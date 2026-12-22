<?php
declare(strict_types=1);

// Search that ignores the case of Cyrillic, and the tag name rules around it.

require_once __DIR__ . '/web_app_helpers.php';

use App\Database\TextSearch;

it('tasks, users, tags, links and wiki pages are found by Cyrillic text in any case', function () {
    $s = _crm_setup();
    try {
        $x = $s['services'];
        $x['tasks']->create($s['pid'], (int)$s['todo']['id'], 'Новий ЇЖАК', (int)$s['admin']['id']);
        $x['users']->create('zhenya@x', 'h', 'ЖЕНЯ Ґудзь');
        $x['tags']->create('task', 'ТЕРМІНОВО');
        $links = new \App\Repository\ShortLinkRepository($s['pdo']);
        $s['pdo']->prepare('INSERT INTO short_links (slug, target_url, title, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute(['abc', 'https://e.x', 'АКЦІЯ Літо', (int)$s['admin']['id'], iso_now_utc(), iso_now_utc()]);
        $pages = new \App\Repository\KnowledgePageRepository($s['pdo']);
        $pages->create('ІНСТРУКЦІЯ', '', null, (int)$s['admin']['id']);

        assert_eq(1, count($x['tasks']->listForProjectAfterId($s['pid'], ['search' => 'їжак'], 0, 10)));
        assert_eq(1, count($x['users']->listPaged(10, 0, 'женя ґУДЗЬ')));
        assert_eq(1, count($x['tags']->listPaged(10, 0, 'терміново')));
        assert_eq(1, count($links->listForUser((int)$s['admin']['id'], true, 'акція')));
        assert_eq(1, $pages->listFiltered(null, null, 'інструкція', 1, 10)['total']);
        assert_eq(0, count($x['tags']->listPaged(10, 0, 'немає')));
    } finally { _de_cleanup($s); }
});

it('uses the Unicode function on SQLite and plain LOWER elsewhere', function () {
    assert_eq('(LOWER(a) LIKE ? OR LOWER(b) LIKE ?)', TextSearch::anyLike(new PDO('sqlite::memory:'), ['a', 'b']));
    $s = _de_setup();
    try { assert_eq('(mb_lower(a) LIKE ?)', TextSearch::anyLike($s['pdo'], ['a'])); } finally { _de_cleanup($s); }
});

it('tags: renaming into an existing name and over-long values are refused with a text', function () {
    $s = _crm_setup();
    try {
        $tags = $s['services']['tags'];
        $a = $tags->create('task', 'one'); $tags->create('task', 'two'); $tags->create('project', 'three');
        $edit = fn(array $body) => _web_json($s, $s['admin'], 'TagAdmin', 'update', ['id' => $a], $body);
        assert_true(str_contains($edit(['name' => 'two'])['error'], 'two'));
        assert_true(!empty($edit(['name' => str_repeat('я', 65)])['error']));
        assert_true(!empty($edit(['color' => '#123456789'])['error']));
        assert_eq('one', $tags->findById($a)['name']);
        assert_true($edit(['name' => 'one'])['ok'], 'its own name');
        assert_true($edit(['name' => 'three'])['ok'], 'another scope is not a duplicate');
        assert_true(!empty(_web_json($s, $s['admin'], 'Tag', 'create', [], ['scope' => 'task', 'name' => str_repeat('я', 65)])['error']));
        [$r] = _de_with_body(['name' => str_repeat('я', 65)], fn() => _de_api($s, 'TagsHandler')->createGlobal(_de_req('POST', '/')));
        assert_eq([422, 'too_long'], [$r['status'], _api_body($r)['fields']['name']]);
    } finally { _de_cleanup($s); }
});

it('API: due_date is stored when a task is created, a wrong one is 422', function () {
    $s = _crm_setup();
    try {
        $s['services']['members']->add($s['pid'], (int)$s['employee']['id'], 'member');
        $post = function (array $user, mixed $due) use ($s): array {
            [$r] = _de_with_body(['title' => 'T', 'due_date' => $due],
                fn() => _api_as($s, $user, 'TasksHandler')->createInProject(_de_req('POST', '/'), ['id' => $s['pid']]));
            return [$r['status'], _api_body($r)];
        };
        [$code, $body] = $post($s['employee'], '2026-12-31');
        assert_eq([201, '2026-12-31'], [$code, $body['due_date']]);
        foreach ([null, ''] as $none) assert_eq(null, $post($s['admin'], $none)[1]['due_date']);
        foreach (['31.12.2026', '2026-02-30', 20261231, ['x']] as $bad) {
            [$code, $body] = $post($s['admin'], $bad);
            assert_eq([422, 'invalid'], [$code, $body['fields']['due_date']], json_encode($bad));
        }
        assert_eq(404, $post($s['manager'], '2026-12-31')[0], 'a foreign project stays invisible');
    } finally { _de_cleanup($s); }
});
