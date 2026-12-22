<?php
declare(strict_types=1);
namespace App\Controller;

use App\Http\Request;
use App\Http\Response;
use App\Http\ValidationException;
use App\Http\Validator;
use App\Repository\AttachmentRepository;
use App\Repository\CommentRepository;
use App\Repository\ProjectMemberRepository;
use App\Repository\ProjectRepository;
use App\Repository\TagRepository;
use App\Repository\TaskColumnRepository;
use App\Repository\TaskParticipantRepository;
use App\Repository\TaskRepository;
use App\Repository\UserRepository;
use App\Service\DomainEvents;
use App\Service\EntityLifecycle;
use App\Service\ProjectAutoArchive;
use App\View\Renderer;
use PDO;

final class ProjectController extends BaseController {
    public function __construct(
        Renderer $view,
        ?array $user,
        private ProjectRepository $projects,
        private ProjectMemberRepository $members,
        private TaskColumnRepository $columns,
        private TaskRepository $tasks,
        private TagRepository $tags,
        private UserRepository $users,
        private CommentRepository $comments,
        private AttachmentRepository $attachments,
        private EntityLifecycle $lifecycle,
        private DomainEvents $domainEvents,
        private PDO $db,
        private TaskParticipantRepository $participants,
        private ?ProjectAutoArchive $autoArchive = null,
    ) {
        parent::__construct($view, $user);
    }


    private function assertAccess(array $project): void {
        $isAdmin = $this->user['role'] === 'admin';
        if (!$isAdmin && !$this->members->isMember((int)$project['id'], (int)$this->user['id'])) {
            Response::forbidden('Not a project member'); exit;
        }
    }

    public function index(Request $req, array $params = []): void {
        $this->autoArchive?->runIfStale(); // projects paused for six months; once a day, never throws
        $isAdmin = $this->user['role'] === 'admin';
        $allStatuses = array_keys(\project_statuses());
        $reqStatus   = (string)($req->query['status'] ?? 'active');
        $status  = in_array($reqStatus, $allStatuses, true) ? $reqStatus : 'active';
        $query   = trim((string)($req->query['q'] ?? ''));
        $page    = max(1, (int)($req->query['page'] ?? 1));
        $perPage = 12;
        $offset  = ($page - 1) * $perPage;
        $list    = $this->projects->listForUserPaged((int)$this->user['id'], $isAdmin, $status, $perPage, $offset, $query);
        $taskCounts = $this->tasks->countByProject(array_map(fn($p) => (int)$p['id'], $list));
        $statusCounts = [];
        foreach ($allStatuses as $s) {
            $statusCounts[$s] = $this->projects->countAllForUser((int)$this->user['id'], $isAdmin, $s, $query);
        }
        $total   = $statusCounts[$status] ?? 0;
        $pages   = max(1, (int)ceil($total / $perPage));
        $csrf = $this->csrfToken();
        $sidebar = $this->view->render('partials/sidebar', ['user' => $this->user, 'activeNav' => 'projects', 'csrfToken' => $csrf]);
        $topbar  = $this->view->render('partials/topbar', ['user' => $this->user, 'crumb' => t('nav.projects')]);
        Response::html($this->view->render('layouts/main', [
            'title' => t('nav.projects'), 'csrfToken' => $csrf, 'sidebar' => $sidebar, 'topbar' => $topbar,
            'content' => $this->view->render('projects/index', [
                'projects'      => $list,
                'status'        => $status,
                'page'          => $page,
                'pages'         => $pages,
                'total'         => $total,
                'statusCounts'  => $statusCounts,
                'taskCounts'    => $taskCounts,
                'query'         => $query,
                'canCreateProject' => \App\Service\RolePolicy::canCreateProject($this->user),
            ]),
        ]));
    }

