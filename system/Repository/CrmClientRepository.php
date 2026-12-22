<?php
declare(strict_types=1);
namespace App\Repository;

use App\Service\RolePolicy;

/**
 * Clients of the pipeline (crm_clients, D6). Visibility (D9): an admin sees
 * every client; a manager sees clients attached to projects they are a
 * member of, plus clients they created themselves (a client is often created
 * from the "new project" modal a moment before the project exists). Anyone
 * else sees nothing. Money never lives here — totals come from project_crm
 * through CrmFinance, admin-only.
 */
final class CrmClientRepository
{
    public const KINDS = ['company', 'person'];
    private const FIELDS = ['name', 'kind', 'tax_id', 'address', 'website', 'notes'];

    public function __construct(private \PDO $pdo) {}

    /**
     * @param string $q case-insensitive substring over name / tax id
     * @return list<array<string,mixed>> name order, with project_count
     */
    public function listForViewer(array $viewer, string $q = '', ?int $limit = null, int $offset = 0): array
    {
        [$scope, $args] = $this->scopeSql($viewer);
        if ($scope === null) return [];
        $where = $scope !== '' ? [$scope] : [];
        // project_count follows the same visibility: a manager counts only
        // projects they are a member of.
        [$projScope, $projArgs] = ProjectCrmRepository::scopeSql($viewer);
        $countSql = '(SELECT COUNT(*) FROM project_crm pc WHERE pc.client_id = c.id'
            . ($projScope ? ' AND ' . $projScope : '')
            . ') AS project_count';
        array_unshift($args, ...$projArgs);
        $this->addSearch($q, $where, $args);
        $st = $this->pdo->prepare(
            'SELECT c.*, ' . $countSql . ' FROM crm_clients c'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY c.name ASC, c.id ASC'
            . ($limit !== null ? ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset) : '')
        );
        $st->execute($args);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function countForViewer(array $viewer, string $q = ''): int
    {
        [$scope, $args] = $this->scopeSql($viewer);
        if ($scope === null) return 0;
        $where = $scope !== '' ? [$scope] : [];
        $this->addSearch($q, $where, $args);
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM crm_clients c' . ($where ? ' WHERE ' . implode(' AND ', $where) : ''));
        $st->execute($args);
        return (int)$st->fetchColumn();
    }

    /** @param list<string> $where @param list<mixed> $args */
    private function addSearch(string $q, array &$where, array &$args): void
    {
        if ($q === '') return;
        $lower = \App\Database\Connection::driverFor($this->pdo)?->name() === 'sqlite' ? 'mb_lower' : 'LOWER';
        $where[] = "($lower(c.name) LIKE ? OR $lower(COALESCE(c.tax_id, '')) LIKE ?)";
        $needle = '%' . mb_strtolower($q, 'UTF-8') . '%';
        array_push($args, $needle, $needle);
    }

    /** @return array<string,mixed>|null null when missing or not visible to $viewer */
    public function findForViewer(int $id, array $viewer): ?array
    {
        [$scope, $args] = $this->scopeSql($viewer);
        if ($scope === null) return null;
        $st = $this->pdo->prepare(
            'SELECT c.* FROM crm_clients c WHERE c.id = ?' . ($scope !== '' ? ' AND ' . $scope : '')
        );
        $st->execute(array_merge([$id], $args));
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return array<string,mixed>|null unscoped — for internal lookups */
    public function findById(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM crm_clients WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @param array<string,mixed> $fields name required; see FIELDS */
    public function create(array $fields, int $createdBy): int
    {
        $row = self::clean($fields);
        $now = iso_now_utc();
        $this->pdo->prepare(
            'INSERT INTO crm_clients (name, kind, tax_id, address, website, notes, created_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            (string)($row['name'] ?? ''), $row['kind'] ?? 'company', $row['tax_id'] ?? null,
            $row['address'] ?? null, $row['website'] ?? null, $row['notes'] ?? null,
            $createdBy ?: null, $now, $now,
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    public function update(int $id, array $fields): void
    {
        $row = self::clean($fields);
        if (!$row) return;
        $set = []; $vals = [];
        foreach ($row as $k => $v) { $set[] = "$k = ?"; $vals[] = $v; }
        $set[] = 'updated_at = ?'; $vals[] = iso_now_utc();
        $vals[] = $id;
        $this->pdo->prepare('UPDATE crm_clients SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals);
    }

    /** Contacts cascade; projects keep running without a client (SET NULL). */
    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM crm_clients WHERE id = ?')->execute([$id]);
    }

    /**
     * WHERE fragment over alias `c` limiting rows to what $viewer may see:
     * '' = everything (admin), null = nothing (no CRM access).
     *
     * @return array{0: ?string, 1: list<mixed>}
     */
    private function scopeSql(array $viewer): array
    {
        if (RolePolicy::isAdmin($viewer)) return ['', []];
        if (!RolePolicy::canUseCrm($viewer)) return [null, []];
        $uid = (int)($viewer['id'] ?? 0);
        return [
            '(c.created_by = ? OR c.id IN (
                SELECT pc.client_id FROM project_crm pc
                INNER JOIN project_members pm ON pm.project_id = pc.project_id
                WHERE pm.user_id = ? AND pc.client_id IS NOT NULL))',
            [$uid, $uid],
        ];
    }

    /** @return array<string,?string> whitelisted, '' → NULL for optional fields */
    private static function clean(array $fields): array
    {
        $out = [];
        foreach (self::FIELDS as $k) {
            if (!array_key_exists($k, $fields)) continue;
            $v = $fields[$k] === null ? null : trim((string)$fields[$k]);
            if ($k === 'kind' && !in_array($v, self::KINDS, true)) $v = 'company';
            if ($k !== 'name' && $k !== 'kind' && $v === '') $v = null;
            $out[$k] = $k === 'name' ? (string)$v : $v;
        }
        return $out;
    }
}
