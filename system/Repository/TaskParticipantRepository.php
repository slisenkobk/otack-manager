<?php
declare(strict_types=1);
namespace App\Repository;

/**
 * Task participants — project members working on a task next to the single
 * responsible person (tasks.assignee_id). Rows go away with the task or the
 * user through the FK cascade (see 20260830_001_task_participants).
 *
 * Rows carry the same user fields the assignee is rendered from
 * (TaskRepository: assignee_name / assignee_avatar → user_avatar_html()).
 */
final class TaskParticipantRepository {
    public function __construct(private \PDO $pdo) {}

    /**
     * @return list<array{user_id:int, name:string, avatar:?string}> ordered by name
     */
    public function listForTask(int $taskId): array {
        return $this->listForTasks([$taskId])[$taskId] ?? [];
    }

    /**
     * One query for a whole board: task id => participant rows. Tasks without
     * participants are absent from the map.
     *
     * @param list<int> $taskIds
     * @return array<int, list<array{user_id:int, name:string, avatar:?string}>>
     */
    public function listForTasks(array $taskIds): array {
        $taskIds = array_values(array_unique(array_map('intval', $taskIds)));
        if (!$taskIds) return [];
        $in = implode(',', array_fill(0, count($taskIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT tp.task_id, u.id AS user_id, u.name, u.avatar
             FROM task_participants tp
             INNER JOIN users u ON u.id = tp.user_id
             WHERE tp.task_id IN ($in)
             ORDER BY u.name ASC, u.id ASC"
        );
        $stmt->execute($taskIds);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['task_id']][] = [
                'user_id' => (int)$r['user_id'],
                'name'    => (string)$r['name'],
                'avatar'  => $r['avatar'] !== null && $r['avatar'] !== '' ? (string)$r['avatar'] : null,
            ];
        }
        return $out;
    }

    /** @return list<int> */
    public function userIds(int $taskId): array {
        $stmt = $this->pdo->prepare('SELECT user_id FROM task_participants WHERE task_id = ? ORDER BY user_id');
        $stmt->execute([$taskId]);
        return array_map('intval', array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), 'user_id'));
    }

    /**
     * Replace the participant set in one transaction. Duplicates and
     * non-positive ids are dropped; callers validate membership first.
     * Users kept in the set keep their original created_at.
     *
     * @param list<int> $userIds
     * @return array{added: list<int>, removed: list<int>}
     */
    public function set(int $taskId, array $userIds): array {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), fn($id) => $id > 0)));
        $own = !$this->pdo->inTransaction();
        if ($own) $this->pdo->beginTransaction();
        try {
            $current = $this->userIds($taskId);
            $removed = array_values(array_diff($current, $userIds));
            $added   = array_values(array_diff($userIds, $current));
            if ($removed) {
                $in = implode(',', array_fill(0, count($removed), '?'));
                $this->pdo->prepare("DELETE FROM task_participants WHERE task_id = ? AND user_id IN ($in)")
                    ->execute(array_merge([$taskId], $removed));
            }
            if ($added) {
                $ins = $this->pdo->prepare('INSERT INTO task_participants (task_id, user_id, created_at) VALUES (?, ?, ?)');
                $now = iso_now_utc();
                foreach ($added as $uid) $ins->execute([$taskId, $uid, $now]);
            }
            if ($own) $this->pdo->commit();
            sort($added); sort($removed);
            return ['added' => $added, 'removed' => $removed];
        } catch (\Throwable $e) {
            if ($own) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function isParticipant(int $taskId, int $userId): bool {
        $stmt = $this->pdo->prepare('SELECT 1 FROM task_participants WHERE task_id = ? AND user_id = ?');
        $stmt->execute([$taskId, $userId]);
        return (bool)$stmt->fetch();
    }

    /** Drop a user's participation in every task of one project (they left the project). */
    public function removeUserFromProject(int $projectId, int $userId): void {
        $this->pdo->prepare(
            'DELETE FROM task_participants WHERE user_id = ? AND task_id IN (SELECT id FROM tasks WHERE project_id = ?)'
        )->execute([$userId, $projectId]);
    }
}
