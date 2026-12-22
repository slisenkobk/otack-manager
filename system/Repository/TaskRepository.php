<?php
declare(strict_types=1);
namespace App\Repository;

use App\Database\TextSearch;

final class TaskRepository {
    use Concerns\TaskDashboardQueries;

    /**
     * SET fragment that keeps `done_at` in step with the task's column: set on
     * entering a done column, kept while moving inside done columns, cleared on
     * leaving. Binds the timestamp to use on entry. Append a WHERE on `tasks`.
     */
    public const DONE_AT_SQL = 'UPDATE tasks SET done_at = CASE
        WHEN (SELECT c.is_done FROM task_columns c WHERE c.id = tasks.column_id) = 1
        THEN COALESCE(done_at, ?) ELSE NULL END';

    /** Longest title the column takes (VARCHAR(255) on MySQL); callers answer 422 above it. */
    public const TITLE_MAX = 255;

    private ProjectActivity $activity;

    public function __construct(private \PDO $pdo) { $this->activity = new ProjectActivity($pdo); }

    private function syncDoneAt(int $id): void {
        $this->pdo->prepare(self::DONE_AT_SQL . ' WHERE id = ?')->execute([iso_now_utc(), $id]);
    }

    public static function computePosition(?float $prev, ?float $next): float {
        if ($prev === null && $next === null) return 1024.0;
        if ($prev === null) return $next - 1024.0;
        if ($next === null) return $prev + 1024.0;
        return ($prev + $next) / 2.0;
    }

    public function create(
        int $projectId, int $columnId, string $title, int $createdBy,
        ?string $description = null, ?int $assigneeId = null, ?string $dueDate = null
    ): int {
        $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(position), 0) AS m FROM tasks WHERE column_id = ?');
        $stmt->execute([$columnId]);
        $maxPos = (float)$stmt->fetch()['m'];
        $position = $maxPos + 1024.0;
        $now = iso_now_utc();
        $ins = $this->pdo->prepare(
            'INSERT INTO tasks (project_id, column_id, title, description, position, assignee_id, due_date, created_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([$projectId, $columnId, $title, $description, $position, $assigneeId, $dueDate, $createdBy, $now, $now]);
        $id = (int)$this->pdo->lastInsertId(); // before the touch: an UPDATE resets it on MySQL
        $this->activity->touchProject($projectId);
        $this->syncDoneAt($id);
        return $id;
    }

    /** @return list<array<string,mixed>> */
    public function listForColumnPaged(int $columnId, int $limit, int $offset): array {
        $stmt = $this->pdo->prepare(
            'SELECT t.*, u.name AS assignee_name, u.avatar AS assignee_avatar
             FROM tasks t
             LEFT JOIN users u ON u.id = t.assignee_id
             WHERE t.column_id = ?
             ORDER BY t.position ASC, t.id ASC
             LIMIT ? OFFSET ?'
        );
        $stmt->execute([$columnId, $limit, $offset]);
        return $stmt->fetchAll();
    }

