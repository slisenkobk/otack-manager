<?php
declare(strict_types=1);
namespace App\Repository;

use App\Service\CrmFinance;
use App\Service\RolePolicy;

/**
 * Read side of the pipeline list view (C6): one server-side page of client
 * projects with search, filters and sorting. Scoped with
 * ProjectCrmRepository::scopeSql (admin: all, manager: member projects).
 * Money (D9) — amount, payment state, the payment filter and amount sorting —
 * exists for admins only; for a manager the keys are absent and the filter
 * values are ignored. Sort columns and filter values are whitelisted; dates
 * are computed in PHP and bound as parameters.
 */
final class CrmProjectListQuery
{
    public const PER_PAGE = 50;
    /** sort key → ORDER BY column (stage is special: stage position, then card position). */
    private const SORTS = [
        'project' => 'p.name', 'client' => 'c.name', 'type' => 'ty.name', 'owner' => 'u.name',
        'created' => 'p.created_at', 'amount' => 'pc.amount_minor',
    ];
    public const DEADLINES = ['overdue', 'week', 'month', 'none'];
    public const PAYMENTS = ['expected', 'partial', 'paid'];

    public function __construct(private \PDO $pdo) {}

    /**
     * Clean the raw GET params: unknown values are dropped, money-only ones
     * for non-admins too.
     *
     * @return array{q:string, owner:string, type:int, stage:int, pay:string, deadline:string, sort:string, dir:string, page:int}
     */
    public static function normalize(array $viewer, array $raw): array
    {
        $money = RolePolicy::canSeeCrmFinance($viewer);
        $pick = fn(string $k, array $allowed): string => in_array((string)($raw[$k] ?? ''), $allowed, true) ? (string)$raw[$k] : '';
        $owner = (string)($raw['owner'] ?? '');
        $sort = (string)($raw['sort'] ?? '');
        if (!($sort === 'stage' || isset(self::SORTS[$sort])) || ($sort === 'amount' && !$money)) $sort = '';
        return [
            'q'        => mb_substr(trim((string)($raw['q'] ?? '')), 0, 100),
            'owner'    => $owner === 'none' ? 'none' : ((int)$owner > 0 ? (string)(int)$owner : ''),
            'type'     => max(0, (int)($raw['type'] ?? 0)),
            'stage'    => max(0, (int)($raw['stage'] ?? 0)),
            'pay'      => $money ? $pick('pay', self::PAYMENTS) : '',
            'deadline' => $pick('deadline', self::DEADLINES),
            'sort'     => $sort,
            'dir'      => $sort !== '' && ($raw['dir'] ?? '') === 'desc' ? 'desc' : 'asc',
            'page'     => max(1, (int)($raw['page'] ?? 1)),
        ];
    }

    /** Number of active filters (search counts, sort and page don't). */
    public static function activeCount(array $f): int
    {
        $n = 0;
        foreach (['q', 'owner', 'pay', 'deadline'] as $k) if ($f[$k] !== '') $n++;
        foreach (['type', 'stage'] as $k) if ($f[$k] > 0) $n++;
        return $n;
    }

