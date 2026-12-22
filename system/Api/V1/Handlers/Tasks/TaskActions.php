<?php
declare(strict_types=1);
namespace App\Api\V1\Handlers\Tasks;

use App\Api\V1\ApiResponse;
use App\Api\V1\JsonRequest;
use App\Service\EntityLifecycle;
use App\Service\RolePolicy;
use App\Service\TaskPromotion;
use App\Http\Request;

/**
 * Task move, delete, promote-to-project and link/unlink endpoints.
 * Mixed into TasksHandler (routes and activity event names stay under
 * "Tasks"); uses its AGENT_STATES constant and svc()/user() helpers.
 */
trait TaskActions
{
    /** POST /api/v1/tasks/{id}/move */
    public function move(Request $req, array $params = []): array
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
        $columnId = (int)($body['column_id'] ?? 0);
        $position = (float)($body['position'] ?? 0);
        if ($columnId <= 0) {
            return ApiResponse::error(422, 'validation_failed', 'column_id is required', ['column_id' => 'required']);
        }
        // Shared with TaskBoardController::move: validates the column belongs to
        // this task's project and writes the reopened/returned sub_status.
        $column = $this->lifecycle()->moveTask($task, $columnId, $position);
        if ($column === null) {
            return ApiResponse::error(422, 'validation_failed', 'column_id does not belong to project', ['column_id' => 'invalid']);
        }
        // Mirrors TaskBoardController::move, which notifies on every move call.
        $this->domainEvents()->taskStatusChanged($this->user(), $id, (int)$task['project_id'], (string)$task['title'], $columnId, (string)$column['name']);
        return ApiResponse::ok($this->serializeOne($this->svc('tasks')->findById($id)));
    }

    /** DELETE /api/v1/tasks/{id} */
    public function destroy(Request $req, array $params = []): array
    {
        $id = (int)($params['id'] ?? 0);
        $task = $this->svc('tasks')->findById($id);
        if (!$task) return $this->notFound();
        $project = $this->svc('projects')->findById((int)$task['project_id']);
        if (!$project || !$this->canSeeProject($project)) return $this->notFound();
        if (!RolePolicy::canEditTask($this->user(), $task, $this->svc('members'))) {
            return $this->forbidden();
        }

        // Shared with TaskController::delete: also detaches form submissions,
        // poll summaries and task links pointing at this task.
        $this->lifecycle()->deleteTask($id);
        $this->domainEvents()->taskDeleted($this->user(), $task, $project);
        return ApiResponse::noContent();
    }

    /** POST /api/v1/tasks/{id}/promote-to-project — repeating it returns the same project. */
    public function promoteToProject(Request $req, array $params = []): array
    {
        $id = (int)($params['id'] ?? 0);
        $task = $this->svc('tasks')->findById($id);
        if (!$task) return $this->notFound();
        $project = $this->svc('projects')->findById((int)$task['project_id']);
        if (!$project || !$this->canSeeProject($project)) return $this->notFound();
        if (!RolePolicy::canEditTask($this->user(), $task, $this->svc('members'))) {
            return $this->forbidden();
        }
        if (!RolePolicy::canPromoteTaskToProject($this->user())) return $this->forbidden();

        $res = $this->svc('task_promotion')->promote($this->user(), $id);
        if (isset($res['error'])) {
            return $res['error'] === TaskPromotion::ERR_NO_TITLE
                ? ApiResponse::error(422, 'validation_failed', 'task has no title', ['title' => 'required'])
                : $this->notFound();
        }
        return ApiResponse::ok($res);
    }

    /** POST /api/v1/tasks/{id}/links */
    public function link(Request $req, array $params = []): array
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
        $otherId = (int)($body['other_id'] ?? 0);
        if ($otherId <= 0 || $otherId === $id) {
            return ApiResponse::error(422, 'validation_failed', 'other_id is required', ['other_id' => 'required']);
        }
        $other = $this->svc('tasks')->findById($otherId);
        if (!$other) return $this->notFound();
        $otherProject = $this->svc('projects')->findById((int)$other['project_id']);
        if (!$otherProject || !$this->canSeeProject($otherProject)) return $this->notFound();

        $created = $this->svc('task_links')->link($id, $otherId, $this->userId());
        if ($created) {
            $this->domainEvents()->taskLinked($this->user(), $task, $other, $project);
        }
        return ApiResponse::created([
            'task_id'  => $id,
            'other_id' => $otherId,
            'created'  => $created,
        ]);
    }

    /** DELETE /api/v1/tasks/{id}/links/{otherId} */
    public function unlink(Request $req, array $params = []): array
    {
        $id      = (int)($params['id'] ?? 0);
        $otherId = (int)($params['otherId'] ?? 0);
        $task = $this->svc('tasks')->findById($id);
        if (!$task) return $this->notFound();
        $project = $this->svc('projects')->findById((int)$task['project_id']);
        if (!$project || !$this->canSeeProject($project)) return $this->notFound();
        if (!RolePolicy::canEditTask($this->user(), $task, $this->svc('members'))) {
            return $this->forbidden();
        }
        $otherTask = $this->svc('tasks')->findById($otherId);
        $this->svc('task_links')->unlink($id, $otherId);
        $this->domainEvents()->taskUnlinked($this->user(), $task, $otherId, $otherTask, $project);
        return ApiResponse::noContent();
    }
}
