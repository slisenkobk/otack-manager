<?php
declare(strict_types=1);
namespace App\Repository;

use App\Database\TextSearch;

final class TagRepository {
    public function __construct(private \PDO $pdo) {}

    /** Column limits (20260522_050_tags): longer values are a 422, not a DB error. */
    public const NAME_MAX = 64;
    public const COLOR_MAX = 8;

    /**
     * Another tag of the same scope with this name (the UNIQUE pair). The
     * comparison uses the column collation, exactly like the index does.
     */
    public function nameTaken(string $scope, string $name, int $exceptId): bool {
        $stmt = $this->pdo->prepare('SELECT 1 FROM tags WHERE scope = ? AND name = ? AND id <> ?');
        $stmt->execute([$scope, $name, $exceptId]);
        return (bool)$stmt->fetchColumn();
    }

    public function create(string $scope, string $name, string $color = '#8B7C68'): int {
        $stmt = $this->pdo->prepare('SELECT id FROM tags WHERE scope = ? AND name = ?');
        $stmt->execute([$scope, $name]);
        $row = $stmt->fetch();
        if ($row) return (int)$row['id'];
        $ins = $this->pdo->prepare('INSERT INTO tags (scope, name, color) VALUES (?, ?, ?)');
        $ins->execute([$scope, $name, $color]);
        return (int)$this->pdo->lastInsertId();
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM tags WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    /** @return list<array<string,mixed>> */
    public function listForScope(string $scope): array {
        $stmt = $this->pdo->prepare('SELECT * FROM tags WHERE scope = ? ORDER BY name ASC');
        $stmt->execute([$scope]);
        return $stmt->fetchAll();
    }

    public function attachToProject(int $projectId, int $tagId): void {
        $verb = \App\Database\Connection::driverFor($this->pdo)
            ?->insertIgnoreVerb()
            ?? throw new \RuntimeException('TagRepository: no driver bound to PDO');
        $this->pdo->prepare("$verb INTO project_tag_map (project_id, tag_id) VALUES (?, ?)")
            ->execute([$projectId, $tagId]);
    }

    public function detachFromProject(int $projectId, int $tagId): void {
        $this->pdo->prepare('DELETE FROM project_tag_map WHERE project_id = ? AND tag_id = ?')
            ->execute([$projectId, $tagId]);
    }

    public function attachToTask(int $taskId, int $tagId): void {
        $verb = \App\Database\Connection::driverFor($this->pdo)
            ?->insertIgnoreVerb()
            ?? throw new \RuntimeException('TagRepository: no driver bound to PDO');
        $this->pdo->prepare("$verb INTO task_tag_map (task_id, tag_id) VALUES (?, ?)")
            ->execute([$taskId, $tagId]);
    }

    public function detachFromTask(int $taskId, int $tagId): void {
        $this->pdo->prepare('DELETE FROM task_tag_map WHERE task_id = ? AND tag_id = ?')
            ->execute([$taskId, $tagId]);
    }

    /** @return list<array<string,mixed>> */
    public function listForProject(int $projectId): array {
        $stmt = $this->pdo->prepare(
            'SELECT t.* FROM tags t INNER JOIN project_tag_map m ON m.tag_id = t.id WHERE m.project_id = ? ORDER BY t.name ASC'
        );
        $stmt->execute([$projectId]);
        return $stmt->fetchAll();
    }

    /**
     * @param list<int> $taskIds
     * @return array<int, array<array{id:int, name:string, color:string}>>
     *   Map of task_id => [tag rows]
     */
    public function listForTasks(array $taskIds): array {
        if (!$taskIds) return [];
        $placeholders = implode(',', array_fill(0, count($taskIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT m.task_id, t.id AS tag_id, t.name, t.color
             FROM task_tag_map m
             INNER JOIN tags t ON t.id = m.tag_id
             WHERE m.task_id IN ($placeholders)"
        );
        $stmt->execute(array_values($taskIds));
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[(int)$r['task_id']][] = ['id' => (int)$r['tag_id'], 'name' => $r['name'], 'color' => $r['color']];
        }
        return $out;
    }

    /**
     * Every tag used on a task of the project, in the order of the first task that has it.
     *
     * @return list<array{id:int, name:string, color:string}>
     */
    public function listUsedOnProjectTasks(int $projectId): array {
        $stmt = $this->pdo->prepare(
            'SELECT t.id, t.name, t.color
             FROM task_tag_map m
             INNER JOIN tags t ON t.id = m.tag_id
             INNER JOIN tasks k ON k.id = m.task_id
             WHERE k.project_id = ?
             GROUP BY t.id, t.name, t.color
             ORDER BY MIN(m.task_id), t.id'
        );
        $stmt->execute([$projectId]);
        $byName = [];
        foreach ($stmt->fetchAll() as $r) {
            $byName[$r['name']] = ['id' => (int)$r['id'], 'name' => $r['name'], 'color' => $r['color']];
        }
        return array_values($byName);
    }

    /** @return list<array<string,mixed>> */
    public function listForTask(int $taskId): array {
        $stmt = $this->pdo->prepare(
            'SELECT t.* FROM tags t INNER JOIN task_tag_map m ON m.tag_id = t.id WHERE m.task_id = ? ORDER BY t.name ASC'
        );
        $stmt->execute([$taskId]);
        return $stmt->fetchAll();
    }

    // ─── Knowledge page <-> tag pivot ──────────────────────────────
    // Mirrors the task/project pivots so /knowledge listings can JOIN
    // through a single map table. scope must always be 'knowledge_page'
    // — the controller enforces that when minting tags for this surface.

    public function attachToKnowledgePage(int $pageId, int $tagId): void {
        $stmt = $this->pdo->prepare('SELECT 1 FROM knowledge_page_tag_map WHERE page_id = ? AND tag_id = ?');
        $stmt->execute([$pageId, $tagId]);
        if ($stmt->fetchColumn()) return;
        $this->pdo->prepare('INSERT INTO knowledge_page_tag_map (page_id, tag_id) VALUES (?, ?)')
            ->execute([$pageId, $tagId]);
    }

    public function detachFromKnowledgePage(int $pageId, int $tagId): void {
        $this->pdo->prepare('DELETE FROM knowledge_page_tag_map WHERE page_id = ? AND tag_id = ?')
            ->execute([$pageId, $tagId]);
    }

    /** @return list<array<string,mixed>> */
    public function listForKnowledgePage(int $pageId): array {
        $stmt = $this->pdo->prepare(
            'SELECT t.* FROM tags t INNER JOIN knowledge_page_tag_map m ON m.tag_id = t.id WHERE m.page_id = ? ORDER BY t.name ASC'
        );
        $stmt->execute([$pageId]);
        return $stmt->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    public function listAll(): array {
        $stmt = $this->pdo->query('SELECT * FROM tags ORDER BY scope ASC, name ASC');
        return $stmt->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    public function listPaged(int $limit, int $offset, string $query = ''): array {
        if ($query !== '') {
            $like = TextSearch::needle($query);
            $stmt = $this->pdo->prepare('SELECT * FROM tags WHERE ' . TextSearch::anyLike($this->pdo, ['name']) . ' ORDER BY scope ASC, name ASC LIMIT ? OFFSET ?');
            $stmt->execute([$like, $limit, $offset]);
        } else {
            $stmt = $this->pdo->prepare('SELECT * FROM tags ORDER BY scope ASC, name ASC LIMIT ? OFFSET ?');
            $stmt->execute([$limit, $offset]);
        }
        return $stmt->fetchAll();
    }

    public function countAll(string $query = ''): int {
        if ($query !== '') {
            $like = TextSearch::needle($query);
            $stmt = $this->pdo->prepare('SELECT COUNT(*) AS c FROM tags WHERE ' . TextSearch::anyLike($this->pdo, ['name']));
            $stmt->execute([$like]);
            return (int)$stmt->fetch()['c'];
        }
        return (int)$this->pdo->query('SELECT COUNT(*) AS c FROM tags')->fetch()['c'];
    }

    /** @return array{project_count:int,task_count:int} */
    public function countUsage(int $tagId): array {
        $proj = $this->pdo->prepare('SELECT COUNT(*) FROM project_tag_map WHERE tag_id = ?');
        $proj->execute([$tagId]);
        $task = $this->pdo->prepare('SELECT COUNT(*) FROM task_tag_map WHERE tag_id = ?');
        $task->execute([$tagId]);
        return [
            'project_count' => (int)$proj->fetchColumn(),
            'task_count'    => (int)$task->fetchColumn(),
        ];
    }

    public function update(int $id, array $fields): void {
        $allowed = ['name', 'color'];
        $sets = [];
        $vals = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $fields)) {
                $sets[] = "$key = ?";
                $vals[] = $fields[$key];
            }
        }
        if (!$sets) return;
        $vals[] = $id;
        $this->pdo->prepare('UPDATE tags SET ' . implode(', ', $sets) . ' WHERE id = ?')
            ->execute($vals);
    }

    public function delete(int $id): void {
        // Map tables use ON DELETE CASCADE via FK; SQLite requires foreign_keys=ON
        // We delete from map tables explicitly for safety.
        $this->pdo->prepare('DELETE FROM project_tag_map WHERE tag_id = ?')->execute([$id]);
        $this->pdo->prepare('DELETE FROM task_tag_map WHERE tag_id = ?')->execute([$id]);
        $this->pdo->prepare('DELETE FROM tags WHERE id = ?')->execute([$id]);
    }
}
