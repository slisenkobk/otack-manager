<?php
declare(strict_types=1);

// CRM C4: CrmProjectQuery (sums, next action, paging), inline client, board page, CrmMoney.

require_once __DIR__ . '/crm_board_helpers.php';

use App\Repository\CrmProjectQuery;
use App\Service\CrmMoney;

it('column sums: per currency, parked phases counted but never summed, manager gets no sums key', function () {
    $s = _crm_setup();
    try {
        $lead = _crm_stage($s, 'lead'); $lost = _crm_stage($s, 'lost'); $hold = _crm_stage($s, 'on_hold');
        _crm_project($s, 'A', (int)$lead['id'], ['amount_minor' => 1000, 'currency' => 'PLN']);
        _crm_project($s, 'B', (int)$lead['id'], ['amount_minor' => 2500, 'currency' => 'PLN']);
        _crm_project($s, 'C', (int)$lead['id'], ['amount_minor' => 900, 'currency' => 'EUR']);
        _crm_project($s, 'D', (int)$lost['id'], ['amount_minor' => 9999, 'currency' => 'PLN']);
        _crm_project($s, 'E', (int)$hold['id'], ['amount_minor' => 5555, 'currency' => 'USD']);
        $q = new CrmProjectQuery($s['pdo']);
        $cols = [];
        foreach ($q->board($s['admin']) as $c) $cols[(int)$c['stage']['id']] = $c;
        assert_eq(3, $cols[(int)$lead['id']]['total']);
        assert_eq(['EUR' => 900, 'PLN' => 3500], $cols[(int)$lead['id']]['sums']);
        assert_eq([1, []], [$cols[(int)$lost['id']]['total'], $cols[(int)$lost['id']]['sums']]);
        assert_eq([1, []], [$cols[(int)$hold['id']]['total'], $cols[(int)$hold['id']]['sums']]);
        foreach ($q->board($s['manager']) as $c) assert_true(!array_key_exists('sums', $c), 'manager column has sums');
        assert_true(!array_key_exists('sums', $q->columnSummary($s['manager'], (int)$lead['id'])));
    } finally { _de_cleanup($s); }
});

it('card: next action urgency (overdue/today/upcoming), payment state for admins only', function () {
    $s = _crm_setup();
    try {
        $active = _crm_stage($s, 'active');
        $pid = _crm_project($s, 'Pay', (int)$active['id'], ['amount_minor' => 10000, 'currency' => 'PLN']);
        _cb_member($s, $pid, $s['manager']);
        $today = \App\Service\CrmFinance::today();
        $past = (new DateTimeImmutable($today))->modify('-3 days')->format('Y-m-d');
        $future = (new DateTimeImmutable($today))->modify('+5 days')->format('Y-m-d');
        $s['reminders']->create($s['admin'], $pid, (int)$s['admin']['id'], 'Call back', $future);
        $s['reminders']->create($s['admin'], $pid, (int)$s['admin']['id'], 'Send invoice', $past);
        $q = new CrmProjectQuery($s['pdo']);
        $card = $q->card($s['admin'], $pid);
        assert_eq(['Send invoice', 'overdue', 3], [$card['next_action']['text'], $card['next_action']['urgency'], $card['next_action']['days']]);
        assert_eq('expected', $card['payment_status']);
        $s['payments']->create($s['admin'], $pid, ['label' => 'Adv', 'amount_minor' => 4000, 'paid_date' => $today]);
        assert_eq('partial', $q->card($s['admin'], $pid)['payment_status']);
        $s['payments']->create($s['admin'], $pid, ['label' => 'Rest', 'amount_minor' => 6000, 'paid_date' => $today]);
        assert_eq('paid', $q->card($s['admin'], $pid)['payment_status']);
        $mc = $q->card($s['manager'], $pid);
        assert_true(!array_key_exists('payment_status', $mc) && !array_key_exists('amount_minor', $mc) && !array_key_exists('currency', $mc));
        assert_eq('Send invoice', $mc['next_action']['text'], 'manager still sees reminders');
        assert_eq('today', CrmProjectQuery::urgency(['text' => 'x', 'due_date' => $today], $today)['urgency']);
        assert_eq('upcoming', CrmProjectQuery::urgency(['text' => 'x', 'due_date' => $future], $today)['urgency']);
    } finally { _de_cleanup($s); }
});

