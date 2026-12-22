<?php
declare(strict_types=1);
namespace App\Repository\Concerns;

/**
 * Dashboard reads of TaskRepository: scope counters, the 7-day trend and
 * "My tasks". Kept apart from the write paths; uses the repository's $pdo.
 */
trait TaskDashboardQueries
{
    /** Stored form of a UTC moment, comparable as a string (same as iso_now_utc()). */
    private const UTC_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    /** Task `t` is "mine": binds the user id twice (assignee, participant). */
    private const MINE_SQL = '(t.assignee_id = ? OR EXISTS (SELECT 1 FROM task_participants tp WHERE tp.task_id = t.id AND tp.user_id = ?))';

    /**
     * Returns dashboard counters for the visible scope.
     * Admin sees all projects; others see only projects they're members of.
     * Keys: open, backlog, closed, opened_week, closed_week.
     * The week starts on Monday 00:00 in the app timezone.
     *
     * @param ?\DateTimeImmutable $now current moment in the app timezone (tests)
     * @return array{open:int,backlog:int,closed:int,opened_week:int,closed_week:int}
     */
    public function dashboardCounters(int $userId, bool $isAdmin, ?\DateTimeImmutable $now = null): array {
        $now ??= new \DateTimeImmutable('now', \app_timezone());
        $weekStart = self::utc($now->modify('monday this week')->setTime(0, 0));
        $scopeJoin = '';
        $scopeWhere = '';
        $args = [];
        if (!$isAdmin) {
            $scopeJoin  = ' INNER JOIN project_members pm ON pm.project_id = t.project_id';
            $scopeWhere = ' AND pm.user_id = ?';
            $args[] = $userId;
        }
        $get = function (string $extra) use ($scopeJoin, $scopeWhere, $args) {
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM tasks t INNER JOIN task_columns c ON c.id = t.column_id" . $scopeJoin . " WHERE 1=1 " . $extra . $scopeWhere);
            $stmt->execute(array_merge([], $args));
            return (int)$stmt->fetchColumn();
        };
        $getArgs = function (string $extra, array $extraArgs) use ($scopeJoin, $scopeWhere, $args) {
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM tasks t INNER JOIN task_columns c ON c.id = t.column_id" . $scopeJoin . " WHERE 1=1 " . $extra . $scopeWhere);
            $stmt->execute(array_merge($extraArgs, $args));
            return (int)$stmt->fetchColumn();
        };
        return [
            'open'         => $get('AND c.is_done = 0 AND c.is_backlog = 0'),
            'backlog'      => $get('AND c.is_backlog = 1'),
            'closed'       => $get('AND c.is_done = 1'),
            'opened_week'  => $getArgs('AND t.created_at >= ?', [$weekStart]),
            'closed_week'  => $getArgs('AND c.is_done = 1 AND t.done_at >= ?', [$weekStart]),
        ];
    }

    /**
     * 7-day daily counts for opened/closed tasks (used by the dashboard
     * sparkline bars). Returns ['opened' => [int x 7], 'closed' => [int x 7]],
     * oldest day first. Days are calendar days of the app timezone. Scope
     * mirrors dashboardCounters().
     *
     * @return array{opened:list<int>,closed:list<int>}
     */
    public function dashboardWeekTrend(int $userId, bool $isAdmin, ?\DateTimeImmutable $now = null): array {
        $now ??= new \DateTimeImmutable('now', \app_timezone());
        // Eight day borders, 6 days ago … tomorrow, as UTC strings.
        $borders = [];
        for ($i = -6; $i <= 1; $i++) {
            $borders[] = self::utc($now->modify(($i < 0 ? $i : "+$i") . ' days')->setTime(0, 0));
        }
        return [
            'opened' => $this->countPerDay('t.created_at', '1=1', $borders, $isAdmin ? null : $userId),
            'closed' => $this->countPerDay('t.done_at', 'c.is_done = 1', $borders, $isAdmin ? null : $userId),
        ];
    }

    /**
     * Tasks whose $column falls between each pair of neighbouring $borders.
     *
     * @param list<string> $borders ascending UTC strings
     * @param ?int $memberId only projects this user is a member of; null = all
     * @return list<int> one count per interval
     */
    private function countPerDay(string $column, string $where, array $borders, ?int $memberId): array {
        $sums = [];
        $args = [];
        for ($i = 0; $i < count($borders) - 1; $i++) {
            $sums[] = "SUM(CASE WHEN $column >= ? AND $column < ? THEN 1 ELSE 0 END)";
            array_push($args, $borders[$i], $borders[$i + 1]);
        }
        $sql = 'SELECT ' . implode(', ', $sums) . '
                FROM tasks t
                INNER JOIN task_columns c ON c.id = t.column_id'
             . ($memberId === null ? '' : ' INNER JOIN project_members pm ON pm.project_id = t.project_id AND pm.user_id = ?')
             . " WHERE $where AND $column >= ?";
        if ($memberId !== null) $args[] = $memberId;
        $args[] = $borders[0];
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($args);
        return array_map('intval', $stmt->fetch(\PDO::FETCH_NUM));
    }

    private static function utc(\DateTimeImmutable $d): string {
        return $d->setTimezone(new \DateTimeZone('UTC'))->format(self::UTC_FORMAT);
    }

    /**
     * WHERE + binds for "My tasks": open tasks I am responsible for or
     * participate in, in projects that aren't archived and that I can open —
     * an assignee removed from the project keeps the assignment, not the
     * access. Admins open every project, so membership isn't asked of them.
     *
     * @return array{0:string, 1:list<int>}
     */
    private static function mineScope(int $userId, bool $isAdmin): array {
        $sql  = self::MINE_SQL . " AND c.is_done = 0 AND p.status <> 'archived'";
        $args = [$userId, $userId];
        if (!$isAdmin) {
            $sql .= ' AND EXISTS (SELECT 1 FROM project_members pm WHERE pm.project_id = t.project_id AND pm.user_id = ?)';
            $args[] = $userId;
        }
        return [$sql, $args];
    }

    /** See mineScope(). */
    public function countOpenForAssignee(int $userId, bool $isAdmin = false): int {
        [$where, $args] = self::mineScope($userId, $isAdmin);
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS c FROM tasks t
             INNER JOIN projects p ON p.id = t.project_id
             INNER JOIN task_columns c ON c.id = t.column_id
             WHERE ' . $where
        );
        $stmt->execute($args);
        return (int)$stmt->fetch()['c'];
    }

    /**
     * See mineScope().
     * @return list<array<string,mixed>>
     */
    public function listForAssignee(int $userId, int $limit = 6, bool $isAdmin = false, int $offset = 0): array {
        [$where, $args] = self::mineScope($userId, $isAdmin);
        $stmt = $this->pdo->prepare(
            'SELECT t.*, p.name AS project_name, c.name AS column_name
             FROM tasks t
             INNER JOIN projects p ON p.id = t.project_id
             INNER JOIN task_columns c ON c.id = t.column_id
             WHERE ' . $where . '
             ORDER BY t.updated_at DESC, t.id DESC LIMIT ? OFFSET ?'
        );
        $stmt->execute([...$args, $limit, $offset]);
        return $stmt->fetchAll();
    }
}
