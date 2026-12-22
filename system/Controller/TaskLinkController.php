<?php
declare(strict_types=1);
namespace App\Controller;

use App\Database\TextSearch;
use App\Controller\Concerns\AssertsProjectMember;
use App\Http\Request;
use App\Http\Response;
use App\Repository\ProjectMemberRepository;
use App\Repository\ProjectRepository;
use App\Repository\TaskLinkRepository;
use App\Repository\TaskRepository;
use App\Service\DomainEvents;
use App\Service\TaskPromotion;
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
        private TaskLinkRepository $taskLinks,
        private TaskPromotion $promotion,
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
                        WHERE t.project_id = ? AND " . TextSearch::lower($db, 'g.name') . " = ?"
                      . ($q !== '' ? " AND " . TextSearch::anyLike($db, ['t.title']) : "");
                $p = [$projectId, mb_strtolower($tag)];
                if ($q !== '') $p[] = '%' . $qLower . '%';
                $stmt = $db->prepare($sql);
                $stmt->execute($p);
            } else {
                $stmt = $db->prepare(
                    "SELECT id FROM tasks WHERE project_id = ? AND " . TextSearch::anyLike($db, ['title'])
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
            // A number also finds the task by id. Compared as an integer:
            // CAST(... AS TEXT) is not valid on MySQL.
            $byId = ctype_digit($q);
            $sql .= ' AND (' . TextSearch::anyLike($this->db, ['t.title']) . ($byId ? ' OR t.id = ?' : '') . ')';
            $args[] = '%' . mb_strtolower($q) . '%';
            if ($byId) $args[] = (int)$q;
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
     * Spin a task off into a new project (TaskPromotion does the copying).
     * Asking again returns the project created the first time.
     */
    public function promoteToProject(Request $req, array $params): void {
        $id   = (int)$params['id'];
        $task = $this->tasks->findById($id);
        if (!$task) { Response::json(['error' => 'Not found'], 404); return; }
        $this->assertMember((int)$task['project_id']);
        if (!\App\Service\RolePolicy::canPromoteTaskToProject($this->user)) {
            Response::json(['error' => 'Employees cannot create projects'], 403); return;
        }

        $res = $this->promotion->promote($this->user, $id);
        if (isset($res['error'])) {
            if ($res['error'] === TaskPromotion::ERR_NO_TITLE) { Response::json(['error' => 'Task has no title'], 422); return; }
            Response::json(['error' => 'Not found'], 404); return;
        }
        // The task normally moves to Done; tell the user when it could not.
        $notice = $res['source_task_state'] === TaskPromotion::TASK_NO_DONE_COLUMN ? t('tasks.promoted.no_done_column') : null;
        Response::json(['ok' => true, 'notice' => $notice] + $res);
    }
}
