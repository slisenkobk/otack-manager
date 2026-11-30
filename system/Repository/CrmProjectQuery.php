<?php
declare(strict_types=1);
namespace App\Repository;

use App\Service\CrmFinance;
use App\Service\RolePolicy;

/**
 * Read side of the pipeline board (A12): columns with counts and per-currency
 * sums, paged cards, and the "add existing project" candidates. Every query
 * is scoped with ProjectCrmRepository::scopeSql (admin: all, manager: member
 * projects only). Money (D9) is computed and returned for admins only — for
 * anyone else the keys are absent, not hidden. Lost/on-hold columns are
 * counted but never summed (D7).
 */
final class CrmProjectQuery
{
    public const PAGE = 30;
    private const PARKED = ['lost', 'on_hold'];

    public function __construct(private \PDO $pdo) {}

    /**
     * @return list<array{stage:array<string,mixed>, total:int, sums?:array<string,int>, cards:list<array<string,mixed>>, has_more:bool}>
     */
    public function board(array $viewer, int $perColumn = self::PAGE): array
    {
        $summary = $this->summaries($viewer);
        $out = [];
        foreach ((new CrmStageRepository($this->pdo))->listAll() as $stage) {
            $sid = (int)$stage['id'];
            $col = ['stage' => $stage, 'total' => $summary[$sid]['total'] ?? 0];
            if (RolePolicy::canSeeCrmFinance($viewer)) $col['sums'] = $summary[$sid]['sums'] ?? [];
            $col['cards'] = $col['total'] > 0 ? $this->cards($viewer, $sid, 0, $perColumn) : [];
            $col['has_more'] = $col['total'] > count($col['cards']);
            $out[] = $col;
        }
        return $out;
    }

    /**
     * Count (and, for admins, per-currency sums) of one column after a move.
     *
     * @return array{stage_id:int, total:int, sums?:array<string,int>}
     */
    public function columnSummary(array $viewer, int $stageId): array
    {
        $s = $this->summaries($viewer, $stageId)[$stageId] ?? ['total' => 0, 'sums' => []];
        $out = ['stage_id' => $stageId, 'total' => $s['total']];
        if (RolePolicy::canSeeCrmFinance($viewer)) $out['sums'] = $s['sums'];
        return $out;
    }

