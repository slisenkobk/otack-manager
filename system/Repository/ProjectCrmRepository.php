<?php
declare(strict_types=1);
namespace App\Repository;

use App\Service\CrmFieldError;
use App\Service\CrmRuleViolation;
use App\Service\RolePolicy;

/**
 * CRM side of a client project (project_crm, 1:1 with projects; A1). A row
 * here is what makes a project a client project (D3).
 *
 * Access rules live here, not in the views (D9):
 *   • reads go through *ForViewer(): admin sees every client project, a
 *     manager only projects they are a member of, anyone else nothing;
 *   • money fields (FINANCE_FIELDS) are removed from rows for viewers
 *     without RolePolicy::canSeeCrmFinance, so they never reach HTML/JSON;
 *   • update() silently drops money fields for such viewers.
 * Stage moves write crm_stage_history in the same transaction; the caller
 * then fires DomainEvents::projectStageChanged.
 */
final class ProjectCrmRepository
{
    public const CURRENCIES = ['PLN', 'EUR', 'USD'];
    public const FINANCE_FIELDS = ['amount_minor', 'currency'];
    public const URL_FIELDS = ['url_brief', 'url_mockup', 'url_staging', 'url_live'];
    private const ID_FIELDS = ['client_id', 'contact_id', 'type_id', 'owner_id'];
    private const ID_ERRORS = ['client_id' => 'invalid_client', 'contact_id' => 'invalid_contact', 'type_id' => 'invalid_type', 'owner_id' => 'invalid_owner'];

    private const SELECT =
        'SELECT pc.*, p.name AS project_name, p.status AS project_status, p.color AS project_color,
                s.name AS stage_name, s.phase AS phase, s.color AS stage_color, s.position AS stage_order,
                c.name AS client_name, ct.name AS contact_name, ty.name AS type_name, u.name AS owner_name
         FROM project_crm pc
         INNER JOIN projects p ON p.id = pc.project_id
         INNER JOIN crm_stages s ON s.id = pc.stage_id
         LEFT JOIN crm_clients c ON c.id = pc.client_id
         LEFT JOIN crm_contacts ct ON ct.id = pc.contact_id
         LEFT JOIN crm_project_types ty ON ty.id = pc.type_id
         LEFT JOIN users u ON u.id = pc.owner_id';

    public function __construct(private \PDO $pdo) {}

