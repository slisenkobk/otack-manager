<?php
declare(strict_types=1);

// CRM C5a: pipeline side panel — panel HTML (access, money split, tabs), blur-save
// of one field, history feed. Payments and reminders: test_crm_panel_writes.php.

require_once __DIR__ . '/crm_panel_helpers.php';

it('admin gets the panel with amount, payments, reminders, tasks and files; manager member gets it without money', function () {
    $s = _crm_setup();
    try {
        $client = $s['clients']->create(['name' => 'Acme'], (int)$s['admin']['id']);
        $pid = _crm_project($s, 'Panel project', null, ['amount_minor' => 987654, 'currency' => 'EUR', 'client_id' => $client]);
        _cp_member($s, $pid, $s['manager']);
        _cp_tasks($s, $pid);
        $s['payments']->create($s['admin'], $pid, ['label' => 'Advance 30pct', 'amount_minor' => 300000, 'paid_date' => '2026-01-02']);
        $s['reminders']->create($s['admin'], $pid, (int)$s['admin']['id'], 'Call the client', '2026-12-01');

        [$status, $json] = _cp_call($s, $s['admin'], 'panel', [], ['id' => (string)$pid]);
        assert_eq(200, $status);
        $h = $json['html'];
        foreach (['data-crm-panel', 'role="tablist"', 'data-panel-tab="history"', 'data-panel-pane="files"', 'data-panel-field="deadline"',
                  'data-panel-field="amount"', 'data-panel-payments', 'Advance 30pct', '9,876.54', 'data-total="remaining"',
                  'data-panel-reminders', 'Call the client', 'Open task', 'data-open-count="1"', 'data-attach-input', 'Panel project'] as $needle) {
            assert_true(str_contains($h, $needle), "admin panel lacks $needle");
        }
        assert_true(str_contains($h, 'href="/projects/' . $pid . '"'), 'title links to the project page');

        [$status, $json, $raw] = _cp_call($s, $s['manager'], 'panel', [], ['id' => (string)$pid]);
        assert_eq(200, $status);
        assert_true(str_contains($json['html'], 'Call the client'), 'manager sees reminders');
        assert_true(str_contains($json['html'], 'data-panel-field="deadline"'));
        foreach (['Advance 30pct', '9876', '9,876', '987654', 'EUR', 'data-panel-payments', 'data-panel-field="amount"',
                  'data-panel-field="currency"', 'crm-pay', 'data-total', 'name="amount"'] as $needle) {
            assert_true(!str_contains($raw, $needle), "manager response contains $needle");
        }
    } finally { _de_cleanup($s); }
});

it('manager non-member 403, non-client project 404, employee and anonymous denied', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P');
        $plain = $s['services']['projects']->create('Plain', null, (int)$s['admin']['id']);
        [$status] = _cp_call($s, $s['manager'], 'panel', [], ['id' => (string)$pid]);
        assert_eq(403, $status, 'non-member manager');
        [$status] = _cp_call($s, $s['admin'], 'panel', [], ['id' => (string)$plain]);
        assert_eq(404, $status, 'not a client project');
        [$status] = _cp_call($s, $s['admin'], 'panel', [], ['id' => '99999']);
        assert_eq(404, $status, 'unknown project');
        _cp_member($s, $pid, $s['employee']);
        foreach ([$s['employee'], null] as $u) {
            foreach ([['panel', []], ['field', ['field' => 'deadline', 'value' => '2026-01-01']],
                      ['paymentCreate', ['label' => 'x', 'amount' => '1']], ['reminderCreate', ['text' => 'x', 'due_date' => '2026-01-01']]] as [$action, $body]) {
                [$status] = _cp_call($s, $u, $action, $body, ['id' => (string)$pid]);
                assert_eq(403, $status, $action . ' for ' . ($u['role'] ?? 'anon'));
            }
        }
        assert_eq(null, $s['crm']->findRaw($pid)['deadline'], 'nothing written');
    } finally { _de_cleanup($s); }
});

