<?php
declare(strict_types=1);
namespace App\Repository;

final class CommentRepository
{
    /** Comments shown at first and added by each "show earlier". */
    public const PAGE = 30;
    /** The first portion grows at most this many times to reach a fresh reply. */
    private const REACH = 5;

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

    /**
     * One portion of a thread, oldest first. $threaded: whole threads (root +
     * replies), newest roots until $size comments; flat: the newest $size.
     * The first threaded portion goes further up when one of the $size latest
     * comments answers an older thread: a new reply is never hidden.
     * $before = [created_at, id] of the oldest root already shown.
     * $untilId: instead of $size, everything from that comment's thread on.
     *
     * @param  array{0:string,1:int}|null $before
     * @return array{comments:list<array<string,mixed>>, earlier:int} earlier = comments still above
     */
    public function page(string $entityType, int $entityId, bool $threaded, ?array $before = null, ?int $untilId = null, int $size = self::PAGE): array
    {
        $from = 'FROM comments c INNER JOIN users u ON u.id = c.user_id';
        $where = 'c.entity_type = ? AND c.entity_id = ?' . ($threaded ? ' AND c.parent_id IS NULL' : '');
        $args = [$entityType, $entityId];
        if ($before !== null) {
            $where .= ' AND (c.created_at < ? OR (c.created_at = ? AND c.id < ?))';
            array_push($args, $before[0], $before[0], $before[1]);
        }
        $replies = $threaded
            ? '(SELECT COUNT(*) FROM comments r WHERE r.parent_id = c.id AND r.entity_type = c.entity_type AND r.entity_id = c.entity_id)'
            : '0';
        $sql = "SELECT c.id, c.created_at, $replies AS replies $from WHERE $where";
        $argsAnchors = $args;
        if ($untilId !== null) {
            $target = $this->findById($untilId);
            if ($target && $threaded && $target['parent_id'] !== null) $target = $this->findById((int)$target['parent_id']);
            $found = $target && $target['entity_type'] === $entityType && (int)$target['entity_id'] === $entityId;
            $sql .= ' AND (c.created_at > ? OR (c.created_at = ? AND c.id >= ?))';
            // Not a comment of this thread: an empty range.
            array_push($argsAnchors, ...($found ? [$target['created_at'], $target['created_at'], (int)$target['id']] : ['9', '9', 0]));
        }
        $sql .= ' ORDER BY c.created_at DESC, c.id DESC' . ($untilId === null ? ' LIMIT ?' : '');
        $reach = $threaded && $before === null && $untilId === null ? $this->oldestActiveRoot($entityType, $entityId, $size) : null;
        $most = $reach === null ? $size : $size * self::REACH;
        if ($untilId === null) $argsAnchors[] = $most; // a thread is at least one comment
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($argsAnchors);

        $ids = [];
        $oldest = null;
        $taken = 0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $a) {
            $ids[] = (int)$a['id'];
            $oldest = [(string)$a['created_at'], (int)$a['id']];
            $taken += 1 + (int)$a['replies'];
            if ($untilId === null && $taken >= $size && ($reach === null || $oldest <= $reach || $taken >= $most)) break;
        }

        $rows = [];
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $pick = $threaded ? "(c.id IN ($in) OR c.parent_id IN ($in))" : "c.id IN ($in)";
            $stmt = $this->pdo->prepare(
                "SELECT c.*, u.name AS author_name, u.avatar AS author_avatar $from
                 WHERE c.entity_type = ? AND c.entity_id = ? AND $pick
                 ORDER BY c.created_at ASC, c.id ASC"
            );
            $stmt->execute([$entityType, $entityId, ...$ids, ...($threaded ? $ids : [])]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        }
        return ['comments' => $rows, 'earlier' => $this->countBefore($entityType, $entityId, $threaded, $oldest ?? $before)];
    }

    /** @return array{0:string,1:int}|null the oldest thread that the $size latest comments belong to */
    private function oldestActiveRoot(string $entityType, int $entityId, int $size): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.created_at, a.id FROM comments c INNER JOIN comments a ON a.id = COALESCE(c.parent_id, c.id)
             WHERE c.entity_type = ? AND c.entity_id = ? ORDER BY c.created_at DESC, c.id DESC LIMIT ?'
        );
        $stmt->execute([$entityType, $entityId, $size]);
        $roots = array_map(fn($r) => [(string)$r['created_at'], (int)$r['id']], $stmt->fetchAll(\PDO::FETCH_ASSOC));
        return $roots ? min($roots) : null;
    }

    /**
     * page() cursor from a request's `before_at` + `before`.
     *
     * @return array{0:string,1:int}|null
     */
    public static function cursor(array $query): ?array
    {
        $at = (string)($query['before_at'] ?? '');
        return $at === '' ? null : [$at, (int)($query['before'] ?? 0)];
    }

    /** Comments of the threads older than $before; null = all of them. */
    private function countBefore(string $entityType, int $entityId, bool $threaded, ?array $before): int
    {
        $sql = 'SELECT COUNT(*) FROM comments c INNER JOIN users u ON u.id = c.user_id'
             . ($threaded ? ' INNER JOIN comments a ON a.id = COALESCE(c.parent_id, c.id) AND a.parent_id IS NULL' : '')
             . ' WHERE c.entity_type = ? AND c.entity_id = ?';
        $args = [$entityType, $entityId];
        if ($before !== null) {
            $t = $threaded ? 'a' : 'c';
            $sql .= " AND ($t.created_at < ? OR ($t.created_at = ? AND $t.id < ?))";
            array_push($args, $before[0], $before[0], $before[1]);
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($args);
        return (int)$stmt->fetchColumn();
    }

    public function countFor(string $entityType, int $entityId): int
    {
        return $this->countBefore($entityType, $entityId, false, null);
    }

    /**
     * Comments whose text contains a link, oldest first (the task page lists the URLs).
     *
     * @return list<array<string,mixed>>
     */
    public function listWithLinks(string $entityType, int $entityId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT c.id, c.body, u.name AS author_name
             FROM comments c
             INNER JOIN users u ON u.id = c.user_id
             WHERE c.entity_type = ? AND c.entity_id = ? AND c.body LIKE '%http%'
             ORDER BY c.created_at ASC, c.id ASC"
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
