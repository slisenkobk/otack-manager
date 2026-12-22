<?php
declare(strict_types=1);
namespace App\Repository;

final class CommentRepository
{
    public function __construct(private \PDO $pdo) {}

    public function create(
        string $entityType,
        int    $entityId,
        int    $userId,
        string $body,
        ?int   $parentId = null
    ): int {
        $now  = iso_now_utc();
        $stmt = $this->pdo->prepare(
            'INSERT INTO comments (entity_type, entity_id, user_id, body, parent_id, created_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$entityType, $entityId, $userId, $body, $parentId, $now]);
        $id = (int)$this->pdo->lastInsertId(); // before the touch: an UPDATE resets it on MySQL
        (new ProjectActivity($this->pdo))->touchEntity($entityType, $entityId);
        return $id;
    }

    /**
     * Copy a whole thread to another entity, keeping each comment's author,
     * date and place in the thread. A plain data copy: no activity, no events.
     *
     * @return array<int,int> source comment id => copy id
     */
    public function copyThread(string $fromType, int $fromId, string $toType, int $toId): array
    {
        $rows = $this->listFor($fromType, $fromId);
        // A reply is always younger than what it answers, so id order puts
        // every parent into the map before its replies.
        usort($rows, fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);
        $ins = $this->pdo->prepare(
            'INSERT INTO comments (entity_type, entity_id, user_id, body, parent_id, created_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $map = [];
        foreach ($rows as $c) {
            $parent = $c['parent_id'] !== null ? ($map[(int)$c['parent_id']] ?? null) : null;
            $ins->execute([$toType, $toId, (int)$c['user_id'], $c['body'], $parent, $c['created_at']]);
            $map[(int)$c['id']] = (int)$this->pdo->lastInsertId();
        }
        return $map;
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM comments WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /** @return list<array<string,mixed>> */
    public function listFor(string $entityType, int $entityId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.*, u.name AS author_name, u.avatar AS author_avatar
             FROM comments c
             INNER JOIN users u ON u.id = c.user_id
             WHERE c.entity_type = ? AND c.entity_id = ?
             ORDER BY c.created_at ASC'
        );
        $stmt->execute([$entityType, $entityId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function delete(int $id): void
    {
        (new ProjectActivity($this->pdo))->touchEntity('comment', $id);
        // Cascade replies so orphans don't linger with a dangling parent_id.
        $this->pdo->prepare('DELETE FROM comments WHERE id = ? OR parent_id = ?')->execute([$id, $id]);
    }

    /** @return list<array<string,mixed>> */
    public function recentForUser(int $userId, bool $isAdmin, int $limit = 10, int $offset = 0): array
    {
        if ($isAdmin) {
            $stmt = $this->pdo->prepare(
                'SELECT c.*, u.name AS author_name, u.avatar AS author_avatar FROM comments c
                 INNER JOIN users u ON u.id = c.user_id
                 ORDER BY c.created_at DESC LIMIT ? OFFSET ?'
            );
            $stmt->execute([$limit, $offset]);
        } else {
            $stmt = $this->pdo->prepare(
                "SELECT c.*, u.name AS author_name, u.avatar AS author_avatar FROM comments c
                 INNER JOIN users u ON u.id = c.user_id
                 WHERE
                   (c.entity_type = 'project' AND c.entity_id IN (
                      SELECT project_id FROM project_members WHERE user_id = ?
                   ))
                   OR
                   (c.entity_type = 'task' AND c.entity_id IN (
                      SELECT t.id FROM tasks t
                      INNER JOIN project_members pm ON pm.project_id = t.project_id
                      WHERE pm.user_id = ?
                   ))
                 ORDER BY c.created_at DESC LIMIT ? OFFSET ?"
            );
            $stmt->execute([$userId, $userId, $limit, $offset]);
        }
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
