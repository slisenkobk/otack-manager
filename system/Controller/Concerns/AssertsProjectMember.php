<?php
declare(strict_types=1);
namespace App\Controller\Concerns;

use App\Http\Response;

/**
 * Project-membership gate shared by the Task* controllers. Expects the using
 * class to hold `$this->user` (BaseController) and `$this->members`
 * (ProjectMemberRepository).
 */
trait AssertsProjectMember {
    private function assertMember(int $projectId): void {
        if ($this->user['role'] === 'admin') return;
        if (!$this->members->isMember($projectId, (int)$this->user['id'])) {
            Response::json(['error' => 'Forbidden'], 403); exit;
        }
    }
}
