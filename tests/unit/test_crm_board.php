<?php
declare(strict_types=1);

// CRM C4: pipeline board — CrmBoardController endpoints: access (employee 403,
// manager scope, no money for managers), move + history, new project, add existing.
// Query/paging/page/CrmMoney: test_crm_board_query.php.

require_once __DIR__ . '/crm_board_helpers.php';

use App\Http\Request;
use App\Repository\CrmProjectQuery;
use App\Service\CrmMoney;

it('employee and anonymous get 403 everywhere; the page is refused', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P');
        _cb_member($s, $pid, $s['employee']);
        $stage = _crm_stage($s, 'lead');
        $calls = [
            ['move', ['stage_id' => $stage['id']], ['id' => (string)$pid]], ['enroll', [], ['id' => (string)$pid]],
            ['createProject', ['name' => 'X'], []], ['createClient', ['name' => 'X'], []],
            ['candidates', [], []], ['stageCards', [], ['id' => (string)$stage['id']]],
        ];
        foreach ([$s['employee'], null] as $u) {
            foreach ($calls as [$action, $body, $params]) {
                [$status, $json] = _cb_call($s, $u, $action, $body, $params);
                assert_eq(403, $status, $action);
            }
            [, $out] = _de_with_body([], fn() => _cb_ctl($s, $u)->index(new Request('GET', '/crm', [], [], [], [], []), []));
            assert_true(str_contains($out, '403'), 'page refused');
            assert_true(!str_contains($out, 'data-crm-board'), 'no board for ' . ($u['role'] ?? 'anon'));
        }
        assert_eq(1, count($s['crm']->listForViewer($s['admin'])), 'nothing created');
    } finally { _de_cleanup($s); }
});

it('manager sees only member projects and no money in board HTML or paged JSON; admin sees both', function () {
    $s = _crm_setup();
    try {
        $mine  = _crm_project($s, 'Mine card', null, ['amount_minor' => 123456, 'currency' => 'EUR']);
        $other = _crm_project($s, 'Foreign card', null, ['amount_minor' => 7000, 'currency' => 'USD']);
        _cb_member($s, $mine, $s['manager']);
        $s['payments']->create($s['admin'], $mine, ['label' => 'Adv', 'amount_minor' => 1000, 'paid_date' => '2026-01-01']);

        $ctl = _cb_ctl($s, $s['manager']);
        $html = $ctl->content();
        assert_true(str_contains($html, 'Mine card'));
        assert_true(!str_contains($html, 'Foreign card'), 'foreign project leaks');
        foreach (['EUR', 'USD', '1,234', 'crm-card__amount', 'data-sums', 'crm-pay'] as $needle) {
            assert_true(!str_contains($html, $needle), "manager HTML contains $needle");
        }
        assert_true(!str_contains($html, 'name="amount"'), 'no amount field for manager');

        $stageId = (int)$s['crm']->findRaw($mine)['stage_id'];
        [$status, $json, $raw] = _cb_call($s, $s['manager'], 'stageCards', [], ['id' => (string)$stageId], ['offset' => '0']);
        assert_eq(200, $status);
        assert_eq([$mine], $json['ids']);
        foreach (['EUR', '123456', '1,234', 'amount', 'crm-pay'] as $needle) {
            assert_true(!str_contains($raw, $needle), "manager JSON contains $needle");
        }

        $adminHtml = _cb_ctl($s, $s['admin'])->content();
        assert_true(str_contains($adminHtml, 'Mine card') && str_contains($adminHtml, 'Foreign card'));
        assert_true(str_contains($adminHtml, '1,234.56') && str_contains($adminHtml, 'EUR') && str_contains($adminHtml, 'USD'));
        assert_true(str_contains($adminHtml, 'crm-pay--partial') === false, 'lead cards carry no payment state');
    } finally { _de_cleanup($s); }
});

