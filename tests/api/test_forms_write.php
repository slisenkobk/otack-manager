<?php
// POST /api/v1/forms and PATCH /api/v1/forms/{id}: forms and quizzes built by an agent.

require_once __DIR__ . '/test_forms.php';

function fw_call(string $method, string $path, string $token, array $body): array {
    return api_request($method, '/api/v1' . $path, ['headers' => ['Authorization: Bearer ' . $token], 'body' => json_encode($body)]);
}

function fw_quiz(array $over = []): array {
    return $over + [
        'title' => 'Знижка 20%', 'kind' => 'quiz', 'locale' => 'uk',
        'steps' => [
            ['id' => 's1', 'title' => 'Ваш бізнес', 'required' => true],
            ['id' => 's2', 'title' => 'Контакти', 'contact' => true, 'note' => 'Умови акції'],
        ],
        'fields' => [
            ['key' => 'goods', 'type' => 'radio', 'label' => 'Що ви продаєте?', 'required' => true, 'options' => ['Одяг', 'Інше'], 'step' => 's1'],
            ['key' => 'other', 'type' => 'text', 'label' => 'Що саме?', 'step' => 's1', 'show_if' => ['field' => 'goods', 'option' => 'Інше']],
        ],
        'promo_code' => 'OTACK20', 'promo_label' => 'Ваш промокод',
    ];
}

