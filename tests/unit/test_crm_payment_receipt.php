<?php
declare(strict_types=1);

// Expected vs received money: a new payment is always expected, the receipt is a separate
// dated and reversible step, and the "Approved, awaiting payment" tile (CrmFinance::awaitingPayment).

require_once __DIR__ . '/crm_panel_helpers.php';

use App\Controller\CrmAnalyticsController;
use App\Repository\CrmAnalyticsQuery;
use App\Service\{CrmFinance, CrmFinanceStrip};

function _pr_p(int $id, string $phase, int $amount, string $cur = 'PLN', string $status = 'active'): array
{
    return ['project_id' => $id, 'phase' => $phase, 'amount_minor' => $amount, 'currency' => $cur, 'project_status' => $status];
}
function _pr_pay(int $pid, int $amount, ?string $paid, ?string $cur = null): array
{
    return ['project_id' => $pid, 'amount_minor' => $amount, 'planned_date' => '2026-12-01', 'paid_date' => $paid] + ($cur !== null ? ['currency' => $cur] : []);
}
function _pr_strip(array $s, ?array $user = null): ?array
{
    return (new CrmFinanceStrip($s['crm'], $s['payments']))->build($user ?? $s['admin']);
}
function _pr_strip_html(array $strip): string
{
    return _de_view()->render('crm/finance-strip', ['strip' => $strip, 'locale' => 'en']);
}

it('awaiting payment: active phase only, archived out, partial payments subtracted whatever their date', function () {
    $projects = [_pr_p(1, 'active', 10000), _pr_p(2, 'lead', 500), _pr_p(3, 'won', 700), _pr_p(4, 'on_hold', 900),
        _pr_p(5, 'lost', 1100), _pr_p(6, 'active', 1300, 'PLN', 'archived')];
    assert_eq(['PLN' => 10000], CrmFinance::awaitingPayment($projects, []));
    $pays = [_pr_pay(1, 3000, '2024-01-05'), _pr_pay(1, 1000, '2026-12-01'), _pr_pay(1, 4000, null), _pr_pay(3, 200, '2026-12-01')];
    assert_eq(['PLN' => 6000], CrmFinance::awaitingPayment($projects, $pays), 'expected payments are not subtracted');
});

it('awaiting payment: overpaid is zero and does not lower other projects; no budget adds nothing', function () {
    $projects = [_pr_p(1, 'active', 1000), _pr_p(2, 'active', 5000), _pr_p(3, 'active', 0)];
    $pays = [_pr_pay(1, 1800, '2026-12-01'), _pr_pay(3, 400, '2026-12-01')];
    assert_eq(['PLN' => 5000], CrmFinance::awaitingPayment($projects, $pays));
    assert_eq([], CrmFinance::awaitingPayment([$projects[0], $projects[2]], $pays), 'nothing left: no zero line');
});

it('awaiting payment: currencies apart; a payment in another currency than the budget is not subtracted', function () {
    $projects = [_pr_p(1, 'active', 1000, 'PLN'), _pr_p(2, 'active', 700, 'EUR'), _pr_p(3, 'active', 300, 'EUR')];
    $pays = [_pr_pay(1, 400, '2026-12-01', 'PLN'), _pr_pay(1, 500, '2026-12-01', 'EUR'), _pr_pay(2, 100, '2026-12-01', 'EUR')];
    assert_eq(['EUR' => 900, 'PLN' => 600], CrmFinance::awaitingPayment($projects, $pays));
    $r = CrmFinance::summary($projects, $pays, '2026-12-20');
    assert_eq(['EUR' => 900, 'PLN' => 600], $r['awaiting_payment']);
    assert_eq(['EUR' => 600, 'PLN' => 400], $r['received_this_month'], 'received keeps the payment currency');
});

