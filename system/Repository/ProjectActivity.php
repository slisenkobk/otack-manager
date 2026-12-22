<?php
declare(strict_types=1);
namespace App\Repository;

/**
 * Writer of projects.last_activity_at. The task, comment, attachment, column
 * and project repositories call it on every write, so the web and the API keep
 * the date the same way and no controller has to remember about it.
 * Pinning a project is not activity (ProjectRepository::setPinned).
 *
 * Callers that delete a row must touch BEFORE the delete: the project is
 * found through the row.
 */
final class ProjectActivity
{
    public function __construct(private \PDO $pdo) {}

    public function touchProject(int $projectId): void
    {
        $this->pdo->prepare('UPDATE projects SET last_activity_at = ? WHERE id = ?')
            ->execute([iso_now_utc(), $projectId]);
    }

    public function touchTask(int $taskId): void
    {
        $projectId = $this->value('SELECT project_id FROM tasks WHERE id = ?', $taskId);
        if ($projectId) $this->touchProject($projectId);
    }

    /**
     * Project behind a polymorphic owner. A comment leads to its own project
     * or task; anything else (wiki pages) belongs to no project.
     */
    public function touchEntity(string $entityType, int $entityId): void
    {
        if ($entityType === 'comment') {
            $st = $this->pdo->prepare('SELECT entity_type, entity_id FROM comments WHERE id = ?');
            $st->execute([$entityId]);
            $c = $st->fetch(\PDO::FETCH_ASSOC);
            if (!$c) return;
            [$entityType, $entityId] = [(string)$c['entity_type'], (int)$c['entity_id']];
        }
        if ($entityType === 'project') $this->touchProject($entityId);
        elseif ($entityType === 'task') $this->touchTask($entityId);
    }

    private function value(string $sql, int $id): int
    {
        $st = $this->pdo->prepare($sql);
        $st->execute([$id]);
        return (int)$st->fetchColumn();
    }
}