    public function create(Request $req, array $params = []): void {
        if (!\App\Service\RolePolicy::canCreateProject($this->user)) {
            if ($this->isJsonRequest($req)) { Response::json(['error' => 'Forbidden'], 403); return; }
            Response::forbidden('Employees cannot create projects'); return;
        }
        $isJson = $this->isJsonRequest($req);
        $data   = $isJson ? $req->jsonBody([]) : $req->post;
        try {
            $clean = Validator::for($data)->required('name')->maxLength('name', ProjectRepository::NAME_MAX)->clean();
        } catch (ValidationException $e) {
            $msg = $e->fields['name'] === 'too_long' ? self::nameTooLong() : 'Name is required';
            if ($isJson) { Response::json(['error' => $msg, 'fields' => $e->fields], 422); return; }
            Response::redirect('/projects'); return;
        }
        $name        = $clean['name'];
        $description = \App\Service\HtmlSanitizer::clean(trim((string)($data['description'] ?? '')));
        // ProjectRepository::create already wraps its INSERT in a transaction.
        // We run member add and column seed after, each atomic on its own.
        $color = $data['color'] ?? null;
        $id = $this->projects->create($name, $description ?: null, (int)$this->user['id'], $color);
        $this->members->add($id, (int)$this->user['id'], 'owner');
        $this->columns->seedDefaults($id);
        $this->domainEvents->projectCreated($this->user, $id, $name);
        if ($isJson) { Response::json(['ok' => true, 'id' => $id]); return; }
        Response::redirect('/projects/' . $id . '?tab=overview');
    }

    public function show(Request $req, array $params): void {
        $id      = (int)$params['id'];
        $project = $this->projects->findById($id);
        if (!$project) { Response::notFound(); return; }
        $this->assertAccess($project);
        $columns    = $this->columns->listForProject($id);
        $members    = $this->members->list($id);
        $tasksByCol = $this->tasks->listForProject($id);
        // Card rows carry `participants` (kanban "Mine" filter + avatars).
        $byTask = $this->participants->listForTasks(array_column(array_merge([], ...array_values($tasksByCol)), 'id'));
        foreach ($tasksByCol as &$colRows) {
            foreach ($colRows as &$r) $r['participants'] = $byTask[(int)$r['id']] ?? [];
        }
        unset($colRows, $r);
        $taskTags   = $this->tags->listForProjectTasks($id);
        $taskMeta   = $this->tasks->countMetaForProject($id);
        $allTaskTagsInProject = [];
        foreach ($taskTags as $tags) {
            foreach ($tags as $t) {
                $allTaskTagsInProject[$t['name']] = $t;
            }
        }
        $allTaskTagsInProject = array_values($allTaskTagsInProject);
        $allUsersRaw = $this->users->listAll();
        $allUsers = array_values(array_filter($allUsersRaw, fn($u) => $u['status'] === 'approved'));
        $canEdit        = ($this->user['role'] === 'admin' || $this->members->isOwner($id, (int)$this->user['id']));
        $isAdmin        = $this->user['role'] === 'admin';
        $currentUserId  = (int)$this->user['id'];
        $canPost        = $isAdmin || $this->members->isMember($id, $currentUserId);
        $projectComments     = $this->comments->listFor('project', $id);
        $projectAttachments  = $this->attachments->listFor('project', $id);
        $commentIds = array_column($projectComments, 'id');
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
        $projectTags         = $this->tags->listForProject($id);
        // The task this project was made from; hidden from whoever can't open it.
        $sourceTask = !empty($project['source_task_id']) ? $this->tasks->findById((int)$project['source_task_id']) : null;
        if ($sourceTask && !$isAdmin && !$this->members->isMember((int)$sourceTask['project_id'], $currentUserId)) $sourceTask = null;
        $allProjectTags      = $this->tags->listAll();
        $csrf    = $this->csrfToken();
        $sidebar = $this->view->render('partials/sidebar', ['user' => $this->user, 'activeNav' => 'projects', 'csrfToken' => $csrf]);
        $statusPill = sprintf(
            '<span class="status status--%s">%s</span>',
            htmlspecialchars((string)$project['status'], ENT_QUOTES, 'UTF-8'),
            htmlspecialchars(\project_status_label($project['status']), ENT_QUOTES, 'UTF-8')
        );
        $topbar  = $this->view->render('partials/topbar', [
            'user'        => $this->user,
            'crumb'       => $project['name'],
            'crumbNum'    => str_pad((string)$project['id'], 2, '0', STR_PAD_LEFT),
            'crumbExtra'  => $statusPill,
            'csrfToken'   => $csrf,
        ]);
        Response::html($this->view->render('layouts/main', [
            'title' => $project['name'], 'csrfToken' => $csrf, 'sidebar' => $sidebar, 'topbar' => $topbar,
            'content' => $this->view->render('projects/show', [
                'project'        => $project,
                'columns'        => $columns,
                'members'        => $members,
                'csrfToken'      => $csrf,
                'tab'            => $req->query['tab'] ?? 'board',
                'tasksByCol'     => $tasksByCol,
                'taskTags'       => $taskTags,
                'taskMeta'       => $taskMeta,
                'allTaskTagsInProject' => $allTaskTagsInProject,
                'allUsers'       => $allUsers,
                'canEdit'        => $canEdit,
                'isAdmin'        => $isAdmin,
                'currentUserId'  => $currentUserId,
                'canPost'        => $canPost,
                'projectComments'     => $projectComments,
                'projectAttachments' => $projectAttachments,
                'commentAttachments' => $commentAttachments,
                'projectTags'        => $projectTags,
                'sourceTask'         => $sourceTask,
                'allProjectTags'     => $allProjectTags,
            ]),
        ]));
    }

