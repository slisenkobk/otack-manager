<?php
declare(strict_types=1);
namespace App\Controller;

use App\Controller\Concerns\AssertsProjectMember;
use App\Http\Csrf;
use App\Http\Request;
use App\Http\Response;
use App\Repository\AttachmentRepository;
use App\Repository\CommentRepository;
use App\Repository\ProjectMemberRepository;
use App\Repository\ProjectRepository;
use App\Repository\TagRepository;
use App\Repository\TaskColumnRepository;
use App\Repository\TaskLinkRepository;
use App\Repository\TaskParticipantRepository;
use App\Repository\TaskRepository;
use App\Repository\UserRepository;
use App\Service\DomainEvents;
use App\Service\EntityLifecycle;
use App\View\Renderer;
use PDO;

final class TaskController extends BaseController {
    use AssertsProjectMember;

    public function __construct(
        Renderer $view,
        ?array $user,
        private TaskRepository $tasks,
        private ProjectRepository $projects,
        private ProjectMemberRepository $members,
        private TaskColumnRepository $columns,
        private TaskLinkRepository $taskLinks,
        private TagRepository $tags,
        private UserRepository $users,
        private CommentRepository $comments,
        private AttachmentRepository $attachments,
        private EntityLifecycle $lifecycle,
        private DomainEvents $domainEvents,
        private Csrf $csrf,
        private PDO $db,
        private TaskParticipantRepository $participants,
    ) {
        parent::__construct($view, $user);
    }

    public function create(Request $req, array $params): void {
        $projectId = (int)$params['id'];
        if (!$this->projects->findById($projectId)) {
            Response::json(['error' => 'Project not found'], 404); return;
        }
        $this->assertMember($projectId);
        $data = $req->jsonBody($req->post);
        $columnId = (int)($data['column_id'] ?? 0);
        $title = trim($data['title'] ?? '');
        if (!$columnId || $title === '') {
            Response::json(['error' => 'column_id and title required'], 422); return;
        }
        if (mb_strlen($title) > TaskRepository::TITLE_MAX) { self::titleTooLong(); return; }
        $id = $this->tasks->create($projectId, $columnId, $title, (int)$this->user['id']);
        $task = $this->tasks->findById($id);
        $project = $this->projects->findById($projectId);
        $this->domainEvents->taskCreated($this->user, $task, $project, $columnId);
        Response::json(['ok' => true, 'task' => [
            'id' => (int)$task['id'],
            'title' => $task['title'],
            'column_id' => (int)$task['column_id'],
            'position' => (float)$task['position'],
            'priority' => $task['priority'] ?? 'none',
            'assignee_id' => $task['assignee_id'] ? (int)$task['assignee_id'] : null,
        ]]);
    }

