<?php
declare(strict_types=1);
namespace App\Controller;

use App\Controller\Concerns\AssertsProjectMember;
use App\Http\Request;
use App\Http\Response;
use App\Repository\ProjectMemberRepository;
use App\Repository\TaskParticipantRepository;
use App\Repository\TaskRepository;
use App\Service\DomainEvents;
use App\Service\TaskParticipants;
use App\View\Renderer;

/**
 * Task participants next to the single responsible person (assignee_id).
 * Gate mirrors TaskController::update for assignee changes: any member of
 * the task's project (or an admin) may change the set.
 */
final class TaskParticipantController extends BaseController {
    use AssertsProjectMember;

    private TaskParticipants $service;

    public function __construct(
        Renderer $view,
        ?array $user,
        private TaskRepository $tasks,
        private ProjectMemberRepository $members,
        private TaskParticipantRepository $participants,
        private DomainEvents $domainEvents,
    ) {
        parent::__construct($view, $user);
        $this->service = new TaskParticipants($members, $participants, $domainEvents);
    }

    /**
     * POST /api/tasks/{id}/participants  body {"user_ids": [int, …]}
     *
     * Replaces the whole set. Every id must belong to a member of the task's
     * project (422 otherwise). The current assignee is dropped from the list
     * silently — they are already on the task as the responsible person.
     */
    public function set(Request $req, array $params): void {
        $id = (int)$params['id'];
        $task = $this->tasks->findById($id);
        if (!$task) { Response::json(['error' => 'Not found'], 404); return; }
        $projectId = (int)$task['project_id'];
        $this->assertMember($projectId);

        $data = $req->jsonBody([]);
        $res = $this->service->replace($this->user, $task, $data['user_ids'] ?? null);
        if (isset($res['error'])) {
            if ($res['error'] === TaskParticipants::ERR_NOT_MEMBERS) {
                Response::json(['error' => 'Participants must be members of the project', 'invalid_user_ids' => $res['invalid']], 422); return;
            }
            Response::json(['error' => 'user_ids must be an array of user ids'], 422); return;
        }
        $list = $res['participants'];
        Response::json([
            'ok' => true,
            'participants' => $list,
            'assignee_id' => $task['assignee_id'] ? (int)$task['assignee_id'] : null,
        ]);
    }
}
