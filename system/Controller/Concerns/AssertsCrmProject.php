<?php
declare(strict_types=1);
namespace App\Controller\Concerns;

use App\Service\RolePolicy;

/**
 * CRM project gate, run once per request by the controller (A12). Expects the
 * using class to hold `$this->user` (BaseController), `$this->projectCrm`
 * (ProjectCrmRepository) and `$this->members` (ProjectMemberRepository), and
 * to also use RespondsCrmErrors (crmNotFound / crmForbidden).
 * Not a client project → 404; no CRM access to it → 403.
 */
trait AssertsCrmProject {
    protected function assertCrmProject(int $projectId): void {
        if (!$this->projectCrm->isClientProject($projectId)) {
            $this->crmNotFound(); $this->crmAbort();
        }
        if (!$this->user || !RolePolicy::canAccessCrmProject($this->user, $projectId, $this->members)) {
            $this->crmForbidden(); $this->crmAbort();
        }
    }

    /** The single exit point; tests override it to keep running. */
    protected function crmAbort(): void {
        exit;
    }
}
