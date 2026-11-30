<?php
declare(strict_types=1);
namespace App\Repository;

/**
 * Reminders on client projects (crm_reminders). The earliest open reminder
 * of a project is its "next action" on the card (A3). No money here, so
 * managers who may see the project may work with its reminders; callers
 * check project visibility (ProjectCrmRepository::findForViewer) first.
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
     *
     * @return list<array<string,mixed>>
     */
    public function listOpenForUser(int $userId, string $untilDate): array
    {
        $st = $this->pdo->prepare(
            'SELECT r.*, p.name AS project_name FROM crm_reminders r
             INNER JOIN projects p ON p.id = r.project_id
             WHERE r.user_id = ? AND r.done_at IS NULL AND r.due_date <= ?
             ORDER BY r.due_date ASC, r.id ASC'
        );
        $st->execute([$userId, $untilDate]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function create(int $projectId, int $userId, string $text, string $dueDate, int $createdBy): int
    {
        if (!ProjectCrmRepository::isDate($dueDate)) throw new \InvalidArgumentException('due_date must be YYYY-MM-DD');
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
