<?php
declare(strict_types=1);
namespace App\View;

use App\App;
use App\Repository\ProjectMemberRepository;
use App\Service\RolePolicy;

/** What the signed-in viewer may do, for views that show or hide a control. */
final class ViewerAccess
{
    /** @param array<string,mixed>|null $user */
    public function __construct(private ?array $user, private ProjectMemberRepository $members) {}

    public static function current(): self
    {
        return new self(App::make('auth')->currentUser(), App::make('members'));
    }

    /** @param array<string,mixed> $project */
    public function canEditProject(array $project): bool
    {
        return $this->user !== null && RolePolicy::canEditProject($this->user, $project, $this->members);
    }
}