    /**
     * @param array<string,mixed> $filters raw or normalized (normalized again)
     * @return array{rows:list<array<string,mixed>>, total:int}
     */
    public function listPage(array $viewer, array $filters, string $sort = '', string $dir = 'asc', int $limit = self::PER_PAGE, int $offset = 0, ?string $today = null): array
    {
        [$scope, $args] = ProjectCrmRepository::scopeSql($viewer);
        if ($scope === null) return ['rows' => [], 'total' => 0];
        $f = self::normalize($viewer, $filters + ['sort' => $sort, 'dir' => $dir]);
        $money = RolePolicy::canSeeCrmFinance($viewer);
        $today ??= CrmFinance::today();

        $where = ["p.status <> 'archived'"];
        $params = [];
        if ($scope !== '') { $where[] = $scope; $params = $args; }
        $this->filters($f, $today, $where, $params);

        $from = 'FROM project_crm pc
             INNER JOIN projects p ON p.id = pc.project_id
             INNER JOIN crm_stages s ON s.id = pc.stage_id
             LEFT JOIN crm_clients c ON c.id = pc.client_id
             LEFT JOIN crm_project_types ty ON ty.id = pc.type_id
             LEFT JOIN users u ON u.id = pc.owner_id
             WHERE ' . implode(' AND ', $where);
        $st = $this->pdo->prepare('SELECT COUNT(*) ' . $from);
        $st->execute($params);
        $total = (int)$st->fetchColumn();

        $st = $this->pdo->prepare(
            'SELECT pc.project_id, pc.stage_id, pc.amount_minor, pc.currency, pc.deadline, pc.owner_id,
                    p.name AS project_name, p.created_at AS created_at, s.name AS stage_name, s.color AS stage_color, s.phase AS phase,
                    c.name AS client_name, ty.name AS type_name, u.name AS owner_name
             ' . $from . $this->orderBy($f['sort'], $f['dir'])
            . ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset)
        );
        $st->execute($params);
        return ['rows' => $this->decorate($st->fetchAll(\PDO::FETCH_ASSOC), $viewer, $money, $today), 'total' => $total];
    }

    // ── internals ────────────────────────────────────────────────────────

    private function orderBy(string $sort, string $dir): string
    {
        $d = $dir === 'desc' ? 'DESC' : 'ASC';
        if ($sort === '' || $sort === 'stage') {
            return " ORDER BY s.position $d, s.id $d, pc.stage_position ASC, pc.project_id ASC";
        }
        return ' ORDER BY ' . self::SORTS[$sort] . " $d, pc.project_id ASC";
    }

    /** @param list<string> $where @param list<mixed> $params */
    private function filters(array $f, string $today, array &$where, array &$params): void
    {
        if ($f['q'] !== '') {
            $lower = \App\Database\Connection::driverFor($this->pdo)?->name() === 'sqlite' ? 'mb_lower' : 'LOWER';
            $where[] = "($lower(p.name) LIKE ? ESCAPE '\\' OR $lower(c.name) LIKE ? ESCAPE '\\')";
            $like = '%' . addcslashes(mb_strtolower($f['q'], 'UTF-8'), '%_\\') . '%';
            array_push($params, $like, $like);
        }
        if ($f['owner'] === 'none') $where[] = 'pc.owner_id IS NULL';
        elseif ($f['owner'] !== '') { $where[] = 'pc.owner_id = ?'; $params[] = (int)$f['owner']; }
        if ($f['type'] > 0)  { $where[] = 'pc.type_id = ?';  $params[] = $f['type']; }
        if ($f['stage'] > 0) { $where[] = 'pc.stage_id = ?'; $params[] = $f['stage']; }

        if ($f['pay'] !== '') {
            $paidRows = "SELECT 1 FROM crm_payments cp WHERE cp.project_id = pc.project_id AND cp.paid_date IS NOT NULL AND cp.paid_date <> ''";
            $paidSum = "COALESCE((SELECT SUM(cp.amount_minor) FROM crm_payments cp WHERE cp.project_id = pc.project_id AND cp.paid_date IS NOT NULL AND cp.paid_date <> ''), 0)";
            $billing = "s.phase IN ('active', 'won') AND pc.amount_minor > 0";
            $where[] = match ($f['pay']) {
                'expected' => "($billing AND NOT EXISTS ($paidRows))",
                'paid'     => "($billing AND EXISTS ($paidRows) AND $paidSum >= pc.amount_minor)",
                default    => "($billing AND EXISTS ($paidRows) AND $paidSum < pc.amount_minor)",
            };
        }

        $d = new \DateTimeImmutable($today);
        switch ($f['deadline']) {
            case 'overdue':
                $where[] = "(pc.deadline IS NOT NULL AND pc.deadline <> '' AND pc.deadline < ? AND s.phase NOT IN ('won', 'lost'))";
                $params[] = $today;
                break;
            case 'week':
                $where[] = "(pc.deadline >= ? AND pc.deadline <= ?)";
                array_push($params, $d->modify('monday this week')->format('Y-m-d'), $d->modify('sunday this week')->format('Y-m-d'));
                break;
            case 'month':
                $where[] = "(pc.deadline >= ? AND pc.deadline <= ?)";
                array_push($params, $d->format('Y-m-01'), $d->format('Y-m-t'));
                break;
            case 'none':
                $where[] = "(pc.deadline IS NULL OR pc.deadline = '')";
                break;
        }
    }

    /**
     * Next action (A3) for every row; for admins the payment state; money
     * stripped for everyone else.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function decorate(array $rows, array $viewer, bool $money, string $today): array
    {
        if (!$rows) return [];
        $ids = array_map(fn($r) => (int)$r['project_id'], $rows);
        $next = (new CrmReminderRepository($this->pdo))->nextOpenForProjects($ids);
        $payments = $money ? $this->paymentsByProject($ids) : [];
        foreach ($rows as &$r) {
            $pid = (int)$r['project_id'];
            $r['next_action'] = isset($next[$pid]) ? CrmProjectQuery::urgency($next[$pid], $today) : null;
            if ($money && (int)$r['amount_minor'] > 0 && in_array((string)$r['phase'], ['active', 'won'], true)) {
                $r['payment_status'] = CrmFinance::paymentStatus((int)$r['amount_minor'], $payments[$pid] ?? []);
            }
            $r = ProjectCrmRepository::forViewer($r, $viewer);
        }
        return $rows;
    }

    /** @param list<int> $ids @return array<int, list<array<string,mixed>>> */
    private function paymentsByProject(array $ids): array
    {
        $st = $this->pdo->prepare(
            'SELECT project_id, amount_minor, paid_date FROM crm_payments WHERE project_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) $out[(int)$r['project_id']][] = $r;
        return $out;
    }
}
