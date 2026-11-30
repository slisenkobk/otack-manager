<?php
declare(strict_types=1);
namespace App\Service;

use App\Repository\ProjectCrmRepository;
use App\Repository\ProjectMemberRepository;
use App\Repository\ProjectRepository;
use App\Repository\TaskColumnRepository;

/**
 * Data writes for "New project" from the pipeline (D3, A11): an ordinary
 * project (same steps as ProjectController::store — the creator becomes its
 * **owner**, default task columns) plus its project_crm row on the chosen or
 * default stage. Like EntityLifecycle it only writes: permission checks stay
 * with the caller (RolePolicy::canUseCrm), and the caller fires
 * DomainEvents::projectCreated + CrmEvents::projectEnrolled afterwards.
 */
final class CrmProjects
{
    public function __construct(
        private ProjectRepository $projects,
        private ProjectMemberRepository $members,
        private TaskColumnRepository $columns,
        private ProjectCrmRepository $crm,
    ) {}

    /**
     * @param array<string,mixed> $crmFields ProjectCrmRepository fields; money
     *        is dropped when $actor can't see finances (D9)
     * @return int the new project id
     */
    public function createClientProject(array $actor, string $name, array $crmFields, ?int $stageId = null, ?string $description = null, ?string $color = null): int
    {
        if (!RolePolicy::canSeeCrmFinance($actor)) {
            $crmFields = array_diff_key($crmFields, array_flip(ProjectCrmRepository::FINANCE_FIELDS));
        }
        $actorId = (int)$actor['id'];
        // Each step is atomic on its own, as in ProjectController::store
        // (ProjectRepository::create opens its own transaction).
        $id = $this->projects->create($name, $description, $actorId, $color);
        $this->members->add($id, $actorId, 'owner');
        $this->columns->seedDefaults($id);
        try {
            $this->crm->enroll($id, $crmFields + ['owner_id' => $actorId], $stageId, $actorId);
        } catch (\Throwable $e) {
            // Invalid stage / field: don't leave a half-made plain project behind
            // (it has no tasks or payments yet; the FK cascade clears the rest).
            $this->projects->delete($id);
            throw $e;
        }
        return $id;
    }
}
