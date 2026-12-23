<?php
declare(strict_types=1);
namespace App\Controller;

use App\Controller\Concerns\AssertsPollAccess;
use App\Http\FrameEmbed;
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
            Response::json(['error' => t('polls.error.only_draft_activate')], 409);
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
     * Editable once a poll has been activated, like updateEmbedDomains(): admins
     * may attach/detach a project (e.g. they forgot to set one before
     * activating). The poll body, contact gate and choices stay frozen.
     */
    public function updateProject(Request $req, array $params): void
    {
        $poll = $this->loadOwn($params); if (!$poll) return;
        if ($poll['status'] === PollRepository::STATUS_DRAFT) {
            Response::json(['error' => t('polls.error.draft_project')], 409);
            return;
        }
        $data = $req->jsonBody([]);
        $projectId = !empty($data['project_id']) ? (int)$data['project_id'] : null;
        if ($projectId !== null && !$this->canAttachToProject($projectId)) {
            Response::json(['error' => t('polls.error.cannot_attach')], 403);
            return;
        }
        $this->polls->update((int)$poll['id'], ['project_id' => $projectId]);
        $this->activity->log('poll.project_changed', (int)$this->user['id'], $projectId, null,
            "changed attached project on poll '{$poll['title']}'", ['poll_id' => (int)$poll['id']]);
        Response::json(['ok' => true, 'project_id' => $projectId]);
    }

    /** Sites that may show the poll; can change at any time, votes are not affected. */
    public function updateEmbedDomains(Request $req, array $params): void
    {
        $poll = $this->loadOwn($params); if (!$poll) return;
        [$domains, $error] = FrameEmbed::parse($req->jsonBody([])['embed_domains'] ?? null);
        if ($error) {
            $message = FrameEmbed::message($error);
            Response::json(['error' => $message, 'fields' => ['embed_domains' => $message]], 422);
            return;
        }
        $this->polls->update((int)$poll['id'], ['embed_domains' => json_encode($domains)]);
        $this->activity->log('poll.updated', (int)$this->user['id'], null, null,
            "changed embedding sites of poll '{$poll['title']}'", ['poll_id' => (int)$poll['id']]);
        Response::json(['ok' => true, 'embed_domains' => $domains]);
    }

    public function close(Request $req, array $params): void
    {
        $poll = $this->loadOwn($params); if (!$poll) return;
        if (!$this->polls->close((int)$poll['id'])) {
            Response::json(['error' => t('polls.error.only_active_close')], 409);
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
