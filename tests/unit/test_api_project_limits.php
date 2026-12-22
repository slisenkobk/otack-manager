<?php
declare(strict_types=1);

// API projects: a value longer than its column is a 422, not a MySQL error.

require_once __DIR__ . '/web_app_helpers.php';

it('PATCH /projects: values over the column length are refused and nothing is written', function () {
    $s = _crm_setup();
    try {
        $patch = fn(array $body) => _de_with_body($body, fn() => _de_api($s, 'ProjectsHandler')->update(_de_req('PATCH', '/x'), ['id' => $s['pid']]))[0];
        $before = $s['services']['projects']->findById($s['pid']);
        foreach (['name' => 255, 'color' => 8, 'repo_url' => 500, 'default_branch' => 100, 'dev_branch' => 100, 'dev_url' => 500] as $field => $max) {
            $r = $patch([$field => str_repeat('я', $max + 1), 'description' => 'new']);
            assert_eq([422, 'too_long'], [$r['status'], _api_body($r)['fields'][$field] ?? null], $field);
            assert_eq($before, $s['services']['projects']->findById($s['pid']), $field);
            assert_eq(200, $patch([$field => str_repeat('x', $max)])['status'], "$field at the limit");
            $before = $s['services']['projects']->findById($s['pid']);
        }
    } finally { _de_cleanup($s); }
});

it('POST /projects: a color that is not #RRGGBB is replaced from the palette, so it cannot overflow the column', function () {
    $s = _crm_setup();
    try {
        $r = _de_with_body(['name' => 'P', 'color' => str_repeat('#', 50)], fn() => _de_api($s, 'ProjectsHandler')->create(_de_req('POST', '/x')))[0];
        assert_eq(201, $r['status']);
        assert_true(in_array(_api_body($r)['color'], \App\Repository\ProjectRepository::PALETTE, true));
    } finally { _de_cleanup($s); }
});
