<?php
declare(strict_types=1);
namespace App\Api\V1\Handlers;

use App\Api\V1\ApiResponse;
use App\Api\V1\JsonRequest;
use App\Repository\ProjectRepository;
use App\Service\RolePolicy;
use App\Http\Request;

final class ProjectsHandler extends BaseHandler
{
    public function index(Request $req, array $params = []): array
    {
        $after = isset($req->query['after']) ? (int)$req->query['after'] : 0;
        $limit = min(100, max(1, (int)($req->query['limit'] ?? 50)));
        $isAdmin = RolePolicy::isAdmin($this->user());

        $projects = $this->svc('projects');
        $members  = $this->svc('members');

        $items = $isAdmin
            ? $this->listAllAfter($projects, $after, $limit + 1)
            : $this->listVisibleAfter($projects, $members, $this->userId(), $after, $limit + 1);

        $next = null;
        if (count($items) > $limit) {
            $items = array_slice($items, 0, $limit);
            $next = (int)end($items)['id'];
        }
        return ApiResponse::paginated($this->serializeMany($items), $next);
    }

    public function show(Request $req, array $params = []): array
    {
        $id = (int)($params['id'] ?? 0);
        $project = $this->svc('projects')->findById($id);
        if (!$project) return $this->notFound();
        if (!$this->canSeeProject($project)) return $this->notFound();

        $columns = $this->svc('columns')->listForProject($id);
        $members = $this->svc('members')->list($id);
        return ApiResponse::ok($this->serializeOne($project, $columns, $members));
    }

    public function create(Request $req, array $params = []): array
    {
        if (!RolePolicy::canCreateProject($this->user())) return $this->forbidden();
        $body = $this->readBody($req);
        try { $name = JsonRequest::requireString($body, 'name'); }
        catch (\InvalidArgumentException $e) {
            return ApiResponse::error(422, 'validation_failed', 'name is required', ['name' => 'required']);
        }
        if (mb_strlen($name) > ProjectRepository::NAME_MAX) return self::nameTooLong();
        // ProjectRepository::create signature: (name, description, createdBy, color)
        $id = $this->svc('projects')->create(
            $name,
            self::sanitizeDescription(JsonRequest::optionalString($body, 'description')),
            $this->userId(),
            JsonRequest::optionalString($body, 'color')
        );
        // Mirror web controller: register creator as owner so canEditProject
        // works, and give the board its default columns.
        $this->svc('members')->add($id, $this->userId(), 'owner');
        $this->svc('columns')->seedDefaults($id);
        $project = $this->svc('projects')->findById($id);
        $this->domainEvents()->projectCreated($this->user(), $id, $name);
        return ApiResponse::created($this->serializeMany([$project])[0]);
    }

    public function update(Request $req, array $params = []): array
    {
        $id = (int)($params['id'] ?? 0);
        $project = $this->svc('projects')->findById($id);
        if (!$project) return $this->notFound();
        if (!RolePolicy::canEditProject($this->user(), $project, $this->svc('members'))) return $this->forbidden();
        $body = $this->readBody($req);
        // null = absent, like every other field here; anything else must be a known status.
        if (isset($body['status']) && !in_array($body['status'], project_status_codes(), true)) {
            return ApiResponse::error(422, 'validation_failed',
                'status must be one of: ' . implode(', ', project_status_codes()), ['status' => 'invalid']);
        }
        $patch = [];
        foreach (['name', 'color', 'description', 'status', 'repo_url', 'default_branch', 'dev_branch', 'dev_url', 'agent_instructions'] as $f) {
            $v = JsonRequest::optionalString($body, $f);
            if ($v === null) continue;
            $patch[$f] = $f === 'description' ? self::sanitizeDescription($v) : $v;
        }
        if (mb_strlen($patch['name'] ?? '') > ProjectRepository::NAME_MAX) return self::nameTooLong();
        if ($patch) $this->svc('projects')->update($id, $patch);
        $fresh = $this->svc('projects')->findById($id);
        // Mirrors ProjectController::update, which notifies on every save.
        $this->domainEvents()->projectUpdated($this->user(), $id, (string)($fresh['name'] !== '' ? $fresh['name'] : $project['name']));
        return ApiResponse::ok($this->serializeMany([$fresh])[0]);
    }