    /**
     * One page of a column's cards in board order.
     *
     * @return list<array<string,mixed>>
     */
    public function cards(array $viewer, int $stageId, int $offset = 0, int $limit = self::PAGE): array
    {
        [$scope, $args] = ProjectCrmRepository::scopeSql($viewer);
        if ($scope === null) return [];
        $where = ['pc.stage_id = ?', "p.status <> 'archived'"];
        $params = [$stageId];
        if ($scope !== '') { $where[] = $scope; $params = array_merge($params, $args); }
        $rows = $this->fetchCards(implode(' AND ', $where), $params, ' ORDER BY pc.stage_position ASC, pc.project_id ASC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset));
        return $this->decorate($rows, $viewer);
    }

    /** @return array<string,mixed>|null a single card the viewer may see */
    public function card(array $viewer, int $projectId): ?array
    {
        [$scope, $args] = ProjectCrmRepository::scopeSql($viewer);
        if ($scope === null) return null;
        $where = 'pc.project_id = ?' . ($scope !== '' ? ' AND ' . $scope : '');
        $rows = $this->decorate($this->fetchCards($where, array_merge([$projectId], $args), ''), $viewer);
        return $rows[0] ?? null;
    }

    /**
     * Non-client, non-archived projects the viewer may put into the pipeline:
     * admin — any, manager — those they are a member of; others — none.
     *
     * @return list<array{id:int, name:string}>
     */
    public function enrollCandidates(array $viewer, string $q = '', int $limit = 50): array
    {
        if (!RolePolicy::canUseCrm($viewer)) return [];
        $where = ["p.status <> 'archived'", 'p.id NOT IN (SELECT project_id FROM project_crm)'];
        $params = [];
        if (!RolePolicy::isAdmin($viewer)) {
            $where[] = 'p.id IN (SELECT project_id FROM project_members WHERE user_id = ?)';
            $params[] = (int)($viewer['id'] ?? 0);
        }
        $q = trim($q);
        if ($q !== '') {
            $lower = \App\Database\Connection::driverFor($this->pdo)?->name() === 'sqlite' ? 'mb_lower' : 'LOWER';
            $where[] = "$lower(p.name) LIKE ?";
            $params[] = '%' . mb_strtolower($q, 'UTF-8') . '%';
        }
        $st = $this->pdo->prepare(
            'SELECT p.id, p.name FROM projects p WHERE ' . implode(' AND ', $where)
            . ' ORDER BY p.name ASC, p.id ASC LIMIT ' . max(1, $limit)
        );
        $st->execute($params);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name']], $st->fetchAll(\PDO::FETCH_ASSOC));
    }

    // ── internals ────────────────────────────────────────────────────────

    /** @return array<int, array{total:int, sums:array<string,int>}> */
    private function summaries(array $viewer, ?int $onlyStage = null): array
    {
        [$scope, $args] = ProjectCrmRepository::scopeSql($viewer);
        if ($scope === null) return [];
        $where = ["p.status <> 'archived'"];
        $params = [];
        if ($scope !== '') { $where[] = $scope; $params = $args; }
        if ($onlyStage !== null) { $where[] = 'pc.stage_id = ?'; $params[] = $onlyStage; }
        $st = $this->pdo->prepare(
            'SELECT pc.stage_id, pc.currency, s.phase, COUNT(*) AS n, COALESCE(SUM(pc.amount_minor), 0) AS total
             FROM project_crm pc
             INNER JOIN projects p ON p.id = pc.project_id
             INNER JOIN crm_stages s ON s.id = pc.stage_id
             WHERE ' . implode(' AND ', $where) . '
             GROUP BY pc.stage_id, pc.currency, s.phase'
        );
        $st->execute($params);
        $money = RolePolicy::canSeeCrmFinance($viewer);
        $out = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $sid = (int)$r['stage_id'];
            $out[$sid] ??= ['total' => 0, 'sums' => []];
            $out[$sid]['total'] += (int)$r['n'];
            if ($money && !in_array((string)$r['phase'], self::PARKED, true) && (int)$r['total'] !== 0) {
                $out[$sid]['sums'][(string)$r['currency']] = ($out[$sid]['sums'][(string)$r['currency']] ?? 0) + (int)$r['total'];
            }
        }
        foreach ($out as &$o) ksort($o['sums']);
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function fetchCards(string $where, array $params, string $tail): array
    {
        $st = $this->pdo->prepare(
            'SELECT pc.project_id, pc.stage_id, pc.stage_position, pc.amount_minor, pc.currency, pc.deadline, pc.owner_id,
                    p.name AS project_name, s.phase AS phase,
                    c.name AS client_name, ty.name AS type_name, u.name AS owner_name, u.avatar AS owner_avatar
             FROM project_crm pc
             INNER JOIN projects p ON p.id = pc.project_id
             INNER JOIN crm_stages s ON s.id = pc.stage_id
             LEFT JOIN crm_clients c ON c.id = pc.client_id
             LEFT JOIN crm_project_types ty ON ty.id = pc.type_id
             LEFT JOIN users u ON u.id = pc.owner_id
             WHERE ' . $where . $tail
        );
        $st->execute($params);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Add the next action (A3) to every card and, for admins, the payment
     * state (A4); strip money for everyone else.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function decorate(array $rows, array $viewer): array
    {
        if (!$rows) return [];
        $ids = array_map(fn($r) => (int)$r['project_id'], $rows);
        $next = (new CrmReminderRepository($this->pdo))->nextOpenForProjects($ids);
        $money = RolePolicy::canSeeCrmFinance($viewer);
        $payments = $money ? $this->paymentsByProject($ids) : [];
        $today = CrmFinance::today();
        foreach ($rows as &$r) {
            $pid = (int)$r['project_id'];
            $r['next_action'] = isset($next[$pid]) ? self::urgency($next[$pid], $today) : null;
            if ($money && (int)$r['amount_minor'] > 0 && in_array((string)$r['phase'], ['active', 'won'], true)) {
                $r['payment_status'] = CrmFinance::paymentStatus((int)$r['amount_minor'], $payments[$pid] ?? []);
            }
            $r = ProjectCrmRepository::forViewer($r, $viewer);
        }
        return $rows;
    }

    /**
     * @param array<string,mixed> $reminder
     * @return array{text:string, due_date:string, urgency:'overdue'|'today'|'upcoming', days:int}
     */
    public static function urgency(array $reminder, string $today): array
    {
        $due = (string)$reminder['due_date'];
        $days = (int)((new \DateTimeImmutable($today))->diff(new \DateTimeImmutable($due))->format('%r%a'));
        return [
            'text' => (string)$reminder['text'], 'due_date' => $due,
            'urgency' => $due < $today ? 'overdue' : ($due === $today ? 'today' : 'upcoming'),
            'days' => abs($days),
        ];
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
