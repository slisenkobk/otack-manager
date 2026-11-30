<?php
declare(strict_types=1);

// CRM C7: pipeline analytics — CrmAnalytics maths (periods, funnel, revenue per currency, won deals,
// time on stage, outcomes), CrmAnalyticsQuery scope/guard, CrmAnalyticsController page, 403 for non-admins.

require_once __DIR__ . '/crm_board_helpers.php';

use App\Controller\CrmAnalyticsController;
use App\Http\Request;
use App\Repository\CrmAnalyticsQuery;
use App\Service\CrmAnalytics;

$UTC = new DateTimeZone('UTC');

function _ca_stages(): array
{
    return [
        ['id' => 1, 'name' => 'New',    'color' => '#111111', 'phase' => 'lead',    'position' => 1],
        ['id' => 2, 'name' => 'Offer',  'color' => '#222222', 'phase' => 'lead',    'position' => 2],
        ['id' => 3, 'name' => 'Work',   'color' => '#333333', 'phase' => 'active',  'position' => 3],
        ['id' => 4, 'name' => 'Won',    'color' => '#444444', 'phase' => 'won',     'position' => 4],
        ['id' => 5, 'name' => 'Lost',   'color' => '#555555', 'phase' => 'lost',    'position' => 5],
        ['id' => 6, 'name' => 'Hold',   'color' => '#666666', 'phase' => 'on_hold', 'position' => 6],
    ];
}

function _ca_h(int $pid, ?int $from, int $to, string $at): array
{
    $st = [1 => ['New', 'lead'], 2 => ['Offer', 'lead'], 3 => ['Work', 'active'], 4 => ['Won', 'won'], 5 => ['Lost', 'lost'], 6 => ['Hold', 'on_hold']][$to];
    return ['project_id' => $pid, 'from_stage_id' => $from, 'to_stage_id' => $to, 'to_stage_name' => $st[0], 'to_phase' => $st[1], 'created_at' => $at];
}

it('analytics: period bounds for month, quarter, year, all and their edges', function () {
    $m = CrmAnalytics::periodBounds('month', '2026-02-10');
    assert_eq(['2026-02-01', '2026-02-28', ['2026-02']], [$m['from'], $m['to'], $m['months']]);
    $q = CrmAnalytics::periodBounds('quarter', '2026-11-30');
    assert_eq(['2026-10-01', '2026-12-31', ['2026-10', '2026-11', '2026-12']], [$q['from'], $q['to'], $q['months']]);
    $q1 = CrmAnalytics::periodBounds('quarter', '2026-03-31');
    assert_eq(['2026-01-01', '2026-03-31'], [$q1['from'], $q1['to']]);
    $y = CrmAnalytics::periodBounds('year', '2026-06-15');
    assert_eq(['2026-01-01', '2026-12-31', 12, '2026-01', '2026-12'], [$y['from'], $y['to'], count($y['months']), $y['months'][0], $y['months'][11]]);
    $a = CrmAnalytics::periodBounds('all', '2026-11-20');
    assert_eq([null, null, 12, '2025-12', '2026-11'], [$a['from'], $a['to'], count($a['months']), $a['months'][0], $a['months'][11]]);
    assert_eq('year', CrmAnalytics::periodBounds('weekly', '2026-11-20')['period'], 'unknown period → year');
    assert_eq('year', CrmAnalytics::normalizePeriod(null));
    assert_eq('all', CrmAnalytics::normalizePeriod('all'));
    assert_true(CrmAnalytics::dateIn('2026-10-01', $q) && CrmAnalytics::dateIn('2026-12-31', $q));
    assert_true(!CrmAnalytics::dateIn('2026-09-30', $q) && !CrmAnalytics::dateIn('2027-01-01', $q));
});

it('analytics: a timestamp is placed on the app-timezone calendar', function () use ($UTC) {
    $b = CrmAnalytics::periodBounds('month', '2026-11-20');
    $warsaw = new DateTimeZone('Europe/Warsaw');
    assert_true(CrmAnalytics::stampIn('2026-10-31T23:30:00.000000Z', $b, $warsaw), '23:30Z on 31 Oct is 1 Nov in Warsaw');
    assert_true(!CrmAnalytics::stampIn('2026-10-31T23:30:00.000000Z', $b, $UTC));
    assert_true(!CrmAnalytics::stampIn('2026-11-30T23:30:00.000000Z', $b, $warsaw), '23:30Z on 30 Nov is 1 Dec in Warsaw');
});

