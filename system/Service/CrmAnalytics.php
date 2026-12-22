<?php
declare(strict_types=1);
namespace App\Service;

/**
 * Pipeline analytics maths (C7) — pure functions over plain rows, no DB, no
 * clock ("today" is passed in as 'YYYY-MM-DD', see CrmFinance::today()).
 * Admin-only data (D9): the caller gates on RolePolicy::canSeeCrmFinance.
 *
 * Input rows:
 *   history: project_id, from_stage_id ?int, to_stage_id, to_stage_name, to_phase,
 *            created_at (UTC ISO, oldest first) — CrmAnalyticsQuery::history()
 *   stages:  id, name, color, phase, position — CrmStageRepository::listAll()
 *   projects: project_id, phase, amount_minor ?int, currency, project_status? — CrmAnalyticsQuery::projects()
 *   payments: project_id, amount_minor, planned_date, paid_date, currency, phase? — CrmPaymentRepository::listAllForFinance()
 * Money is integer minor units, always per currency, never summed across (D1).
 * All dates are compared in PHP (no SQL date functions).
 */
final class CrmAnalytics
{
    public const PERIODS = ['month', 'quarter', 'year', 'all'];
    private const FUNNEL_PHASES = ['lead', 'active', 'won'];
    private const OUTCOMES = ['won', 'lost', 'on_hold'];

    public static function normalizePeriod(mixed $p): string
    {
        return is_string($p) && in_array($p, self::PERIODS, true) ? $p : 'year';
    }

    /**
     * Local-date window of a period; `from`/`to` are inclusive 'Y-m-d' (null = unbounded),
     * `months` the 'Y-m' buckets of the revenue block ("all" = the last 12 months).
     *
     * @return array{period:string, from:?string, to:?string, months:list<string>}
     */
    public static function periodBounds(string $period, string $today): array
    {
        $period = self::normalizePeriod($period);
        $d = new \DateTimeImmutable($today);
        $y = (int)$d->format('Y');
        $m = (int)$d->format('n');
        if ($period === 'month') {
            $from = $d->format('Y-m-01');
            $to = $d->format('Y-m-t');
            $months = [$d->format('Y-m')];
        } elseif ($period === 'quarter') {
            $qm = intdiv($m - 1, 3) * 3 + 1;
            $start = new \DateTimeImmutable(sprintf('%04d-%02d-01', $y, $qm));
            $from = $start->format('Y-m-d');
            $to = $start->modify('+2 months')->format('Y-m-t');
            $months = self::monthRange($start, 3);
        } elseif ($period === 'year') {
            $from = sprintf('%04d-01-01', $y);
            $to = sprintf('%04d-12-31', $y);
            $months = self::monthRange(new \DateTimeImmutable($from), 12);
        } else {
            $from = $to = null;
            $months = self::monthRange($d->modify('first day of this month')->modify('-11 months'), 12);
        }
        return ['period' => $period, 'from' => $from, 'to' => $to, 'months' => $months];
    }

    /** True when the 'Y-m-d' $date lies inside the window. */
    public static function dateIn(string $date, array $bounds): bool
    {
        return ($bounds['from'] === null || $date >= $bounds['from']) && ($bounds['to'] === null || $date <= $bounds['to']);
    }

    /** True when the UTC ISO timestamp falls inside the window on the app-timezone calendar. */
    public static function stampIn(string $iso, array $bounds, \DateTimeZone $tz): bool
    {
        return self::dateIn((new \DateTimeImmutable($iso))->setTimezone($tz)->format('Y-m-d'), $bounds);
    }