    public function destroy(Request $req, array $params = []): array
    {
        $id = (int)($params['id'] ?? 0);
        $project = $this->svc('projects')->findById($id);
        if (!$project) return $this->notFound();
        if (!RolePolicy::isAdmin($this->user())) return $this->forbidden();
        // Shared with ProjectController::delete: also detaches form
        // submissions converted into this project; refuses a client project
        // with received payments (D8).
        try {
            $this->lifecycle()->deleteProject($id);
        } catch (\App\Service\CrmRuleViolation $e) {
            // Today only admins reach here; keep the reason finance-gated (D9) anyway.
            return ApiResponse::error(409, $e->reason, RolePolicy::canSeeCrmFinance($this->user())
                ? 'Project has received payments; archive it instead'
                : "This project can't be deleted. Archive it instead.");
        }
        $this->domainEvents()->projectDeleted($this->user(), $project);
        return ApiResponse::noContent();
    }

    public function setPin(Request $req, array $params = []): array
    {
        $id = (int)($params['id'] ?? 0);
        $project = $this->svc('projects')->findById($id);
        if (!$project) return $this->notFound();
        // Visibility check first — invisible project should look like a 404,
        // not differentiate against the edit-gate 403 below.
        if (!$this->canSeeProject($project)) return $this->notFound();
        // pinned is a project-wide flag (no per-user state), so changing it
        // affects every member's board view. Plain employees on the project
        // should NOT be able to pin/unpin — match the web UI which gates this
        // to admins/managers/owners. canEditProject is the right policy here.
        if (!RolePolicy::canEditProject($this->user(), $project, $this->svc('members'))) {
            return $this->forbidden();
        }
        $pinned = JsonRequest::optionalBool($this->readBody($req), 'pinned', false);
        // ProjectRepository::setPinned signature is (id, pinned) — no per-user pin state.
        $this->svc('projects')->setPinned($id, $pinned);
        return ApiResponse::ok(['id' => $id, 'pinned' => $pinned]);
    }

    public function addMember(Request $req, array $params = []): array
    {
        $id = (int)($params['id'] ?? 0);
        $project = $this->svc('projects')->findById($id);
        if (!$project) return $this->notFound();
        if (!RolePolicy::canEditProject($this->user(), $project, $this->svc('members'))) return $this->forbidden();
        try { $userId = JsonRequest::requireInt($this->readBody($req), 'user_id'); }
        catch (\InvalidArgumentException $e) {
            return ApiResponse::error(422, 'validation_failed', 'user_id required', ['user_id' => 'required']);
        }
        $this->svc('members')->add($id, $userId);
        return ApiResponse::created(['project_id' => $id, 'user_id' => $userId]);
    }

    public function removeMember(Request $req, array $params = []): array
    {
        $id     = (int)($params['id'] ?? 0);
        $userId = (int)($params['userId'] ?? 0);
        $project = $this->svc('projects')->findById($id);
        if (!$project) return $this->notFound();
        if (!RolePolicy::canEditProject($this->user(), $project, $this->svc('members'))) return $this->forbidden();
        // Same rule as ProjectController::removeMember.
        if ($this->svc('members')->isLastOwner($id, $userId)) {
            return ApiResponse::error(422, 'validation_failed', 'cannot remove the last owner', ['user_id' => 'last_owner']);
        }
        $this->svc('members')->remove($id, $userId);
        return ApiResponse::noContent();
    }

