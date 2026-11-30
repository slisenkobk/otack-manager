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
     *        is dropped by enroll() when $actor can't see finances (D9)
     * @return int the new project id
     */
    public function createClientProject(array $actor, string $name, array $crmFields, ?int $stageId = null, ?string $description = null, ?string $color = null): int
    {
        $actorId = (int)$actor['id'];
        // ProjectRepository::create opens its own transaction, so the steps
        // can't share one; instead any failure after it (invalid stage or
        // field, DB error) deletes the new project — the FK cascade clears
        // its members, columns and project_crm row — and rethrows.
        $id = $this->projects->create($name, $description, $actorId, $color);
        try {
            $this->members->add($id, $actorId, 'owner');
            $this->columns->seedDefaults($id);
            $this->crm->enroll($id, $crmFields + ['owner_id' => $actorId], $stageId, $actor);
        } catch (\Throwable $e) {
            $this->projects->delete($id);
            throw $e;
        }
        return $id;
    }
}
