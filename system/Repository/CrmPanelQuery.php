<?php
declare(strict_types=1);
namespace App\Repository;

use App\Service\CrmEvents;

/**
 * Reads behind the pipeline side panel (C5) that no other repository has:
 * the project's tasks with their column state, its CRM activity rows and the
 * people choices for "responsible" and reminder assignees. Callers gate on
 * CRM access first (A12); money events are left out unless asked for (D9).
 */
final class CrmPanelQuery
{
    public function __construct(private \PDO $pdo) {}

    /**
     * Open tasks first (not done, not backlog), then backlog, then done.
     *
     * @return list<array<string,mixed>> id, title, column_name, state (open|backlog|done), assignee_name
     */
    public function tasks(int $projectId, int $limit = 100): array
    {
        $st = $this->pdo->prepare(
            'SELECT t.id, t.title, c.name AS column_name, c.is_done, c.is_backlog, u.name AS assignee_name
             FROM tasks t
             INNER JOIN task_columns c ON c.id = t.column_id
             LEFT JOIN users u ON u.id = t.assignee_id
             WHERE t.project_id = ?
             ORDER BY CASE WHEN c.is_done = 1 THEN 2 WHEN c.is_backlog = 1 THEN 1 ELSE 0 END ASC,
                      c.position ASC, t.position ASC, t.id ASC
             LIMIT ?'
        );
        $st->execute([$projectId, $limit]);
        $out = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $r['state'] = (int)$r['is_done'] === 1 ? 'done' : ((int)$r['is_backlog'] === 1 ? 'backlog' : 'open');
            $out[] = $r;
        }
        return $out;
    }

    /** @return array{open:int,all:int} counted in full, however many tasks() lists */
    public function taskCounts(int $projectId): array
    {
        $st = $this->pdo->prepare(
            'SELECT COUNT(*) AS n, SUM(CASE WHEN c.is_done = 0 AND c.is_backlog = 0 THEN 1 ELSE 0 END) AS open_n
             FROM tasks t INNER JOIN task_columns c ON c.id = t.column_id WHERE t.project_id = ?'
        );
        $st->execute([$projectId]);
        $r = $st->fetch(\PDO::FETCH_ASSOC);
        return ['open' => (int)$r['open_n'], 'all' => (int)$r['n']];
    }

    /**
     * CRM activity rows of one project, newest first. Stage moves are not
     * here (crm_stage_history is their single source).
     *
     * @return list<array<string,mixed>> event, summary, meta (array), actor_name, created_at
     */
    public function activity(int $projectId, bool $withFinance, int $limit = 50): array
    {
        $st = $this->pdo->prepare(
            "SELECT a.*, u.name AS actor_name FROM activity_log a
             LEFT JOIN users u ON u.id = a.actor_id
             WHERE a.project_id = ? AND a.event LIKE 'crm.%'"
            . ($withFinance ? '' : " AND a.event NOT LIKE '" . CrmEvents::FINANCE_PREFIX . "%'")
            . ' ORDER BY a.created_at DESC, a.id DESC LIMIT ?'
        );
        $st->execute([$projectId, $limit]);
        $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$r) $r['meta'] = $r['meta'] ? (json_decode((string)$r['meta'], true) ?: []) : [];
        return $rows;
    }

    /** Valid "responsible" choices (ProjectCrmRepository::canOwn): approved admins and project members. @return list<array{id:int,name:string}> */
    public function owners(int $projectId): array
    {
        return $this->people("u.role = 'admin' OR u.id IN (SELECT user_id FROM project_members WHERE project_id = ?)", [$projectId]);
    }

    /** Valid reminder recipients (CrmReminderRepository): approved admins and manager members. @return list<array{id:int,name:string}> */
    public function assignees(int $projectId): array
    {
        return $this->people(
            "u.role = 'admin' OR (u.role = 'manager' AND u.id IN (SELECT user_id FROM project_members WHERE project_id = ?))",
            [$projectId]
        );
    }

    /** @return list<array{id:int,name:string}> */
    private function people(string $where, array $args): array
    {
        $st = $this->pdo->prepare("SELECT u.id, u.name FROM users u WHERE u.status = 'approved' AND ($where) ORDER BY u.name ASC, u.id ASC");
        $st->execute($args);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name']], $st->fetchAll(\PDO::FETCH_ASSOC));
    }
}
