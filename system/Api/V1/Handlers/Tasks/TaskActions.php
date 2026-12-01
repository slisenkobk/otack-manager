<?php
declare(strict_types=1);
namespace App\Api\V1\Handlers\Tasks;

use App\Api\V1\ApiResponse;
use App\Api\V1\JsonRequest;
use App\Service\EntityLifecycle;
use App\Service\RolePolicy;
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

    /** POST /api/v1/tasks/{id}/promote-to-project */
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

        $name = trim((string)$task['title']);
        if ($name === '') {
            return ApiResponse::error(422, 'validation_failed', 'task has no title', ['title' => 'required']);
        }
        // Re-sanitise on copy: the source row may predate the sanitiser, or
        // have been written through a path that did not sanitise.
        //
        // Deliberately `clean()`, not `cleanRich()`: project descriptions
        // stay on the narrow allow-list everywhere (see ProjectsHandler /
        // ProjectController), even though task descriptions are now
        // `cleanRich()`. Promoting a task whose description contains a
        // heading or table therefore loses that markup here — known and
        // accepted, not an oversight.
        $description = \App\Service\HtmlSanitizer::clean((string)($task['description'] ?? ''));

        $newId = $this->svc('projects')->create(
            $name,
            $description !== '' ? $description : null,
            $this->userId()
        );
        $this->svc('members')->add($newId, $this->userId(), 'owner');
        $this->svc('columns')->seedDefaults($newId);

        // Duplicate attachments (filename paths shared, no file copy).
        $attachments = $this->svc('attachments')->listFor('task', $id);
        foreach ($attachments as $a) {
            $this->svc('attachments')->create([
                'entity_type'   => 'project',
                'entity_id'     => $newId,
                'filename'      => $a['filename'],
                'original_name' => $a['original_name'],
                'mime'          => $a['mime'],
                'size'          => (int)$a['size'],
                'is_image'      => (int)$a['is_image'] === 1,
                'uploaded_by'   => $this->userId(),
            ]);
        }

        // Copy tags into the project scope.
        $tagsRepo = $this->svc('tags');
        foreach ($tagsRepo->listForTask($id) as $tg) {
            $projTagId = $tagsRepo->create('project', (string)$tg['name'], (string)($tg['color'] ?? '#8B7C68'));
            $tagsRepo->attachToProject($newId, $projTagId);
        }

        $this->domainEvents()->projectPromotedFromTask($this->user(), $newId, $name, $task, count($attachments));

        return ApiResponse::ok([
            'project_id' => $newId,
            'url'        => '/projects/' . $newId . '?tab=overview',
        ]);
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
