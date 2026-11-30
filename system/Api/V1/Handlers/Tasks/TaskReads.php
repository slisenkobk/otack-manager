<?php
declare(strict_types=1);
namespace App\Api\V1\Handlers\Tasks;

use App\Api\V1\ApiResponse;
use App\Api\V1\JsonRequest;
use App\Service\EntityLifecycle;
use App\Service\RolePolicy;
use App\Http\Request;

/**
 * Read endpoints: task show, cross-project list, per-project list.
 * Mixed into TasksHandler (routes and activity event names stay under
 * "Tasks"); uses its AGENT_STATES constant and svc()/user() helpers.
 */
trait TaskReads
{
    /** GET /api/v1/tasks/{id} */
    public function show(Request $req, array $params = []): array
    {
        $id = (int)($params['id'] ?? 0);
        $task = $this->svc('tasks')->findById($id);
        if (!$task) return $this->notFound();
        $project = $this->svc('projects')->findById((int)$task['project_id']);
        if (!$project || !$this->canSeeProject($project)) return $this->notFound();
        return ApiResponse::ok($this->serializeOne($task));
    }

    /**
     * Cross-project task list. Defaults to the caller as assignee — the
     * common case is a service account asking "what is mine?".
     */
    public function index(Request $req, array $params = []): array
    {
        $after = isset($req->query['after']) ? (int)$req->query['after'] : 0;
        $limit = min(100, max(1, (int)($req->query['limit'] ?? 50)));
        // A blank ?assignee_id= must fall back to the caller, not cast to 0
        // and silently return an empty page — same idiom as indexForProject().
        $assigneeId = (isset($req->query['assignee_id']) && $req->query['assignee_id'] !== '')
            ? (int)$req->query['assignee_id']
            : $this->userId();

        $agentState   = isset($req->query['agent_state']) ? (string)$req->query['agent_state'] : null;
        // Validate the read filter against the same closed set the write path
        // uses. Without this a typo ("implmenting") returns 200 with an empty
        // page — indistinguishable from "nothing is assigned to me", which is
        // the one call an automated worker makes on every wake-up.
        if ($agentState !== null && $agentState !== '' && !in_array($agentState, self::AGENT_STATES, true)) {
            return ApiResponse::error(422, 'validation_failed', 'unknown agent_state', ['agent_state' => 'invalid']);
        }
        $updatedAfter = isset($req->query['updated_after']) ? (string)$req->query['updated_after'] : null;

        // Visibility: admins see everything, everyone else is bounded by
        // project membership — the only scoping lever tokens have (docs/API.md §2.1).
        // Deliberately narrower than BaseHandler::canSeeProject(), which also
        // grants access via created_by === userId: that fallback only matters
        // for hand-seeded rows missing an owner membership row, since both
        // API and web project creation insert one. Membership-only here fails
        // closed (under-fetch, never a leak) — do not "fix" it into using
        // canSeeProject()'s created_by branch, which would need a per-project
        // check this cursor-paginated cross-project query can't do in SQL.
        $projectIds = null;
        if (!RolePolicy::isAdmin($this->user())) {
            $visible = $this->svc('projects')->listForUser($this->userId(), false);
            $projectIds = array_values(array_unique(array_map(fn($p) => (int)$p['id'], $visible)));
        }

        $rows = $this->svc('tasks')->listAssignedAfterId(
            $assigneeId, $projectIds, $after, $limit + 1, $updatedAfter, $agentState
        );

        $next = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $next = (int)end($rows)['id'];
        }
        $pmap = $this->participantsMap($rows);
        return ApiResponse::paginated(array_map(fn($t) => $this->serializeListItem($t, $pmap), $rows), $next);
    }

    /** GET /api/v1/projects/{id}/tasks */
    public function indexForProject(Request $req, array $params = []): array
    {
        $projectId = (int)($params['id'] ?? 0);
        $project = $this->svc('projects')->findById($projectId);
        if (!$project) return $this->notFound();
        if (!$this->canSeeProject($project)) return $this->notFound();

        $after = isset($req->query['after']) ? (int)$req->query['after'] : 0;
        $limit = min(100, max(1, (int)($req->query['limit'] ?? 50)));

        $filters = [];
        foreach (['column_id', 'assignee_id', 'tag_id'] as $k) {
            if (isset($req->query[$k]) && $req->query[$k] !== '') {
                $filters[$k] = (int)$req->query[$k];
            }
        }
        foreach (['status', 'priority', 'search', 'agent_state'] as $k) {
            if (isset($req->query[$k]) && $req->query[$k] !== '') {
                $filters[$k] = (string)$req->query[$k];
            }
        }
        // Same closed-set guard as index() and the PATCH write path — an
        // unknown phase is a client bug, not "no matching work".
        if (isset($filters['agent_state']) && !in_array($filters['agent_state'], self::AGENT_STATES, true)) {
            return ApiResponse::error(422, 'validation_failed', 'unknown agent_state', ['agent_state' => 'invalid']);
        }

        $items = $this->svc('tasks')->listForProjectAfterId($projectId, $filters, $after, $limit + 1);
        $next = null;
        if (count($items) > $limit) {
            $items = array_slice($items, 0, $limit);
            $next = (int)end($items)['id'];
        }
        $pmap = $this->participantsMap($items);
        return ApiResponse::paginated(array_map(fn($t) => $this->serializeListItem($t, $pmap), $items), $next);
    }
}
