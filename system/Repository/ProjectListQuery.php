<?php
declare(strict_types=1);
namespace App\Repository;

use App\Service\RolePolicy;

/**
 * Read side of the project list (#93): one server-side page of projects with
 * status tab, search, filters, sorting and task counts.
 *
 * Visibility is the same as everywhere: an admin sees all projects, everybody
 * else only those they are a member of. The client name and the client filter
 * belong to the pipeline (D2), so users without CRM access get no client data
 * and their client filter is ignored.
 *
 * Sort keys and filter values are whitelisted in normalize(); an unknown value
 * falls back to the default and never reaches the SQL.
 */
final class ProjectListQuery
{
    public const ALL = 'all';
    public const PER_PAGE = [25, 50, 100];
    public const DEFAULT_SORT = 'last_activity';
    /** Longest "changed within" period, days. */
    public const DAYS_MAX = 3650;

    /** sort key → direction used when none is asked for */
    public const SORTS = [
        'last_activity' => 'desc', 'name' => 'asc', 'id' => 'desc',
        'status' => 'asc', 'created' => 'desc', 'progress' => 'desc',
    ];

    /** Rows seeded past the repository have no last_activity_at. */
    private const ACTIVITY = 'COALESCE(p.last_activity_at, p.updated_at)';

    public function __construct(private \PDO $pdo) {}

    /**
     * Clean raw GET params (idempotent: a normalized array passes unchanged).
     *
     * @param array<string,mixed> $raw
     * @return array{status:string, q:string, client:int, tag:int, days:int, sort:string, dir:string, page:int, per_page:int}
     */
    public static function normalize(array $viewer, array $raw): array
    {
        $str = fn(string $k): string => is_scalar($raw[$k] ?? null) ? trim((string)$raw[$k]) : '';
        $status = $str('status');
        $sort   = $str('sort');
        $known  = isset(self::SORTS[$sort]);
        if (!$known) $sort = self::DEFAULT_SORT;
        $dir = strtolower($str('dir'));
        $perPage = (int)$str('per_page');
        return [
            'status'   => $status === self::ALL || in_array($status, \project_status_codes(), true) ? $status : 'active',
            'q'        => mb_substr($str('q'), 0, 100),
            'client'   => RolePolicy::canUseCrm($viewer) ? max(0, (int)$str('client')) : 0,
            'tag'      => max(0, (int)$str('tag')),
            'days'     => min(self::DAYS_MAX, max(0, (int)$str('days'))),
            'sort'     => $sort,
            'dir'      => $known && in_array($dir, ['asc', 'desc'], true) ? $dir : self::SORTS[$sort],
            'page'     => max(1, (int)$str('page')),
            'per_page' => in_array($perPage, self::PER_PAGE, true) ? $perPage : self::PER_PAGE[0],
        ];
    }

