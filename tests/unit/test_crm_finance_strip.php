<?php
declare(strict_types=1);

// CRM C6a: finance strip — CrmFinanceStrip (DB → CrmFinance::summary), the strip partial, admin-only rendering.

require_once __DIR__ . '/crm_board_helpers.php';

use App\Controller\CrmBoardController;
use App\Repository\CrmProjectQuery;
use App\Service\CrmFinanceStrip;

function _fs_strip(array $s): CrmFinanceStrip
{
    return new CrmFinanceStrip($s['crm'], $s['payments']);
}

function _fs_board(array $s, ?array $user, bool $withStrip = true): CrmBoardController
{
    $x = $s['services'];
    return new _CbController(_de_view(), $user, $s['crm'], $x['members'], new CrmProjectQuery($s['pdo']), $s['stages'],
        $s['types'], $s['clients'], $x['projects'], $x['users'], $s['crm_projects'], $s['de'], $s['crm_events'],
        $withStrip ? _fs_strip($s) : null);
}

/** Seed: active PLN+EUR, lead USD, on hold, lost; payments around the month end of 2026-11-20. */
function _fs_seed(array $s): void
{
    $active = (int)_crm_stage($s, 'active')['id'];
    $a = _crm_project($s, 'Act PLN', $active, ['amount_minor' => 100000, 'currency' => 'PLN']);
    _crm_project($s, 'Act EUR', $active, ['amount_minor' => 50000, 'currency' => 'EUR']);
    _crm_project($s, 'Lead', (int)_crm_stage($s, 'lead')['id'], ['amount_minor' => 70000, 'currency' => 'USD']);
    _crm_project($s, 'Hold A', (int)_crm_stage($s, 'on_hold')['id'], ['amount_minor' => 3000, 'currency' => 'PLN']);
    _crm_project($s, 'Hold B', (int)_crm_stage($s, 'on_hold')['id'], ['amount_minor' => 2000, 'currency' => 'EUR']);
    _crm_project($s, 'Lost', (int)_crm_stage($s, 'lost')['id'], ['amount_minor' => 999999, 'currency' => 'PLN']);
    $pay = fn(string $label, int $amt, ?string $planned, ?string $paid = null) =>
        $s['payments']->create($s['admin'], $a, ['label' => $label, 'amount_minor' => $amt, 'planned_date' => $planned, 'paid_date' => $paid]);
    $pay('overdue', 1000, '2026-11-05');
    $pay('today', 2000, '2026-11-20');
    $pay('month end', 4000, '2026-11-30');
    $pay('next start', 8000, '2026-12-01');
    $pay('next end', 16000, '2026-12-31');
    $pay('later', 32000, '2027-01-01');
    $pay('received', 64000, '2026-11-01', '2026-11-03');
    $pay('received last month', 128000, '2026-10-01', '2026-10-31');
}

it('finance strip: every tile per currency, month boundaries, phases excluded, hold line', function () {
    $s = _crm_setup();
    try {
        _fs_seed($s);
        $r = _fs_strip($s)->build($s['admin'], '2026-11-20');
        assert_eq(['EUR' => 50000, 'PLN' => 100000], $r['active']);
        assert_eq(['USD' => 70000], $r['potential'], 'lost is not potential');
        assert_eq(['count' => 2, 'sums' => ['EUR' => 2000, 'PLN' => 3000]], $r['on_hold']);
        assert_eq(['PLN' => 1000], $r['overdue']);
        assert_eq(['PLN' => 6000], $r['expected_this_month'], 'today and month end, not the overdue');
        assert_eq(['PLN' => 24000], $r['expected_next_month'], 'first and last day of next month');
        assert_eq(['PLN' => 64000], $r['received_this_month'], 'paid last month stays out');
        $dec = _fs_strip($s)->build($s['admin'], '2026-12-31');
        assert_eq(['PLN' => 16000], $dec['expected_this_month'], 'year end window');
        assert_eq(['PLN' => 32000], $dec['expected_next_month'], 'next month is January');
    } finally { _de_cleanup($s); }
});

it('finance strip: manager and employee get nothing', function () {
    $s = _crm_setup();
    try {
        _fs_seed($s);
        assert_true(_fs_strip($s)->build($s['manager']) === null);
        assert_true(_fs_strip($s)->build($s['employee']) === null);
    } finally { _de_cleanup($s); }
});

it('finance strip view: per-currency lines, dash when empty, overdue danger only when non-zero, hint per tile', function () {
    $s = _crm_setup();
    try {
        $html = _fs_board($s, $s['admin'])->content();
        assert_true(str_contains($html, 'data-crm-finance'), 'strip rendered for admin even on an empty pipeline');
        assert_eq(7, substr_count($html, 'data-fin-tile='), 'seven tiles');
        assert_eq(7, substr_count($html, 'crm-fin__val--none'), 'empty tiles show a dash');
        assert_true(!str_contains($html, '0 PLN') && !str_contains($html, '0&nbsp;PLN'), 'no zero amounts');
        assert_true(!str_contains($html, 'crm-fin__hold'), 'no hold line without held projects');
        assert_true(!str_contains($html, 'crm-fin__tile--danger'));
        assert_eq(7, substr_count($html, 'data-tip'), 'one i hint per tile');
        _fs_seed($s);
        $html = _fs_board($s, $s['admin'])->content();
        assert_true(str_contains($html, 'crm-fin__tile--danger'), 'overdue is danger when non-zero');
        assert_true(str_contains($html, 'crm-fin__hold'), 'hold line');
        assert_true(str_contains($html, '50' . "\u{00A0}" . '000' . "\u{00A0}" . 'EUR') || str_contains($html, '500' . "\u{00A0}" . 'EUR'), 'EUR line');
        assert_true(str_contains($html, 'PLN'), 'PLN line');
    } finally { _de_cleanup($s); }
});

it('finance strip view: manager board has no strip in HTML', function () {
    $s = _crm_setup();
    try {
        _fs_seed($s);
        $html = _fs_board($s, $s['manager'])->content();
        foreach (['data-crm-finance', 'crm-fin', 'PLN', 'EUR', 'crm-finance.js'] as $needle) {
            assert_true(!str_contains($html, $needle), "manager HTML has $needle");
        }
        $plain = _cb_ctl($s, $s['admin'])->content();
        assert_true(!str_contains($plain, 'data-crm-finance'), 'controller without strip service renders none');
    } finally { _de_cleanup($s); }
});
