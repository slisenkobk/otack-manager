<?php
declare(strict_types=1);
namespace App\Api\V1\Handlers\Tasks;

use App\Api\V1\ApiResponse;
use App\Api\V1\JsonRequest;
use App\Repository\TaskRepository;
use App\Service\EntityLifecycle;
use App\Service\RolePolicy;
use App\Http\Request;

/**
 * Create and PATCH endpoints for tasks.
 * Mixed into TasksHandler (routes and activity event names stay under
 * "Tasks"); uses its AGENT_STATES constant and svc()/user() helpers.
 */
trait TaskWrites
{
    /** POST /api/v1/projects/{id}/tasks */
    public function createInProject(Request $req, array $params = []): array
    {
        $projectId = (int)($params['id'] ?? 0);
        $project = $this->svc('projects')->findById($projectId);
        if (!$project) return $this->notFound();
        if (!$this->canSeeProject($project)) return $this->notFound();
        // canEditTask is per-task, but for creation we mirror the controller —
        // member of the project is sufficient (employees can create tasks).
        if (!$this->isMemberOrAdmin($projectId)) return $this->forbidden();

        $body = $this->readBody($req);
        $title = trim((string)($body['title'] ?? ''));
        if ($title === '') {
            return ApiResponse::error(422, 'validation_failed', 'title is required', ['title' => 'required']);
        }
        if (mb_strlen($title) > TaskRepository::TITLE_MAX) return self::titleTooLong();
        $partIds = null;
        if (array_key_exists('participants', $body)) {
            $parsed = $this->participantsService()->parse($projectId, $body['participants']);
            if (isset($parsed['error'])) return $this->participantsError($parsed);
            $partIds = $parsed['ids'];
        }

        // Default column = first non-backlog column by position (the "To Do").
        $columnId = JsonRequest::optionalInt($body, 'column_id');
        $cols = $this->svc('columns')->listForProject($projectId);
        if (!$cols) {
            return ApiResponse::error(422, 'validation_failed', 'project has no columns', ['column_id' => 'required']);
        }
        $byId = [];
        foreach ($cols as $c) { $byId[(int)$c['id']] = $c; }
        if ($columnId !== null) {
            if (!isset($byId[$columnId])) {
                return ApiResponse::error(422, 'validation_failed', 'column_id does not belong to project', ['column_id' => 'invalid']);
            }
        } else {
            $board = array_values(array_filter($cols, fn($c) => (int)($c['is_backlog'] ?? 0) === 0));
            usort($board, fn($a, $b) => (int)$a['position'] <=> (int)$b['position']);
            $columnId = $board ? (int)$board[0]['id'] : (int)$cols[0]['id'];
        }

        $assigneeId = JsonRequest::optionalInt($body, 'assignee_id');
        $description = self::sanitizeDescription(JsonRequest::optionalString($body, 'description'));
        $priority = JsonRequest::optionalString($body, 'priority');
        $subStatus = JsonRequest::optionalString($body, 'sub_status');
        $dueDate = $body['due_date'] ?? null;
        if ($dueDate === '') $dueDate = null;
        if ($dueDate !== null && !(is_string($dueDate) && self::isDueDate($dueDate))) {
            return ApiResponse::error(422, 'validation_failed', 'due_date must be a YYYY-MM-DD date', ['due_date' => 'invalid']);
        }

        $id = $this->svc('tasks')->create($projectId, $columnId, $title, $this->userId(), $description, $assigneeId, $dueDate);

        $patch = [];
        if ($priority !== null && $priority !== '') {
            $allowed = ['none', 'low', 'medium', 'high', 'urgent'];
            $patch['priority'] = in_array($priority, $allowed, true) ? $priority : 'none';
        }
        if ($subStatus !== null && $subStatus !== '') {
            $patch['sub_status'] = $subStatus;
        }
        if ($patch) $this->svc('tasks')->update($id, $patch);

        // Optional tag attachments.
        if (isset($body['tag_ids']) && is_array($body['tag_ids'])) {
            foreach ($body['tag_ids'] as $tagId) {
                $tagId = (int)$tagId;
                if ($tagId > 0) $this->svc('tags')->attachToTask($id, $tagId);
            }
        }

        $task = $this->svc('tasks')->findById($id);
        $this->domainEvents()->taskCreated($this->user(), $task, $project, $columnId);
        if ($partIds !== null) $this->participantsService()->apply($this->user(), $task, $partIds);
        return ApiResponse::created($this->serializeOne($task));
    }

    private static function titleTooLong(): array
    {
        return ApiResponse::error(422, 'validation_failed',
            'title must be at most ' . TaskRepository::TITLE_MAX . ' characters', ['title' => 'too_long']);
    }

