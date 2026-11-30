<?php
declare(strict_types=1);
namespace App\Repository;

use App\Service\CrmFieldError;
use App\Service\CrmRuleViolation;

/**
 * Global pipeline stages (crm_stages). Edited by admins only (D10) — the
 * callers gate with RolePolicy::canManageCrmSettings.
 *
 * Invariant: at least one stage of phase `lead` always exists (new client
 * projects land on the first one), so the last lead stage can be neither
 * deleted nor switched to another phase.
 */
final class CrmStageRepository
{
    public const PHASES = ['lead', 'active', 'won', 'lost', 'on_hold'];
    /** Phases that never count towards pipeline sums (D7). */
    public const PARKED_PHASES = ['lost', 'on_hold'];

    public function __construct(private \PDO $pdo) {}

    /** @return list<array<string,mixed>> board order */
    public function listAll(): array
    {
        return $this->pdo->query('SELECT * FROM crm_stages ORDER BY position ASC, id ASC')
            ->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM crm_stages WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Where new client projects land: the first `lead` stage in board order. */
    public function defaultStage(): ?array
    {
        $st = $this->pdo->prepare(
            "SELECT * FROM crm_stages WHERE phase = 'lead' ORDER BY position ASC, id ASC LIMIT 1"
        );
        $st->execute();
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return array<int,int> stage_id → number of client projects on it */
    public function projectCounts(): array
    {
        $rows = $this->pdo->query('SELECT stage_id, COUNT(*) AS c FROM project_crm GROUP BY stage_id')
            ->fetchAll(\PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) $out[(int)$r['stage_id']] = (int)$r['c'];
        return $out;
    }

    public function create(string $name, string $phase = 'lead', string $color = '#8B7C68'): int
    {
        $name = self::cleanName($name);
        self::assertPhase($phase);
        $pos = (int)$this->pdo->query('SELECT COALESCE(MAX(position), -1) FROM crm_stages')->fetchColumn() + 1;
        $this->pdo->prepare(
            'INSERT INTO crm_stages (name, color, position, phase, created_at) VALUES (?, ?, ?, ?, ?)'
        )->execute([$name, $color, $pos, $phase, iso_now_utc()]);
        return (int)$this->pdo->lastInsertId();
    }

    /** Whitelisted fields: name, color, phase. Order goes through reorder(). */
    public function update(int $id, array $fields): void
    {
        $stage = $this->findById($id);
        if (!$stage) throw new CrmRuleViolation('invalid_stage');
        if (array_key_exists('name', $fields)) $fields['name'] = self::cleanName((string)$fields['name']);
        if (array_key_exists('phase', $fields)) {
            if (!is_string($fields['phase'])) throw new CrmFieldError('phase', 'invalid_phase', 'Unknown stage phase');
            self::assertPhase($fields['phase']);
            if ($stage['phase'] === 'lead' && $fields['phase'] !== 'lead' && $this->leadCount() <= 1) {
                throw new CrmRuleViolation('last_lead_stage');
            }
        }
        $set = []; $vals = [];
        foreach (['name', 'color', 'phase'] as $k) {
            if (!array_key_exists($k, $fields)) continue;
            $set[] = "$k = ?"; $vals[] = (string)$fields[$k];
        }
        if (!$set) return;
        $vals[] = $id;
        $this->pdo->prepare('UPDATE crm_stages SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals);
    }

    /** @param list<int> $orderedIds full board order, first = leftmost */
    public function reorder(array $orderedIds): void
    {
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('UPDATE crm_stages SET position = ? WHERE id = ?');
            foreach (array_values($orderedIds) as $pos => $id) $st->execute([$pos, (int)$id]);
            $this->pdo->commit();
        } catch (\Throwable $e) { $this->pdo->rollBack(); throw $e; }
    }

    /**
     * Delete a stage, moving its cards to $moveTo in one transaction (pattern
     * of TaskColumnRepository::delete). Moved cards are appended after the
     * target's cards in their old order and get a stage-history row each, so
     * time-on-stage stays correct after the stage is gone.
     *
     * @return int number of moved projects
     */
    public function delete(int $id, ?int $moveTo = null, ?int $actorId = null): int
    {
        $stage = $this->findById($id);
        if (!$stage) throw new CrmRuleViolation('invalid_stage');
        if ($stage['phase'] === 'lead' && $this->leadCount() <= 1) {
            throw new CrmRuleViolation('last_lead_stage');
        }
        $st = $this->pdo->prepare('SELECT project_id FROM project_crm WHERE stage_id = ? ORDER BY stage_position ASC, project_id ASC');
        $st->execute([$id]);
        $projectIds = array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
        $target = null;
        if ($projectIds) {
            if ($moveTo === null) throw new CrmRuleViolation('stage_not_empty');
            $target = $moveTo !== $id ? $this->findById($moveTo) : null;
            if (!$target) throw new CrmRuleViolation('invalid_stage');
        }

        $history = new CrmStageHistoryRepository($this->pdo);
        $this->pdo->beginTransaction();
        try {
            if ($target) {
                $max = $this->pdo->prepare('SELECT MAX(stage_position) FROM project_crm WHERE stage_id = ?');
                $max->execute([(int)$target['id']]);
                $pos = $max->fetchColumn();
                $pos = $pos === null || $pos === false ? null : (float)$pos;
                $upd = $this->pdo->prepare(
                    'UPDATE project_crm SET stage_id = ?, stage_position = ?, updated_at = ? WHERE project_id = ?'
                );
                $now = iso_now_utc();
                foreach ($projectIds as $pid) {
                    $pos = TaskRepository::computePosition($pos, null);
                    $upd->execute([(int)$target['id'], $pos, $now, $pid]);
                    $history->record($pid, $id, $target, $actorId);
                }
            }
            $this->pdo->prepare('DELETE FROM crm_stages WHERE id = ?')->execute([$id]);
            $this->pdo->commit();
        } catch (\Throwable $e) { $this->pdo->rollBack(); throw $e; }
        return count($projectIds);
    }

    private function leadCount(): int
    {
        return (int)$this->pdo->query("SELECT COUNT(*) FROM crm_stages WHERE phase = 'lead'")->fetchColumn();
    }

    /**
     * Stage / project type name: trimmed, non-empty, at most 120 characters
     * (the column width). Shared with CrmProjectTypeRepository.
     */
    public static function cleanName(string $name): string
    {
        $name = trim($name);
        if ($name === '') throw new CrmFieldError('name', 'name_required', 'name is required');
        return mb_substr($name, 0, 120);
    }

    private static function assertPhase(string $phase): void
    {
        if (!in_array($phase, self::PHASES, true)) {
            throw new CrmFieldError('phase', 'invalid_phase', "Unknown stage phase: $phase");
        }
    }
}
