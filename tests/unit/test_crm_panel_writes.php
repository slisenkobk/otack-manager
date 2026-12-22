<?php
declare(strict_types=1);

// CRM C5a: panel writes — payments (admin only) and reminders (admin + manager member),
// each answering with the re-rendered section; records are addressed by their own id.
// Expected vs received money: test_crm_payment_receipt.php.

require_once __DIR__ . '/crm_panel_helpers.php';

it('payments: add, mark paid, unmark, delete; section totals follow; events written', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P', _crm_stage($s, 'active')['id'], ['amount_minor' => 100000, 'currency' => 'PLN']);
        $p = ['id' => (string)$pid];

        [$st, $j] = _cp_call($s, $s['admin'], 'paymentCreate', ['label' => 'Advance', 'amount' => '400', 'planned_date' => '2026-03-01'], $p);
        assert_eq(200, $st);
        assert_true(str_contains($j['html'], 'Advance') && str_contains($j['html'], 'data-action="pay"'), 'row with pay action');
        assert_true(str_contains($j['html'], 'data-pay-status="expected"'));
        assert_eq($pid, $j['board']['project_id']);
        $list = $s['payments']->listForProject($s['admin'], $pid);
        assert_eq(1, count($list));
        assert_eq(40000, (int)$list[0]['amount_minor']);
        $payId = (int)$list[0]['id'];

        [$st, $j] = _cp_call($s, $s['admin'], 'paymentPaid', ['paid_date' => '2026-03-02'], ['pid' => (string)$payId]);
        assert_eq(200, $st);
        assert_eq('2026-03-02', $s['payments']->findById($s['admin'], $payId)['paid_date']);
        assert_true(str_contains($j['html'], 'data-pay-status="partial"') && str_contains($j['html'], 'data-action="unpay"'));
        assert_true(str_contains($j['html'], '600'), 'remaining 600 shown');

        [$st, $j] = _cp_call($s, $s['admin'], 'paymentPaid', ['paid_date' => null], ['pid' => (string)$payId]);
        assert_eq(null, $s['payments']->findById($s['admin'], $payId)['paid_date'], 'unmarked');
        [$st] = _cp_call($s, $s['admin'], 'paymentPaid', [], ['pid' => (string)$payId]);
        assert_eq(422, $st, 'no date given: refused, not replaced with today');
        assert_eq(null, $s['payments']->findById($s['admin'], $payId)['paid_date']);

        // paid payment: delete refused, row stays, panel has no delete button on it
        [$st, $j] = _cp_call($s, $s['admin'], 'paymentPaid', ['paid_date' => '2026-03-02'], ['pid' => (string)$payId]);
        assert_true(!str_contains($j['html'], 'data-action="delete-payment"'), 'no delete button on a paid row');
        assert_true(!str_contains($j['html'], 'data-confirm-paid'));
        [$st, $j] = _cp_call($s, $s['admin'], 'paymentDelete', [], ['pid' => (string)$payId]);
        assert_eq(409, $st);
        assert_eq('crm_payment_paid', $j['code']);
        assert_eq(t('crm.error.crm_payment_paid'), $j['error']);
        assert_eq(1, count($s['payments']->listForProject($s['admin'], $pid)), 'row still exists');
        // unmark, then delete works (and the unpaid row keeps its delete button)
        [$st, $j] = _cp_call($s, $s['admin'], 'paymentPaid', ['paid_date' => null], ['pid' => (string)$payId]);
        assert_true(str_contains($j['html'], 'data-action="delete-payment"'), 'unpaid row has delete');
        [$st, $j] = _cp_call($s, $s['admin'], 'paymentDelete', [], ['pid' => (string)$payId]);
        assert_eq(200, $st);
        assert_eq(0, count($s['payments']->listForProject($s['admin'], $pid)));
        assert_true(str_contains($j['html'], 'data-empty'));
        $ev = _cp_events($s, $pid);
        foreach (['added', 'paid', 'unpaid', 'deleted'] as $a) assert_true(in_array('crm.finance.payment_' . $a, $ev, true), "event $a");

        foreach ([['paymentCreate', ['label' => '', 'amount' => '1'], 'label'], ['paymentCreate', ['label' => 'x', 'amount' => 'zz'], 'amount'],
                  ['paymentCreate', ['label' => 'x', 'amount' => '1', 'planned_date' => 'bad'], 'planned_date']] as [$a, $b, $f]) {
            [$st, $j] = _cp_call($s, $s['admin'], $a, $b, $p);
            assert_eq(422, $st, $f);
            assert_eq($f, $j['field']);
        }
        [$st] = _cp_call($s, $s['admin'], 'paymentPaid', [], ['pid' => '9999']);
        assert_eq(404, $st);
    } finally { _de_cleanup($s); }
});

