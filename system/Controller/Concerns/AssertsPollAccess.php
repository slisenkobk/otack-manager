<?php
declare(strict_types=1);
namespace App\Controller\Concerns;

use App\Http\Response;
use App\Service\RolePolicy;

/**
 * Poll access rules shared by the Poll* controllers. Expects the using class to
 * hold `$this->user` (BaseController), `$this->polls`, `$this->projects` and
 * `$this->members`.
 */
trait AssertsPollAccess {
    /** Constructor gate: the whole Polls surface is admin + manager only. */
    private function requirePollManager(): void
    {
        if (!RolePolicy::canManagePolls($this->user)) {
            Response::forbidden(t('polls.error.managers_only')); exit;
        }
    }

    /**
     * Load a poll by {id} and ensure the current user can manage it.
     * Returns the poll row or null after writing a JSON error response.
     * When $writeError is false, returns null silently so GET endpoints can
     * decide their own response shape.
     */
    private function loadOwn(array $params, bool $writeError = true): ?array
    {
        $id = (int)($params['id'] ?? 0);
        $poll = $this->polls->findById($id);
        if (!$poll) {
            if ($writeError) Response::json(['error' => t('polls.error.not_found')], 404);
            return null;
        }
        if (!$this->canManage($poll)) {
            if ($writeError) Response::json(['error' => t('polls.error.forbidden')], 403);
            return null;
        }
        return $poll;
    }

    private function canManage(array $poll): bool
    {
        if (RolePolicy::isAdmin($this->user)) return true;
        return (int)$poll['created_by'] === (int)$this->user['id'];
    }

    private function canAttachToProject(int $projectId): bool
    {
        $project = $this->projects->findById($projectId);
        if (!$project) return false;
        if (RolePolicy::isAdmin($this->user)) return true;
        return $this->members->isMember($projectId, (int)$this->user['id']);
    }
}