    /**
     * Share of projects that entered the pipeline in the period which reached each step.
     * Steps = stages of phase lead/active/won in board order (lost/on_hold left out);
     * a project reached a step when it ever moved into it or into a later one.
     *
     * @return array{entered:int, steps:list<array{stage_id:int,name:string,color:string,phase:string,count:int,pct:float}>}
     */
    public static function funnel(array $stages, array $history, array $bounds, \DateTimeZone $tz): array
    {
        $steps = [];
        foreach (self::ordered($stages) as $st) {
            if (in_array($st['phase'], self::FUNNEL_PHASES, true)) $steps[] = $st;
        }
        $rank = [];
        foreach ($steps as $i => $st) $rank[(int)$st['id']] = $i;
        $counts = array_fill(0, count($steps), 0);
        $entered = 0;
        foreach (self::byProject($history) as $rows) {
            $in = false;
            $max = -1;
            foreach ($rows as $r) {
                if ($r['from_stage_id'] === null && self::stampIn((string)$r['created_at'], $bounds, $tz)) $in = true;
                $max = max($max, $rank[(int)$r['to_stage_id']] ?? -1);
            }
            if (!$in) continue;
            $entered++;
            for ($i = 0; $i <= $max; $i++) $counts[$i]++;
        }
        $out = [];
        foreach ($steps as $i => $st) {
            $out[] = [
                'stage_id' => (int)$st['id'], 'name' => (string)$st['name'], 'color' => (string)$st['color'],
                'phase' => (string)$st['phase'], 'count' => $counts[$i],
                'pct' => $entered > 0 ? round($counts[$i] / $entered * 100, 1) : 0.0,
            ];
        }
        return ['entered' => $entered, 'steps' => $out];
    }

    /**
     * Mean days per stage over stays that ended (the next move) inside the period; open stays excluded.
     * Board order first, stages deleted since (name snapshot) last.
     *
     * @return list<array{stage_id:int,name:string,days:float,n:int}>
     */
    public static function timeOnStage(array $stages, array $history, array $bounds, \DateTimeZone $tz): array
    {
        $sum = [];
        $n = [];
        $names = [];
        foreach (self::byProject($history) as $rows) {
            for ($i = 0, $c = count($rows) - 1; $i < $c; $i++) {
                $end = (string)$rows[$i + 1]['created_at'];
                if (!self::stampIn($end, $bounds, $tz)) continue;
                $sid = (int)$rows[$i]['to_stage_id'];
                $secs = max(0, (new \DateTimeImmutable($end))->getTimestamp() - (new \DateTimeImmutable((string)$rows[$i]['created_at']))->getTimestamp());
                $sum[$sid] = ($sum[$sid] ?? 0) + $secs;
                $n[$sid] = ($n[$sid] ?? 0) + 1;
                $names[$sid] = (string)$rows[$i]['to_stage_name'];
            }
        }
        $out = [];
        $emit = function (int $sid, string $name) use (&$out, $sum, $n) {
            if (!isset($n[$sid])) return;
            $out[] = ['stage_id' => $sid, 'name' => $name, 'days' => round($sum[$sid] / $n[$sid] / 86400, 1), 'n' => $n[$sid]];
        };
        $known = [];
        foreach (self::ordered($stages) as $st) { $known[(int)$st['id']] = true; $emit((int)$st['id'], (string)$st['name']); }
        foreach ($names as $sid => $name) if (!isset($known[$sid])) $emit($sid, $name);
        return $out;
    }

    /** Moves into a won / lost / on_hold stage inside the period. @return array{won:int,lost:int,on_hold:int,total:int} */
    public static function outcomes(array $history, array $bounds, \DateTimeZone $tz): array
    {
        $out = ['won' => 0, 'lost' => 0, 'on_hold' => 0, 'total' => 0];
        foreach ($history as $r) {
            $ph = (string)$r['to_phase'];
            if (!in_array($ph, self::OUTCOMES, true) || !self::stampIn((string)$r['created_at'], $bounds, $tz)) continue;
            $out[$ph]++;
            $out['total']++;
        }
        return $out;
    }

    /**
     * Average amount of projects that are won now and moved into won inside the period, per currency.
     *
     * @return list<array{currency:string,count:int,avg_minor:int,total_minor:int}>
     */
    public static function wonDeals(array $projects, array $history, array $bounds, \DateTimeZone $tz): array
    {
        $won = [];
        foreach ($history as $r) {
            if ((string)$r['to_phase'] === 'won' && self::stampIn((string)$r['created_at'], $bounds, $tz)) $won[(int)$r['project_id']] = true;
        }
        $sum = [];
        $cnt = [];
        foreach ($projects as $p) {
            $cur = (string)($p['currency'] ?? '');
            if ((string)$p['phase'] !== 'won' || !isset($won[(int)$p['project_id']]) || $p['amount_minor'] === null || $cur === '') continue;
            $sum[$cur] = ($sum[$cur] ?? 0) + (int)$p['amount_minor'];
            $cnt[$cur] = ($cnt[$cur] ?? 0) + 1;
        }
        ksort($sum);
        $out = [];
        foreach ($sum as $cur => $total) {
            $out[] = ['currency' => $cur, 'count' => $cnt[$cur], 'avg_minor' => (int)round($total / $cnt[$cur]), 'total_minor' => $total];
        }
        return $out;
    }