it('paging: 30 cards per column, "show more" offset, manager scope, unknown stage 404', function () {
    $s = _crm_setup();
    try {
        $lead = _crm_stage($s, 'lead');
        $ids = [];
        for ($i = 1; $i <= 35; $i++) {
            $ids[] = _crm_project($s, sprintf('Card %02d', $i), (int)$lead['id']);
        }
        $q = new CrmProjectQuery($s['pdo']);
        $col = null;
        foreach ($q->board($s['admin']) as $c) if ((int)$c['stage']['id'] === (int)$lead['id']) $col = $c;
        assert_eq([35, 30, true], [$col['total'], count($col['cards']), $col['has_more']]);
        assert_eq($ids[0], (int)$col['cards'][0]['project_id'], 'board order');
        $html = _cb_ctl($s, $s['admin'])->content();
        assert_eq(30, substr_count($html, 'data-card '), 'page renders 30 cards');
        assert_true(str_contains($html, 'data-more data-offset="30"') && !str_contains($html, 'data-more data-offset="30" hidden'), 'Show more visible');
        [$st, $j] = _cb_call($s, $s['admin'], 'stageCards', [], ['id' => (string)$lead['id']], ['offset' => '30']);
        assert_eq([200, array_slice($ids, 30), 35, false], [$st, $j['ids'], $j['next_offset'], $j['has_more']]);
        [, $j1] = _cb_call($s, $s['admin'], 'stageCards', [], ['id' => (string)$lead['id']], ['offset' => '0']);
        assert_eq([30, 30, true], [count($j1['ids']), $j1['next_offset'], $j1['has_more']]);
        assert_eq(404, _cb_call($s, $s['admin'], 'stageCards', [], ['id' => '99999'])[0]);
        _cb_member($s, $ids[3], $s['manager']);
        [, $jm] = _cb_call($s, $s['manager'], 'stageCards', [], ['id' => (string)$lead['id']], ['offset' => '0']);
        assert_eq([[$ids[3]], false], [$jm['ids'], $jm['has_more']]);
    } finally { _de_cleanup($s); }
});

it('inline client: created for the viewer (a manager sees his own), blank name 422', function () {
    $s = _crm_setup();
    try {
        [$st, $j] = _cb_call($s, $s['manager'], 'createClient', ['name' => '  New Co  ']);
        assert_eq([200, 'New Co'], [$st, $j['client']['name']]);
        $id = (int)$j['client']['id'];
        assert_true($s['clients']->findForViewer($id, $s['manager']) !== null);
        assert_true($s['clients']->findForViewer($id, $s['manager2']) === null, 'other manager does not see it');
        assert_eq('name_required', _cb_call($s, $s['manager'], 'createClient', ['name' => ' '])[1]['code']);
        $html = _cb_ctl($s, $s['manager'])->content();
        assert_true(str_contains($html, 'New Co'), 'client list in the modal');
    } finally { _de_cleanup($s); }
});

it('board page: columns in stage order, parked columns marked, ?project focus, phone switcher', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'Focus me', (int)_crm_stage($s, 'active')['id']);
        $html = _cb_ctl($s, $s['admin'])->content($pid);
        $stages = $s['stages']->listAll();
        assert_eq(count($stages), substr_count($html, 'data-col'), 'one column per stage');
        $pos = -1;
        foreach ($stages as $st) {
            $at = strpos($html, 'data-stage-id="' . $st['id'] . '" data-phase');
            assert_true($at !== false && $at > $pos, 'stage order ' . $st['name']);
            $pos = $at;
        }
        assert_true(str_contains($html, 'crm-col--parked'));
        assert_true(str_contains($html, 'data-focus="' . $pid . '"'));
        assert_true(str_contains($html, 'data-switcher') && str_contains($html, 'data-move-menu'));
        assert_true(str_contains($html, 'data-add-here'), 'empty columns have an add target');
    } finally { _de_cleanup($s); }
});

it('CrmMoney: locale separators, cents only when present, per-currency map largest first', function () {
    assert_eq("12,400\u{00A0}PLN", CrmMoney::format(1240000, 'PLN', 'en'));
    assert_eq("12\u{00A0}400\u{00A0}PLN", CrmMoney::format(1240000, 'PLN', 'pl'));
    assert_eq("1,234.56\u{00A0}EUR", CrmMoney::format(123456, 'EUR', 'en'));
    assert_eq("1\u{00A0}234,05\u{00A0}EUR", CrmMoney::format(123405, 'EUR', 'uk'));
    assert_eq(["500\u{00A0}EUR", "30\u{00A0}PLN"], CrmMoney::formatMap(['PLN' => 3000, 'EUR' => 50000, 'USD' => 0], 'en'));
    assert_eq([123450, 100, 1050, null, null, null], [CrmMoney::parseMajor('1234.5'), CrmMoney::parseMajor(1), CrmMoney::parseMajor("10,5"),
        CrmMoney::parseMajor('-1'), CrmMoney::parseMajor('1.234'), CrmMoney::parseMajor('')]);
    assert_eq(1234500, CrmMoney::parseMajor("12\u{00A0}345"));
});