api_it('POST /forms creates a one-page form and answers with its public url', function () {
    [$pdo,, $tok] = forms_setup();
    $r = fw_call('POST', '/forms', $tok, ['title' => ' Lead ', 'locale' => 'en', 'fields' => [
        ['key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true],
        ['type' => 'select', 'label' => 'Plan', 'options' => ['A', 'B']],
    ]]);
    assert_eq(201, $r['status']);
    $f = $r['json'];
    assert_eq(['Lead', 'form', null, 800, null], [$f['title'], $f['kind'], $f['steps'], $f['created_by'], $f['project_id']]);
    assert_eq(['name', 'field_2'], array_column($f['fields'], 'key'));
    assert_true(str_ends_with($f['url'], '/f/' . $f['hash']), $f['url']);
    assert_eq($f, api_request('GET', '/api/v1/forms/' . $f['id'], ['headers' => ['Authorization: Bearer ' . $tok]])['json']);
    assert_eq(1, (int)$pdo->query("SELECT COUNT(*) FROM activity_log WHERE event = 'form.created' AND actor_id = 800 AND meta LIKE '%\"form_id\":{$f['id']}%'")->fetchColumn());
});

api_it('POST /forms creates a quiz: contact fields are added, the public page opens', function () {
    [,, $tok] = forms_setup();
    $r = fw_call('POST', '/forms', $tok, fw_quiz());
    assert_eq(201, $r['status']);
    $f = $r['json'];
    assert_eq(['quiz', 'OTACK20', 'Ваш промокод'], [$f['kind'], $f['promo_code'], $f['promo_label']]);
    assert_eq(['goods', 'other', 'name', 'email', 'phone'], array_column($f['fields'], 'key'));
    assert_eq(['field' => 'goods', 'option' => 'Інше'], $f['fields'][1]['show_if']);
    assert_eq([false, true], array_column($f['steps'], 'contact'));
    $html = (string)@file_get_contents('http://localhost:8765/f/' . $f['hash']);
    assert_true(str_contains($html, 'Що ви продаєте?'), 'public page shows the quiz');
    assert_true(!str_contains($html, 'OTACK20'), 'the code is not on the page before the answers');
});

api_it('PATCH /forms/{id} changes only what was sent', function () {
    [,, $tok] = forms_setup();
    $f = fw_call('POST', '/forms', $tok, fw_quiz(['description' => '<p>Hi</p>', 'footer' => ['show_email' => true, 'email' => 'a@example.com']]))['json'];
    $r = fw_call('PATCH', '/forms/' . $f['id'], $tok, ['promo_code' => 'NEW30', 'footer' => ['show_phone' => true]]);
    assert_eq(200, $r['status']);
    $want = $f;
    $want['promo_code'] = 'NEW30';
    $want['footer']['show_phone'] = true;
    unset($want['updated_at'], $r['json']['updated_at']);
    assert_eq($want, $r['json']);

    // What GET returns can be sent back as is.
    $again = fw_call('PATCH', '/forms/' . $f['id'], $tok, $r['json']);
    assert_eq(200, $again['status']);
    unset($again['json']['updated_at']);
    assert_eq($want, $again['json']);

    $null = fw_call('PATCH', '/forms/' . $f['id'], $tok, ['fields' => null, 'footer' => null, 'locale' => null]);
    assert_eq([422, ['fields' => 'invalid', 'footer' => 'invalid', 'locale' => 'invalid']], [$null['status'], $null['json']['fields']]);

    // Contact fields of a quiz take the client's label and requirement.
    $phone = array_map(fn($x) => $x['key'] === 'phone' ? array_replace($x, ['label' => 'WhatsApp', 'required' => true]) : $x, $f['fields']);
    $r = fw_call('PATCH', '/forms/' . $f['id'], $tok, ['fields' => $phone]);
    assert_eq([200, $phone], [$r['status'], $r['json']['fields']]);

    $form = fw_call('PATCH', '/forms/' . $f['id'], $tok, ['kind' => 'form', 'steps' => null]);
    assert_eq([200, 'form', null], [$form['status'], $form['json']['kind'], $form['json']['steps']]);
});

api_it('POST and PATCH /forms: employee 403, someone else\'s form 404, no token 401', function () {
    [$pdo,, $tok, $emp] = forms_setup();
    forms_seed_form($pdo, 8060, 1, 'Admin form');
    assert_eq(403, fw_call('POST', '/forms', $emp, fw_quiz())['status']);
    assert_eq(403, fw_call('PATCH', '/forms/8060', $emp, ['title' => 'x'])['status']);
    assert_eq(404, fw_call('PATCH', '/forms/8060', $tok, ['title' => 'x'])['status']);
    assert_eq(404, fw_call('PATCH', '/forms/999999', $tok, ['title' => 'x'])['status']);
    assert_eq(401, api_request('POST', '/api/v1/forms', ['body' => json_encode(fw_quiz())])['status']);
    assert_eq('Admin form', $pdo->query('SELECT title FROM forms WHERE id = 8060')->fetchColumn());
});

api_it('POST /forms: a project the token cannot reach is refused, a reachable one attaches', function () {
    [$pdo, $admin, $tok] = forms_setup();
    $pdo->exec("INSERT OR IGNORE INTO projects (id, name, slug, color, status, created_by, created_at, updated_at) VALUES (8090, 'Foreign', 'foreign-8090', '#fff', 'active', 1, '2026-01-01', '2026-01-01')");
    $r = fw_call('POST', '/forms', $tok, fw_quiz(['project_id' => 8090]));
    assert_eq([422, ['project_id' => 'not_found']], [$r['status'], $r['json']['fields']]);
    $ok = fw_call('POST', '/forms', $admin, fw_quiz(['project_id' => 8090, 'auto_create_task' => true]));
    assert_eq([201, 8090, true], [$ok['status'], $ok['json']['project_id'], $ok['json']['auto_create_task']]);
});

api_it('POST /forms strips scripts from the description and the footer note', function () {
    [,, $tok] = forms_setup();
    $bad = '<p>ok</p><script>alert(1)</script><img src=x onerror=alert(2)>';
    $f = fw_call('POST', '/forms', $tok, fw_quiz(['title' => '<script>alert(3)</script>', 'description' => $bad, 'footer' => ['show_note' => true, 'note' => $bad]]))['json'];
    foreach ([$f['description'], $f['footer']['note']] as $html) {
        assert_true(str_contains($html, 'ok') && !str_contains($html, '<script') && !str_contains($html, 'onerror'), $html);
    }
    $page = (string)@file_get_contents('http://localhost:8765/f/' . $f['hash']);
    assert_true(!str_contains($page, '<script>alert(') && !str_contains($page, 'onerror=alert'), 'public page is clean');
});

api_it('POST /forms names every broken part instead of dropping it', function () {
    [$pdo,, $tok] = forms_setup();
    $before = (int)$pdo->query('SELECT COUNT(*) FROM forms')->fetchColumn();
    $radio = ['key' => 'a', 'type' => 'radio', 'label' => 'A', 'options' => ['x', 'y'], 'step' => 's1'];
    $cases = [
        [['title' => '  ', 'fields' => [['type' => 'text', 'label' => 'L']]], ['title' => 'required']],
        [['title' => 'T'], ['fields' => 'required']],
        [['title' => 'T', 'fields' => 'x'], ['fields' => 'invalid']],
        [['title' => str_repeat('я', 201), 'kind' => 'poll', 'locale' => 'xx', 'fields' => [['type' => 'text', 'label' => 'L']]],
            ['title' => 'too_long', 'locale' => 'unknown', 'kind' => 'unknown']],
        [['title' => 'T', 'fields' => [['type' => 'date', 'label' => ''], 5, ['type' => 'radio', 'label' => 'R', 'required' => 'yes']]],
            ['fields[0].label' => 'required', 'fields[0].type' => 'unknown', 'fields[1]' => 'invalid', 'fields[2].required' => 'invalid', 'fields[2].options' => 'required']],
        [['title' => 'T', 'auto_create_task' => true, 'fields' => [['type' => 'text', 'label' => 'L']]], ['auto_create_task' => 'project_required']],
        [fw_quiz(['fields' => [
            ['key' => 'b', 'type' => 'text', 'label' => 'B', 'step' => 's1', 'show_if' => ['field' => 'a', 'option' => 'x']],
            $radio,
            ['key' => 'c', 'type' => 'text', 'label' => 'C', 'step' => 's1', 'show_if' => ['field' => 'a', 'option' => 'z']],
            ['key' => 'a', 'type' => 'text', 'label' => 'D', 'step' => 's9'],
            ['key' => 'email', 'type' => 'email', 'label' => 'E', 'step' => 's1'],
            ['key' => 'phone', 'type' => 'phone', 'label' => 'P', 'step' => 's2', 'show_if' => ['field' => 'a', 'option' => 'x']],
        ]]), ['fields[0].show_if' => 'unknown_field', 'fields[2].show_if' => 'unknown_option', 'fields[3].step' => 'unknown',
            'fields[3].key' => 'duplicate', 'fields[4].key' => 'reserved', 'fields[5].show_if' => 'not_allowed']],
        [fw_quiz(['fields' => [
            ['key' => 'name', 'label' => 'Company', 'required' => true, 'step' => 's2'],
            ['key' => 'phone', 'type' => 'tel', 'label' => 'WhatsApp', 'step' => 's2'],
            ['key' => 'email', 'type' => 'text', 'label' => 'E', 'step' => 's2'],
            ['key' => 'b', 'type' => 'radio', 'label' => 'B', 'step' => 's1', 'options' => ["x\ny"]],
        ]]), ['fields[0].type' => 'unknown', 'fields[1].type' => 'unknown', 'fields[2].type' => 'fixed', 'fields[3].options' => 'invalid']],
    ];
    foreach ($cases as [$body, $want]) {
        $r = fw_call('POST', '/forms', $tok, $body);
        assert_eq(422, $r['status']);
        assert_eq($want, $r['json']['fields']);
    }
    assert_eq($before, (int)$pdo->query('SELECT COUNT(*) FROM forms')->fetchColumn());
});

api_it('forms API: embed_domains is read, written, refused with a path and kept when absent', function () {
    [,, $tok] = forms_setup();
    $list = ['example.com', 'localhost'];
    $f = fw_call('POST', '/forms', $tok, fw_quiz())['json'];
    assert_eq([], $f['embed_domains']);
    $patch = fn(array $body) => fw_call('PATCH', '/forms/' . $f['id'], $tok, $body);

    $r = $patch(['embed_domains' => ['https://www.Example.com/page', 'localhost', 'example.com']]);
    assert_eq([200, $list], [$r['status'], $r['json']['embed_domains']]);
    assert_eq($list, $patch(['title' => 'Other'])['json']['embed_domains']);
    assert_eq($list, api_request('GET', '/api/v1/forms/' . $f['id'], ['headers' => ['Authorization: Bearer ' . $tok]])['json']['embed_domains']);

    foreach ([
        [['a.com', 'bad'], ['embed_domains[1]' => 'invalid']],
        [['a.com; script-src *'], ['embed_domains[0]' => 'invalid']],
        [["a.com\r\nX: 1"], ['embed_domains[0]' => 'invalid']],
        [[7], ['embed_domains[0]' => 'invalid']],
        ['a.com', ['embed_domains' => 'invalid']],
        [['x' => 'a.com'], ['embed_domains' => 'invalid']],
        [null, ['embed_domains' => 'invalid']],
        [array_map(fn($n) => "s$n.com", range(1, 21)), ['embed_domains' => 'too_many']],
    ] as [$value, $fields]) {
        $r = $patch(['title' => 'Must not be saved', 'embed_domains' => $value]);
        assert_eq([422, $fields], [$r['status'], $r['json']['fields'] ?? null], json_encode($value));
    }
    $now = $patch(['embed_domains' => []])['json'];
    assert_eq(['Other', []], [$now['title'], $now['embed_domains']]);
});