    /**
     * Money by month, one series per currency: received (paid, by paid_date) vs expected (unpaid, by
     * planned_date, active/won projects only like CrmFinance). Currencies without any money in the
     * window are left out.
     *
     * @return array<string,list<array{month:string,received:int,expected:int}>>
     */
    public static function revenue(array $payments, array $bounds): array
    {
        $by = [];
        $months = array_flip($bounds['months']);
        foreach ($payments as $p) {
            $cur = (string)($p['currency'] ?? '');
            if ($cur === '') continue;
            $paid = (string)($p['paid_date'] ?? '');
            if ($paid !== '') { $key = 'received'; $date = $paid; }
            else {
                if (isset($p['phase']) && !in_array($p['phase'], ['active', 'won'], true)) continue;
                $key = 'expected';
                $date = (string)($p['planned_date'] ?? '');
            }
            $mo = substr($date, 0, 7);
            if ($date === '' || !isset($months[$mo])) continue;
            $by[$cur][$mo][$key] = ($by[$cur][$mo][$key] ?? 0) + (int)$p['amount_minor'];
        }
        ksort($by);
        $out = [];
        foreach ($by as $cur => $perMonth) {
            $rows = [];
            $any = false;
            foreach ($bounds['months'] as $mo) {
                $r = (int)($perMonth[$mo]['received'] ?? 0);
                $e = (int)($perMonth[$mo]['expected'] ?? 0);
                $any = $any || $r !== 0 || $e !== 0;
                $rows[] = ['month' => $mo, 'received' => $r, 'expected' => $e];
            }
            if ($any) $out[$cur] = $rows;
        }
        return $out;
    }

    /** 'Nov 2026' / 'лист. 2026' / 'lis 2026' for a 'Y-m' bucket; plain 'Y-m' without ext-intl. */
    public static function monthLabel(string $ym, string $locale): string
    {
        if (!class_exists(\IntlDateFormatter::class)) return $ym;
        $fmt = new \IntlDateFormatter($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'UTC', \IntlDateFormatter::GREGORIAN, 'LLL y');
        $out = $fmt->format(new \DateTimeImmutable($ym . '-01', new \DateTimeZone('UTC')));
        return is_string($out) && $out !== '' ? $out : $ym;
    }

    /** Everything the page shows for one period; `awaiting` is the state now, whatever the period. */
    public static function build(array $stages, array $history, array $projects, array $payments, string $period, string $today, \DateTimeZone $tz): array
    {
        $b = self::periodBounds($period, $today);
        return [
            'period'   => $b['period'],
            'awaiting' => CrmFinance::awaitingPayment($projects, $payments),
            'funnel'   => self::funnel($stages, $history, $b, $tz),
            'revenue'  => self::revenue($payments, $b),
            'won'      => self::wonDeals($projects, $history, $b, $tz),
            'stages'   => self::timeOnStage($stages, $history, $b, $tz),
            'outcomes' => self::outcomes($history, $b, $tz),
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function ordered(array $stages): array
    {
        usort($stages, fn($a, $b) => [(int)$a['position'], (int)$a['id']] <=> [(int)$b['position'], (int)$b['id']]);
        return $stages;
    }

    /** @return array<int,list<array<string,mixed>>> project id → rows in journal order */
    private static function byProject(array $history): array
    {
        $out = [];
        foreach ($history as $r) $out[(int)$r['project_id']][] = $r;
        return $out;
    }

    /** @return list<string> */
    private static function monthRange(\DateTimeImmutable $start, int $n): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) $out[] = $start->modify("+$i months")->format('Y-m');
        return $out;
    }
}