it('field save: valid values are saved with an event, the board gets a fresh card', function () {
    $s = _crm_setup();
    try {
        $client = $s['clients']->create(['name' => 'Acme'], (int)$s['admin']['id']);
        $other = $s['clients']->create(['name' => 'Other'], (int)$s['admin']['id']);
        $contact = $s['contacts']->create($client, ['name' => 'Ann']);
        $pid = _crm_project($s, 'P');
        $call = fn(string $f, $v) => _cp_call($s, $s['admin'], 'field', ['field' => $f, 'value' => $v], ['id' => (string)$pid]);

        [$st, $j] = $call('deadline', '2026-12-31');
        assert_eq(200, $st);
        assert_eq(true, $j['changed']);
        assert_eq('2026-12-31', $j['value']);
        assert_eq('31.12.2026', $j['display']);
        assert_true(!isset($j['board']), 'deadline is not on the card');
        assert_eq('2026-12-31', $s['crm']->findRaw($pid)['deadline']);
        assert_true(in_array('crm.updated', _cp_events($s, $pid), true), 'event written');

        [$st, $j] = $call('url_live', 'https://example.com');
        assert_eq(200, $st);
        assert_eq('https://example.com', $s['crm']->findRaw($pid)['url_live']);

        [$st, $j] = $call('client_id', (string)$client);
        assert_eq('Acme', $j['display']);
        assert_eq($client, $j['value']);
        assert_true(str_contains($j['board']['card_html'], 'Acme'), 'card refreshed');
        assert_eq($pid, $j['board']['project_id']);
        assert_eq([['id' => $contact, 'name' => 'Ann']], $j['contacts']);

        [$st, $j] = $call('contact_id', (string)$contact);
        assert_eq(200, $st);
        assert_eq('Ann', $j['display']);

        [$st, $j] = $call('client_id', (string)$other);
        assert_eq(['contact_id' => null], $j['reset'], 'contact of the old client is reset');
        assert_eq(null, $s['crm']->findRaw($pid)['contact_id']);

        [$st, $j] = $call('amount', '1 234,50');
        assert_eq(200, $st);
        assert_eq(123450, $s['crm']->findRaw($pid)['amount_minor']);
        assert_eq(1234.5, $j['value']);
        assert_true(isset($j['board']['column']['sums_text']), 'admin gets column sums');
        [$st, $j] = $call('currency', 'USD');
        assert_eq('USD', $s['crm']->findRaw($pid)['currency']);

        [$st, $j] = $call('deadline', '2026-12-31');
        assert_eq(false, $j['changed'], 'same value is not a change');
        $n = count(array_keys(_cp_events($s, $pid), 'crm.updated'));
        $call('deadline', '2026-12-31');
        assert_eq($n, count(array_keys(_cp_events($s, $pid), 'crm.updated')), 'no event for a no-op');
    } finally { _de_cleanup($s); }
});

it('field save errors: bad date / URL / foreign contact / amount 422 with field, unknown field 422, manager money 403', function () {
    $s = _crm_setup();
    try {
        $c1 = $s['clients']->create(['name' => 'A'], (int)$s['admin']['id']);
        $c2 = $s['clients']->create(['name' => 'B'], (int)$s['admin']['id']);
        $foreign = $s['contacts']->create($c2, ['name' => 'Bob']);
        $pid = _crm_project($s, 'P', null, ['client_id' => $c1]);
        _cp_member($s, $pid, $s['manager']);
        $s['pending'] = $s['services']['users']->create('pend@x', 'h', 'Pending');
        _cp_member($s, $pid, $s['services']['users']->findById($s['pending']));
        $p = ['id' => (string)$pid];
        foreach ([['deadline', 'not-a-date', 'invalid_date'], ['deadline', '2026-02-31', 'invalid_date'], ['url_brief', 'ftp://x', 'invalid_url'], ['url_live', 'javascript:alert(1)', 'invalid_url'],
                  ['contact_id', (string)$foreign, 'invalid_contact'], ['type_id', '9999', 'invalid_type'], ['owner_id', '9999', 'invalid_owner'], ['owner_id', (string)$s['pending'], 'invalid_owner'],
                  ['amount', 'abc', 'invalid_amount'], ['amount', '-5', 'invalid_amount'], ['currency', 'XXX', 'invalid_currency']] as [$f, $v, $code]) {
            [$st, $j] = _cp_call($s, $s['admin'], 'field', ['field' => $f, 'value' => $v], $p);
            assert_eq(422, $st, "$f=$v");
            assert_eq($code, $j['code'], "$f=$v");
            assert_eq($f, $j['field'], "$f field");
        }
        [$st, $j] = _cp_call($s, $s['admin'], 'field', ['field' => 'stage_id', 'value' => '1'], $p);
        assert_eq(422, $st, 'stage goes through /move');
        [$st, $j] = _cp_call($s, $s['admin'], 'field', ['field' => 'nope', 'value' => 'x'], $p);
        assert_eq(422, $st);
        assert_eq('nope', $j['field']);
        [$st, $j] = _cp_call($s, $s['admin'], 'field', ['field' => 'deadline', 'value' => ['x']], $p);
        assert_eq(422, $st, 'non-scalar value');
        foreach (['amount', 'currency'] as $f) {
            [$st] = _cp_call($s, $s['manager'], 'field', ['field' => $f, 'value' => $f === 'amount' ? '10' : 'EUR'], $p);
            assert_eq(403, $st, "manager $f");
        }
        assert_eq(0, (int)$s['crm']->findRaw($pid)['amount_minor']);
        [$st, $j, $raw] = _cp_call($s, $s['manager'], 'field', ['field' => 'deadline', 'value' => '2026-05-05'], $p);
        assert_eq(200, $st, 'manager may edit non-money fields');
        assert_true(!isset($j['board']['column']['sums']) && !str_contains($raw, 'EUR'), 'no money for manager');
        [$st, $j] = _cp_call($s, $s['manager'], 'field', ['field' => 'client_id', 'value' => (string)$c2], $p);
        assert_eq(422, $st, 'a manager cannot attach a client outside their scope');
        assert_eq('client_id', $j['field']);
    } finally { _de_cleanup($s); }
});

