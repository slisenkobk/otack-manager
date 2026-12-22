<?php
// Integration tests for /api/v1/forms and /api/v1/submissions endpoints.
// Uses ids 8000+ to isolate from other fixtures.

/** @return array{0:\PDO,1:string,2:string,3:string} pdo, adminTok, managerTok, empTok */
function forms_setup(): array {
    api_request('GET', '/api/v1/ping');
    $pdo = \App\Database\Connection::open(dirname(__DIR__, 2) . '/data/app.api-test.sqlite');
    $pdo->exec("INSERT OR IGNORE INTO users (id, name, email, password_hash, role, status, created_at) VALUES (1, 'U', 'u@x', 'x', 'admin',    'approved', '2026-01-01')");
    // 800 is unique to this suite — other tests use 1, 2, 3 with varying roles.
    $pdo->exec("INSERT OR IGNORE INTO users (id, name, email, password_hash, role, status, created_at) VALUES (800, 'M', 'm-forms@x', 'x', 'manager',  'approved', '2026-01-01')");
    $pdo->exec("INSERT OR IGNORE INTO users (id, name, email, password_hash, role, status, created_at) VALUES (2,   'E', 'e@x',         'x', 'employee', 'approved', '2026-01-01')");
    $repo = new \App\Repository\ApiTokenRepository($pdo);
    $adminTok   = $repo->create(1,   'forms-admin-'   . bin2hex(random_bytes(3)))['token'];
    $managerTok = $repo->create(800, 'forms-manager-' . bin2hex(random_bytes(3)))['token'];
    $empTok     = $repo->create(2,   'forms-emp-'     . bin2hex(random_bytes(3)))['token'];
    return [$pdo, $adminTok, $managerTok, $empTok];
}

function forms_seed_form(\PDO $pdo, int $id, int $createdBy, string $title = 'Lead form'): void {
    $fields = json_encode([
        ['key' => 'name',  'type' => 'text',  'label' => 'Your name', 'required' => true,  'options' => []],
        ['key' => 'email', 'type' => 'email', 'label' => 'Email',     'required' => true,  'options' => []],
        ['key' => 'msg',   'type' => 'textarea', 'label' => 'Message','required' => false, 'options' => []],
    ]);
    $footer = json_encode(['show_company' => false]);
    $pdo->prepare(
        "INSERT OR IGNORE INTO forms (id, hash, title, description, fields_json, footer_json, status, locale, created_by, created_at, updated_at)
         VALUES (?, ?, ?, NULL, ?, ?, 'published', 'en', ?, '2026-01-01', '2026-01-01')"
    )->execute([$id, 'hash-' . $id, $title, $fields, $footer, $createdBy]);
}

function forms_seed_submission(\PDO $pdo, int $id, int $formId, string $status = 'new'): void {
    $data = json_encode(['name' => 'Alice', 'email' => 'a@x', 'msg' => 'hello']);
    $pdo->prepare(
        "INSERT OR IGNORE INTO form_submissions (id, form_id, data_json, footer_json, status, created_at, updated_at)
         VALUES (?, ?, ?, '{}', ?, '2026-01-01', '2026-01-01')"
    )->execute([$id, $formId, $data, $status]);
}

api_it('GET /forms as manager returns own forms', function () {
    [$pdo, , $managerTok,] = forms_setup();
    forms_seed_form($pdo, 8001, 800, 'Manager-owned form');
    forms_seed_form($pdo, 8002, 1,   'Admin-owned form'); // manager must not see this one

    $r = api_request('GET', '/api/v1/forms', [
        'headers' => ['Authorization: Bearer ' . $managerTok],
    ]);
    assert_eq(200, $r['status']);
    $ids = array_column($r['json']['items'], 'id');
    assert_true(in_array(8001, $ids, true), 'manager should see own form');
    assert_true(!in_array(8002, $ids, true), 'manager should NOT see admin-owned form');
});

api_it('GET /forms as employee returns 403', function () {
    [,,, $empTok] = forms_setup();
    $r = api_request('GET', '/api/v1/forms', [
        'headers' => ['Authorization: Bearer ' . $empTok],
    ]);
    assert_eq(403, $r['status']);
});

api_it('GET /forms/{id} returns parsed fields[]', function () {
    [$pdo, $adminTok,,] = forms_setup();
    forms_seed_form($pdo, 8010, 1);

    $r = api_request('GET', '/api/v1/forms/8010', [
        'headers' => ['Authorization: Bearer ' . $adminTok],
    ]);
    assert_eq(200, $r['status']);
    assert_eq(8010, $r['json']['id']);
    assert_true(is_array($r['json']['fields'] ?? null), 'fields must be array');
    assert_eq(3, count($r['json']['fields']));
    $keys = array_column($r['json']['fields'], 'key');
    assert_true(in_array('name',  $keys, true));
    assert_true(in_array('email', $keys, true));
});

