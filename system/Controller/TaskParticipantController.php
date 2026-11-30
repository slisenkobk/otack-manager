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
use App\View\Renderer;

/**
 * Task participants next to the single responsible person (assignee_id).
 * Gate mirrors TaskController::update for assignee changes: any member of
 * the task's project (or an admin) may change the set.
 */
final class TaskParticipantController extends BaseController {
    use AssertsProjectMember;

    public function __construct(
        Renderer $view,
        ?array $user,
        private TaskRepository $tasks,
        private ProjectMemberRepository $members,
        private TaskParticipantRepository $participants,
        private DomainEvents $domainEvents,
    ) {
        parent::__construct($view, $user);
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
        $raw = $data['user_ids'] ?? null;
        if (!is_array($raw) || !array_is_list($raw)) {
            Response::json(['error' => 'user_ids must be an array of user ids'], 422); return;
        }
        $ids = [];
        foreach ($raw as $v) {
            $n = filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($n === false) {
                Response::json(['error' => 'user_ids must be an array of user ids'], 422); return;
            }
            $ids[$n] = $n;
        }
        $memberIds = array_map('intval', array_column($this->members->list($projectId), 'id'));
        $invalid = array_values(array_diff($ids, $memberIds));
        if ($invalid) {
            Response::json(['error' => 'Participants must be members of the project', 'invalid_user_ids' => $invalid], 422); return;
        }
        unset($ids[(int)($task['assignee_id'] ?? 0)]);

        $before = $this->participants->listForTask($id);
        $diff = $this->participants->set($id, array_values($ids));
        $list = $this->participants->listForTask($id);
        if ($diff['added'] || $diff['removed']) {
            // Names for added/removed ids (removed ones are gone from $list).
            $byId = [];
            foreach (array_merge($before, $list) as $p) $byId[(int)$p['user_id']] = (string)$p['name'];
            $diff['added_names']   = array_map(fn($u) => $byId[$u] ?? ('#' . $u), $diff['added']);
            $diff['removed_names'] = array_map(fn($u) => $byId[$u] ?? ('#' . $u), $diff['removed']);
            $this->domainEvents->taskParticipantsChanged($this->user, $task, $list, $diff);
        }
        Response::json([
            'ok' => true,
            'participants' => $list,
            'assignee_id' => $task['assignee_id'] ? (int)$task['assignee_id'] : null,
        ]);
    }
}
