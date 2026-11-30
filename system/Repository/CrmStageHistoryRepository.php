<?php
declare(strict_types=1);
namespace App\Repository;

/**
 * Append-only journal of pipeline stage moves (crm_stage_history). Rows keep
 * a snapshot of the target stage's name and phase because stages can be
 * renamed or deleted later; analytics read the snapshots, never a join.
 * Durations ("time on stage") are computed in PHP from consecutive rows —
 * no SQL date functions (repo portability rule).
 */
final class CrmStageHistoryRepository
{
    public function __construct(private \PDO $pdo) {}

    /** @param array $toStage crm_stages row (id, name, phase) */
    public function record(int $projectId, ?int $fromStageId, array $toStage, ?int $actorId): int
    {
        $this->pdo->prepare(
            'INSERT INTO crm_stage_history
                (project_id, from_stage_id, to_stage_id, to_stage_name, to_phase, actor_id, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $projectId, $fromStageId, (int)$toStage['id'],
            (string)$toStage['name'], (string)$toStage['phase'],
            $actorId ?: null, iso_now_utc(),
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    /** @return list<array<string,mixed>> oldest first, with actor_name */
    public function listForProject(int $projectId): array
    {
        $st = $this->pdo->prepare(
            'SELECT h.*, u.name AS actor_name
             FROM crm_stage_history h
             LEFT JOIN users u ON u.id = h.actor_id
             WHERE h.project_id = ?
             ORDER BY h.id ASC'
        );
        $st->execute([$projectId]);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Seconds spent on each visited stage, in visit order. The open (current)
     * stage is measured up to $nowIso. Pure PHP over listForProject() rows.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array{stage_id:int, stage_name:string, phase:string, seconds:int, open:bool}>
     */
    public static function durations(array $rows, string $nowIso): array
    {
        $out = [];
        $n = count($rows);
        for ($i = 0; $i < $n; $i++) {
            $start = new \DateTimeImmutable((string)$rows[$i]['created_at']);
            $open  = $i === $n - 1;
            $end   = new \DateTimeImmutable($open ? $nowIso : (string)$rows[$i + 1]['created_at']);
            $out[] = [
                'stage_id'   => (int)$rows[$i]['to_stage_id'],
                'stage_name' => (string)$rows[$i]['to_stage_name'],
                'phase'      => (string)$rows[$i]['to_phase'],
                'seconds'    => max(0, $end->getTimestamp() - $start->getTimestamp()),
                'open'       => $open,
            ];
        }
        return $out;
    }
}