api_it('GET /forms/{id}/submissions returns paginated list', function () {
    [$pdo, $adminTok,,] = forms_setup();
    forms_seed_form($pdo, 8020, 1);
    forms_seed_submission($pdo, 8101, 8020, 'new');
    forms_seed_submission($pdo, 8102, 8020, 'done');

    $r = api_request('GET', '/api/v1/forms/8020/submissions', [
        'headers' => ['Authorization: Bearer ' . $adminTok],
    ]);
    assert_eq(200, $r['status']);
    assert_true(is_array($r['json']['items'] ?? null), 'items must be array');
    assert_eq(2, count($r['json']['items']));
    $ids = array_column($r['json']['items'], 'id');
    assert_true(in_array(8101, $ids, true));
    assert_true(in_array(8102, $ids, true));
});

api_it('GET /submissions/{id} returns single submission with answers', function () {
    [$pdo, $adminTok,,] = forms_setup();
    forms_seed_form($pdo, 8030, 1);
    forms_seed_submission($pdo, 8110, 8030, 'new');

    $r = api_request('GET', '/api/v1/submissions/8110', [
        'headers' => ['Authorization: Bearer ' . $adminTok],
    ]);
    assert_eq(200, $r['status']);
    assert_eq(8110, $r['json']['id']);
    assert_eq(8030, $r['json']['form_id']);
    assert_true(is_array($r['json']['answers'] ?? null), 'answers must be array');
    assert_eq('Alice', $r['json']['answers']['name']);
    assert_eq('hello', $r['json']['answers']['msg']);
    assert_true(is_array($r['json']['form']['fields'] ?? null));
});

api_it('GET /forms and /forms/{id} expose kind, steps and promo code', function () {
    [$pdo, $adminTok,,] = forms_setup();
    $id = (new \App\Repository\FormRepository($pdo))->create('Quiz', null,
        [['key' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => true, 'options' => [], 'step' => 's1']],
        [], 1, 'en', null, false, null, null,
        ['kind' => 'quiz', 'steps' => [['id' => 's1', 'title' => 'Contacts', 'required' => true, 'contact' => true, 'note' => 'n']],
         'promo_code' => 'OTACK20', 'promo_label' => 'Your code']);
    forms_seed_form($pdo, 8040, 1);
    $auth = ['headers' => ['Authorization: Bearer ' . $adminTok]];

    $list = array_column(api_request('GET', '/api/v1/forms', $auth)['json']['items'], null, 'id');
    assert_eq('quiz', $list[$id]['kind']);
    assert_eq('form', $list[8040]['kind']);
    assert_true(!array_key_exists('promo_code', $list[$id]), 'list stays light');

    $quiz = api_request('GET', "/api/v1/forms/$id", $auth)['json'];
    assert_eq([['id' => 's1', 'title' => 'Contacts', 'required' => true, 'contact' => true, 'note' => 'n']], $quiz['steps']);
    assert_eq(['OTACK20', 'Your code'], [$quiz['promo_code'], $quiz['promo_label']]);
    assert_eq('s1', $quiz['fields'][0]['step']);

    $plain = api_request('GET', '/api/v1/forms/8040', $auth)['json'];
    assert_true(array_key_exists('steps', $plain) && $plain['steps'] === null, 'one-page form → steps null');
    assert_eq(null, $plain['promo_code']);
});

api_it('POST /f/{hash} over the rate limit answers 429 with the form and the answers', function () {
    [$pdo] = forms_setup();
    forms_seed_form($pdo, 8050, 1);
    $subs = new \App\Repository\FormSubmissionRepository($pdo);
    foreach (['127.0.0.1', '::1'] as $ip) for ($i = 0; $i < 5; $i++) $subs->create(8050, ['name' => 'x'], [], $ip);
    $trap = \App\Service\FormSpamGuard::tokens('hash-8050', true);
    $body = http_build_query(['ts' => $trap['ts'], 'ts_sig' => $trap['sig'], 'name' => 'Ann Example', 'email' => 'ann@example.com']);
    $html = (string)@file_get_contents('http://localhost:8765/f/hash-8050', false, stream_context_create(['http' => [
        'method' => 'POST', 'ignore_errors' => true, 'timeout' => 5, 'content' => $body,
        'header' => ['Content-Type: application/x-www-form-urlencoded'],
    ]]));
    assert_true(str_contains($http_response_header[0], ' 429 '), $http_response_header[0]);
    assert_true(str_contains($html, 'value="Ann Example"'), 'answers kept');
    assert_eq(0, (int)$pdo->query("SELECT COUNT(*) FROM form_submissions WHERE data_json LIKE '%Ann Example%'")->fetchColumn());
});