    /**
     * Returns ['open' => int, 'total' => int] grouped by project_id for the given ids.
     * Open = tasks in columns where is_done = 0 AND is_backlog = 0.
     *
     * @param list<int> $projectIds
     * @return array<int, array{open:int,total:int}>
     */
    public function countByProject(array $projectIds): array {
        if (!$projectIds) return [];
        $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT t.project_id,
                    SUM(CASE WHEN c.is_done = 0 AND c.is_backlog = 0 THEN 1 ELSE 0 END) AS open_count,
                    COUNT(*) AS total_count
             FROM tasks t
             INNER JOIN task_columns c ON c.id = t.column_id
             WHERE t.project_id IN ($placeholders)
             GROUP BY t.project_id"
        );
        $stmt->execute($projectIds);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['project_id']] = ['open' => (int)$r['open_count'], 'total' => (int)$r['total_count']];
        }
        return $out;
    }

    /**
     * Per-tab counts for a single project.
     *
     * @return array{board_open:int,backlog:int,done:int}
     */
    public function countsForProject(int $projectId): array {
        $stmt = $this->pdo->prepare(
            "SELECT
                SUM(CASE WHEN c.is_done = 0 AND c.is_backlog = 0 THEN 1 ELSE 0 END) AS board_open,
                SUM(CASE WHEN c.is_backlog = 1 THEN 1 ELSE 0 END)                  AS backlog,
                SUM(CASE WHEN c.is_done = 1 THEN 1 ELSE 0 END)                     AS done
             FROM tasks t
             INNER JOIN task_columns c ON c.id = t.column_id
             WHERE t.project_id = ?"
        );
        $stmt->execute([$projectId]);
        $r = $stmt->fetch() ?: [];
        return [
            'board_open' => (int)($r['board_open'] ?? 0),
            'backlog'    => (int)($r['backlog'] ?? 0),
            'done'       => (int)($r['done'] ?? 0),
        ];
    }

    public function countForColumn(int $columnId): int {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) AS c FROM tasks WHERE column_id = ?');
        $stmt->execute([$columnId]);
        return (int)$stmt->fetch()['c'];
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM tasks WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Cursor-paginated tasks assigned to one user, optionally constrained to
     * a set of visible project ids. $projectIds === null means "no visibility
     * constraint" (admin); an empty array means "sees nothing" and short-
     * circuits, because `IN ()` is a syntax error in both drivers.
     *
     * @param  list<int>|null $projectIds
     * @return list<array<string,mixed>>
     */
    public function listAssignedAfterId(
        int $assigneeId,
        ?array $projectIds,
        int $after,
        int $limit,
        ?string $updatedAfter = null,
        ?string $agentState = null
    ): array {
        if ($projectIds !== null && $projectIds === []) return [];

        $sql  = 'SELECT * FROM tasks WHERE assignee_id = ? AND id > ?';
        $vals = [$assigneeId, $after];

        if ($projectIds !== null) {
            $sql .= ' AND project_id IN (' . implode(',', array_fill(0, count($projectIds), '?')) . ')';
            foreach ($projectIds as $pid) $vals[] = (int)$pid;
        }
        if ($updatedAfter !== null && $updatedAfter !== '') {
            // Inclusive on purpose — see normaliseUpdatedAfterBound().
            $sql .= ' AND updated_at >= ?';
            $vals[] = self::normaliseUpdatedAfterBound($updatedAfter);
        }
        if ($agentState !== null && $agentState !== '') {
            $sql .= ' AND agent_state = ?';
            $vals[] = $agentState;
        }
        $sql .= ' ORDER BY id ASC LIMIT ?';
        $vals[] = $limit;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($vals);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Normalise an `updated_after` bound so a second-precision cursor covers
     * the whole second it names.
     *
     * `updated_at` is written by iso_now_utc() with microseconds
     * (`2026-08-27T10:00:00.900000Z`), but the API only ever *emits* second
     * precision via BaseHandler::isoTime() (`2026-08-27T10:00:00Z`). A client
     * that echoes an `updated_at` it received back as its cursor therefore
     * sends a shorter string, and the comparison here is lexical on both
     * SQLite and MySQL: at offset 19 the stored row has `.` (0x2E) and the
     * cursor has `Z` (0x5A), so `'...00.900000Z' > '...00Z'` is FALSE. With a
     * strict `>` every row updated inside the cursor's own second is dropped —
     * and dropped permanently, because the cursor only ever moves forward.
     *
     * Padding a fraction-less bound to `.000000` puts it at the *start* of the
     * second, and `>=` then returns every row in it. The trade is that the
     * exact boundary row the client already saw comes back once more: the
     * endpoint is at-least-once at the second boundary, which is the correct
     * failure direction against silent, permanent loss. Clients should treat
     * the feed as idempotent (documented in docs/API.md §5.4 `GET /tasks`).
     *
     * A value the pattern does not recognise (offsets, garbage) is passed
     * through untouched, preserving the previous behaviour.
     */
    private static function normaliseUpdatedAfterBound(string $updatedAfter): string
    {
        $v = trim($updatedAfter);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(Z?)$/', $v, $m)) {
            return $m[1] . 'T' . $m[2] . '.000000' . $m[3];
        }
        return $v;
    }

    /**
     * Cursor-paginated, filterable task list for the external API.
     *
     * Filters (all optional):
     *   - column_id   (int)    exact match
     *   - assignee_id (int)    exact match
     *   - tag_id      (int)    inner join on task_tag_map
     *   - status      (string) 'open' | 'done' | 'backlog' (joins task_columns)
     *   - priority    (string) one of TaskRepository priority enum
     *   - search      (string) case-insensitive LIKE on title
     *
     * Returns the requested page of tasks ordered by id ASC, where the page
     * is "all tasks in this project with id > $afterId". Cap the limit before
     * calling — this method trusts the value.
     *
     * @param array<string,mixed> $filters
     * @return list<array<string,mixed>>
     */
    public function listForProjectAfterId(int $projectId, array $filters, int $afterId, int $limit): array {
        $sql = "SELECT t.* FROM tasks t";
        $where = ['t.project_id = ?', 't.id > ?'];
        $args  = [$projectId, $afterId];

        if (isset($filters['tag_id']) && (int)$filters['tag_id'] > 0) {
            $sql .= ' INNER JOIN task_tag_map ttm ON ttm.task_id = t.id';
            $where[] = 'ttm.tag_id = ?';
            $args[] = (int)$filters['tag_id'];
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            $sql .= ' INNER JOIN task_columns tc ON tc.id = t.column_id';
            $st = (string)$filters['status'];
            if ($st === 'done') {
                $where[] = 'tc.is_done = 1';
            } elseif ($st === 'backlog') {
                $where[] = 'tc.is_backlog = 1';
            } elseif ($st === 'open') {
                $where[] = 'tc.is_done = 0 AND tc.is_backlog = 0';
            }
        }
        if (isset($filters['column_id']) && (int)$filters['column_id'] > 0) {
            $where[] = 't.column_id = ?';
            $args[] = (int)$filters['column_id'];
        }
        if (isset($filters['assignee_id']) && (int)$filters['assignee_id'] > 0) {
            $where[] = 't.assignee_id = ?';
            $args[] = (int)$filters['assignee_id'];
        }
        if (isset($filters['priority']) && $filters['priority'] !== '') {
            $where[] = 't.priority = ?';
            $args[] = (string)$filters['priority'];
        }
        if (isset($filters['agent_state']) && $filters['agent_state'] !== '') {
            $where[] = 't.agent_state = ?';
            $args[] = (string)$filters['agent_state'];
        }
        if (isset($filters['search']) && $filters['search'] !== '') {
            $where[] = TextSearch::anyLike($this->pdo, ['t.title']);
            $args[] = TextSearch::needle((string)$filters['search']);
        }

        $sql .= ' WHERE ' . implode(' AND ', $where);
        $sql .= ' ORDER BY t.id ASC LIMIT ?';
        $args[] = $limit;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<int, list<array<string,mixed>>> */
    public function listForProject(int $projectId): array {
        $stmt = $this->pdo->prepare(
            'SELECT t.*, u.name AS assignee_name, u.avatar AS assignee_avatar
             FROM tasks t
             LEFT JOIN users u ON u.id = t.assignee_id
             WHERE t.project_id = ?
             ORDER BY t.column_id ASC, t.position ASC'
        );
        $stmt->execute([$projectId]);
        $rows = $stmt->fetchAll();
        $byCol = [];
        foreach ($rows as $r) {
            $byCol[(int)$r['column_id']][] = $r;
        }
        return $byCol;
    }

    /** @return array<int,int> column id => number of tasks; empty columns are absent */
    public function countByColumn(int $projectId): array {
        $stmt = $this->pdo->prepare('SELECT column_id, COUNT(*) AS c FROM tasks WHERE project_id = ? GROUP BY column_id');
        $stmt->execute([$projectId]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) $out[(int)$r['column_id']] = (int)$r['c'];
        return $out;
    }

    /**
     * Counts of comments + attachments + links for the given tasks.
     *
     * @param list<int> $taskIds
     * @return array<int, array{comments: int, attachments: int, links: int}>
     */
    public function countMetaForTasks(array $taskIds): array {
        if (!$taskIds) return [];
        $placeholders = implode(',', array_fill(0, count($taskIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT t.id,
                    (SELECT COUNT(*) FROM comments WHERE entity_type='task' AND entity_id = t.id) AS comments,
                    (SELECT COUNT(*) FROM attachments WHERE entity_type='task' AND entity_id = t.id) AS attachments,
                    (SELECT COUNT(*) FROM task_links WHERE task_id = t.id OR linked_task_id = t.id) AS links
             FROM tasks t WHERE t.id IN ($placeholders)"
        );
        $stmt->execute(array_values($taskIds));
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[(int)$r['id']] = [
                'comments' => (int)$r['comments'],
                'attachments' => (int)$r['attachments'],
                'links' => (int)$r['links'],
            ];
        }
        return $out;
    }

    public function update(int $id, array $fields): void {
        $allowed = ['title', 'description', 'column_id', 'position', 'assignee_id', 'due_date', 'priority', 'sub_status', 'agent_state', 'agent_state_at'];
        $set = []; $vals = [];
        foreach ($fields as $k => $v) {
            if (!in_array($k, $allowed, true)) continue;
            $set[] = "$k = ?"; $vals[] = $v;
        }
        if (!$set) return;
        $set[] = 'updated_at = ?';
        $vals[] = iso_now_utc();
        $vals[] = $id;
        $this->pdo->prepare('UPDATE tasks SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals);
        $this->activity->touchTask($id);
        if (array_key_exists('column_id', $fields)) $this->syncDoneAt($id);
    }

    public function move(int $id, int $newColumnId, float $newPosition, ?string $subStatus = null, bool $clearSubStatus = false): void {
        $now = iso_now_utc();
        if ($subStatus !== null) {
            $this->pdo->prepare('UPDATE tasks SET column_id = ?, position = ?, sub_status = ?, updated_at = ? WHERE id = ?')
                ->execute([$newColumnId, $newPosition, $subStatus, $now, $id]);
        } elseif ($clearSubStatus) {
            $this->pdo->prepare('UPDATE tasks SET column_id = ?, position = ?, sub_status = NULL, updated_at = ? WHERE id = ?')
                ->execute([$newColumnId, $newPosition, $now, $id]);
        } else {
            $this->pdo->prepare('UPDATE tasks SET column_id = ?, position = ?, updated_at = ? WHERE id = ?')
                ->execute([$newColumnId, $newPosition, $now, $id]);
        }
        $this->activity->touchTask($id);
        $this->syncDoneAt($id);
    }

    public function delete(int $id): void {
        $this->activity->touchTask($id);
        $this->pdo->prepare('DELETE FROM tasks WHERE id = ?')->execute([$id]);
    }
}