it('payments: manager (member or not) gets 403 on every payment endpoint and nothing changes', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P', null, ['amount_minor' => 5000]);
        _cp_member($s, $pid, $s['manager']);
        $payId = $s['payments']->create($s['admin'], $pid, ['label' => 'L', 'amount_minor' => 100]);
        foreach ([$s['manager'], $s['manager2']] as $m) {
            [$st] = _cp_call($s, $m, 'paymentCreate', ['label' => 'x', 'amount' => '1'], ['id' => (string)$pid]);
            assert_eq(403, $st);
            foreach (['paymentPaid', 'paymentDelete'] as $a) {
                [$st, , $raw] = _cp_call($s, $m, $a, [], ['pid' => (string)$payId]);
                assert_eq(403, $st, $a);
                assert_true(!str_contains($raw, '100'), 'no amounts in the error');
            }
        }
        $row = $s['payments']->findById($s['admin'], $payId);
        assert_eq(null, $row['paid_date']);
        assert_eq(1, count($s['payments']->listForProject($s['admin'], $pid)));
    } finally { _de_cleanup($s); }
});

it('reminders: add, done, undo, delete; open sorted earliest first with urgency; done collapsed', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P');
        _cp_member($s, $pid, $s['manager']);
        $p = ['id' => (string)$pid];
        $today = \App\Service\CrmFinance::today();

        [$st, $j] = _cp_call($s, $s['manager'], 'reminderCreate', ['text' => 'Later one', 'due_date' => '2999-01-01'], $p);
        assert_eq(200, $st);
        [$st, $j] = _cp_call($s, $s['manager'], 'reminderCreate', ['text' => 'Overdue one', 'due_date' => '2001-01-01', 'user_id' => (int)$s['manager']['id']], $p);
        assert_eq(200, $st);
        assert_true(strpos($j['html'], 'Overdue one') < strpos($j['html'], 'Later one'), 'earliest first');
        assert_true(str_contains($j['html'], 'data-urgency="overdue"') && str_contains($j['html'], 'data-urgency="upcoming"'));
        [$st, $j] = _cp_call($s, $s['manager'], 'reminderCreate', ['text' => 'Today one', 'due_date' => $today], $p);
        assert_true(str_contains($j['html'], 'data-urgency="today"'));

        $rows = $s['reminders']->listForProject($pid);
        $rid = (int)array_values(array_filter($rows, fn($r) => $r['text'] === 'Overdue one'))[0]['id'];
        [$st, $j] = _cp_call($s, $s['manager'], 'reminderDone', ['done' => true], ['rid' => (string)$rid]);
        assert_eq(200, $st);
        assert_true($s['reminders']->findById($rid)['done_at'] !== null);
        assert_true(str_contains($j['html'], 'data-reminders-done') && str_contains($j['html'], 'data-action="reminder-undo"'));
        [$st, $j] = _cp_call($s, $s['manager'], 'reminderDone', ['done' => false], ['rid' => (string)$rid]);
        assert_eq(null, $s['reminders']->findById($rid)['done_at']);
        [$st, $j] = _cp_call($s, $s['manager'], 'reminderDelete', [], ['rid' => (string)$rid]);
        assert_eq(200, $st);
        assert_eq(null, $s['reminders']->findById($rid));
        $ev = _cp_events($s, $pid);
        foreach (['added', 'done', 'reopened', 'deleted'] as $a) assert_true(in_array('crm.reminder_' . $a, $ev, true), "event $a");

        [$st, $j] = _cp_call($s, $s['manager'], 'reminderCreate', ['text' => '', 'due_date' => $today], $p);
        assert_eq(422, $st); assert_eq('text', $j['field']);
        [$st, $j] = _cp_call($s, $s['manager'], 'reminderCreate', ['text' => 'x', 'due_date' => 'bad'], $p);
        assert_eq(422, $st); assert_eq('due_date', $j['field']);
        [$st, $j] = _cp_call($s, $s['manager'], 'reminderCreate', ['text' => 'x', 'due_date' => $today, 'user_id' => (int)$s['manager2']['id']], $p);
        assert_eq(422, $st); assert_eq('user_id', $j['field']);
    } finally { _de_cleanup($s); }
});

it('reminders: non-member manager 403 on create/done/delete; a reminder is checked by its own project', function () {
    $s = _crm_setup();
    try {
        $mine = _crm_project($s, 'Mine');
        $foreign = _crm_project($s, 'Foreign');
        _cp_member($s, $mine, $s['manager']);
        $rid = $s['reminders']->create($s['admin'], $foreign, (int)$s['admin']['id'], 'Secret', '2026-01-01');
        [$st] = _cp_call($s, $s['manager'], 'reminderCreate', ['text' => 'x', 'due_date' => '2026-01-01'], ['id' => (string)$foreign]);
        assert_eq(403, $st);
        foreach ([['reminderDone', ['done' => true]], ['reminderDelete', []]] as [$a, $b]) {
            [$st, , $raw] = _cp_call($s, $s['manager'], $a, $b, ['rid' => (string)$rid]);
            assert_eq(403, $st, $a);
            assert_true(!str_contains($raw, 'Secret'));
        }
        assert_eq(null, $s['reminders']->findById($rid)['done_at']);
        [$st] = _cp_call($s, $s['manager'], 'reminderDone', ['done' => true], ['rid' => '9999']);
        assert_eq(404, $st);
        [$st] = _cp_call($s, $s['employee'], 'reminderDone', ['done' => true], ['rid' => (string)$rid]);
        assert_eq(403, $st);
    } finally { _de_cleanup($s); }
});

