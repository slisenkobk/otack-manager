<?php
declare(strict_types=1);

// Columns and the project pin: same rights and rules on the web and in the API.

require_once __DIR__ . '/web_app_helpers.php';

it('web columns: admin and the owning manager may edit, everyone else gets Forbidden', function () {
    $s = _crm_setup();
    try {
        [$pid, $cols] = _web_project($s, $s['manager'], 'Mine');
        $s['services']['members']->add($pid, (int)$s['manager2']['id'], 'member');
        $s['services']['members']->add($pid, (int)$s['employee']['id'], 'member');
        $id = (int)$cols['todo']['id'];
        foreach (['manager2', 'employee'] as $who) {
            assert_eq('Forbidden', _web_json($s, $s[$who], 'Column', 'create', [], ['project_id' => $pid, 'name' => 'X'])['error'], $who);
            assert_eq('Forbidden', _web_json($s, $s[$who], 'Column', 'update', ['id' => $id], ['name' => 'X'])['error'], $who);
            assert_eq('Forbidden', _web_json($s, $s[$who], 'Column', 'reorder', ['id' => $pid], ['ids' => [$id]])['error'], $who);
            assert_eq('Forbidden', _web_json($s, $s[$who], 'Column', 'delete', ['id' => $id])['error'], $who);
        }
        assert_eq($cols['todo']['name'], $s['services']['columns']->findById($id)['name']);
        foreach (['manager', 'admin'] as $who) {
            assert_true(_web_json($s, $s[$who], 'Column', 'create', [], ['project_id' => $pid, 'name' => "By $who"])['ok'], $who);
            assert_true(_web_json($s, $s[$who], 'Column', 'update', ['id' => $id], ['name' => "By $who"])['ok'], $who);
        }
    } finally { _de_cleanup($s); }
});

it('web columns: blank and over-long names and colors are refused', function () {
    $s = _crm_setup();
    try {
        [$pid, $cols] = _web_project($s, $s['manager'], 'Mine');
        $id = (int)$cols['todo']['id'];
        $before = $s['services']['columns']->findById($id);
        foreach ([['name' => '   '], ['name' => str_repeat('я', 256)], ['color' => '#1234567890']] as $body) {
            assert_true(!empty(_web_json($s, $s['manager'], 'Column', 'update', ['id' => $id], $body)['error']), json_encode($body));
            if (isset($body['name'])) {
                assert_true(!empty(_web_json($s, $s['manager'], 'Column', 'create', [], ['project_id' => $pid] + $body)['error']));
            }
        }
        assert_eq($before, $s['services']['columns']->findById($id));
        assert_true(_web_json($s, $s['manager'], 'Column', 'update', ['id' => $id], ['name' => str_repeat('я', 255)])['ok']);
    } finally { _de_cleanup($s); }
});

it('web columns: last done / last backlog stay, move_to must be in the same project', function () {
    $s = _crm_setup();
    try {
        [$pid, $cols] = _web_project($s, $s['manager'], 'Mine');
        [, $foreign] = _web_project($s, $s['manager'], 'Other');
        $tasks = $s['services']['tasks'];
        $tid = $tasks->create($pid, (int)$cols['todo']['id'], 'T', (int)$s['manager']['id']);
        $del = fn(string $col, array $body = []) => _web_json($s, $s['manager'], 'Column', 'delete', ['id' => (int)$cols[$col]['id']], $body);

        assert_eq('last_done', $del('done')['code']);
        assert_eq('last_done', $del('done', ['move_to' => (int)$cols['todo']['id']])['code']);
        assert_eq('last_backlog', $del('backlog')['code']);
        assert_eq('move_to_foreign', $del('todo', ['move_to' => (int)$foreign['todo']['id']])['code']);
        assert_eq('move_to_foreign', $del('todo', ['move_to' => (int)$cols['todo']['id']])['code']);
        assert_true($del('todo')['has_tasks'] === true, 'the move dialog flag');
        assert_eq((int)$cols['todo']['id'], (int)$tasks->findById($tid)['column_id']);

        assert_true($del('todo', ['move_to' => (int)$cols['next']['id']])['ok']);
        assert_eq((int)$cols['next']['id'], (int)$tasks->findById($tid)['column_id']);

        // A second done column makes the first one deletable.
        $s['pdo']->prepare('UPDATE task_columns SET is_done = 1 WHERE id = ?')->execute([(int)$cols['next']['id']]);
        assert_true($del('done')['ok']);
    } finally { _de_cleanup($s); }
});

it('API columns: last done / last backlog answer 409 even with force; names are limited', function () {
    $s = _crm_setup();
    try {
        [$pid, $cols] = _web_project($s, $s['manager'], 'Mine');
        $api = _api_as($s, $s['manager'], 'ColumnsHandler');
        foreach (['done' => 'last_done', 'backlog' => 'last_backlog'] as $col => $why) {
            foreach ([[], ['force' => 'true']] as $query) {
                $r = $api->destroy(new \App\Http\Request('DELETE', '/', $query, [], [], [], []), ['id' => (int)$cols[$col]['id']]);
                assert_eq([409, $why], [$r['status'], _api_body($r)['fields']['column']]);
            }
        }
        [$r] = _de_with_body(['name' => str_repeat('я', 256)], fn() => $api->createInProject(_de_req('POST', '/'), ['id' => $pid]));
        assert_eq([422, 'too_long'], [$r['status'], _api_body($r)['fields']['name']]);
        [$r] = _de_with_body(['name' => '  '], fn() => $api->update(_de_req('PATCH', '/'), ['id' => (int)$cols['todo']['id']]));
        assert_eq(422, $r['status']);

        $s['services']['members']->add($pid, (int)$s['employee']['id'], 'member');
        $r = _api_as($s, $s['employee'], 'ColumnsHandler')->destroy(_de_req('DELETE', '/'), ['id' => (int)$cols['todo']['id']]);
        assert_eq(403, $r['status']);
    } finally { _de_cleanup($s); }
});

