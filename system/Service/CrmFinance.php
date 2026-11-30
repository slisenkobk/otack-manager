<?php
declare(strict_types=1);
namespace App\Service;

/**
 * Pipeline money maths (A4) — pure functions over plain rows, no DB, no
 * clock: "today" is passed in as 'YYYY-MM-DD' (use CrmFinance::today() for
 * the app timezone). Admin-only data (D9): callers gate on
 * RolePolicy::canSeeCrmFinance before building any of this.
 *
 * Money is integer minor units; every total is a map currency → minor
 * units, one entry per currency, never converted or mixed (D1). Maps are
 * key-sorted so output is stable.
 *
 * Input rows (the canonical keys of ProjectCrmRepository / CrmPaymentRepository):
 *   project: project_id, phase (stage phase), amount_minor, currency,
 *            project_status? ('archived' rows stay out of the pipeline tiles)
 *   payment: project_id, amount_minor, planned_date ?string, paid_date ?string,
 *            currency?, phase? (CrmPaymentRepository::listAllForFinance carries
 *            both; without them the project row supplies them)
 *
 * Feed it ProjectCrmRepository::listForFinance() + CrmPaymentRepository::
 * listAllForFinance(): both include archived projects, so money received on
 * a project archived instead of deleted (D8) stays in the totals.
 */
final class CrmFinance
{
    /** Phases whose unpaid payments count as expected / overdue money. */
    private const BILLABLE = ['active', 'won'];

    /** Today in the app timezone (settings → timezone), 'YYYY-MM-DD'. */
    public static function today(?\DateTimeZone $tz = null): string
    {
        return (new \DateTimeImmutable('now', $tz ?? \app_timezone()))->format('Y-m-d');
    }

    /**
     * Month windows around $today.
     * @return array{month_start:string, month_end:string, next_start:string, next_end:string}
     */
    public static function monthBounds(string $today): array
    {
        $d = new \DateTimeImmutable($today);
        $next = $d->modify('first day of next month');
        return [
            'month_start' => $d->format('Y-m-01'),
            'month_end'   => $d->format('Y-m-t'),
            'next_start'  => $next->format('Y-m-01'),
            'next_end'    => $next->format('Y-m-t'),
        ];
    }

    /**
     * The finance strip over the board.
     *
     * @param list<array<string,mixed>> $projects
     * @param list<array<string,mixed>> $payments
     * @return array{
     *   active: array<string,int>, potential: array<string,int>,
     *   on_hold: array{count:int, sums: array<string,int>},
     *   expected_this_month: array<string,int>, expected_next_month: array<string,int>,
     *   overdue: array<string,int>, received_this_month: array<string,int>
     * }
     */
    public static function summary(array $projects, array $payments, string $today): array
    {
        $out = [
            'active' => [], 'potential' => [], 'on_hold' => ['count' => 0, 'sums' => []],
            'expected_this_month' => [], 'expected_next_month' => [],
            'overdue' => [], 'received_this_month' => [],
        ];
        $byId = [];
        foreach ($projects as $p) {
            $byId[(int)$p['project_id']] = $p;
            if (($p['project_status'] ?? '') === 'archived') continue;
            $cur = (string)$p['currency'];
            $amount = (int)$p['amount_minor'];
            switch ((string)$p['phase']) {
                case 'active':  self::add($out['active'], $cur, $amount); break;
                case 'lead':    self::add($out['potential'], $cur, $amount); break;
                case 'on_hold': $out['on_hold']['count']++; self::add($out['on_hold']['sums'], $cur, $amount); break;
            }
        }

        $b = self::monthBounds($today);
        foreach ($payments as $pay) {
            $p = $byId[(int)$pay['project_id']] ?? [];
            $cur = (string)($pay['currency'] ?? $p['currency'] ?? '');
            $phase = (string)($pay['phase'] ?? $p['phase'] ?? '');
            if ($cur === '') continue; // no currency known — can't be totalled
            $amount = (int)$pay['amount_minor'];
            $paid = (string)($pay['paid_date'] ?? '');
            if ($paid !== '') {
                if ($paid >= $b['month_start'] && $paid <= $b['month_end']) self::add($out['received_this_month'], $cur, $amount);
                continue;
            }
            $planned = (string)($pay['planned_date'] ?? '');
            if ($planned === '' || !in_array($phase, self::BILLABLE, true)) continue;
            if ($planned < $today) {
                self::add($out['overdue'], $cur, $amount);
            } elseif ($planned <= $b['month_end']) {
                self::add($out['expected_this_month'], $cur, $amount);
            } elseif ($planned <= $b['next_end']) {
                self::add($out['expected_next_month'], $cur, $amount);
            }
        }

        foreach (['active', 'potential', 'expected_this_month', 'expected_next_month', 'overdue', 'received_this_month'] as $k) {
            ksort($out[$k]);
        }
        ksort($out['on_hold']['sums']);
        return $out;
    }

    /**
     * Sum of project amounts per currency (column header "N · sum", client
     * totals). Parked phases (lost, on_hold) are skipped unless asked for.
     *
     * @param list<array<string,mixed>> $projects
     * @return array<string,int>
     */
    public static function totalsByCurrency(array $projects, bool $includeParked = false): array
    {
        $out = [];
        foreach ($projects as $p) {
            if (!$includeParked && in_array((string)$p['phase'], ['lost', 'on_hold'], true)) continue;
            self::add($out, (string)$p['currency'], (int)$p['amount_minor']);
        }
        ksort($out);
        return $out;
    }

    /** @param list<array<string,mixed>> $payments */
    public static function paidTotal(array $payments): int
    {
        $sum = 0;
        foreach ($payments as $pay) {
            if ((string)($pay['paid_date'] ?? '') !== '') $sum += (int)$pay['amount_minor'];
        }
        return $sum;
    }

    /** Remaining to be paid; never negative. */
    public static function balance(int $amountMinor, array $payments): int
    {
        return max(0, $amountMinor - self::paidTotal($payments));
    }

    /**
     * Card payment badge: nothing paid → expected; paid ≥ project amount →
     * paid; anything in between → partial.
     *
     * @param list<array<string,mixed>> $payments the project's payments
     * @return 'expected'|'partial'|'paid'
     */
    public static function paymentStatus(int $amountMinor, array $payments): string
    {
        $hasPaid = false;
        foreach ($payments as $pay) {
            if ((string)($pay['paid_date'] ?? '') !== '') { $hasPaid = true; break; }
        }
        if (!$hasPaid) return 'expected';
        return self::paidTotal($payments) >= $amountMinor ? 'paid' : 'partial';
    }

    /** @param array<string,int> $map */
    private static function add(array &$map, string $currency, int $amount): void
    {
        $map[$currency] = ($map[$currency] ?? 0) + $amount;
    }
}
