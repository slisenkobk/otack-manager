<?php
declare(strict_types=1);
namespace App\Repository;

/**
 * Planned and received payments of client projects (crm_payments). This is
 * finance data end to end: every caller gates on
 * RolePolicy::canSeeCrmFinance (admin only, D9) before touching it.
 * Amounts are integers in minor units; the currency is the project's
 * (project_crm.currency). paid_date NULL = not paid yet.
 */
final class CrmPaymentRepository
{
    public function __construct(private \PDO $pdo) {}

    /** @return list<array<string,mixed>> plan order (undated last) */
    public function listForProject(int $projectId): array
    {
        $st = $this->pdo->prepare(
            'SELECT * FROM crm_payments WHERE project_id = ?
             ORDER BY CASE WHEN planned_date IS NULL THEN 1 ELSE 0 END, planned_date ASC, id ASC'
        );
        $st->execute([$projectId]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Every payment of every client project, joined with what CrmFinance
     * needs (currency + stage phase of the project).
     *
     * @return list<array<string,mixed>>
     */
    public function listAllForFinance(): array
    {
        return $this->pdo->query(
            'SELECT cp.*, pc.currency, s.phase
             FROM crm_payments cp
             INNER JOIN project_crm pc ON pc.project_id = cp.project_id
             INNER JOIN crm_stages s ON s.id = pc.stage_id
             ORDER BY cp.id ASC'
        )->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM crm_payments WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @param array<string,mixed> $fields label, amount_minor, planned_date, paid_date, note */
    public function create(int $projectId, array $fields, int $createdBy): int
    {
        $row = self::clean($fields);
        $this->pdo->prepare(
            'INSERT INTO crm_payments (project_id, label, amount_minor, planned_date, paid_date, note, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $projectId, (string)($row['label'] ?? ''), (int)($row['amount_minor'] ?? 0),
            $row['planned_date'] ?? null, $row['paid_date'] ?? null, $row['note'] ?? null,
            $createdBy ?: null, iso_now_utc(),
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
        $this->pdo->prepare('UPDATE crm_payments SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals);
    }

    /** @param ?string $date YYYY-MM-DD, null = unmark */
    public function setPaid(int $id, ?string $date): void
    {
        $this->update($id, ['paid_date' => $date]);
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM crm_payments WHERE id = ?')->execute([$id]);
    }

    /** D8: a project with received money must not be deleted (archive instead). */
    public function hasPaid(int $projectId): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM crm_payments WHERE project_id = ? AND paid_date IS NOT NULL LIMIT 1');
        $st->execute([$projectId]);
        return (bool)$st->fetchColumn();
    }

    /** @return array<string,mixed> */
    private static function clean(array $fields): array
    {
        $out = [];
        if (array_key_exists('label', $fields)) $out['label'] = mb_substr(trim((string)$fields['label']), 0, 200);
        if (array_key_exists('amount_minor', $fields)) {
            $a = filter_var($fields['amount_minor'], FILTER_VALIDATE_INT);
            if ($a === false || $a < 0) throw new \InvalidArgumentException('amount_minor must be a non-negative integer');
            $out['amount_minor'] = $a;
        }
        foreach (['planned_date', 'paid_date'] as $k) {
            if (!array_key_exists($k, $fields)) continue;
            $d = trim((string)$fields[$k]);
            if ($d !== '' && !ProjectCrmRepository::isDate($d)) throw new \InvalidArgumentException("$k must be YYYY-MM-DD");
            $out[$k] = $d !== '' ? $d : null;
        }
        if (array_key_exists('note', $fields)) {
            $n = trim((string)$fields['note']);
            $out['note'] = $n !== '' ? $n : null;
        }
        return $out;
    }
}
