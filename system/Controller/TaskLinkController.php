<?php
declare(strict_types=1);
namespace App\Controller;

use App\Controller\Concerns\AssertsProjectMember;
use App\Http\Request;
use App\Http\Response;
use App\Repository\AttachmentRepository;
use App\Repository\ProjectMemberRepository;
use App\Repository\ProjectRepository;
use App\Repository\TagRepository;
use App\Repository\TaskColumnRepository;
use App\Repository\TaskLinkRepository;
use App\Repository\TaskRepository;
use App\Service\DomainEvents;
use App\View\Renderer;
use PDO;

final class TaskLinkController extends BaseController {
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
        private AttachmentRepository $attachments,
        private DomainEvents $domainEvents,
        private PDO $db,
    ) {
        parent::__construct($view, $user);
    }

    public function search(Request $req, array $params): void {
        $projectId = (int)$params['id'];
        if (!$this->projects->findById($projectId)) {
            Response::json(['error' => 'Not found'], 404); return;
        }
        $this->assertMember($projectId);
        $q   = trim($req->query['q'] ?? '');
        $tag = trim($req->query['tag'] ?? '');
        $db  = $this->db;

        if ($q !== '' || $tag !== '') {
            $qLower = mb_strtolower($q);
            if ($tag !== '') {
                $sql = "SELECT DISTINCT t.id FROM tasks t
                        INNER JOIN task_tag_map m ON m.task_id = t.id
                        INNER JOIN tags g ON g.id = m.tag_id
                        WHERE t.project_id = ? AND LOWER(g.name) = LOWER(?)"
                      . ($q !== '' ? " AND LOWER(t.title) LIKE ?" : "")
                      . " LIMIT 200";
                $p = [$projectId, $tag];
                if ($q !== '') $p[] = '%' . $qLower . '%';
                $stmt = $db->prepare($sql);
                $stmt->execute($p);
            } else {
                $stmt = $db->prepare(
                    "SELECT id FROM tasks WHERE project_id = ? AND LOWER(title) LIKE ? LIMIT 200"
                );
                $stmt->execute([$projectId, '%' . $qLower . '%']);
            }
            $ids = array_map('intval', array_column($stmt->fetchAll(), 'id'));
        } else {
            $ids = null; // null = no filter
        }
        Response::json(['ok' => true, 'ids' => $ids]);
    }

    public function searchLinkable(Request $req, array $params): void {
        $id = (int)$params['id'];
        $task = $this->tasks->findById($id);
        if (!$task) { Response::json(['error' => 'Not found'], 404); return; }
        $projectId = (int)$task['project_id'];
        $this->assertMember($projectId);

        $q = trim($req->query['q'] ?? '');
        $linkedIds = $this->taskLinks->linkedIds($id);
        $exclude = array_merge([$id], $linkedIds);

        $placeholders = implode(',', array_fill(0, count($exclude), '?'));
        $sql = "SELECT t.id, t.title, c.name AS column_name, c.color AS column_color,
                       c.is_done AS column_is_done, c.is_backlog AS column_is_backlog
                FROM tasks t
                INNER JOIN task_columns c ON c.id = t.column_id
                WHERE t.project_id = ? AND t.id NOT IN ($placeholders)";
        $args = array_merge([$projectId], $exclude);
        if ($q !== '') {
            $sql .= ' AND (LOWER(t.title) LIKE ? OR CAST(t.id AS TEXT) = ?)';
            $args[] = '%' . mb_strtolower($q) . '%';
            $args[] = $q;
        }
        $sql .= ' ORDER BY t.id DESC LIMIT 30';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);
        Response::json(['ok' => true, 'tasks' => $stmt->fetchAll(\PDO::FETCH_ASSOC)]);
    }

    public function link(Request $req, array $params): void {
        $id = (int)$params['id'];
        $task = $this->tasks->findById($id);
        if (!$task) { Response::json(['error' => 'Not found'], 404); return; }
        $projectId = (int)$task['project_id'];
        $this->assertMember($projectId);

        $data = $req->jsonBody([]);
        $other = (int)($data['linked_task_id'] ?? 0);
        if ($other <= 0 || $other === $id) { Response::json(['error' => 'Invalid task'], 422); return; }
        $otherTask = $this->tasks->findById($other);
        if (!$otherTask || (int)$otherTask['project_id'] !== $projectId) {
            Response::json(['error' => 'Task must be in the same project'], 422); return;
        }
        $created = $this->taskLinks->link($id, $other, (int)$this->user['id']);

        if ($created) {
            $project = $this->projects->findById($projectId);
            $this->domainEvents->taskLinked($this->user, $task, $otherTask, $project);
        }

        // Return the linked-task row for instant UI render
        $stmt = $this->db->prepare(
            "SELECT t.id, t.title, t.column_id, t.priority, t.sub_status,
                    c.name AS column_name, c.color AS column_color,
                    c.is_done AS column_is_done, c.is_backlog AS column_is_backlog
             FROM tasks t INNER JOIN task_columns c ON c.id = t.column_id
             WHERE t.id = ?"
        );
        $stmt->execute([$other]);
        Response::json(['ok' => true, 'task' => $stmt->fetch(\PDO::FETCH_ASSOC)]);
    }

    public function unlink(Request $req, array $params): void {
        $id = (int)$params['id'];
        $other = (int)$params['otherId'];
        $task = $this->tasks->findById($id);
        if (!$task) { Response::json(['error' => 'Not found'], 404); return; }
        $this->assertMember((int)$task['project_id']);
        $otherTask = $this->tasks->findById($other);
        $this->taskLinks->unlink($id, $other);
        $project = $this->projects->findById((int)$task['project_id']);
        $this->domainEvents->taskUnlinked($this->user, $task, $other, $otherTask, $project);
        Response::json(['ok' => true]);
    }

    /**
     * Spin a task off into a new project. Copies:
     *  - title → name, description → description
     *  - attachments (duplicates rows pointing at the same files; both task and project keep them)
     *  - tags      (finds/creates a project-scope tag with same name/color for each task tag)
     */
    public function promoteToProject(Request $req, array $params): void {
        $id   = (int)$params['id'];
        $task = $this->tasks->findById($id);
        if (!$task) { Response::json(['error' => 'Not found'], 404); return; }
        $this->assertMember((int)$task['project_id']);
        if (!\App\Service\RolePolicy::canPromoteTaskToProject($this->user)) {
            Response::json(['error' => 'Employees cannot create projects'], 403); return;
        }

        $name = trim((string)$task['title']);
        if ($name === '') { Response::json(['error' => 'Task has no title'], 422); return; }
        // Re-sanitise on copy: the source row may predate the sanitiser, or
        // have been written through a path that did not sanitise.
        //
        // Deliberately `clean()`, not `cleanRich()`: project descriptions
        // stay on the narrow allow-list everywhere (see ProjectController),
        // even though task descriptions are now `cleanRich()`. Promoting a
        // task whose description contains a heading or table therefore
        // loses that markup here — known and accepted, not an oversight.
        $description = \App\Service\HtmlSanitizer::clean((string)($task['description'] ?? ''));

        $newId = $this->projects->create($name, $description !== '' ? $description : null, (int)$this->user['id']);
        $this->members->add($newId, (int)$this->user['id'], 'owner');
        $this->columns->seedDefaults($newId);

        // Duplicate attachment rows so the new project carries the same files
        // (filename column is a path, shared — files themselves are not copied).
        $attachments = $this->attachments->listFor('task', $id);
        foreach ($attachments as $a) {
            $this->attachments->create([
                'entity_type'   => 'project',
                'entity_id'     => $newId,
                'filename'      => $a['filename'],
                'original_name' => $a['original_name'],
                'mime'          => $a['mime'],
                'size'          => (int)$a['size'],
                'is_image'      => (int)$a['is_image'] === 1,
                'uploaded_by'   => (int)$this->user['id'],
            ]);
        }

        // Copy tags. Task tags live in 'task' scope, project tags in 'project'
        // scope — so we resolve/create a sibling tag in the project scope by name+color.
        $tagsRepo = $this->tags;
        foreach ($tagsRepo->listForTask($id) as $tg) {
            $projTagId = $tagsRepo->create('project', (string)$tg['name'], (string)($tg['color'] ?? '#8B7C68'));
            $tagsRepo->attachToProject($newId, $projTagId);
        }

        $this->domainEvents->projectPromotedFromTask($this->user, $newId, $name, $task, count($attachments));

        Response::json(['ok' => true, 'project_id' => $newId, 'url' => '/projects/' . $newId . '?tab=overview']);
    }
}