    public function editForm(Request $req, array $params): void {
        $id      = (int)$params['id'];
        $project = $this->projects->findById($id);
        if (!$project) { Response::notFound(); return; }
        $isOwnerOrAdmin = $this->user['role'] === 'admin' || $this->members->isOwner($id, (int)$this->user['id']);
        if (!$isOwnerOrAdmin) { Response::forbidden(); return; }
        $csrf    = $this->csrfToken();
        $sidebar = $this->view->render('partials/sidebar', ['user' => $this->user, 'activeNav' => 'projects', 'csrfToken' => $csrf]);
        $topbar  = $this->view->render('partials/topbar', ['user' => $this->user, 'crumb' => t('projects.edit_crumb', ['name' => $project['name']])]);
        Response::html($this->view->render('layouts/main', [
            'title' => t('projects.edit_crumb', ['name' => $project['name']]), 'csrfToken' => $csrf, 'sidebar' => $sidebar, 'topbar' => $topbar,
            'content' => $this->view->render('projects/form', [
                'csrfToken'   => $csrf,
                'project'     => $project,
                'mode'        => 'edit',
                'fieldErrors' => $this->consumeFieldErrors(),
            ]),
        ]));
    }

    public function update(Request $req, array $params): void {
        $id      = (int)$params['id'];
        $project = $this->projects->findById($id);
        if (!$project) { Response::notFound(); return; }
        $isOwnerOrAdmin = $this->user['role'] === 'admin' || $this->members->isOwner($id, (int)$this->user['id']);
        if (!$isOwnerOrAdmin) {
            if ($this->isJsonRequest($req)) { Response::json(['error' => 'Forbidden'], 403); return; }
            Response::forbidden(); return;
        }
        $isJson = $this->isJsonRequest($req);
        $data   = $isJson ? $req->jsonBody([]) : $req->post;
        $fields = [];
        if (isset($data['name'])) {
            $name = trim((string)$data['name']);
            if (mb_strlen($name) > ProjectRepository::NAME_MAX) {
                if ($isJson) { Response::json(['error' => self::nameTooLong(), 'fields' => ['name' => 'too_long']], 422); return; }
                $this->flashFieldErrors(['name' => 'too_long']);
                Response::redirect('/projects/' . $id . '/edit'); return;
            } elseif ($name !== '') {
                $fields['name'] = $name;
            } elseif (!$isJson) {
                // The edit-form posts name= unconditionally; an empty value
                // means the user blanked the input. Flash an inline error
                // so they see what's wrong on the next render.
                $this->flashFieldErrors(['name' => 'required']);
                Response::redirect('/projects/' . $id . '/edit'); return;
            }
        }
        if (array_key_exists('description', $data)) {
            $rawDesc = (string)$data['description'];
            $fields['description'] = trim($rawDesc) === '' ? null : \App\Service\HtmlSanitizer::clean($rawDesc);
        }
        if (isset($data['status'])) {
            $status = trim((string)$data['status']);
            if (in_array($status, array_keys(\project_statuses()), true)) {
                $fields['status'] = $status;
            }
        }
        if (isset($data['color'])) {
            $color = (string)$data['color'];
            if (preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                $fields['color'] = $color;
            }
        }
        foreach (['repo_url', 'default_branch', 'dev_branch', 'dev_url', 'agent_instructions'] as $f) {
            if (!array_key_exists($f, $data)) continue;
            $v = trim((string)$data[$f]);
            $fields[$f] = $v === '' ? null : $v;
        }
        if ($fields) {
            $this->projects->update($id, $fields);
        }
        $fresh   = $this->projects->findById($id);
        $name    = $fields['name'] ?? $project['name'];
        $this->domainEvents->projectUpdated($this->user, $id, $name !== '' ? $name : $project['name']);
        if ($isJson) {
            Response::json([
                'ok' => true,
                'project' => [
                    'id'          => (int)$fresh['id'],
                    'name'        => $fresh['name'],
                    // Sanitise on read, same as views/projects/show.php. The
                    // client moves these nodes into the live document via
                    // <template> + replaceChildren (project-page.js), so a
                    // stored payload would execute — this is the last gate.
                    'description' => \App\Service\LinkPreview::enhance(
                        \App\Service\HtmlSanitizer::clean((string)($fresh['description'] ?? ''))
                    ),
                    'status'      => $fresh['status'],
                    'color'       => $fresh['color'] ?? '#1A1612',
                ],
            ]);
            return;
        }
        Response::redirect('/projects/' . $id);
    }

