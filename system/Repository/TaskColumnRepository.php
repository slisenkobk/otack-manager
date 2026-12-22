<?php
declare(strict_types=1);
namespace App\Repository;

final class TaskColumnRepository {
    public function __construct(private \PDO $pdo) {}

    public function seedDefaults(int $projectId): void {
        // [name, color, position, is_done, is_backlog]
        $defaults = [
            ['Backlog',      '#8B7C68', 0, 0, 1],
            ['To Do',        '#5A4E3F', 1, 0, 0],
            ['In Progress',  '#C2410C', 2, 0, 0],
            ['Done',         '#4D6840', 3, 1, 0],
        ];
        $stmt = $this->pdo->prepare(
            'INSERT INTO task_columns (project_id, name, color, position, is_done, is_backlog) VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($defaults as $d) {
            $stmt->execute([$projectId, $d[0], $d[1], $d[2], $d[3], $d[4]]);
        }
    }

    /** @return array<string,mixed>|null */
    public function findBacklog(int $projectId): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM task_columns WHERE project_id = ? AND is_backlog = 1 LIMIT 1');
        $stmt->execute([$projectId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM task_columns WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** @return list<array<string,mixed>> */
    public function listForProject(int $projectId): array {
        $stmt = $this->pdo->prepare('SELECT * FROM task_columns WHERE project_id = ? ORDER BY position ASC');
        $stmt->execute([$projectId]);
        return $stmt->fetchAll();
    }

    public function create(int $projectId, string $name, string $color = '#8B7C68'): int {
        $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(position), -1) AS m FROM task_columns WHERE project_id = ?');
        $stmt->execute([$projectId]);
        $pos = (int)$stmt->fetch()['m'] + 1;
        $ins = $this->pdo->prepare(
            'INSERT INTO task_columns (project_id, name, color, position, is_done) VALUES (?, ?, ?, ?, 0)'
        );
        $ins->execute([$projectId, $name, $color, $pos]);
        return (int)$this->pdo->lastInsertId();
    }

    public function update(int $id, array $fields): void {
        $allowed = ['name', 'color', 'position', 'is_done'];
        $set = []; $vals = [];
        foreach ($fields as $k => $v) {
            if (!in_array($k, $allowed, true)) continue;
            $set[] = "$k = ?"; $vals[] = $v;
        }
        if (!$set) return;
        $vals[] = $id;
        $this->pdo->prepare('UPDATE task_columns SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals);
    }

    public function delete(int $id, ?int $moveTasksTo = null): void {
        $this->pdo->beginTransaction();
        try {
            $countStmt = $this->pdo->prepare('SELECT COUNT(*) AS c FROM tasks WHERE column_id = ?');
            $countStmt->execute([$id]);
            $hasTasks = (int)$countStmt->fetch()['c'] > 0;
            if ($hasTasks) {
                if ($moveTasksTo === null) throw new \RuntimeException('Column has tasks; provide moveTasksTo');
                $this->pdo->prepare('UPDATE tasks SET column_id = ? WHERE column_id = ?')->execute([$moveTasksTo, $id]);
                $this->touchProjectOf($id);
            }
            $this->pdo->prepare('DELETE FROM task_columns WHERE id = ?')->execute([$id]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack(); throw $e;
        }
    }

    /** Hard-delete a column and any tasks it owns. Used by the REST API force flag. */
    public function deleteWithTasks(int $id): void {
        $this->pdo->beginTransaction();
        try {
            // Projects made from these tasks must not keep a dead link (EntityLifecycle::deleteTask).
            $this->pdo->prepare('UPDATE projects SET source_task_id = NULL WHERE source_task_id IN (SELECT id FROM tasks WHERE column_id = ?)')->execute([$id]);
            $del = $this->pdo->prepare('DELETE FROM tasks WHERE column_id = ?');
            $del->execute([$id]);
            if ($del->rowCount() > 0) $this->touchProjectOf($id);
            $this->pdo->prepare('DELETE FROM task_columns WHERE id = ?')->execute([$id]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack(); throw $e;
        }
    }

    /** Tasks moved or went away together with their column: that is project activity. */
    private function touchProjectOf(int $columnId): void {
        $projectId = (int)($this->findById($columnId)['project_id'] ?? 0);
        if ($projectId) (new ProjectActivity($this->pdo))->touchProject($projectId);
    }

    public function reorder(int $projectId, array $orderedIds): void {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('UPDATE task_columns SET position = ? WHERE id = ? AND project_id = ?');
            foreach ($orderedIds as $pos => $id) {
                $stmt->execute([$pos, $id, $projectId]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) { $this->pdo->rollBack(); throw $e; }
    }
}
