<?php
declare(strict_types=1);
namespace App\Repository;

final class AttachmentRepository
{
    public function __construct(private \PDO $pdo) {}

    /** Files of all comments of a task, each with its `comment_id`. @return list<array<string,mixed>> */
    public function listForTaskComments(int $taskId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT a.*, c.id AS comment_id FROM attachments a
             INNER JOIN comments c ON c.id = a.entity_id
             WHERE a.entity_type = 'comment' AND c.entity_type = 'task' AND c.entity_id = ?
             ORDER BY a.created_at ASC, a.id ASC"
        );
        $stmt->execute([$taskId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function create(array $p): int
    {
        $now  = iso_now_utc();
        $stmt = $this->pdo->prepare(
            'INSERT INTO attachments
                (entity_type, entity_id, filename, original_name, mime, size, is_image, uploaded_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $p['entity_type'],
            $p['entity_id'],
            $p['filename'],
            $p['original_name'],
            $p['mime'],
            $p['size'],
            $p['is_image'] ? 1 : 0,
            $p['uploaded_by'],
            $now,
        ]);
        $id = (int)$this->pdo->lastInsertId(); // before the touch: an UPDATE resets it on MySQL
        (new ProjectActivity($this->pdo))->touchEntity((string)$p['entity_type'], (int)$p['entity_id']);
        return $id;
    }

    /**
     * Attach the same files to another entity: new rows with the original
     * uploader and date, pointing at the same `filename`. The file on disk is
     * shared, so it may only be removed through AttachmentRemover.
     *
     * Call it inside a transaction. Every source row is locked and read again,
     * so a row deleted meanwhile is skipped, and AttachmentRemover waits until
     * the copy is visible. SQLite needs no row lock: it has one writer at a time.
     *
     * @param list<array<string,mixed>> $rows attachment rows
     * @return int number of rows copied
     */
    public function copyRows(array $rows, string $toType, int $toId): int
    {
        $forUpdate = \App\Database\Connection::driverFor($this->pdo)?->name() === 'mysql' ? ' FOR UPDATE' : '';
        $source = $this->pdo->prepare('SELECT * FROM attachments WHERE id = ?' . $forUpdate);
        $stmt = $this->pdo->prepare(
            'INSERT INTO attachments
                (entity_type, entity_id, filename, original_name, mime, size, is_image, uploaded_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $copied = 0;
        foreach ($rows as $row) {
            $source->execute([(int)$row['id']]);
            $a = $source->fetchAll()[0] ?? null;
            if (!$a) continue;
            $stmt->execute([
                $toType, $toId, $a['filename'], $a['original_name'], $a['mime'], (int)$a['size'],
                (int)$a['is_image'], (int)$a['uploaded_by'], $a['created_at'],
            ]);
            $copied++;
        }
        return $copied;
    }

    /** Is the stored file still referenced by any attachment row? */
    public function isFileUsed(string $filename): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM attachments WHERE filename = ? LIMIT 1');
        $stmt->execute([$filename]);
        return (bool)$stmt->fetchColumn();
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM attachments WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    /** @return list<array<string,mixed>> */
    public function listFor(string $entityType, int $entityId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM attachments WHERE entity_type = ? AND entity_id = ? ORDER BY created_at ASC'
        );
        $stmt->execute([$entityType, $entityId]);
        return $stmt->fetchAll();
    }

    /**
     * Files attached to the given comments (entity_type='comment'), grouped
     * by comment id, oldest first — one query for a whole page of comments.
     *
     * @param list<int> $commentIds
     * @return array<int, list<array<string,mixed>>>
     */
    public function listForComments(array $commentIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $commentIds)));
        if ($ids === []) return [];
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM attachments WHERE entity_type = 'comment' AND entity_id IN ($placeholders) ORDER BY created_at ASC, id ASC"
        );
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll() as $a) {
            $out[(int)$a['entity_id']][] = $a;
        }
        return $out;
    }

    /** Row only. Use App\Service\AttachmentRemover to drop the file with it. */
    public function delete(int $id): void
    {
        $row = $this->findById($id);
        if ($row) (new ProjectActivity($this->pdo))->touchEntity((string)$row['entity_type'], (int)$row['entity_id']);
        $this->pdo->prepare('DELETE FROM attachments WHERE id = ?')->execute([$id]);
    }
}