it('analytics: funnel counts projects that reached a stage or a later one, skips lost, honours the period', function () use ($UTC) {
    $b = CrmAnalytics::periodBounds('year', '2026-11-20');
    $h = [
        // 1: New → Work (skips Offer) → Lost
        _ca_h(1, null, 1, '2026-03-01T10:00:00.000000Z'), _ca_h(1, 1, 3, '2026-03-05T10:00:00.000000Z'), _ca_h(1, 3, 5, '2026-03-09T10:00:00.000000Z'),
        // 2: New only
        _ca_h(2, null, 1, '2026-04-01T10:00:00.000000Z'),
        // 3: New → Offer → Work → Won
        _ca_h(3, null, 1, '2026-05-01T10:00:00.000000Z'), _ca_h(3, 1, 2, '2026-05-02T10:00:00.000000Z'), _ca_h(3, 2, 3, '2026-05-03T10:00:00.000000Z'), _ca_h(3, 3, 4, '2026-05-04T10:00:00.000000Z'),
        // 4: entered last year — out of the period
        _ca_h(4, null, 1, '2025-12-31T10:00:00.000000Z'), _ca_h(4, 1, 4, '2026-01-02T10:00:00.000000Z'),
    ];
    $f = CrmAnalytics::funnel(_ca_stages(), $h, $b, $UTC);
    assert_eq(3, $f['entered']);
    assert_eq(['New', 'Offer', 'Work', 'Won'], array_column($f['steps'], 'name'), 'lost / on hold are not steps');
    assert_eq([3, 2, 2, 1], array_column($f['steps'], 'count'), 'project 1 skipped Offer but reached Work');
    assert_eq([100.0, 66.7, 66.7, 33.3], array_column($f['steps'], 'pct'));
    $empty = CrmAnalytics::funnel(_ca_stages(), [], $b, $UTC);
    assert_eq(0, $empty['entered']);
    assert_eq(0.0, $empty['steps'][0]['pct'], 'no division by zero');
});

it('analytics: revenue per currency and month — paid by paid_date, unpaid by planned_date, never summed across currencies', function () {
    $b = CrmAnalytics::periodBounds('quarter', '2026-11-20'); // Oct–Dec
    $pay = fn($amt, $cur, $planned, $paid, $phase = 'active') => ['amount_minor' => $amt, 'currency' => $cur, 'planned_date' => $planned, 'paid_date' => $paid, 'phase' => $phase];
    $r = CrmAnalytics::revenue([
        $pay(1000, 'PLN', '2026-10-05', '2026-10-07'),
        $pay(500,  'PLN', '2026-11-30', null),
        $pay(700,  'PLN', '2026-11-12', null, 'lost'),   // lost project: not expected
        $pay(300,  'EUR', '2026-12-01', null),
        $pay(200,  'EUR', null, '2026-11-02'),
        $pay(900,  'PLN', '2026-09-30', '2026-09-30'),    // outside the quarter
        $pay(50,   'USD', null, null),                    // no date at all
    ], $b);
    assert_eq(['EUR', 'PLN'], array_keys($r), 'USD has nothing in the window');
    assert_eq([['month' => '2026-10', 'received' => 1000, 'expected' => 0], ['month' => '2026-11', 'received' => 0, 'expected' => 500], ['month' => '2026-12', 'received' => 0, 'expected' => 0]], $r['PLN']);
    assert_eq([0, 200, 0], array_column($r['EUR'], 'received'));
    assert_eq([0, 0, 300], array_column($r['EUR'], 'expected'));
    assert_eq([], CrmAnalytics::revenue([], $b));
});

it('analytics: average won deal per currency counts only projects won now that entered won in the period', function () use ($UTC) {
    $b = CrmAnalytics::periodBounds('month', '2026-11-20');
    $h = [
        _ca_h(1, 3, 4, '2026-11-02T10:00:00.000000Z'), _ca_h(2, 3, 4, '2026-11-03T10:00:00.000000Z'), _ca_h(3, 3, 4, '2026-11-04T10:00:00.000000Z'),
        _ca_h(4, 3, 4, '2026-10-04T10:00:00.000000Z'),                                          // won last month
        _ca_h(5, 3, 4, '2026-11-05T10:00:00.000000Z'), _ca_h(5, 4, 3, '2026-11-06T10:00:00.000000Z'), // won, then reopened
        _ca_h(6, 3, 4, '2026-11-05T10:00:00.000000Z'),                                          // no amount
    ];
    $p = fn($id, $phase, $amt, $cur) => ['project_id' => $id, 'phase' => $phase, 'amount_minor' => $amt, 'currency' => $cur];
    $w = CrmAnalytics::wonDeals([$p(1, 'won', 1000, 'PLN'), $p(2, 'won', 2001, 'PLN'), $p(3, 'won', 500, 'EUR'), $p(4, 'won', 9999, 'PLN'),
        $p(5, 'active', 7777, 'PLN'), $p(6, 'won', null, 'PLN')], $h, $b, $UTC);
    assert_eq([['currency' => 'EUR', 'count' => 1, 'avg_minor' => 500, 'total_minor' => 500], ['currency' => 'PLN', 'count' => 2, 'avg_minor' => 1501, 'total_minor' => 3001]], $w);
    assert_eq([], CrmAnalytics::wonDeals([], [], $b, $UTC));
});