it('move: writes stage history + event, positions between neighbours, returns column numbers', function () {
    $s = _crm_setup();
    try {
        $lead = _crm_stage($s, 'lead'); $active = _crm_stage($s, 'active');
        $a = _crm_project($s, 'A', (int)$active['id'], ['amount_minor' => 100, 'currency' => 'PLN']);
        $b = _crm_project($s, 'B', (int)$active['id']);
        $m = _crm_project($s, 'M', (int)$lead['id'], ['amount_minor' => 5000, 'currency' => 'PLN']);
        [$status, $json] = _cb_call($s, $s['admin'], 'move', ['stage_id' => (int)$active['id'], 'prev_id' => $a, 'next_id' => $b], ['id' => (string)$m]);
        assert_eq(200, $status);
        assert_true($json['changed']);
        assert_eq((int)$active['id'], (int)$s['crm']->findRaw($m)['stage_id']);
        $pa = (float)$s['crm']->findRaw($a)['stage_position']; $pb = (float)$s['crm']->findRaw($b)['stage_position'];
        $pm = (float)$s['crm']->findRaw($m)['stage_position'];
        assert_true($pa < $pm && $pm < $pb, "position between neighbours ($pa < $pm < $pb)");
        $hist = $s['history']->listForProject($m);
        assert_eq(2, count($hist), 'entry row + move row');
        assert_eq((int)$active['id'], (int)end($hist)['to_stage_id']);
        assert_eq(1, count(_de_fired($s, 'project.stage_changed')));
        assert_eq(1, count(_de_activity($s, 'project.stage_changed')));
        $byStage = [];
        foreach ($json['columns'] as $c) $byStage[$c['stage_id']] = $c;
        assert_eq(3, $byStage[(int)$active['id']]['total']);
        assert_eq(0, $byStage[(int)$lead['id']]['total']);
        assert_true(isset($byStage[(int)$active['id']]['sums_text']) && $byStage[(int)$active['id']]['sums_text'] !== []);
        // within the same stage: position only, no history, no new event
        [$st2, $j2] = _cb_call($s, $s['admin'], 'move', ['stage_id' => (int)$active['id'], 'next_id' => $a], ['id' => (string)$b]);
        assert_eq([200, false], [$st2, $j2['changed']]);
        assert_true((float)$s['crm']->findRaw($b)['stage_position'] < (float)$s['crm']->findRaw($a)['stage_position']);
        assert_eq(1, count($s['history']->listForProject($b)));
        assert_eq(1, count(_de_fired($s, 'project.stage_changed')));
        // explicit position and a neighbour from another stage (ignored)
        _cb_call($s, $s['admin'], 'move', ['stage_id' => (int)$lead['id'], 'position' => 77.5], ['id' => (string)$a]);
        assert_eq(77.5, (float)$s['crm']->findRaw($a)['stage_position']);
        _cb_call($s, $s['admin'], 'move', ['stage_id' => (int)$lead['id'], 'prev_id' => $b], ['id' => (string)$m]);
        assert_eq(77.5 + 1024.0, (float)$s['crm']->findRaw($m)['stage_position'], 'neighbour from another stage ignored → appended');
    } finally { _de_cleanup($s); }
});

it('move: manager only on member projects, 404 for non-client, 422 unknown stage; manager response has no sums', function () {
    $s = _crm_setup();
    try {
        $lead = _crm_stage($s, 'lead'); $active = _crm_stage($s, 'active');
        $mine = _crm_project($s, 'Mine', (int)$lead['id'], ['amount_minor' => 100, 'currency' => 'PLN']);
        $other = _crm_project($s, 'Other', (int)$lead['id']);
        _cb_member($s, $mine, $s['manager']);
        $plain = $s['services']['projects']->create('Plain', null, (int)$s['admin']['id']);
        $to = ['stage_id' => (int)$active['id']];
        assert_eq(403, _cb_call($s, $s['manager'], 'move', $to, ['id' => (string)$other])[0]);
        assert_eq((int)$lead['id'], (int)$s['crm']->findRaw($other)['stage_id'], 'foreign project untouched');
        assert_eq(404, _cb_call($s, $s['admin'], 'move', $to, ['id' => (string)$plain])[0]);
        assert_eq(404, _cb_call($s, $s['admin'], 'move', $to, ['id' => '99999'])[0]);
        assert_eq('invalid_stage', _cb_call($s, $s['manager'], 'move', ['stage_id' => 99999], ['id' => (string)$mine])[1]['code']);
        [$st, $json, $raw] = _cb_call($s, $s['manager'], 'move', $to, ['id' => (string)$mine]);
        assert_eq(200, $st);
        foreach ($json['columns'] as $c) assert_true(!isset($c['sums']) && !isset($c['sums_text']));
        assert_true(!str_contains($raw, 'sums'));
    } finally { _de_cleanup($s); }
});