    public function togglePin(Request $req, array $params): void {
        $id      = (int)$params['id'];
        $project = $this->projects->findById($id);
        if (!$project) { Response::json(['error' => 'Not found'], 404); return; }
        // The pin is shared by everyone who sees the project; same right as in the API.
        if (!\App\Service\RolePolicy::canEditProject($this->user, $project, $this->members)) {
            Response::json(['error' => 'Forbidden'], 403); return;
        }
        $shouldPin = empty($project['pinned_at']);
        $this->projects->setPinned($id, $shouldPin);
        Response::json(['ok' => true, 'pinned' => $shouldPin]);
    }

    private static function nameTooLong(): string {
        return t('projects.error.name_too_long', ['max' => ProjectRepository::NAME_MAX]);
    }

    private function isJsonRequest(Request $req): bool {
        $ct = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
        return stripos($ct, 'application/json') !== false;
    }

    public function delete(Request $req, array $params): void {
        $id      = (int)$params['id'];
        $project = $this->projects->findById($id);
        if (!$project) { Response::notFound(); return; }
        $isOwnerOrAdmin = $this->user['role'] === 'admin' || $this->members->isOwner($id, (int)$this->user['id']);
        if (!$isOwnerOrAdmin) { Response::json(['error' => 'Forbidden'], 403); return; }
        // Shared with the API (ProjectsHandler::destroy): deletes the row and
        // detaches form submissions converted into this project. Refuses a
        // client project with received payments (D8) — archive it instead.
        try {
            $this->lifecycle->deleteProject($id);
        } catch (\App\Service\CrmRuleViolation $e) {
            // Only finance roles learn why (D9): payments are admin-only data.
            $msg = \App\Service\RolePolicy::canSeeCrmFinance($this->user) ? t('crm.error.delete_paid_payments') : t('crm.error.delete_refused');
            Response::json(['error' => $msg, 'code' => $e->reason], 409); return;
        }
        $this->domainEvents->projectDeleted($this->user, $project);
        Response::json(['ok' => true]);
    }

    public function addMember(Request $req, array $params): void {
        $projectId = (int)$params['id'];
        $project = $this->projects->findById($projectId);
        if (!$project) { Response::json(['error' => 'Not found'], 404); return; }
        $isOwnerOrAdmin = $this->user['role'] === 'admin' || $this->members->isOwner($projectId, (int)$this->user['id']);
        if (!$isOwnerOrAdmin) { Response::json(['error' => 'Forbidden'], 403); return; }

        $data = $req->jsonBody([]);
        $userId = (int)($data['user_id'] ?? 0);
        if (!$userId) { Response::json(['error' => 'user_id required'], 422); return; }
        $u = $this->users->findById($userId);
        if (!$u || $u['status'] !== 'approved') {
            Response::json(['error' => 'User must be approved'], 422); return;
        }
        $this->members->add($projectId, $userId);
        Response::json(['ok' => true]);
    }

    public function removeMember(Request $req, array $params): void {
        $projectId = (int)$params['id'];
        $userId = (int)$params['userId'];
        $project = $this->projects->findById($projectId);
        if (!$project) { Response::json(['error' => 'Not found'], 404); return; }
        $isOwnerOrAdmin = $this->user['role'] === 'admin' || $this->members->isOwner($projectId, (int)$this->user['id']);
        if (!$isOwnerOrAdmin) { Response::json(['error' => 'Forbidden'], 403); return; }

        if ($this->members->isLastOwner($projectId, $userId)) {
            Response::json(['error' => 'Cannot remove the last owner'], 422); return;
        }
        $this->members->remove($projectId, $userId);
        Response::json(['ok' => true]);
    }
}
