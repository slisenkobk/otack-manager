<?php
declare(strict_types=1);
namespace App\Repository;

use App\Service\CrmFieldError;
use App\Service\CrmRuleViolation;

/**
 * Reminders on client projects (crm_reminders). The earliest open reminder
 * of a project is its "next action" on the card (A3). No money here, so
 * managers who may see the project may work with its reminders.
 *
 * CRM access is part of the data rules: a reminder is created only by an
 * admin or a manager who is a member of the (client) project, for a
 * recipient of the same kind; the Dashboard list re-checks it at read time,
 * so a user removed from the project or demoted to employee stops seeing it.
 * Dates are 'YYYY-MM-DD' strings compared as strings — no SQL date maths.
 */
final class CrmReminderRepository
{
    public function __construct(private \PDO $pdo) {}

    /** @return list<array<string,mixed>> open first (by due date), then done */
    public function listForProject(int $projectId): array
    {
        $st = $this->pdo->prepare(
            'SELECT r.*, u.name AS user_name FROM crm_reminders r
             LEFT JOIN users u ON u.id = r.user_id
             WHERE r.project_id = ?
             ORDER BY CASE WHEN r.done_at IS NULL THEN 0 ELSE 1 END, r.due_date ASC, r.id ASC'
        );
        $st->execute([$projectId]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM crm_reminders WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Next action per project: the earliest open reminder (ties → lowest id).
     *
     * @param list<int> $projectIds
     * @return array<int, array<string,mixed>> project_id → reminder row
     */
    public function nextOpenForProjects(array $projectIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $projectIds)));
        if (!$ids) return [];
        $st = $this->pdo->prepare(
            'SELECT * FROM crm_reminders
             WHERE done_at IS NULL AND project_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
             ORDER BY due_date ASC, id ASC'
        );
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['project_id']] ??= $r;
        }
        return $out;
    }

    /**
     * Open reminders assigned to $userId due on or before $untilDate
     * (overdue included) — the Dashboard widget. Joined with the project name.
     * Only client projects the user may still use in the CRM (admin, or a
     * manager who is still a member).
     *
     * @return list<array<string,mixed>>
     */
    public function listOpenForUser(int $userId, string $untilDate): array
    {
        $st = $this->pdo->prepare(
            'SELECT r.*, p.name AS project_name FROM crm_reminders r
             INNER JOIN projects p ON p.id = r.project_id
             INNER JOIN project_crm pc ON pc.project_id = r.project_id
             INNER JOIN users u ON u.id = r.user_id
             WHERE r.user_id = ? AND r.done_at IS NULL AND r.due_date <= ?
               AND ' . self::crmUserSql('u.role', 'r.project_id', 'r.user_id') . '
             ORDER BY r.due_date ASC, r.id ASC'
        );
        $st->execute([$userId, $untilDate]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @throws CrmRuleViolation forbidden — $actor is not an admin or a manager member of the client project
     * @throws \InvalidArgumentException bad date / text, or a recipient without CRM access to the project
     */
    public function create(array $actor, int $projectId, int $userId, string $text, string $dueDate): int
    {
        $createdBy = (int)($actor['id'] ?? 0);
        if (!$this->hasCrmAccess($createdBy, $projectId)) throw new CrmRuleViolation('forbidden');
        if (!$this->hasCrmAccess($userId, $projectId)) {
            throw new CrmFieldError('user_id', 'invalid_user', 'Recipient must be an admin or a manager on the project');
        }
        if (trim($text) === '') throw new CrmFieldError('text', 'text_required', 'text is required');
        if (!ProjectCrmRepository::isDate($dueDate)) throw new CrmFieldError('due_date', 'invalid_date', 'due_date must be YYYY-MM-DD');
        $this->pdo->prepare(
            'INSERT INTO crm_reminders (project_id, user_id, text, due_date, done_at, created_by, created_at)
             VALUES (?, ?, ?, ?, NULL, ?, ?)'
        )->execute([$projectId, $userId, mb_substr(trim($text), 0, 500), $dueDate, $createdBy ?: null, iso_now_utc()]);
        return (int)$this->pdo->lastInsertId();
    }

    public function setDone(int $id, bool $done): void
    {
        $this->pdo->prepare('UPDATE crm_reminders SET done_at = ? WHERE id = ?')
            ->execute([$done ? iso_now_utc() : null, $id]);
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM crm_reminders WHERE id = ?')->execute([$id]);
    }

    /** $userId may use the CRM on client project $projectId (role read from the DB, not the session). */
    private function hasCrmAccess(int $userId, int $projectId): bool
    {
        $st = $this->pdo->prepare(
            'SELECT 1 FROM users u INNER JOIN project_crm pc ON pc.project_id = ?
             WHERE u.id = ? AND ' . self::crmUserSql('u.role', 'pc.project_id', 'u.id')
        );
        $st->execute([$projectId, $userId]);
        return (bool)$st->fetchColumn();
    }

    /** SQL: admin, or a manager who is a member of the project (RolePolicy::canAccessCrmProject). */
    private static function crmUserSql(string $role, string $projectId, string $userId): string
    {
        return "($role = 'admin' OR ($role = 'manager' AND EXISTS (
                    SELECT 1 FROM project_members pm WHERE pm.project_id = $projectId AND pm.user_id = $userId)))";
    }

    /**
     * Urgency of a due date against "today" in the app timezone (A3):
     * overdue (with days late) / today / later.
     *
     * @return array{level: string, days: int}
     */
    public static function urgency(string $dueDate, string $today): array
    {
        if ($dueDate === $today) return ['level' => 'today', 'days' => 0];
        $days = (int)(new \DateTimeImmutable($today))->diff(new \DateTimeImmutable($dueDate))->format('%r%a');
        return $days < 0 ? ['level' => 'overdue', 'days' => -$days] : ['level' => 'later', 'days' => $days];
    }
}