it('history shows a stage move and a field change once each, newest first', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P');
        $to = null;
        foreach ($s['stages']->listAll() as $st) if ((int)$st['id'] !== (int)$s['crm']->findRaw($pid)['stage_id']) { $to = $st; break; }
        $s['crm']->moveToStage($pid, (int)$to['id'], null, (int)$s['admin']['id']);
        $s['services']['domain_events']->projectStageChanged($s['admin'], $pid, 'P', ['name' => 'x'], $to);
        sleep(1);
        _cp_call($s, $s['admin'], 'field', ['field' => 'deadline', 'value' => '2026-08-08'], ['id' => (string)$pid]);

        [, $json] = _cp_call($s, $s['admin'], 'panel', [], ['id' => (string)$pid]);
        $h = substr($json['html'], strpos($json['html'], 'data-panel-history'));
        assert_eq(3, substr_count($h, 'crm-panel__history-item'), 'entered + moved + deadline, nothing twice');
        assert_eq(1, substr_count($h, 'moved from'), 'the stage move appears once');
        assert_eq(1, substr_count($h, 'entered the pipeline'));
        assert_eq(1, substr_count($h, 'Deadline'));
        $pos = fn(string $n) => strpos($h, $n);
        assert_true($pos('Deadline') < $pos('moved from') && $pos('moved from') < $pos('entered the pipeline'), 'newest first');
    } finally { _de_cleanup($s); }
});

it('long history goes by 50; the tasks tab counts every task and links to the board', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'Long');
        $add = $s['pdo']->prepare("INSERT INTO activity_log (event, actor_id, project_id, summary, created_at) VALUES ('crm.updated', ?, ?, '', ?)");
        for ($i = 0; $i < 60; $i++) $add->execute([(int)$s['admin']['id'], $pid, sprintf('2026-01-01 10:%02d:00', $i)]);
        $s['services']['columns']->seedDefaults($pid);
        $col = (int)$s['services']['columns']->listForProject($pid)[1]['id'];
        for ($i = 0; $i < 103; $i++) $s['services']['tasks']->create($pid, $col, "T$i", (int)$s['admin']['id']);
        $rows = fn(string $h) => substr_count($h, 'crm-panel__history-item');

        $h = _cp_call($s, $s['admin'], 'panel', [], ['id' => (string)$pid])[1]['html'];
        assert_eq(50, $rows($h));
        assert_true(str_contains($h, 'data-history-more="100"'));
        assert_eq(100, substr_count($h, 'crm-panel__task-title'));
        assert_true(str_contains($h, 'data-tasks-more') && str_contains($h, '(103)'));
    } finally { _de_cleanup($s); }
});
