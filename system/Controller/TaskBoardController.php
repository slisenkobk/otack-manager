<?php
declare(strict_types=1);
namespace App\Controller;

use App\Controller\Concerns\AssertsProjectMember;
use App\Http\Request;
use App\Http\Response;
use App\Repository\ProjectMemberRepository;
use App\Repository\ProjectRepository;
use App\Repository\TaskColumnRepository;
use App\Repository\TaskParticipantRepository;
use App\Repository\TaskRepository;
use App\Service\DomainEvents;
use App\Service\EntityLifecycle;
use App\View\Renderer;
use PDO;

final class TaskBoardController extends BaseController {
    use AssertsProjectMember;

    public function __construct(
        Renderer $view,
        ?array $user,
        private TaskRepository $tasks,
        private ProjectRepository $projects,
        private ProjectMemberRepository $members,
        private EntityLifecycle $lifecycle,
        private DomainEvents $domainEvents,
        private PDO $db,
        private TaskColumnRepository $columns,
        private TaskParticipantRepository $participants,
    ) {
        parent::__construct($view, $user);
    }

    public function move(Request $req, array $params): void {
        $taskId = (int)$params['id'];
        $task = $this->tasks->findById($taskId);
        if (!$task) { Response::json(['error' => 'Not found'], 404); return; }
        $this->assertMember((int)$task['project_id']);
        $data = $req->jsonBody([]);
        $columnId = (int)($data['column_id'] ?? 0);
        $position = (float)($data['position'] ?? 0);
        if (!$columnId) { Response::json(['error' => 'column_id required'], 422); return; }
        // Drag on a sorted board: the neighbours are not in manual order, so
        // the card goes to the end of the target column.
        if (!empty($data['end'])) {
            $stmt = $this->db->prepare('SELECT COALESCE(MAX(position), 0) FROM tasks WHERE column_id = ? AND id <> ?');
            $stmt->execute([$columnId, $taskId]);
            $position = (float)$stmt->fetchColumn() + 1024.0;
        }

        // Shared with the API (TasksHandler::move / PATCH column_id): writes
        // the reopened/returned sub_status badge. A foreign column id would
        // move the task across project boundaries — refuse it.
        $newCol = $this->lifecycle->moveTask($task, $columnId, $position);
        if ($newCol === null) {
            Response::json(['error' => 'Column does not belong to this project'], 422); return;
        }

        $newColName = $newCol['name'] ?? '';
        $this->domainEvents->taskStatusChanged($this->user, $taskId, (int)$task['project_id'], (string)$task['title'], $columnId, $newColName);
        $fresh = $this->tasks->findById($taskId);
        Response::json(['ok' => true, 'sub_status' => $fresh['sub_status'] ?? null, 'position' => (float)($fresh['position'] ?? $position)]);
    }

    public function listForColumn(Request $req, array $params): void {
        $projectId = (int)$params['id'];
        $columnId  = (int)$params['cid'];
        if (!$this->projects->findById($projectId)) { Response::json(['error' => 'Not found'], 404); return; }
        $this->assertMember($projectId);
        // The column must belong to the project the caller was checked against.
        $column = $this->columns->findById($columnId);
        if (!$column || (int)$column['project_id'] !== $projectId) { Response::json(['error' => 'Not found'], 404); return; }
        $offset = max(0, (int)($req->query['offset'] ?? 0));
        $limit  = min(200, max(1, (int)($req->query['limit'] ?? 50)));
        $rows   = $this->tasks->listForColumnPaged($columnId, $limit, $offset);
        $total  = $this->tasks->countForColumn($columnId);

        $taskIds = array_column($rows, 'id');
        $tagsByTask = [];
        $metaByTask = [];
        if ($taskIds) {
            $placeholders = implode(',', array_fill(0, count($taskIds), '?'));
            $stmt = $this->db->prepare(
                "SELECT ttm.task_id, t.id, t.name, t.color
                 FROM task_tag_map ttm
                 INNER JOIN tags t ON t.id = ttm.tag_id
                 WHERE ttm.task_id IN ($placeholders)"
            );
            $stmt->execute($taskIds);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $tagsByTask[(int)$r['task_id']][] = ['id' => (int)$r['id'], 'name' => $r['name'], 'color' => $r['color']];
            }
            $stmt = $this->db->prepare(
                "SELECT t.id,
                        (SELECT COUNT(*) FROM comments WHERE entity_type='task' AND entity_id = t.id) AS comments,
                        (SELECT COUNT(*) FROM attachments WHERE entity_type='task' AND entity_id = t.id) AS attachments,
                        (SELECT COUNT(*) FROM task_links WHERE task_id = t.id OR linked_task_id = t.id) AS links
                 FROM tasks t WHERE t.id IN ($placeholders)"
            );
            $stmt->execute($taskIds);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $metaByTask[(int)$r['id']] = [
                    'comments' => (int)$r['comments'],
                    'attachments' => (int)$r['attachments'],
                    'links' => (int)$r['links'],
                ];
            }
        }

        // Same `participants` rows ProjectController::show puts on cards.
        $byTask = $this->participants->listForTasks($taskIds);
        foreach ($rows as &$r) $r['participants'] = $byTask[(int)$r['id']] ?? [];
        unset($r);

        $format  = ($req->query['format'] ?? 'card') === 'backlog' ? 'backlog' : 'card';
        $partial = $format === 'backlog' ? 'backlog-row' : 'kanban-card';

        // Resolve assignee names for backlog rendering
        if ($format === 'backlog') {
            $assignees = array_filter(array_unique(array_map(fn($r) => (int)($r['assignee_id'] ?? 0), $rows)));
            if ($assignees) {
                $placeholders = implode(',', array_fill(0, count($assignees), '?'));
                $stmt = $this->db->prepare("SELECT id, name FROM users WHERE id IN ($placeholders)");
                $stmt->execute(array_values($assignees));
                $byId = [];
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $u) { $byId[(int)$u['id']] = $u['name']; }
                foreach ($rows as &$r) {
                    if (!empty($r['assignee_id']) && isset($byId[(int)$r['assignee_id']])) {
                        $r['assignee_name'] = $byId[(int)$r['assignee_id']];
                    }
                }
                unset($r);
            }
        }

        ob_start();
        foreach ($rows as $t) {
            $tags = $tagsByTask[(int)$t['id']] ?? [];
            $meta = $metaByTask[(int)$t['id']] ?? ['comments' => 0, 'attachments' => 0, 'links' => 0];
            require APP_ROOT . '/views/partials/' . $partial . '.php';
        }
        $html = ob_get_clean();
        Response::json([
            'ok'    => true,
            'html'  => $html,
            'count' => count($rows),
            'total' => $total,
        ]);
    }
}
