<?php
declare(strict_types=1);
namespace App\Repository;

/**
 * Dashboard "Reminders" widget read (C6b): the viewer's own open reminders on
 * pipeline projects they may use, grouped Overdue / Today / next 7 days.
 * Scope comes from ProjectCrmRepository::scopeSql (admin: all, manager:
 * member projects, anyone else: nothing). No money. Dates are 'YYYY-MM-DD'
 * strings computed in PHP by the caller (app timezone).
 */
final class CrmDashboardReminders
{
    public const DAYS_AHEAD = 7;
    public const LIMIT = 10;

    public function __construct(private \PDO $pdo) {}

    /**
     * @return array{groups: array{overdue: list<array<string,mixed>>, today: list<array<string,mixed>>, week: list<array<string,mixed>>}, later: int, shown: int, counts: array{overdue:int, today:int, week:int}}
     *   `groups` holds $limit rows from $offset on; `counts` are the full numbers.
     */
    public function forViewer(array $viewer, string $today, int $limit = self::LIMIT, int $offset = 0): array
    {
        $out = ['groups' => ['overdue' => [], 'today' => [], 'week' => []], 'later' => 0, 'shown' => 0,
                'counts' => ['overdue' => 0, 'today' => 0, 'week' => 0]];
        [$scope, $args] = ProjectCrmRepository::scopeSql($viewer);
        if ($scope === null) return $out;
        $until = (new \DateTimeImmutable($today))->modify('+' . self::DAYS_AHEAD . ' days')->format('Y-m-d');
        $base = "FROM crm_reminders r
                 INNER JOIN project_crm pc ON pc.project_id = r.project_id
                 INNER JOIN projects p ON p.id = pc.project_id
                 LEFT JOIN crm_clients c ON c.id = pc.client_id
                 WHERE r.user_id = ? AND r.done_at IS NULL AND p.status <> 'archived'"
              . ($scope !== '' ? ' AND ' . $scope : '');
        $params = array_merge([(int)($viewer['id'] ?? 0)], $args);

        $st = $this->pdo->prepare(
            'SELECT r.id, r.project_id, r.text, r.due_date, p.name AS project_name, c.name AS client_name ' . $base
            . ' AND r.due_date <= ? ORDER BY r.due_date ASC, r.id ASC LIMIT ? OFFSET ?'
        );
        $st->execute(array_merge($params, [$until, max(0, $limit), max(0, $offset)]));
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $u = CrmProjectQuery::urgency($r, $today);
            $r['urgency'] = $u['urgency'];
            $r['days'] = $u['days'];
            $out['groups'][match ($u['urgency']) { 'overdue' => 'overdue', 'today' => 'today', default => 'week' }][] = $r;
            $out['shown']++;
        }

        $st = $this->pdo->prepare(
            'SELECT SUM(CASE WHEN r.due_date < ? THEN 1 ELSE 0 END) AS overdue,
                    SUM(CASE WHEN r.due_date = ? THEN 1 ELSE 0 END) AS today,
                    SUM(CASE WHEN r.due_date > ? THEN 1 ELSE 0 END) AS week '
            . $base . ' AND r.due_date <= ?'
        );
        $st->execute([$today, $today, $today, ...$params, $until]);
        $counts = $st->fetch(\PDO::FETCH_ASSOC) ?: [];
        foreach ($out['counts'] as $k => $_) $out['counts'][$k] = (int)($counts[$k] ?? 0);

        $st = $this->pdo->prepare('SELECT COUNT(*) ' . $base . ' AND r.due_date > ?');
        $st->execute(array_merge($params, [$until]));
        $out['later'] = (int)$st->fetchColumn();
        return $out;
    }
}