it('rejects non-scalar bodies, zero payments, bad done flags and non-members as recipients', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P');
        _cp_member($s, $pid, $s['manager']);
        _cp_member($s, $pid, $s['employee']);
        $p = ['id' => (string)$pid];
        foreach ([['label' => ['x'], 'amount' => '1'], ['label' => 'x', 'amount' => ['1']], ['label' => 'x', 'amount' => '1', 'planned_date' => ['a']]] as $b) {
            [$st, $j] = _cp_call($s, $s['admin'], 'paymentCreate', $b, $p);
            assert_eq(422, $st);
            assert_true(isset($j['field']));
        }
        foreach (['0', '0.00'] as $zero) {
            [$st, $j] = _cp_call($s, $s['admin'], 'paymentCreate', ['label' => 'x', 'amount' => $zero], $p);
            assert_eq(422, $st); assert_eq('invalid_amount', $j['code']);
        }
        assert_eq(0, count($s['payments']->listForProject($s['admin'], $pid)));

        foreach ([['text' => ['a'], 'due_date' => '2026-01-01'], ['text' => 'x', 'due_date' => ['2026']], ['text' => 'x', 'due_date' => '2026-01-01', 'user_id' => [1]]] as $b) {
            [$st] = _cp_call($s, $s['manager'], 'reminderCreate', $b, $p);
            assert_eq(422, $st);
        }
        foreach ([(int)$s['employee']['id'], (int)$s['manager2']['id']] as $uid) {
            [$st, $j] = _cp_call($s, $s['admin'], 'reminderCreate', ['text' => 'x', 'due_date' => '2026-01-01', 'user_id' => $uid], $p);
            assert_eq(422, $st); assert_eq('invalid_user', $j['code']);
        }
        assert_eq(0, count($s['reminders']->listForProject($pid)));

        $rid = $s['reminders']->create($s['admin'], $pid, (int)$s['admin']['id'], 'R', '2026-01-01');
        [$st, $j] = _cp_call($s, $s['admin'], 'reminderDone', ['done' => 'false'], ['rid' => (string)$rid]);
        assert_eq(200, $st);
        assert_eq(null, $s['reminders']->findById($rid)['done_at'], '"false" is false');
        [$st, $j] = _cp_call($s, $s['admin'], 'reminderDone', ['done' => 'maybe'], ['rid' => (string)$rid]);
        assert_eq(422, $st); assert_eq('done', $j['field']);
        [$st] = _cp_call($s, $s['admin'], 'reminderDone', ['done' => ['x']], ['rid' => (string)$rid]);
        assert_eq(422, $st);
    } finally { _de_cleanup($s); }
});

it('manager history hides crm.finance events; manager reminder responses carry no column sums', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P', _crm_stage($s, 'active')['id']);
        _cp_member($s, $pid, $s['manager']);
        $p = ['id' => (string)$pid];
        _cp_call($s, $s['admin'], 'paymentCreate', ['label' => 'Secret pay', 'amount' => '50'], $p);
        _cp_call($s, $s['admin'], 'field', ['field' => 'amount', 'value' => '777'], $p);
        _cp_call($s, $s['admin'], 'field', ['field' => 'deadline', 'value' => '2026-06-06'], $p);
        assert_true(in_array('crm.finance.payment_added', _cp_events($s, $pid), true) && in_array('crm.finance.amount_changed', _cp_events($s, $pid), true));

        [, , $raw] = _cp_call($s, $s['manager'], 'panel', [], $p);
        assert_true(str_contains($raw, 'Deadline'), 'non-money change is visible');
        foreach (['Secret pay', 'added a payment', 'changed the project amount', '777', 'Amount'] as $n) assert_true(!str_contains($raw, $n), "manager history leaks $n");
        [, $json, $raw] = _cp_call($s, $s['admin'], 'panel', [], $p);
        assert_true(str_contains($raw, 'Secret pay'), 'admin sees payment event');

        [$st, $j, $raw] = _cp_call($s, $s['manager'], 'reminderCreate', ['text' => 'x', 'due_date' => '2026-01-01'], $p);
        assert_eq(200, $st);
        assert_true(isset($j['board']['column']) && !isset($j['board']['column']['sums']) && !isset($j['board']['column']['sums_text']), 'no sums for manager');
    } finally { _de_cleanup($s); }
});