    /**
     * Cursor-paginated list for admins. Falls back to listForUser + PHP filter
     * when no dedicated cursor SQL exists on the repository yet.
     */
    private function listAllAfter(object $projects, int $after, int $limit): array
    {
        if (method_exists($projects, 'listAfterId')) {
            return $projects->listAfterId($after, $limit);
        }
        // Fallback: full admin listing, then PHP-side cursor + sort by id ASC.
        $all = method_exists($projects, 'listForUser')
            ? $projects->listForUser(0, true)
            : [];
        $rest = array_values(array_filter($all, fn($p) => (int)$p['id'] > $after));
        usort($rest, fn($a, $b) => (int)$a['id'] - (int)$b['id']);
        return array_slice($rest, 0, $limit);
    }

    private function listVisibleAfter(object $projects, object $members, int $userId, int $after, int $limit): array
    {
        if (method_exists($projects, 'listVisibleToUserAfterId')) {
            return $projects->listVisibleToUserAfterId($userId, $after, $limit);
        }
        // Fallback: listForUser(non-admin) already enforces membership join.
        // Creator-only visibility (where caller created a project but isn't a
        // member row) is intentionally not surfaced here — keep it minimal and
        // add a dedicated SQL method in a follow-up if needed.
        $visible = method_exists($projects, 'listForUser')
            ? $projects->listForUser($userId, false)
            : [];
        $byId = [];
        foreach ($visible as $p) $byId[(int)$p['id']] = $p;
        $rest = array_values(array_filter($byId, fn($p) => (int)$p['id'] > $after));
        usort($rest, fn($a, $b) => (int)$a['id'] - (int)$b['id']);
        return array_slice($rest, 0, $limit);
    }

    /**
     * Run project descriptions through the same HTML allow-list the web
     * controller uses (ProjectController::store/update). The value is later
     * rendered as raw HTML in the project overview and in the WYSIWYG edit
     * form, so an unsanitised API write would be stored XSS: a manager who
     * owns a project could plant a payload that fires in an admin's session.
     * `null` stays `null` (absent field); `''` stays `''` — this only
     * scrubs, it does not change the presence semantics documented for
     * PATCH /projects/{id}.
     */
    private static function sanitizeDescription(?string $html): ?string
    {
        return $html === null ? null : \App\Service\HtmlSanitizer::clean($html);
    }

    private static function nameTooLong(): array
    {
        return ApiResponse::error(422, 'validation_failed',
            'name must be at most ' . ProjectRepository::NAME_MAX . ' characters', ['name' => 'too_long']);
    }

    private function serializeMany(array $rows): array
    {
        return array_map(fn($p) => [
            'id'         => (int)$p['id'],
            'name'       => $p['name'],
            'description' => $p['description'] ?? null,
            'repo_url'           => $p['repo_url'] ?? null,
            'default_branch'     => $p['default_branch'] ?? null,
            'dev_branch'         => $p['dev_branch'] ?? null,
            'dev_url'            => $p['dev_url'] ?? null,
            'agent_instructions' => $p['agent_instructions'] ?? null,
            'slug'       => $p['slug'] ?? null,
            'color'      => $p['color'] ?? null,
            'status'     => $p['status'] ?? 'active',
            'pinned'     => !empty($p['pinned_at']),
            'source_task_id' => isset($p['source_task_id']) ? (int)$p['source_task_id'] : null,
            'created_at' => $this->isoTime($p['created_at'] ?? null),
            'updated_at' => $this->isoTime($p['updated_at'] ?? null),
        ], $rows);
    }

    private function serializeOne(array $p, array $columns, array $members): array
    {
        $base = $this->serializeMany([$p])[0];
        $base['columns'] = array_map(fn($c) => [
            'id'         => (int)$c['id'],
            'name'       => $c['name'],
            'position'   => (int)$c['position'],
            'is_done'    => !empty($c['is_done']),
            'is_backlog' => !empty($c['is_backlog']),
        ], $columns);
        $base['members'] = array_map(fn($m) => [
            'user_id' => (int)($m['user_id'] ?? $m['id'] ?? 0),
            'name'    => $m['name'] ?? null,
            'role'    => $m['role'] ?? null,
        ], $members);
        return $base;
    }

    // isoTime() now lives on BaseHandler — used by every handler that emits
    // created_at/updated_at, ensuring a single ISO normalisation source.
}