    /** A real calendar date, optionally with a time part (`2026-06-15T10:00:00Z`). */
    private static function isDueDate(string $v): bool
    {
        return strlen($v) <= 32
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ][\d:.+Z-]+)?$/', $v, $m) === 1
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    /** PATCH /api/v1/tasks/{id} */
    public function update(Request $req, array $params = []): array
    {
        $id = (int)($params['id'] ?? 0);
        $task = $this->svc('tasks')->findById($id);
        if (!$task) return $this->notFound();
        $project = $this->svc('projects')->findById((int)$task['project_id']);
        if (!$project || !$this->canSeeProject($project)) return $this->notFound();
        if (!RolePolicy::canEditTask($this->user(), $task, $this->svc('members'))) {
            return $this->forbidden();
        }

        $body = $this->readBody($req);
        $partIds = null;
        if (array_key_exists('participants', $body)) {
            $parsed = $this->participantsService()->parse((int)$task['project_id'], $body['participants']);
            if (isset($parsed['error'])) return $this->participantsError($parsed);
            $partIds = $parsed['ids'];
        }
        $fields = [];
        $newColumnName = '';
        if (isset($body['title'])) {
            $title = trim((string)$body['title']);
            if ($title === '') {
                return ApiResponse::error(422, 'validation_failed', 'title cannot be empty', ['title' => 'required']);
            }
            if (mb_strlen($title) > TaskRepository::TITLE_MAX) return self::titleTooLong();
            $fields['title'] = $title;
        }
        if (array_key_exists('description', $body)) {
            $fields['description'] = $body['description'] === '' || $body['description'] === null
                ? null
                : self::sanitizeDescription((string)$body['description']);
        }
        if (isset($body['column_id'])) {
            $newColumnId = (int)$body['column_id'];
            $cols = $this->svc('columns')->listForProject((int)$task['project_id']);
            $byId = [];
            foreach ($cols as $c) { $byId[(int)$c['id']] = $c; }
            if (!isset($byId[$newColumnId])) {
                return ApiResponse::error(422, 'validation_failed', 'column_id does not belong to project', ['column_id' => 'invalid']);
            }
            $fields['column_id'] = $newColumnId;
            $newColumnName = (string)$byId[$newColumnId]['name'];
            // Same reopened/returned badge rule as the web board, applied only
            // on a real column change (TaskController::update). An explicit
            // sub_status in the same body is applied below and wins.
            if ($newColumnId !== (int)$task['column_id']) {
                $fields += EntityLifecycle::subStatusChange($task, $cols, $newColumnId);
            }
        }
        if (array_key_exists('assignee_id', $body)) {
            $fields['assignee_id'] = $body['assignee_id'] === null || $body['assignee_id'] === ''
                ? null : (int)$body['assignee_id'];
        }
        if (array_key_exists('due_date', $body)) {
            $dueDate = $body['due_date'] === '' ? null : $body['due_date'];
            if ($dueDate !== null && !(is_string($dueDate) && self::isDueDate($dueDate))) {
                return ApiResponse::error(422, 'validation_failed', 'due_date must be a YYYY-MM-DD date', ['due_date' => 'invalid']);
            }
            $fields['due_date'] = $dueDate;
        }
        if (array_key_exists('priority', $body)) {
            $p = (string)$body['priority'];
            $allowed = ['none', 'low', 'medium', 'high', 'urgent'];
            $fields['priority'] = in_array($p, $allowed, true) ? $p : 'none';
        }
        if (array_key_exists('sub_status', $body)) {
            $fields['sub_status'] = $body['sub_status'] === '' || $body['sub_status'] === null
                ? null : (string)$body['sub_status'];
        }
        if (array_key_exists('agent_state', $body)) {
            $s = $body['agent_state'];
            if ($s === null || $s === '') {
                $fields['agent_state']    = null;
                $fields['agent_state_at'] = null;
            } elseif (is_string($s) && in_array($s, self::AGENT_STATES, true)) {
                $fields['agent_state']    = $s;
                // Stamped server-side: clients must not be able to backdate a
                // phase, since staleness detection keys on this value.
                $fields['agent_state_at'] = iso_now_utc();
            } else {
                return ApiResponse::error(422, 'validation_failed', 'unknown agent_state', ['agent_state' => 'invalid']);
            }
        }

        if ($fields) $this->svc('tasks')->update($id, $fields);
        $fresh = $this->svc('tasks')->findById($id);
        // Same change-detection as TaskController::update — only a real column
        // or assignee change notifies; re-sending the current value is silent.
        if (isset($fields['column_id']) && (int)$fields['column_id'] !== (int)$task['column_id']) {
            $this->domainEvents()->taskStatusChanged($this->user(), $id, (int)$task['project_id'], (string)$fresh['title'], (int)$fields['column_id'], $newColumnName);
        }
        if (array_key_exists('assignee_id', $fields) && (int)($fields['assignee_id'] ?? 0) !== (int)($task['assignee_id'] ?? 0)) {
            $this->domainEvents()->taskAssigneeChanged($this->user(), $id, (string)$fresh['title'], $fields['assignee_id']);
        }
        // The new assignee stops being a participant (they are the responsible
        // person now); an explicit `participants` set is applied after that.
        if (!empty($fields['assignee_id']) && (int)$fields['assignee_id'] !== (int)($task['assignee_id'] ?? 0)) {
            $this->participantsService()->dropUser($id, (int)$fields['assignee_id']);
        }
        if ($partIds !== null) $this->participantsService()->apply($this->user(), $fresh, $partIds);
        return ApiResponse::ok($this->serializeOne($fresh));
    }
}