    public function isClientProject(int $projectId): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM project_crm WHERE project_id = ?');
        $st->execute([$projectId]);
        return (bool)$st->fetchColumn();
    }

    /**
     * INTERNAL: the raw project_crm row — unscoped, money included. Never
     * hand it to a view or JSON; use findForViewer() for anything a user sees.
     *
     * @return array<string,mixed>|null
     */
    public function findRaw(int $projectId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM project_crm WHERE project_id = ?');
        $st->execute([$projectId]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return array<string,mixed>|null null when missing or not visible to $viewer */
    public function findForViewer(int $projectId, array $viewer): ?array
    {
        [$scope, $args] = self::scopeSql($viewer);
        if ($scope === null) return null;
        $st = $this->pdo->prepare(self::SELECT . ' WHERE pc.project_id = ?' . ($scope !== '' ? ' AND ' . $scope : ''));
        $st->execute(array_merge([$projectId], $args));
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row ? self::forViewer($row, $viewer) : null;
    }

    /**
     * Board/list rows visible to $viewer, in board order (stage, then card
     * position). Archived projects are left out unless asked for.
     *
     * @return list<array<string,mixed>>
     */
    public function listForViewer(array $viewer, bool $includeArchived = false, ?int $clientId = null): array
    {
        [$scope, $args] = self::scopeSql($viewer);
        if ($scope === null) return [];
        $where = $scope !== '' ? [$scope] : [];
        if (!$includeArchived) $where[] = "p.status <> 'archived'";
        if ($clientId !== null) { $where[] = 'pc.client_id = ?'; $args[] = $clientId; }
        $st = $this->pdo->prepare(
            self::SELECT . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY s.position ASC, s.id ASC, pc.stage_position ASC, pc.project_id ASC'
        );
        $st->execute($args);
        return array_map(fn(array $r) => self::forViewer($r, $viewer), $st->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Projects of the given clients (one page of the client list), archived ones included.
     *
     * @param list<int> $clientIds
     * @return list<array<string,mixed>>
     */
    public function listForClients(array $viewer, array $clientIds): array
    {
        [$scope, $args] = self::scopeSql($viewer);
        if ($scope === null || !$clientIds) return [];
        $where = $scope !== '' ? [$scope] : [];
        $where[] = 'pc.client_id IN (' . implode(',', array_fill(0, count($clientIds), '?')) . ')';
        $st = $this->pdo->prepare(self::SELECT . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY pc.project_id ASC');
        $st->execute([...$args, ...array_map('intval', $clientIds)]);
        return array_map(fn(array $r) => self::forViewer($r, $viewer), $st->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Money view of every client project, archived ones included — archiving
     * instead of deleting (D8) must keep the money in the reports. Rows are
     * shaped for CrmFinance: project_id, phase, amount_minor, currency.
     * Admin only (D9).
     *
     * @return list<array<string,mixed>>
     * @throws CrmRuleViolation forbidden — $viewer can't see finances
     */
    public function listForFinance(array $viewer): array
    {
        if (!RolePolicy::canSeeCrmFinance($viewer)) throw new CrmRuleViolation('forbidden');
        return $this->pdo->query(
            'SELECT pc.project_id, s.phase, pc.amount_minor, pc.currency, p.status AS project_status
             FROM project_crm pc
             INNER JOIN projects p ON p.id = pc.project_id
             INNER JOIN crm_stages s ON s.id = pc.stage_id
             ORDER BY pc.project_id ASC'
        )->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Put an existing project into the pipeline (D3). Lands at the end of
     * $stageId, or of the default (first lead) stage. Writes the entry row of
     * the stage history (from_stage_id NULL). Returns false when the project
     * already is a client project (nothing written).
     *
     * @param array<string,mixed> $fields same keys and rules as update();
     *        money is dropped when $actor can't see finances
     */
    public function enroll(int $projectId, array $fields, ?int $stageId, array $actor): bool
    {
        if ($this->isClientProject($projectId)) return false;
        $actorId = (int)($actor['id'] ?? 0) ?: null;
        if (!RolePolicy::canSeeCrmFinance($actor)) {
            $fields = array_diff_key($fields, array_flip(self::FINANCE_FIELDS));
        }
        $stages = new CrmStageRepository($this->pdo);
        $stage = $stageId !== null ? $stages->findById($stageId) : $stages->defaultStage();
        if (!$stage) throw new CrmRuleViolation('invalid_stage');
        $row = $this->cleanFields($projectId, $fields, null, $actor);
        $now = iso_now_utc();
        $row += [
            'project_id' => $projectId, 'stage_id' => (int)$stage['id'],
            'stage_position' => $this->appendPosition((int)$stage['id']),
            'created_at' => $now, 'updated_at' => $now,
        ];
        $cols = array_keys($row);
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'INSERT INTO project_crm (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')'
            )->execute(array_values($row));
            (new CrmStageHistoryRepository($this->pdo))->record($projectId, null, $stage, $actorId);
            $this->pdo->commit();
        } catch (\Throwable $e) { $this->pdo->rollBack(); throw $e; }
        return true;
    }

    /**
     * Update CRM fields (not the stage — see moveToStage). Money fields are
     * dropped for viewers who can't see finances. Returns what changed as
     * field => [old, new] for CrmEvents.
     *
     * @return array<string, array{0:mixed, 1:mixed}>
     */
    public function update(int $projectId, array $fields, array $viewer): array
    {
        $current = $this->findRaw($projectId);
        if (!$current) return [];
        if (!RolePolicy::canSeeCrmFinance($viewer)) {
            $fields = array_diff_key($fields, array_flip(self::FINANCE_FIELDS));
        }
        $row = $this->cleanFields($projectId, $fields, $current, $viewer);
        $changes = [];
        foreach ($row as $k => $v) {
            $old = $current[$k];
            $same = in_array($k, [...self::ID_FIELDS, 'amount_minor'], true)
                ? ($old === null ? null : (int)$old) === $v
                : $old === $v;
            if (!$same) $changes[$k] = [$old, $v];
        }
        if (!$changes) return [];
        $set = []; $vals = [];
        foreach ($changes as $k => [, $v]) { $set[] = "$k = ?"; $vals[] = $v; }
        $set[] = 'updated_at = ?'; $vals[] = iso_now_utc();
        $vals[] = $projectId;
        $this->pdo->prepare('UPDATE project_crm SET ' . implode(', ', $set) . ' WHERE project_id = ?')->execute($vals);
        return $changes;
    }

    /**
     * Move a card to $stageId at $position (null = end of the stage; compute
     * between neighbours with TaskRepository::computePosition). A real stage
     * change writes a history row in the same transaction.
     *
     * @return array{from: ?array, to: array, changed: bool}|null null when
     *         the project is not a client project or the stage is unknown
     */
    public function moveToStage(int $projectId, int $stageId, ?float $position, ?int $actorId): ?array
    {
        $current = $this->findRaw($projectId);
        if (!$current) return null;
        $stages = new CrmStageRepository($this->pdo);
        $to = $stages->findById($stageId);
        if (!$to) return null;
        $fromId = (int)$current['stage_id'];
        $changed = $fromId !== $stageId;
        $position ??= $changed ? $this->appendPosition($stageId) : (float)$current['stage_position'];
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'UPDATE project_crm SET stage_id = ?, stage_position = ?, updated_at = ? WHERE project_id = ?'
            )->execute([$stageId, $position, iso_now_utc(), $projectId]);
            if ($changed) {
                (new CrmStageHistoryRepository($this->pdo))->record($projectId, $fromId, $to, $actorId);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) { $this->pdo->rollBack(); throw $e; }
        return ['from' => $changed ? $stages->findById($fromId) : $to, 'to' => $to, 'changed' => $changed];
    }

    /** Remove money fields from a row unless $viewer may see finances. */
    public static function forViewer(array $row, array $viewer): array
    {
        return RolePolicy::canSeeCrmFinance($viewer) ? $row : array_diff_key($row, array_flip(self::FINANCE_FIELDS));
    }

    private function appendPosition(int $stageId): float
    {
        $st = $this->pdo->prepare('SELECT MAX(stage_position) FROM project_crm WHERE stage_id = ?');
        $st->execute([$stageId]);
        $max = $st->fetchColumn();
        return TaskRepository::computePosition($max === null || $max === false ? null : (float)$max, null);
    }

    /**
     * Whitelist + normalise + validate fields; anything invalid throws
     * InvalidArgumentException (callers answer 422), nothing is written.
     *   • ids: null/''/0 clear the field, anything else must be a positive
     *     integer of an existing row;
     *   • client_id must be visible to $viewer (CrmClientRepository scope),
     *     so a manager can't attach — and then read — someone else's client;
     *   • owner_id must be an admin or a member of the project;
     *   • a contact must belong to the project's client: an explicitly given
     *     foreign contact is rejected, a stale one (client changed) cleared.
     *
     * @return array<string,mixed>
     */
    private function cleanFields(int $projectId, array $fields, ?array $current, array $viewer): array
    {
        $row = [];
        foreach (self::ID_FIELDS as $k) {
            if (array_key_exists($k, $fields)) $row[$k] = self::parseId($k, $fields[$k]);
        }
        if (($row['client_id'] ?? null) !== null
            && !(new CrmClientRepository($this->pdo))->findForViewer($row['client_id'], $viewer)) {
            throw new CrmFieldError('client_id', 'invalid_client', 'Unknown client');
        }
        if (($row['type_id'] ?? null) !== null && !(new CrmProjectTypeRepository($this->pdo))->findById($row['type_id'])) {
            throw new CrmFieldError('type_id', 'invalid_type', 'Unknown project type');
        }
        if (($row['owner_id'] ?? null) !== null && !$this->canOwn($projectId, $row['owner_id'])) {
            throw new CrmFieldError('owner_id', 'invalid_owner', 'Owner must be an admin or a member of the project');
        }
        if (array_key_exists('amount_minor', $fields)) {
            $amount = filter_var($fields['amount_minor'], FILTER_VALIDATE_INT);
            if ($amount === false || $amount < 0) throw new CrmFieldError('amount_minor', 'invalid_amount', 'amount_minor must be a non-negative integer');
            $row['amount_minor'] = $amount;
        }
        if (array_key_exists('currency', $fields)) {
            $cur = strtoupper(trim((string)$fields['currency']));
            if (!in_array($cur, self::CURRENCIES, true)) throw new CrmFieldError('currency', 'invalid_currency', 'Unknown currency');
            $row['currency'] = $cur;
        }
        if (array_key_exists('deadline', $fields)) {
            $d = trim((string)$fields['deadline']);
            if ($d !== '' && !self::isDate($d)) throw new CrmFieldError('deadline', 'invalid_date', 'deadline must be YYYY-MM-DD');
            $row['deadline'] = $d !== '' ? $d : null;
        }
        foreach (self::URL_FIELDS as $k) {
            if (!array_key_exists($k, $fields)) continue;
            $u = trim((string)$fields[$k]);
            if ($u !== '' && !preg_match('#^https?://#i', $u)) throw new CrmFieldError($k, 'invalid_url', "$k must be an http(s) URL");
            $row[$k] = $u !== '' ? mb_substr($u, 0, 500) : null;
        }

        $clientId  = array_key_exists('client_id', $row) ? $row['client_id'] : ($current['client_id'] ?? null);
        $contactId = array_key_exists('contact_id', $row) ? $row['contact_id'] : ($current['contact_id'] ?? null);
        if ($contactId !== null) {
            $contact = (new CrmContactRepository($this->pdo))->findById((int)$contactId);
            $belongs = $contact && $clientId !== null && (int)$contact['client_id'] === (int)$clientId;
            if (!$belongs) {
                if (array_key_exists('contact_id', $row)) throw new CrmFieldError('contact_id', 'invalid_contact', 'contact does not belong to the client');
                $row['contact_id'] = null;
            }
        }
        return $row;
    }

    /** null / '' / 0 → null; a positive integer (int or digit string) → int; else invalid. */
    private static function parseId(string $field, mixed $v): ?int
    {
        if ($v === null || $v === '' || $v === 0 || $v === '0') return null;
        $id = filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || is_bool($v) || is_float($v)) throw new CrmFieldError($field, self::ID_ERRORS[$field] ?? 'invalid', "$field must be an id");
        return $id;
    }

    private function canOwn(int $projectId, int $userId): bool
    {
        $st = $this->pdo->prepare(
            "SELECT 1 FROM users u WHERE u.id = ? AND u.status = 'approved' AND (u.role = 'admin'
                OR EXISTS (SELECT 1 FROM project_members pm WHERE pm.project_id = ? AND pm.user_id = u.id))"
        );
        $st->execute([$userId, $projectId]);
        return (bool)$st->fetchColumn();
    }

    public static function isDate(string $d): bool
    {
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $d);
        return $dt !== false && $dt->format('Y-m-d') === $d;
    }

    /**
     * WHERE fragment over alias `pc`: '' = everything (admin), null = nothing.
     * @return array{0: ?string, 1: list<mixed>}
     */
    public static function scopeSql(array $viewer): array
    {
        if (RolePolicy::isAdmin($viewer)) return ['', []];
        if (!RolePolicy::canUseCrm($viewer)) return [null, []];
        return ['pc.project_id IN (SELECT project_id FROM project_members WHERE user_id = ?)', [(int)($viewer['id'] ?? 0)]];
    }
}
