<?php
declare(strict_types=1);
namespace App\Repository;

use App\Service\CrmFinance;

/**
 * Shared card decoration for the pipeline board and list (A3, A4, D9): the
 * next action for every row, the payment state for admins only, money
 * stripped for everyone else.
 */
final class CrmCardDecorator
{
    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function decorate(\PDO $pdo, array $rows, array $viewer, bool $money, string $today): array
    {
        if (!$rows) return [];
        $ids = array_map(fn($r) => (int)$r['project_id'], $rows);
        $next = (new CrmReminderRepository($pdo))->nextOpenForProjects($ids);
        $payments = $money ? self::paymentsByProject($pdo, $ids) : [];
        foreach ($rows as &$r) {
            $pid = (int)$r['project_id'];
            $r['next_action'] = isset($next[$pid]) ? CrmProjectQuery::urgency($next[$pid], $today) : null;
            if ($money && (int)$r['amount_minor'] > 0 && in_array((string)$r['phase'], ['active', 'won'], true)) {
                $r['payment_status'] = CrmFinance::paymentStatus((int)$r['amount_minor'], $payments[$pid] ?? []);
            }
            $r = ProjectCrmRepository::forViewer($r, $viewer);
        }
        return $rows;
    }

    /** @param list<int> $ids @return array<int, list<array<string,mixed>>> */
    private static function paymentsByProject(\PDO $pdo, array $ids): array
    {
        $st = $pdo->prepare(
            'SELECT project_id, amount_minor, paid_date FROM crm_payments WHERE project_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) $out[(int)$r['project_id']][] = $r;
        return $out;
    }
}
