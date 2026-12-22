<?php
declare(strict_types=1);
namespace App\Repository;

/**
 * Contact persons of a client (crm_contacts). Callers check the client is
 * visible to the viewer (CrmClientRepository::findForViewer) first. At most
 * one contact per client is primary; setPrimary() keeps that atomic.
 */
final class CrmContactRepository
{
    private const FIELDS = ['name', 'role', 'phone', 'email'];

    public function __construct(private \PDO $pdo) {}

    /** @return list<array<string,mixed>> primary first, then manual order */
    public function listForClient(int $clientId): array
    {
        $st = $this->pdo->prepare(
            'SELECT * FROM crm_contacts WHERE client_id = ? ORDER BY is_primary DESC, position ASC, id ASC'
        );
        $st->execute([$clientId]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<int,array<string,mixed>> client_id → its primary contact (clients without one are absent) */
    public function primaryByClient(array $clientIds): array
    {
        $out = [];
        if (!$clientIds) return $out;
        $st = $this->pdo->prepare('SELECT * FROM crm_contacts WHERE is_primary = 1 AND client_id IN ('
            . implode(',', array_fill(0, count($clientIds), '?')) . ') ORDER BY id ASC');
        $st->execute(array_map('intval', array_values($clientIds)));
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[(int)$row['client_id']] = $row;
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM crm_contacts WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** The client's first contact becomes primary automatically. */
    public function create(int $clientId, array $fields): int
    {
        $row = self::clean($fields);
        $st = $this->pdo->prepare('SELECT COUNT(*), COALESCE(MAX(position), -1) FROM crm_contacts WHERE client_id = ?');
        $st->execute([$clientId]);
        [$count, $maxPos] = array_map('intval', $st->fetch(\PDO::FETCH_NUM));
        $this->pdo->prepare(
            'INSERT INTO crm_contacts (client_id, name, role, phone, email, is_primary, position)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $clientId, (string)($row['name'] ?? ''), $row['role'] ?? null, $row['phone'] ?? null,
            $row['email'] ?? null, $count === 0 ? 1 : 0, $maxPos + 1,
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    public function update(int $id, array $fields): void
    {
        $row = self::clean($fields);
        if (!$row) return;
        $set = []; $vals = [];
        foreach ($row as $k => $v) { $set[] = "$k = ?"; $vals[] = $v; }
        $vals[] = $id;
        $this->pdo->prepare('UPDATE crm_contacts SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals);
    }

    public function setPrimary(int $clientId, int $contactId): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('UPDATE crm_contacts SET is_primary = 0 WHERE client_id = ?')->execute([$clientId]);
            $this->pdo->prepare('UPDATE crm_contacts SET is_primary = 1 WHERE id = ? AND client_id = ?')
                ->execute([$contactId, $clientId]);
            $this->pdo->commit();
        } catch (\Throwable $e) { $this->pdo->rollBack(); throw $e; }
    }

    /** Projects pointing at the contact keep their client (contact_id SET NULL). */
    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM crm_contacts WHERE id = ?')->execute([$id]);
    }

    /** @return array<string,?string> */
    private static function clean(array $fields): array
    {
        $out = [];
        foreach (self::FIELDS as $k) {
            if (!array_key_exists($k, $fields)) continue;
            $v = $fields[$k] === null ? null : trim((string)$fields[$k]);
            if ($k !== 'name' && $v === '') $v = null;
            $out[$k] = $k === 'name' ? (string)$v : $v;
        }
        return $out;
    }
}