it('analytics: time on stage uses finished stays only, several visits count separately', function () use ($UTC) {
    $b = CrmAnalytics::periodBounds('year', '2026-11-20');
    $h = [
        // project 1: New 2 days, Work 4 days, back to New 1 day, then Work (open → ignored)
        _ca_h(1, null, 1, '2026-03-01T00:00:00.000000Z'), _ca_h(1, 1, 3, '2026-03-03T00:00:00.000000Z'),
        _ca_h(1, 3, 1, '2026-03-07T00:00:00.000000Z'), _ca_h(1, 1, 3, '2026-03-08T00:00:00.000000Z'),
        // project 2: New 3 days (ended in period), then open on Work
        _ca_h(2, null, 1, '2026-04-01T00:00:00.000000Z'), _ca_h(2, 1, 3, '2026-04-04T00:00:00.000000Z'),
        // project 3: New stay ended after the period start year → excluded (ended 2027)
        _ca_h(3, null, 1, '2026-12-30T00:00:00.000000Z'), _ca_h(3, 1, 3, '2027-01-05T00:00:00.000000Z'),
    ];
    $t = CrmAnalytics::timeOnStage(_ca_stages(), $h, $b, $UTC);
    assert_eq(['New', 'Work'], array_column($t, 'name'), 'only stages with finished stays, board order');
    assert_eq([2.0, 3], [$t[0]['days'], $t[0]['n']], 'New: (2 + 1 + 3) / 3');
    assert_eq([4.0, 1], [$t[1]['days'], $t[1]['n']], 'Work: one finished stay');
    assert_eq([], CrmAnalytics::timeOnStage(_ca_stages(), [_ca_h(1, null, 1, '2026-03-01T00:00:00.000000Z')], $b, $UTC), 'open stay alone');
});

it('analytics: outcomes count moves into won / lost / on hold inside the period', function () use ($UTC) {
    $b = CrmAnalytics::periodBounds('month', '2026-11-20');
    $h = [_ca_h(1, 3, 4, '2026-11-02T10:00:00.000000Z'), _ca_h(2, 3, 5, '2026-11-03T10:00:00.000000Z'), _ca_h(3, 3, 5, '2026-11-04T10:00:00.000000Z'),
        _ca_h(4, 3, 6, '2026-11-05T10:00:00.000000Z'), _ca_h(5, 3, 4, '2026-10-05T10:00:00.000000Z'), _ca_h(6, null, 1, '2026-11-05T10:00:00.000000Z')];
    assert_eq(['won' => 1, 'lost' => 2, 'on_hold' => 1, 'total' => 4], CrmAnalytics::outcomes($h, $b, $UTC));
    assert_eq(0, CrmAnalytics::outcomes([], $b, $UTC)['total']);
});

it('analytics: month label is localized, or plain Y-m without intl', function () {
    $en = CrmAnalytics::monthLabel('2026-11', 'en');
    if (class_exists(\IntlDateFormatter::class)) assert_true(str_contains($en, 'Nov') && str_contains($en, '2026'), $en);
    else assert_eq('2026-11', $en);
});

it('analytics: build() on no data returns empty shapes, not zeros', function () use ($UTC) {
    $d = CrmAnalytics::build(_ca_stages(), [], [], [], 'month', '2026-11-20', $UTC);
    assert_eq([0, [], [], []], [$d['funnel']['entered'], $d['revenue'], $d['won'], $d['stages']]);
    assert_eq(0, $d['outcomes']['total']);
});