    /**
     * One page. `page` in the answer is clamped to the last existing one, so
     * a stale link never shows an empty list while there are projects.
     *
     * @param array<string,mixed> $filters raw or normalized
     * @return array{rows:list<array<string,mixed>>, total:int, page:int, pages:int, per_page:int, filters:array<string,mixed>}
     */
    public function page(array $viewer, array $filters): array
    {
        $f = self::normalize($viewer, $filters);
        [$where, $args] = $this->scope($viewer, $f);

        $st = $this->pdo->prepare("SELECT COUNT(*) FROM projects p WHERE $where");
        $st->execute($args);
        $total = (int)$st->fetchColumn();
        $pages = max(1, (int)ceil($total / $f['per_page']));
        $f['page'] = min($f['page'], $pages);

        $crm = RolePolicy::canUseCrm($viewer);
        // All task counts come from one aggregate, not a query per row.
        $joins = " LEFT JOIN (SELECT t.project_id, COUNT(*) AS total,
                                SUM(CASE WHEN c.is_done = 1 THEN 1 ELSE 0 END) AS done
                         FROM tasks t INNER JOIN task_columns c ON c.id = t.column_id
                         GROUP BY t.project_id) tc ON tc.project_id = p.id"
            . ($crm ? ' LEFT JOIN project_crm pc ON pc.project_id = p.id LEFT JOIN crm_clients cl ON cl.id = pc.client_id' : '');
        $st = $this->pdo->prepare(
            'SELECT p.id, p.name, p.slug, p.description, p.color, p.status, p.status_changed_at, p.pinned_at,
                    p.created_by, p.created_at, p.updated_at, ' . self::ACTIVITY . ' AS last_activity_at,
                    COALESCE(tc.total, 0) AS tasks_total, COALESCE(tc.done, 0) AS tasks_done'
            . ($crm ? ', cl.id AS client_id, cl.name AS client_name' : '')
            . " FROM projects p$joins WHERE $where"
            . $this->orderBy($f['sort'], $f['dir'])
            . ' LIMIT ' . $f['per_page'] . ' OFFSET ' . (($f['page'] - 1) * $f['per_page'])
        );
        $st->execute($args);
        return [
            'rows'     => array_map([self::class, 'row'], $st->fetchAll(\PDO::FETCH_ASSOC)),
            'total'    => $total,
            'page'     => $f['page'],
            'pages'    => $pages,
            'per_page' => $f['per_page'],
            'filters'  => $f,
        ];
    }

    /**
     * Tab counters under the same search and filters (the status tab itself
     * aside): every known status plus `all`.
     *
     * @param array<string,mixed> $filters raw or normalized
     * @return array<string,int>
     */
    public function statusCounts(array $viewer, array $filters): array
    {
        $f = ['status' => self::ALL] + self::normalize($viewer, $filters);
        [$where, $args] = $this->scope($viewer, $f);
        $st = $this->pdo->prepare("SELECT p.status, COUNT(*) AS n FROM projects p WHERE $where GROUP BY p.status");
        $st->execute($args);
        $out = array_fill_keys(\project_status_codes(), 0) + [self::ALL => 0];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            if (isset($out[$r['status']])) $out[$r['status']] = (int)$r['n'];
            $out[self::ALL] += (int)$r['n'];
        }
        return $out;
    }

    // ── internals ────────────────────────────────────────────────────────

    /** @return array{0:string, 1:list<mixed>} conditions on `projects p` and their arguments */
    private function scope(array $viewer, array $f): array
    {
        $where = ['1 = 1'];
        $args  = [];
        if (!RolePolicy::isAdmin($viewer)) {
            $where[] = 'EXISTS (SELECT 1 FROM project_members pm WHERE pm.project_id = p.id AND pm.user_id = ?)';
            $args[]  = (int)($viewer['id'] ?? 0);
        }
        if ($f['status'] !== self::ALL) { $where[] = 'p.status = ?'; $args[] = $f['status']; }
        if ($f['q'] !== '') {
            // '!' as the escape character: a backslash would need different
            // quoting on SQLite and MySQL (same as CrmProjectListQuery).
            $lower = $this->lowerFn();
            $like  = fn(string $s): string => '%' . strtr(mb_strtolower($s, 'UTF-8'), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $where[] = "($lower(p.name) LIKE ? ESCAPE '!' OR $lower(p.description) LIKE ? ESCAPE '!')";
            // The description is stored as HTML: "R&D" is "R&amp;D" there.
            array_push($args, $like($f['q']), $like(htmlspecialchars($f['q'], ENT_NOQUOTES, 'UTF-8')));
        }
        if ($f['client'] > 0) {
            $where[] = 'EXISTS (SELECT 1 FROM project_crm fc WHERE fc.project_id = p.id AND fc.client_id = ?)';
            $args[]  = $f['client'];
        }
        if ($f['tag'] > 0) {
            $where[] = 'EXISTS (SELECT 1 FROM project_tag_map m WHERE m.project_id = p.id AND m.tag_id = ?)';
            $args[]  = $f['tag'];
        }
        if ($f['days'] > 0) {
            $where[] = self::ACTIVITY . ' >= ?';
            $args[]  = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                ->modify('-' . $f['days'] . ' days')->format('Y-m-d\TH:i:s.u\Z');
        }
        return [implode(' AND ', $where), $args];
    }

    /** Pinned projects first; the chosen sort applies inside both groups. */
    private function orderBy(string $sort, string $dir): string
    {
        $d = $dir === 'asc' ? 'ASC' : 'DESC';
        $expr = match ($sort) {
            'name'     => $this->lowerFn() . '(p.name)',
            'id'       => 'p.id',
            'status'   => $this->statusRank(),
            'created'  => 'p.created_at',
            // Share of done tasks; a project without tasks ranks below 0 %.
            'progress' => 'CASE WHEN COALESCE(tc.total, 0) = 0 THEN -1 ELSE tc.done * 1.0 / tc.total END',
            default    => self::ACTIVITY,
        };
        return " ORDER BY (p.pinned_at IS NULL) ASC, $expr $d, p.id DESC";
    }

    /** Tab order rather than alphabetical. Codes are constants, not input. */
    private function statusRank(): string
    {
        $sql = 'CASE p.status';
        foreach (\project_status_codes() as $i => $code) $sql .= " WHEN '$code' THEN $i";
        return $sql . ' ELSE 99 END';
    }

    /** SQLite's LOWER() folds only ASCII; mb_lower() is registered by SqliteDriver. */
    private function lowerFn(): string
    {
        return \App\Database\Connection::driverFor($this->pdo)?->name() === 'sqlite' ? 'mb_lower' : 'LOWER';
    }

    /** @param array<string,mixed> $r */
    private static function row(array $r): array
    {
        $r['id']          = (int)$r['id'];
        $r['created_by']  = (int)$r['created_by'];
        $r['pinned']      = $r['pinned_at'] !== null && $r['pinned_at'] !== '';
        $r['tasks_total'] = (int)$r['tasks_total'];
        $r['tasks_done']  = (int)$r['tasks_done'];
        // Rounded down, so 100 % means that nothing is left.
        $r['progress']    = $r['tasks_total'] > 0 ? intdiv($r['tasks_done'] * 100, $r['tasks_total']) : null;
        if (array_key_exists('client_id', $r)) $r['client_id'] = $r['client_id'] !== null ? (int)$r['client_id'] : null;
        return $r;
    }
}