    public function show(Request $req, array $params): void {
        $id = (int)$params['id'];
        $task = $this->tasks->findById($id);
        if (!$task) { Response::notFound(); return; }
        $projectId = (int)$task['project_id'];
        $project = $this->projects->findById($projectId);
        $isAdmin = \App\Service\RolePolicy::isAdmin($this->user);
        if (!$isAdmin && !$this->members->isMember($projectId, (int)$this->user['id'])) {
            Response::forbidden(); return;
        }
        $columns = $this->columns->listForProject($projectId);
        $members = $this->members->list($projectId);
        $comments = $this->comments->listFor('task', $id);
        $attachments = $this->attachments->listFor('task', $id);
        $commentIds = array_column($comments, 'id');
        $commentAttachments = [];
        if ($commentIds) {
            $placeholders = implode(',', array_fill(0, count($commentIds), '?'));
            $stmt = $this->db->prepare(
                "SELECT * FROM attachments WHERE entity_type = 'comment' AND entity_id IN ($placeholders) ORDER BY created_at ASC"
            );
            $stmt->execute($commentIds);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $a) {
                $commentAttachments[(int)$a['entity_id']][] = $a;
            }
        }
        // Files attached on comments — flattened for the "From comments" panel section
        $commentAttachmentsFlat = [];
        foreach ($commentAttachments as $cid => $list) {
            foreach ($list as $a) {
                $a['comment_id'] = $cid;
                $commentAttachmentsFlat[] = $a;
            }
        }
        // Bare URLs inside comment bodies — collected once per URL with first author
        $commentLinks = [];
        $seenUrls = [];
        foreach ($comments as $c) {
            if (preg_match_all('#https?://[^\s<>"\)\]]+#i', (string)$c['body'], $m)) {
                foreach ($m[0] as $url) {
                    $url = rtrim($url, '.,;:!?');
                    if ($url === '' || isset($seenUrls[$url])) continue;
                    $seenUrls[$url] = true;
                    $commentLinks[] = [
                        'url'         => $url,
                        'author_name' => $c['author_name'] ?? '',
                        'comment_id'  => (int)$c['id'],
                    ];
                }
            }
        }
        $taskTags    = $this->tags->listForTask($id);
        $allTaskTags = $this->tags->listAll();
        $linkedTasks = $this->taskLinks->listForTask($id);
        // The assignee is the responsible person, never also a participant.
        $assigneeId = (int)($task['assignee_id'] ?? 0);
        $participants = array_values(array_filter(
            $this->participants->listForTask($id), fn($p) => $p['user_id'] !== $assigneeId
        ));
        $createdBy = $this->users->findById((int)$task['created_by']);
        // The project made from this task: name and link only for those who can
        // open it (it may have been renamed since), a neutral line for the rest.
        $promotedProject = $this->projects->findBySourceTask($id);
        $canOpenPromoted = $promotedProject
            && ($isAdmin || $this->members->isMember((int)$promotedProject['id'], (int)$this->user['id']));
        $csrfToken = $this->csrf->token();
        $sidebar = $this->view->render('partials/sidebar', [
            'user' => $this->user, 'activeNav' => 'projects', 'csrfToken' => $csrfToken,
        ]);
        $topbar = $this->view->render('partials/topbar', [
            'user' => $this->user,
            'crumb' => $project['name'],
            'crumbExtra' => '<span class="topbar__title-sub">/ ' . e(t('tasks.crumb_id', ['id' => (int)$id])) . '</span>',
        ]);
        Response::html($this->view->render('layouts/main', [
            'title' => $task['title'] . ' — ' . $project['name'],
            'csrfToken' => $csrfToken,
            'sidebar' => $sidebar,
            'topbar' => $topbar,
            'content' => $this->view->render('tasks/show', [
                'task' => $task, 'project' => $project, 'columns' => $columns,
                'members' => $members, 'comments' => $comments, 'attachments' => $attachments,
                'createdBy' => $createdBy, 'csrfToken' => $csrfToken,
                'currentUserId' => (int)$this->user['id'], 'isAdmin' => $isAdmin,
                'canEdit' => true,
                'canEditTask' => \App\Service\RolePolicy::canEditTask($this->user, $task, $this->members),
                'canCreateProject' => \App\Service\RolePolicy::canCreateProject($this->user),
                'taskTags'    => $taskTags,
                'allTaskTags' => $allTaskTags,
                'commentAttachments' => $commentAttachments,
                'commentAttachmentsFlat' => $commentAttachmentsFlat,
                'commentLinks' => $commentLinks,
                'tabCounts'   => $this->tasks->countsForProject($projectId),
                'linkedTasks' => $linkedTasks,
                'participants' => $participants,
                'promotedProject' => $promotedProject,
                'canOpenPromoted' => $canOpenPromoted,
            ]),
        ]));
    }

    public function update(Request $req, array $params): void {
        $id = (int)$params['id'];
        $task = $this->tasks->findById($id);
        if (!$task) { Response::json(['error' => 'Not found'], 404); return; }
        $this->assertMember((int)$task['project_id']);
        $data = $req->jsonBody([]);

        // Title/description are "structural" edits — restricted to the author,
        // project manager (owner), or admin. Status / assignee / due / priority
        // remain open to any project member (employees can re-prioritise, move).
        $touchesRestricted = isset($data['title']) || array_key_exists('description', $data);
        if ($touchesRestricted && !\App\Service\RolePolicy::canEditTask($this->user, $task, $this->members)) {
            Response::json(['error' => 'Only the task author or project owner can edit title/description'], 403); return;
        }

        $fields = [];
        if (isset($data['title'])) {
            $title = trim((string)$data['title']);
            if ($title === '') { Response::json(['error' => 'Title cannot be empty'], 422); return; }
            if (mb_strlen($title) > TaskRepository::TITLE_MAX) { self::titleTooLong(); return; }
            $fields['title'] = $title;
        }
        if (array_key_exists('description', $data)) {
            $rawDesc = $data['description'] === '' ? '' : (string)$data['description'];
            // cleanRich(), not clean(): task descriptions carry the wider
            // allow-list (headings, tables, images) — see
            // HtmlSanitizer::cleanRich() and TasksHandler::sanitizeDescription()
            // for why. Every render path for this field uses cleanRich() too.
            $fields['description'] = $rawDesc === '' ? null : \App\Service\HtmlSanitizer::cleanRich($rawDesc);
        }
        if (isset($data['column_id'])) {
            $newColumnId = (int)$data['column_id'];
            // Validate the column belongs to this task's project — otherwise a
            // member of two projects could move a task across project boundaries
            // just by sending the foreign column id.
            $cols = $this->columns->listForProject((int)$task['project_id']);
            $byId = [];
            foreach ($cols as $c) { $byId[(int)$c['id']] = $c; }
            if (!isset($byId[$newColumnId])) {
                Response::json(['error' => 'Column does not belong to this project'], 422); return;
            }
            $fields['column_id'] = $newColumnId;
            if ($newColumnId !== (int)$task['column_id']) {
                $fields += EntityLifecycle::subStatusChange($task, $cols, $newColumnId);
            }
        }
        if (array_key_exists('assignee_id', $data)) {
            $aid = $data['assignee_id'];
            $fields['assignee_id'] = $aid === null || $aid === '' ? null : (int)$aid;
        }
        if (array_key_exists('due_date', $data)) {
            $fields['due_date'] = $data['due_date'] === '' ? null : $data['due_date'];
        }
        if (array_key_exists('priority', $data)) {
            $p = (string)$data['priority'];
            $allowedP = ['none', 'low', 'medium', 'high', 'urgent'];
            $fields['priority'] = in_array($p, $allowedP, true) ? $p : 'none';
        }

        $this->tasks->update($id, $fields);
        $fresh = $this->tasks->findById($id);
        if (isset($fields['column_id']) && (int)$fields['column_id'] !== (int)$task['column_id']) {
            $cols = $this->columns->listForProject((int)$task['project_id']);
            $newColName = '';
            foreach ($cols as $c) if ((int)$c['id'] === (int)$fields['column_id']) { $newColName = $c['name']; break; }
            $this->domainEvents->taskStatusChanged($this->user, $id, (int)$task['project_id'], (string)$fresh['title'], (int)$fields['column_id'], $newColName);
        }
        if (array_key_exists('assignee_id', $fields) && (int)($fields['assignee_id'] ?? 0) !== (int)($task['assignee_id'] ?? 0)) {
            $this->domainEvents->taskAssigneeChanged($this->user, $id, (string)$fresh['title'], $fields['assignee_id']);
            // The new responsible person stops being a participant (same as API v1).
            $newAid = (int)($fields['assignee_id'] ?? 0);
            if ($newAid && $this->participants->isParticipant($id, $newAid)) {
                $this->participants->set($id, array_values(array_diff($this->participants->userIds($id), [$newAid])));
            }
        }
        // Never trust the stored value: sanitise on read exactly as
        // views/tasks/show.php does, then enhance plain links into preview
        // cards. The client assigns this straight to innerHTML
        // (public/assets/js/task-page.js), so this is the last gate.
        // cleanRich() to match the write path above and every other task
        // description render site — a mismatch here would silently drop
        // headings/tables between save and view.
        $descHtml = \App\Service\LinkPreview::enhance(
            \App\Service\HtmlSanitizer::cleanRich((string)($fresh['description'] ?? ''))
        );
        Response::json([
            'ok' => true,
            'task' => [
                'id' => (int)$fresh['id'],
                'title' => $fresh['title'],
                'description' => $fresh['description'],
                'description_html' => $descHtml,
                'column_id' => (int)$fresh['column_id'],
                'assignee_id' => $fresh['assignee_id'] ? (int)$fresh['assignee_id'] : null,
                'due_date' => $fresh['due_date'],
                'priority' => $fresh['priority'] ?? 'none',
                'sub_status' => $fresh['sub_status'] ?? null,
            ],
        ]);
    }

    private static function titleTooLong(): void {
        Response::json([
            'error'  => t('tasks.error.title_too_long', ['max' => TaskRepository::TITLE_MAX]),
            'fields' => ['title' => 'too_long'],
        ], 422);
    }

    public function delete(Request $req, array $params): void {
        $id = (int)$params['id'];
        $task = $this->tasks->findById($id);
        if (!$task) { Response::json(['error' => 'Not found'], 404); return; }
        $this->assertMember((int)$task['project_id']);
        if (!\App\Service\RolePolicy::canEditTask($this->user, $task, $this->members)) {
            Response::json(['error' => 'Only the task author or project owner can delete this task'], 403); return;
        }
        $project = $this->projects->findById((int)$task['project_id']);
        // Shared with the API (TasksHandler::destroy): deletes the row and
        // detaches form submissions, poll summaries and task links.
        $this->lifecycle->deleteTask($id);
        $this->domainEvents->taskDeleted($this->user, $task, $project);
        Response::json(['ok' => true]);
    }
}
