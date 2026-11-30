<?php
declare(strict_types=1);
namespace App\Repository;

/**
 * Project types for client projects (crm_project_types). Admin-only edits
 * (D10). Deleting a type leaves its projects untyped (FK SET NULL).
 */
final class CrmProjectTypeRepository
{
    public function __construct(private \PDO $pdo) {}

    /** @return list<array<string,mixed>> */
    public function listAll(): array
    {
        return $this->pdo->query('SELECT * FROM crm_project_types ORDER BY position ASC, id ASC')
            ->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM crm_project_types WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function create(string $name): int
    {
        $name = CrmStageRepository::cleanName($name);
        $pos = (int)$this->pdo->query('SELECT COALESCE(MAX(position), -1) FROM crm_project_types')->fetchColumn() + 1;
        $this->pdo->prepare('INSERT INTO crm_project_types (name, position) VALUES (?, ?)')->execute([$name, $pos]);
        return (int)$this->pdo->lastInsertId();
    }

    public function rename(int $id, string $name): void
    {
        $this->pdo->prepare('UPDATE crm_project_types SET name = ? WHERE id = ?')
            ->execute([CrmStageRepository::cleanName($name), $id]);
    }

    /** @param list<int> $orderedIds */
    public function reorder(array $orderedIds): void
    {
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('UPDATE crm_project_types SET position = ? WHERE id = ?');
            foreach (array_values($orderedIds) as $pos => $id) $st->execute([$pos, (int)$id]);
            $this->pdo->commit();
        } catch (\Throwable $e) { $this->pdo->rollBack(); throw $e; }
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM crm_project_types WHERE id = ?')->execute([$id]);
    }
}
