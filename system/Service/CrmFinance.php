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
    /**
     * Phases of an approved, not yet closed project (awaitingPayment): `active`
     * starts at the approved offer and ends where `won` (closed) begins. Stage
     * names are editable, the phase is not derived from them.
     */
    private const APPROVED = ['active'];

    /** Today in the app timezone (settings → timezone), 'YYYY-MM-DD'. $now is for tests. */
    public static function today(?\DateTimeZone $tz = null, ?\DateTimeImmutable $now = null): string
    {
        return ($now ?? new \DateTimeImmutable('now'))->setTimezone($tz ?? \app_timezone())->format('Y-m-d');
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
     *   awaiting_payment: array<string,int>,
     *   expected_this_month: array<string,int>, expected_next_month: array<string,int>,
     *   overdue: array<string,int>, received_this_month: array<string,int>
     * }
     */
    public static function summary(array $projects, array $payments, string $today): array
    {
        $out = [
            'active' => [], 'potential' => [], 'on_hold' => ['count' => 0, 'sums' => []],
            'awaiting_payment' => self::awaitingPayment($projects, $payments),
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
     * Approved but not received yet: Σ max(0, budget − received) over the
     * projects of an APPROVED phase, per budget currency. An overpaid project
     * gives 0 and never lowers the others; no budget or an archived project —
     * left out. All received payments count, whatever their date. A payment
     * row in another currency than the budget is not subtracted (no FX, D1);
     * today payments inherit the project's currency, so rows from the
     * repositories always match.
     *
     * @param list<array<string,mixed>> $projects
     * @param list<array<string,mixed>> $payments
     * @return array<string,int> currencies with nothing left to receive are absent
     */
    public static function awaitingPayment(array $projects, array $payments): array
    {
        $received = [];
        foreach ($payments as $pay) {
            if ((string)($pay['paid_date'] ?? '') === '') continue;
            $pid = (int)$pay['project_id'];
            $cur = (string)($pay['currency'] ?? ''); // '' = not carried by the row: the project's currency
            $received[$pid][$cur] = ($received[$pid][$cur] ?? 0) + (int)$pay['amount_minor'];
        }
        $out = [];
        foreach ($projects as $p) {
            if (($p['project_status'] ?? '') === 'archived' || !in_array((string)$p['phase'], self::APPROVED, true)) continue;
            $cur = (string)$p['currency'];
            $got = $received[(int)$p['project_id']] ?? [];
            $left = (int)$p['amount_minor'] - ($got[$cur] ?? 0) - ($got[''] ?? 0);
            if ($cur !== '' && $left > 0) self::add($out, $cur, $left);
        }
        ksort($out);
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
