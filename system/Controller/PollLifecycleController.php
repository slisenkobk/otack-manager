<?php
declare(strict_types=1);
namespace App\Controller;

use App\Controller\Concerns\AssertsPollAccess;
use App\Http\Request;
use App\Http\Response;
use App\Repository\ActivityLogRepository;
use App\Repository\PollRepository;
use App\Repository\ProjectMemberRepository;
use App\Repository\ProjectRepository;
use App\Service\EventBus;
use App\View\Renderer;

/**
 * State changes of an existing poll.
 *
 *   POST /polls/{id}/activate            → draft → active
 *   POST /polls/{id}/close               → active → closed
 *   POST /polls/{id}/delete | /rotate-hash | /project
 */
final class PollLifecycleController extends BaseController
{
    use AssertsPollAccess;

    public function __construct(
        Renderer $view,
        ?array $user,
        private PollRepository $polls,
        private ProjectRepository $projects,
        private ProjectMemberRepository $members,
        private ActivityLogRepository $activity,
        private EventBus $events,
    ) {
        parent::__construct($view, $user);
        $this->requirePollManager();
    }

    public function activate(Request $req, array $params): void
    {
        $poll = $this->loadOwn($params); if (!$poll) return;
        if (!$this->polls->activate((int)$poll['id'])) {
            Response::json(['error' => 'Only draft polls can be activated'], 409);
            return;
        }
        $this->activity->log('poll.activated', (int)$this->user['id'], null, null,
            "activated poll '{$poll['title']}'", ['poll_id' => (int)$poll['id']]);
        $this->events->fire('poll.activated', [
            'poll_id' => (int)$poll['id'], 'title' => $poll['title'], 'actor_name' => $this->user['name'],
        ]);
        Response::json(['ok' => true]);
    }

    /**
     * The only field still editable once a poll has been activated — admins
     * may attach/detach a project (e.g. they forgot to set one before
     * activating). The poll body, contact gate and choices stay frozen.
     */
    public function updateProject(Request $req, array $params): void
    {
        $poll = $this->loadOwn($params); if (!$poll) return;
        if ($poll['status'] === PollRepository::STATUS_DRAFT) {
            Response::json(['error' => 'Draft polls edit the project via the main builder'], 409);
            return;
        }
        $data = $req->jsonBody([]);
        $projectId = !empty($data['project_id']) ? (int)$data['project_id'] : null;
        if ($projectId !== null && !$this->canAttachToProject($projectId)) {
            Response::json(['error' => 'You cannot attach this poll to that project'], 403);
            return;
        }
        $this->polls->update((int)$poll['id'], ['project_id' => $projectId]);
        $this->activity->log('poll.project_changed', (int)$this->user['id'], $projectId, null,
            "changed attached project on poll '{$poll['title']}'", ['poll_id' => (int)$poll['id']]);
        Response::json(['ok' => true, 'project_id' => $projectId]);
    }

    public function close(Request $req, array $params): void
    {
        $poll = $this->loadOwn($params); if (!$poll) return;
        if (!$this->polls->close((int)$poll['id'])) {
            Response::json(['error' => 'Only active polls can be closed'], 409);
            return;
        }
        $this->activity->log('poll.closed', (int)$this->user['id'], null, null,
            "closed poll '{$poll['title']}'", ['poll_id' => (int)$poll['id']]);
        $this->events->fire('poll.closed', [
            'poll_id' => (int)$poll['id'], 'title' => $poll['title'], 'actor_name' => $this->user['name'],
        ]);
        Response::json(['ok' => true]);
    }

    public function delete(Request $req, array $params): void
    {
        $poll = $this->loadOwn($params); if (!$poll) return;
        $title = $poll['title'];
        $this->polls->delete((int)$poll['id']);
        $this->activity->log('poll.deleted', (int)$this->user['id'], null, null,
            "deleted poll '$title'", ['poll_id' => (int)$poll['id']]);
        Response::json(['ok' => true]);
    }

    public function regenerateHash(Request $req, array $params): void
    {
        $poll = $this->loadOwn($params); if (!$poll) return;
        $hash = $this->polls->rotateHash((int)$poll['id']);
        Response::json(['ok' => true, 'hash' => $hash, 'url' => \abs_url('/p/' . $hash)]);
    }
}
