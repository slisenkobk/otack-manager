<?php
declare(strict_types=1);
namespace App\Repository;

/** One API cursor page of a task's or project's comments, oldest first (CommentRepository::listFor order). */
final class CommentCursorQuery
{
    public function __construct(private \PDO $pdo) {}

    /** @return list<array<string,mixed>> rows with id > $afterId */
    public function after(string $entityType, int $entityId, int $afterId, int $limit): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.*, u.name AS author_name, u.avatar AS author_avatar
             FROM comments c
             INNER JOIN users u ON u.id = c.user_id
             WHERE c.entity_type = ? AND c.entity_id = ? AND c.id > ?
             ORDER BY c.created_at ASC, c.id ASC LIMIT ?'
        );
        $stmt->execute([$entityType, $entityId, $afterId, $limit]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}