/** DB part: replace the auto-written history with explicit rows. */
function _ca_seed(array $s): array
{
    $lead = _crm_stage($s, 'lead'); $active = _crm_stage($s, 'active'); $won = _crm_stage($s, 'won');
    $a = _crm_project($s, 'A', (int)$lead['id'], ['amount_minor' => 1000, 'currency' => 'PLN']);
    $b = _crm_project($s, 'B', (int)$won['id'], ['amount_minor' => 4000, 'currency' => 'EUR']);
    $s['pdo']->exec('DELETE FROM crm_stage_history');
    $ins = $s['pdo']->prepare('INSERT INTO crm_stage_history (project_id, from_stage_id, to_stage_id, to_stage_name, to_phase, created_at) VALUES (?,?,?,?,?,?)');
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $ins->execute([$a, null, $lead['id'], $lead['name'], 'lead', $now->modify('-2 days')->format('Y-m-d\TH:i:s.u\Z')]);
    $ins->execute([$b, null, $lead['id'], $lead['name'], 'lead', $now->modify('-3 days')->format('Y-m-d\TH:i:s.u\Z')]);
    $ins->execute([$b, $lead['id'], $won['id'], $won['name'], 'won', $now->modify('-1 days')->format('Y-m-d\TH:i:s.u\Z')]);
    $s['payments']->create($s['admin'], $b, ['label' => 'x', 'amount_minor' => 4000, 'planned_date' => $now->format('Y-m-d'), 'paid_date' => $now->format('Y-m-d')]);
    return [$a, $b];
}

function _ca_ctl(array $s, ?array $user): CrmAnalyticsController
{
    return new CrmAnalyticsController(_de_view(), $user, new CrmAnalyticsQuery($s['pdo']), $s['stages'], $s['payments']);
}

it('analytics query: admin only; admin gets history and projects', function () {
    $s = _crm_setup();
    try {
        _ca_seed($s);
        $q = new CrmAnalyticsQuery($s['pdo']);
        assert_eq(3, count($q->history($s['admin'])));
        assert_eq(2, count($q->projects($s['admin'])));
        foreach (['manager', 'employee'] as $role) {
            foreach (['history', 'projects'] as $m) {
                $code = '';
                try { $q->$m($s[$role]); } catch (\App\Service\CrmRuleViolation $e) { $code = $e->getMessage(); }
                assert_eq('forbidden', $code, "$role cannot read $m");
            }
        }
    } finally { _de_cleanup($s); }
});

it('analytics page: renders all blocks for admin, per-currency, and never for a manager', function () {
    $s = _crm_setup();
    try {
        _ca_seed($s);
        $html = _ca_ctl($s, $s['admin'])->content(['period' => 'month']);
        assert_true(str_contains($html, 'data-crm-analytics'));
        foreach (['crm-an-funnel', 'crm-an-stage', 'crm-an-rev', 'crm-an-won', 'crm-an-out'] as $id) assert_true(str_contains($html, $id), $id);
        assert_true(str_contains($html, 'EUR'), 'won deal in EUR');
        assert_true(str_contains($html, 'view=analytics'));
        assert_eq('', _ca_ctl($s, $s['manager'])->content([]), 'manager gets nothing');
        assert_eq('', _ca_ctl($s, $s['employee'])->content([]));
        // empty pipeline: honest empty states
        $s['pdo']->exec('DELETE FROM crm_stage_history'); $s['pdo']->exec('DELETE FROM crm_payments');
        $empty = _ca_ctl($s, $s['admin'])->content(['period' => 'all']);
        assert_true(substr_count($empty, 'crm-an__empty') === 5, 'five empty states');
        assert_true(!str_contains($empty, 'crm-an__table'), 'no fake table');
    } finally { _de_cleanup($s); }
});

it('analytics: /crm?view=analytics is 403 for manager and employee, ok for admin; the switch shows the option to admins only', function () {
    $s = _crm_setup();
    try {
        $req = new Request('GET', '/crm', ['view' => 'analytics'], [], [], [], []);
        foreach (['manager', 'employee'] as $role) {
            [, $out] = _de_with_body([], function () use ($s, $role, $req) { _cb_ctl($s, $s[$role])->index($req, []); });
            assert_true(str_contains($out, '403'), "$role gets 403");
            assert_true(!str_contains($out, 'data-crm-analytics'));
        }
        // the switch: board body rendered by the controller (index() itself needs the csrf service)
        assert_true(str_contains(_cb_ctl($s, $s['admin'])->content(0, []), 'view=analytics'), 'admin board shows the Analytics option');
        assert_true(!str_contains(_cb_ctl($s, $s['manager'])->content(0, []), 'view=analytics'), 'manager board has no Analytics option');
    } finally { _de_cleanup($s); }
});
