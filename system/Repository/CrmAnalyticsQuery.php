<?php
declare(strict_types=1);
namespace App\Repository;

use App\Service\CrmRuleViolation;
use App\Service\RolePolicy;

/**
 * Reads behind the pipeline analytics view (C7). Admin only (D9): amounts are
 * finance data, so every method throws CrmRuleViolation('forbidden') for anyone
 * else. Rows go to App\Service\CrmAnalytics, which does all date maths in PHP.
 */
final class CrmAnalyticsQuery
{
    public function __construct(private \PDO $pdo) {}

    /** @return list<array<string,mixed>> stage moves of client projects, oldest first */
    public function history(array $viewer): array
    {
        return $this->run($viewer,
            'SELECT h.id, h.project_id, h.from_stage_id, h.to_stage_id, h.to_stage_name, h.to_phase, h.created_at
             FROM crm_stage_history h INNER JOIN project_crm pc ON pc.project_id = h.project_id',
            'ORDER BY h.id ASC');
    }

    /** @return list<array<string,mixed>> project_id, phase, amount_minor, currency, project_status */
    public function projects(array $viewer): array
    {
        return $this->run($viewer,
            'SELECT pc.project_id, s.phase, pc.amount_minor, pc.currency, p.status AS project_status
             FROM project_crm pc
             INNER JOIN projects p ON p.id = pc.project_id
             INNER JOIN crm_stages s ON s.id = pc.stage_id',
            'ORDER BY pc.project_id ASC');
    }

    private function run(array $viewer, string $select, string $order): array
    {
        if (!RolePolicy::canSeeCrmFinance($viewer)) throw new CrmRuleViolation('forbidden');
        [$where, $params] = ProjectCrmRepository::scopeSql($viewer);
        if ($where === null) return [];
        $st = $this->pdo->prepare($select . ($where !== '' ? ' WHERE ' . $where : '') . ' ' . $order);
        $st->execute($params);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }
}
