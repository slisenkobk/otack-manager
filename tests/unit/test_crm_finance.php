<?php
declare(strict_types=1);

// CRM C1: CrmFinance — month bounds, per-currency totals (no FX), parked
// phases, expected/overdue/received windows, payment badge.

use App\Service\CrmFinance;

function _fin_p(int $id, string $phase, int $amount, string $cur): array
{
    return ['project_id' => $id, 'phase' => $phase, 'amount_minor' => $amount, 'currency' => $cur];
}
function _fin_pay(int $pid, int $amount, ?string $planned, ?string $paid = null): array
{
    return ['project_id' => $pid, 'amount_minor' => $amount, 'planned_date' => $planned, 'paid_date' => $paid];
}

it('finance: month bounds across year end and leap February', function () {
    assert_eq(['month_start' => '2026-12-01', 'month_end' => '2026-12-31', 'next_start' => '2027-01-01', 'next_end' => '2027-01-31'],
        CrmFinance::monthBounds('2026-12-15'));
    assert_eq(['month_start' => '2028-01-01', 'month_end' => '2028-01-31', 'next_start' => '2028-02-01', 'next_end' => '2028-02-29'],
        CrmFinance::monthBounds('2028-01-31'), 'no Jan 31 + 1 month overflow into March');
    assert_eq('2026-02-28', CrmFinance::monthBounds('2026-02-01')['month_end']);
});

it('finance: today() honours the given timezone', function () {
    $tz = new DateTimeZone('Pacific/Kiritimati'); // UTC+14
    assert_eq((new DateTimeImmutable('now', $tz))->format('Y-m-d'), CrmFinance::today($tz));
    assert_true((bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', CrmFinance::today()));
});

it('finance: summary — active/potential per currency, on_hold and lost kept out', function () {
    $projects = [
        _fin_p(1, 'active', 1000, 'PLN'), _fin_p(2, 'active', 500, 'EUR'), _fin_p(3, 'active', 250, 'PLN'),
        _fin_p(4, 'lead', 9000, 'USD'), _fin_p(5, 'won', 7000, 'PLN'),
        _fin_p(6, 'on_hold', 300, 'EUR'), _fin_p(7, 'on_hold', 200, 'EUR'), _fin_p(8, 'lost', 100000, 'PLN'),
    ];
    $r = CrmFinance::summary($projects, [], '2026-11-30');
    assert_eq(['EUR' => 500, 'PLN' => 1250], $r['active'], 'sorted by currency, never converted');
    assert_eq(['USD' => 9000], $r['potential']);
    assert_eq(['count' => 2, 'sums' => ['EUR' => 500]], $r['on_hold']);
    foreach (['expected_this_month', 'expected_next_month', 'overdue', 'received_this_month'] as $k) assert_eq([], $r[$k]);
});

it('finance: summary — payment windows, only active/won bill, received counts any phase', function () {
    $projects = [
        _fin_p(1, 'active', 0, 'PLN'), _fin_p(2, 'won', 0, 'EUR'), _fin_p(3, 'lead', 0, 'PLN'),
        _fin_p(4, 'on_hold', 0, 'PLN'), _fin_p(5, 'lost', 0, 'USD'),
    ];
    $payments = [
        _fin_pay(1, 100, '2026-11-15'),               // overdue
        _fin_pay(1, 200, '2026-11-20'),               // today — this month
        _fin_pay(1, 300, '2026-11-30'),               // month end — this month
        _fin_pay(2, 400, '2026-12-01'),               // next month (EUR)
        _fin_pay(2, 500, '2026-12-31'),               // next month end
        _fin_pay(1, 600, '2027-01-01'),               // beyond next month — nowhere
        _fin_pay(1, 700, null),                       // undated — nowhere
        _fin_pay(3, 800, '2026-11-10'),               // lead → not billed
        _fin_pay(4, 900, '2026-11-25'),               // on hold → not billed
        _fin_pay(1, 1000, '2026-10-01', '2026-11-01'), // received this month
        _fin_pay(5, 50, null, '2026-11-02'),          // received, lost project still counts as money in
        _fin_pay(2, 70, '2026-11-01', '2026-10-31'),  // paid last month
        _fin_pay(99, 5, '2026-11-01'),                // orphan payment ignored
    ];
    $r = CrmFinance::summary($projects, $payments, '2026-11-20');
    assert_eq(['PLN' => 100], $r['overdue']);
    assert_eq(['PLN' => 500], $r['expected_this_month']);
    assert_eq(['EUR' => 900], $r['expected_next_month']);
    assert_eq(['PLN' => 1000, 'USD' => 50], $r['received_this_month']);
});

it('finance: totals, paid total, balance and the card badge', function () {
    $projects = [_fin_p(1, 'active', 100, 'PLN'), _fin_p(2, 'lost', 50, 'PLN'), _fin_p(3, 'lead', 7, 'EUR')];
    assert_eq(['EUR' => 7, 'PLN' => 100], CrmFinance::totalsByCurrency($projects));
    assert_eq(['EUR' => 7, 'PLN' => 150], CrmFinance::totalsByCurrency($projects, true));

    $none    = [_fin_pay(1, 300, '2026-12-01')];
    $partial = [_fin_pay(1, 300, null, '2026-11-01'), _fin_pay(1, 700, '2026-12-01')];
    $full    = [_fin_pay(1, 300, null, '2026-11-01'), _fin_pay(1, 700, null, '2026-11-20')];
    assert_eq('expected', CrmFinance::paymentStatus(1000, []));
    assert_eq('expected', CrmFinance::paymentStatus(1000, $none));
    assert_eq('partial', CrmFinance::paymentStatus(1000, $partial));
    assert_eq('paid', CrmFinance::paymentStatus(1000, $full));
    assert_eq('paid', CrmFinance::paymentStatus(900, $full), 'overpaid is paid');
    assert_eq('paid', CrmFinance::paymentStatus(0, $partial), 'no amount set, something paid');
    assert_eq(300, CrmFinance::paidTotal($partial));
    assert_eq(700, CrmFinance::balance(1000, $partial));
    assert_eq(0, CrmFinance::balance(900, $full), 'never negative');
});