it('month of receipt follows the app timezone, not UTC', function () {
    $now = new DateTimeImmutable('2026-11-30T22:30:00Z');
    $kyiv = CrmFinance::today(new DateTimeZone('Europe/Kyiv'), $now);
    assert_eq(['2026-12-01', '2026-11-30'], [$kyiv, CrmFinance::today(new DateTimeZone('UTC'), $now)]);
    $r = fn(string $paid) => CrmFinance::summary([_pr_p(1, 'active', 1000)], [_pr_pay(1, 400, $paid)], $kyiv)['received_this_month'];
    assert_eq([['PLN' => 400], []], [$r('2026-12-01'), $r('2026-11-30')]);
});

it('new payment is expected even with a paid_date in the request; the budget never counts as received', function () {
    $s = _crm_setup();
    try {
        $today = CrmFinance::today();
        $pid = _crm_project($s, 'Site', (int)_crm_stage($s, 'active')['id'], ['amount_minor' => 100000, 'currency' => 'PLN']);
        assert_eq([[], ['PLN' => 100000]], [_pr_strip($s)['received_this_month'], _pr_strip($s)['awaiting_payment']]);

        [$st, $j] = _cp_call($s, $s['admin'], 'paymentCreate', ['label' => 'Advance', 'amount' => '400', 'planned_date' => $today, 'paid_date' => $today], ['id' => (string)$pid]);
        assert_eq(200, $st);
        assert_eq(null, $s['payments']->listForProject($s['admin'], $pid)[0]['paid_date']);
        assert_true(str_contains($j['html'], 'data-payment-state="expected"') && !str_contains($j['html'], 'data-payment-state="received"'));
        assert_true((bool)preg_match('~data-payment-state="expected">.*?</i>' . preg_quote(t('crm.panel.payments.state_expected')) . '</span>~s', $j['html']), 'state in words');
        assert_true(!preg_match('~<input[^>]*type="date"[^>]*value="\d~', $j['html']), 'no date field is prefilled in the section');
        $r = _pr_strip($s);
        assert_eq([[], ['PLN' => 40000], ['PLN' => 100000]], [$r['received_this_month'], $r['expected_this_month'], $r['awaiting_payment']]);
    } finally { _de_cleanup($s); }
});