it('new project: owner membership, project_crm row, default stage, money only for admin, events', function () {
    $s = _crm_setup();
    try {
        $client = $s['clients']->create(['name' => 'Acme'], (int)$s['admin']['id']);
        $type = (int)$s['types']->listAll()[0]['id'];
        // admin with money
        [$st, $j] = _cb_call($s, $s['admin'], 'createProject', ['name' => ' Shop ', 'client_id' => (string)$client, 'type_id' => (string)$type,
            'amount' => '1234.50', 'currency' => 'eur', 'owner_id' => (string)$s['admin']['id']]);
        assert_eq(200, $st);
        $pid = (int)$j['project_id'];
        $row = $s['crm']->findRaw($pid);
        assert_eq([123450, 'EUR', $client, $type], [(int)$row['amount_minor'], $row['currency'], (int)$row['client_id'], (int)$row['type_id']]);
        assert_eq((int)_crm_stage($s, 'lead')['id'], (int)$row['stage_id'], 'default first lead stage');
        assert_true($s['services']['members']->isMember($pid, (int)$s['admin']['id']));
        assert_eq('Shop', $s['services']['projects']->findById($pid)['name']);
        assert_true(str_contains($j['html'], 'Shop') && str_contains($j['html'], '1,234.50'));
        assert_eq(1, count(_de_fired($s, 'project.created')));
        assert_eq(1, count(_de_activity($s, 'crm.project_added')));
        assert_eq(1, $j['columns'][0]['total']);
        // manager: becomes owner member, amount is silently dropped, HTML has no money
        $active = _crm_stage($s, 'active');
        [$st, $j, $raw] = _cb_call($s, $s['manager'], 'createProject', ['name' => 'Mgr project', 'amount' => '999', 'currency' => 'USD', 'stage_id' => (int)$active['id']]);
        assert_eq(200, $st);
        $mp = (int)$j['project_id'];
        $members = $s['services']['members']->list($mp);
        assert_eq('owner', $members[0]['role'] ?? null);
        assert_eq((int)$s['manager']['id'], (int)$members[0]['id']);
        $mrow = $s['crm']->findRaw($mp);
        assert_eq([0, (int)$active['id'], (int)$s['manager']['id']], [(int)$mrow['amount_minor'], (int)$mrow['stage_id'], (int)$mrow['owner_id']]);
        assert_true(!str_contains($raw, 'USD') && !str_contains($raw, '999') && !isset($j['columns'][0]['sums']));
        // validation
        assert_eq('name_required', _cb_call($s, $s['admin'], 'createProject', ['name' => '  '])[1]['code']);
        assert_eq('invalid_amount', _cb_call($s, $s['admin'], 'createProject', ['name' => 'X', 'amount' => 'abc'])[1]['code']);
        assert_eq('invalid_client', _cb_call($s, $s['manager'], 'createProject', ['name' => 'X', 'client_id' => (string)$client])[1]['code'], 'manager can\'t attach a client he does not see');
        assert_eq('invalid_stage', _cb_call($s, $s['admin'], 'createProject', ['name' => 'X', 'stage_id' => 99999])[1]['code']);
        assert_eq(0, (int)$s['pdo']->query("SELECT COUNT(*) FROM projects WHERE name = 'X'")->fetchColumn(), 'failed creates leave no project behind');
    } finally { _de_cleanup($s); }
});

it('add existing: candidates are scoped, enroll needs membership, once only, lands on the chosen stage', function () {
    $s = _crm_setup();
    try {
        $x = $s['services'];
        $mine = $x['projects']->create('Mine plain', null, (int)$s['admin']['id']); _cb_member($s, $mine, $s['manager']);
        $foreign = $x['projects']->create('Foreign plain', null, (int)$s['admin']['id']);
        $arch = $x['projects']->create('Old archived', null, (int)$s['admin']['id']); _cb_member($s, $arch, $s['manager']);
        $s['pdo']->prepare("UPDATE projects SET status = 'archived' WHERE id = ?")->execute([$arch]);
        $already = _crm_project($s, 'Already client'); _cb_member($s, $already, $s['manager']);

        $names = fn(array $j) => array_column($j['projects'], 'name');
        $admin = $names(_cb_call($s, $s['admin'], 'candidates')[1]);
        assert_true(in_array('Mine plain', $admin, true) && in_array('Foreign plain', $admin, true));
        assert_true(!in_array('Old archived', $admin, true) && !in_array('Already client', $admin, true));
        assert_eq(['Mine plain'], $names(_cb_call($s, $s['manager'], 'candidates')[1]));
        assert_eq(['Foreign plain'], $names(_cb_call($s, $s['admin'], 'candidates', [], [], ['q' => 'FOREIGN'])[1]));

        assert_eq(403, _cb_call($s, $s['manager'], 'enroll', [], ['id' => (string)$foreign])[0]);
        assert_true(!$s['crm']->isClientProject($foreign));
        assert_eq(404, _cb_call($s, $s['admin'], 'enroll', [], ['id' => '99999'])[0]);
        $active = _crm_stage($s, 'active');
        [$st, $j] = _cb_call($s, $s['manager'], 'enroll', ['stage_id' => (int)$active['id']], ['id' => (string)$mine]);
        assert_eq(200, $st);
        assert_eq([(int)$active['id'], (int)$s['manager']['id']], [(int)$s['crm']->findRaw($mine)['stage_id'], (int)$s['crm']->findRaw($mine)['owner_id']]);
        assert_true(str_contains($j['html'], 'Mine plain'));
        assert_eq(1, count($s['history']->listForProject($mine)));
        assert_eq(1, count(_de_activity($s, 'crm.project_added')));
        assert_eq('invalid', _cb_call($s, $s['manager'], 'enroll', [], ['id' => (string)$mine])[1]['code'], 'second enroll refused (409)');
        assert_eq(1, count($s['history']->listForProject($mine)), 'nothing written twice');
        assert_eq('invalid_stage', _cb_call($s, $s['admin'], 'enroll', ['stage_id' => 99999], ['id' => (string)$foreign])[1]['code']);
    } finally { _de_cleanup($s); }
});
