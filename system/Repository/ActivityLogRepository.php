<?php
declare(strict_types=1);
namespace App\Repository;

use App\Service\CrmEvents;

final class ActivityLogRepository
{
    public function __construct(private \PDO $pdo) {}

    /**
     * Record an activity log entry.
     *
     * Two call styles supported:
     *   - Positional (legacy): log('task.created', $userId, $projectId, $taskId, $summary, $meta = [])
     *   - Assoc (preferred):   log([
     *         'event'      => 'task.created',
     *         'actor_id'   => $userId,
     *         'project_id' => $projectId,
     *         'task_id'    => $taskId,
     *         'summary'    => '…',
     *         'meta'       => [...],
     *     ])
     *
     * The assoc form is forward-compatible if new fields are added.
     *
     * @param string|array<string,mixed> $event
     * @param array<string,mixed> $meta
     */
    public function log(
        string|array $event,
        int $actorId = 0,
        ?int $projectId = null,
        ?int $taskId = null,
        string $summary = '',
        array $meta = [],
    ): int {
        if (is_array($event)) {
            $args      = $event;
            $event     = (string)($args['event'] ?? '');
            $actorId   = (int)($args['actor_id'] ?? 0);
            $projectId = isset($args['project_id']) ? (int)$args['project_id'] : null;
            $taskId    = isset($args['task_id']) ? (int)$args['task_id'] : null;
            $summary   = (string)($args['summary'] ?? '');
            $meta      = (array)($args['meta'] ?? []);
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO activity_log (event, actor_id, project_id, task_id, summary, meta, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $event,
            $actorId,
            $projectId,
            $taskId,
            mb_substr($summary, 0, 500),
            $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Recent activity visible to the user — see visibleSql().
     *
     * @return list<array<string,mixed>>
     */
    public function recentForUser(int $userId, bool $isAdmin, int $limit = 10, int $offset = 0, bool $canUseCrm = false, bool $canViewForms = false): array
    {
        [$where, $params] = self::visibleSql($userId, $isAdmin, $canUseCrm, $canViewForms);
        $stmt = $this->pdo->prepare(
            'SELECT a.*, u.name AS actor_name,
                    p.name AS project_name,
                    t.title AS task_title
             FROM activity_log a
             LEFT JOIN users u ON u.id = a.actor_id
             LEFT JOIN projects p ON p.id = a.project_id
             LEFT JOIN tasks t ON t.id = a.task_id
             WHERE ' . $where . '
             ORDER BY a.created_at DESC, a.id DESC LIMIT ? OFFSET ?'
        );
        $stmt->execute([...$params, $limit, $offset]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Delete activity_log rows older than the given cutoff timestamp.
     * `$cutoff` must be in the same string format as `activity_log.created_at`
     * (`Y-m-d H:i:s`). Returns the number of rows pruned.
     */
    public function pruneBefore(string $cutoff): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM activity_log WHERE created_at < ?');
        $stmt->execute([$cutoff]);
        return $stmt->rowCount();
    }

    /** Same visibility rules as recentForUser(). */
    public function countForUser(int $userId, bool $isAdmin, bool $canUseCrm = false, bool $canViewForms = false): int
    {
        [$where, $params] = self::visibleSql($userId, $isAdmin, $canUseCrm, $canViewForms);
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM activity_log a WHERE ' . $where);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /**
     * WHERE + binds for the rows of activity_log `a` a user may see in the feed.
     *
     * API request rows (api.*, one per call) are an audit trail, never feed
     * items. Admins see everything else. Other users see rows of their
     * projects plus, among rows without a project (deleted projects, links,
     * forms, polls, Compass), only their own.
     *
     * form.submitted carries a preview of the answers and is filed under the
     * form's owner: only that owner sees it, and only with access to the Forms
     * Data section ($canViewForms, RolePolicy::canViewFormsData) — the same
     * rule as FormDataController::canManage. Pipeline rows are role-gated by
     * crmFilterSql(). Both flags default to the safe "no".
     *
     * @return array{0:string, 1:list<int>}
     */
    private static function visibleSql(int $userId, bool $isAdmin, bool $canUseCrm, bool $canViewForms): array
    {
        $sql = "a.event NOT LIKE 'api.%'";
        if ($isAdmin) return [$sql, []];
        $sql .= ' AND (a.project_id IN (SELECT project_id FROM project_members WHERE user_id = ?)
                       OR (a.project_id IS NULL AND a.actor_id = ?))';
        $params = [$userId, $userId];
        if ($canViewForms) {
            $sql .= " AND (a.event <> 'form.submitted' OR a.actor_id = ?)";
            $params[] = $userId;
        } else {
            $sql .= " AND a.event <> 'form.submitted'";
        }
        return [$sql . self::crmFilterSql($canUseCrm), $params];
    }

    /**
     * Non-admin pipeline filter: money events (crm.finance.*, CrmEvents) are
     * admin-only (D9); without CRM access (employees, D2) no pipeline rows at all.
     */
    private static function crmFilterSql(bool $canUseCrm): string
    {
        return $canUseCrm
            ? " AND a.event NOT LIKE '" . CrmEvents::FINANCE_PREFIX . "%'"
            : " AND a.event NOT LIKE 'crm.%' AND a.event <> 'project.stage_changed'";
    }
}