it('receipt: confirmed with an explicit date, moves the money, and is reversible', function () {
    $s = _crm_setup();
    try {
        $today = CrmFinance::today();
        $pid = _crm_project($s, 'Site <b>', (int)_crm_stage($s, 'active')['id'], ['amount_minor' => 100000, 'currency' => 'EUR']);
        $id = $s['payments']->create($s['admin'], $pid, ['label' => 'Advance', 'amount_minor' => 40000, 'planned_date' => $today]);
        $p = ['pid' => (string)$id];

        $tomorrow = (new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
        foreach ([[[], 'invalid_date'], [['paid_date' => ''], 'invalid_date'], [['paid_date' => 'soon'], 'invalid_date'],
                  [['paid_date' => ['x']], 'invalid_date'], [['paid_date' => $tomorrow], 'paid_date_future']] as [$body, $code]) {
            [$st, $j] = _cp_call($s, $s['admin'], 'paymentPaid', $body, $p);
            assert_eq([422, $code, 'paid_date'], [$st, $j['code'], $j['field']]);
            assert_true($j['error'] !== '' && $j['error'] !== 'crm.error.' . $code);
        }
        assert_eq(null, $s['payments']->findById($s['admin'], $id)['paid_date'], 'refused requests change nothing');

        [$st, $j] = _cp_call($s, $s['admin'], 'paymentPaid', ['paid_date' => $today], $p);
        assert_eq(200, $st);
        assert_true(str_contains($j['html'], 'data-payment-state="received"') && str_contains($j['html'], 'data-action="unpay"'));
        assert_true(str_contains($j['html'], 'data-project-name="Site &lt;b&gt;"') && str_contains($j['html'], 'data-today="' . $today . '"'), 'dialog facts, escaped');
        $r = _pr_strip($s);
        assert_eq([['EUR' => 40000], ['EUR' => 60000], []], [$r['received_this_month'], $r['awaiting_payment'], $r['expected_this_month']]);

        [$st, $j] = _cp_call($s, $s['admin'], 'paymentPaid', ['paid_date' => null], $p);
        assert_eq(200, $st);
        assert_true(str_contains($j['html'], 'data-payment-state="expected"'));
        $row = $s['payments']->findById($s['admin'], $id);
        assert_eq([null, $today], [$row['paid_date'], $row['planned_date']], 'the expected date survives');
        $r = _pr_strip($s);
        assert_eq([[], ['EUR' => 100000], ['EUR' => 40000]], [$r['received_this_month'], $r['awaiting_payment'], $r['expected_this_month']]);
    } finally { _de_cleanup($s); }
});

it('awaiting tile and analytics card: admin sees them, manager and employee get no money at all', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'Site', (int)_crm_stage($s, 'active')['id'], ['amount_minor' => 123400, 'currency' => 'USD']);
        _cp_member($s, $pid, $s['manager']);
        $id = $s['payments']->create($s['admin'], $pid, ['label' => 'A', 'amount_minor' => 3400, 'paid_date' => '2026-01-10']);
        $an = fn(array $u) => (new CrmAnalyticsController(_de_view(), $u, new CrmAnalyticsQuery($s['pdo']), $s['stages'], $s['payments']))->content(['period' => 'month']);
        assert_true(str_contains(_pr_strip_html(_pr_strip($s)), 'data-fin-tile="awaiting_payment"'));
        assert_true((bool)preg_match('~data-an-awaiting>.*?1,200\x{00A0}USD~su', $an($s['admin'])), '1234 − 34 on the analytics page');
        foreach (['manager', 'employee'] as $role) {
            assert_true(_pr_strip($s, $s[$role]) === null, "$role: no strip data");
            assert_eq('', $an($s[$role]), "$role: no analytics");
            [$st] = _cp_call($s, $s[$role], 'paymentPaid', ['paid_date' => '2026-01-11'], ['pid' => (string)$id]);
            assert_eq(403, $st);
        }
        [, , $raw] = _cp_call($s, $s['manager'], 'panel', [], ['id' => (string)$pid]);
        foreach (['data-payment-state', 'data-project-name', 'USD'] as $n) assert_true(!str_contains($raw, $n), "manager panel leaks $n");
        $s['services']['projects']->update($pid, ['status' => 'archived']);
        assert_eq([], _pr_strip($s)['awaiting_payment'], 'archived project is out of the strip');
        assert_true((bool)preg_match('~data-an-awaiting>.*?crm-an__big">—<~su', $an($s['admin'])), 'and out of analytics');
    } finally { _de_cleanup($s); }
});

it('on hold line: no separator without sums, sums after it otherwise, plural forms in every locale', function () {
    $line = function (array $projects): string {
        assert_true((bool)preg_match('~<p class="crm-fin__hold">(.*?)</p>~s', _pr_strip_html(CrmFinance::summary($projects, [], '2026-12-20')), $m));
        return html_entity_decode($m[1]);
    };
    assert_eq('On hold: 1 project', $line([_pr_p(1, 'on_hold', 0)]));
    assert_eq("On hold: 2 projects · 5\u{00A0}EUR", $line([_pr_p(1, 'on_hold', 0), _pr_p(2, 'on_hold', 500, 'EUR')]));
    foreach (['en', 'uk', 'pl'] as $l) {
        $cat = require dirname(__DIR__, 2) . "/system/i18n/$l.php";
        assert_eq($l === 'en' ? ['one', 'other'] : ['one', 'few', 'many'], array_keys($cat['crm.finance.on_hold']));
        foreach ($cat['crm.finance.on_hold'] as $f) assert_true(!str_contains($f, '·') && !str_contains($f, ':sums'), "$l: $f");
    }
});