it('API force delete detaches what pointed at the deleted tasks', function () {
    $s = _crm_setup();
    try {
        [$pid, $cols] = _web_project($s, $s['manager'], 'Mine');
        $x = $s['services'];
        $tid = $x['tasks']->create($pid, (int)$cols['todo']['id'], 'From a form', (int)$s['manager']['id']);
        $form = (new \App\Repository\FormRepository($s['pdo']))->create('F', null, [], [], (int)$s['manager']['id']);
        $sub = $x['form_submissions']->create($form, ['a' => 'b'], []);
        $x['form_submissions']->setStatus($sub, 'converted_task', $tid, null);

        $r = _api_as($s, $s['manager'], 'ColumnsHandler')->destroy(_de_req('DELETE', '/'), ['id' => (int)$cols['todo']['id']]);
        assert_eq([409, '1'], [$r['status'], _api_body($r)['fields']['tasks']]);
        $r = _api_as($s, $s['manager'], 'ColumnsHandler')->destroy(
            new \App\Http\Request('DELETE', '/', ['force' => 'true'], [], [], [], []), ['id' => (int)$cols['todo']['id']]);
        assert_eq(204, $r['status']);
        assert_eq(null, $x['tasks']->findById($tid));
        assert_eq('new', $x['form_submissions']->findById($sub)['status'], 'the submission can be converted again');
    } finally { _de_cleanup($s); }
});

it('pin: only admin and the owning manager, on the server and in the project list', function () {
    $s = _crm_setup();
    try {
        [$pid] = _web_project($s, $s['manager'], 'Mine');
        foreach (['manager2', 'employee'] as $who) $s['services']['members']->add($pid, (int)$s[$who]['id'], 'member');
        foreach (['manager2' => false, 'employee' => false, 'manager' => true, 'admin' => true] as $who => $may) {
            $r = _web_json($s, $s[$who], 'Project', 'togglePin', ['id' => $pid]);
            assert_eq($may, !empty($r['ok']), "$who pin");
            $html = _web_call($s, $s[$who], 'ProjectList', 'index');
            assert_true(str_contains($html, 'Mine'), "$who sees the card");
            assert_eq($may, str_contains($html, 'data-action="toggle-pin"'), "$who button");
        }
    } finally { _de_cleanup($s); }
});

it('board page: column controls only for those who may use them', function () {
    $s = _crm_setup();
    try {
        [$pid] = _web_project($s, $s['manager'], 'Mine');
        foreach (['manager2', 'employee'] as $who) $s['services']['members']->add($pid, (int)$s[$who]['id'], 'member');
        foreach (['manager2' => false, 'employee' => false, 'manager' => true, 'admin' => true] as $who => $may) {
            $html = _web_call($s, $s[$who], 'Project', 'show', ['id' => $pid]);
            assert_true(str_contains($html, 'kanban-col__list'), "$who sees the board");
            foreach (['kanban-col__drag', 'col-settings', 'add-column'] as $cls) {
                assert_eq($may, str_contains($html, $cls), "$who $cls");
            }
        }
    } finally { _de_cleanup($s); }
});

it('force-deleting a column is all or nothing', function () {
    $s = _crm_setup();
    try {
        [$pid, $cols] = _web_project($s, $s['manager'], 'Mine');
        $x = $s['services'];
        $col = (int)$cols['todo']['id'];
        $t1 = $x['tasks']->create($pid, $col, 'One', (int)$s['manager']['id']);
        $t2 = $x['tasks']->create($pid, $col, 'Two', (int)$s['manager']['id']);
        $sub = $x['form_submissions']->create(1, [], []);
        $x['form_submissions']->setStatus($sub, 'converted_task', $t1);

        // The second task refuses to go: the first one and its links must come back.
        $s['pdo']->exec("CREATE TRIGGER boom BEFORE DELETE ON tasks WHEN OLD.id = $t2 BEGIN SELECT RAISE(ABORT, 'boom'); END");
        $threw = false;
        try { $x['entity_lifecycle']->deleteColumn($cols['todo'], null, true); } catch (PDOException) { $threw = true; }
        assert_true($threw && !$s['pdo']->inTransaction());
        assert_true($x['tasks']->findById($t1) !== null, 'first task kept');
        assert_eq('converted_task', $x['form_submissions']->findById($sub)['status']);

        $s['pdo']->exec('DROP TRIGGER boom');
        $x['entity_lifecycle']->deleteColumn($cols['todo'], null, true);
        assert_eq([null, null, null], [$x['tasks']->findById($t1), $x['tasks']->findById($t2), $x['columns']->findById($col)]);
        assert_eq('new', $x['form_submissions']->findById($sub)['status']);
    } finally { _de_cleanup($s); }
});
