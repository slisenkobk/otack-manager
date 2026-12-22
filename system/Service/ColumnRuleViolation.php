<?php
declare(strict_types=1);
namespace App\Service;

/**
 * A kanban column can't be deleted the way it was asked. Nothing was written.
 *
 * Codes:
 *   last_done       — the project's only done column
 *   last_backlog    — the project's only backlog column
 *   move_to_foreign — the target column is unknown, belongs to another
 *                     project or is the deleted column itself
 *   has_tasks       — the column has tasks and no target for them
 */
final class ColumnRuleViolation extends \DomainException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
