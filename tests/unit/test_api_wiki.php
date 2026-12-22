<?php
declare(strict_types=1);

// /api/v1/wiki: same rights and same writes as the web wiki.

require_once __DIR__ . '/web_app_helpers.php';

function _wk_setup(): array
{
    $s = _crm_setup();
    $pdo = $s['pdo'];
    $x = &$s['services'];
    $x['knowledge_pages']      = new \App\Repository\KnowledgePageRepository($pdo);
    $x['knowledge_categories'] = new \App\Repository\KnowledgeCategoryRepository($pdo);
    $x['knowledge_versions']   = new \App\Repository\KnowledgePageVersionRepository($pdo);
    $x['knowledge_writer']     = new \App\Service\KnowledgeWriter(
        $x['knowledge_pages'], $x['tags'], new \App\Repository\ActivityLogRepository($pdo)
    );
    $s['cat'] = $x['knowledge_categories']->create('Guides');
    $s['tag'] = $x['tags']->create('knowledge_page', 'howto');
    // The seeded welcome page would get into every list.
    $pdo->exec('DELETE FROM knowledge_pages');
    return $s;
}

/** @return array{int, array} status and decoded body of one handler call */
function _wk(array $s, string $who, string $action, array $params = [], ?array $body = null, array $query = [], string $class = 'WikiHandler'): array
{
    $req = new \App\Http\Request('GET', '/', $query, [], [], [], []);
    $h   = _api_as($s, $s[$who], $class);
    $run = fn() => $h->$action($req, $params);
    $r   = $body === null ? $run() : _de_with_body($body, $run)[0];
    return [$r['status'], _api_body($r)];
}

it('wiki rights per role: everyone reads, admin and manager write, only admin deletes', function () {
    $s = _wk_setup();
    try {
        foreach (['admin' => 201, 'manager' => 201, 'employee' => 403] as $who => $want) {
            assert_eq($want, _wk($s, $who, 'create', [], ['title' => "By $who"])[0], "create $who");
        }
        $v = _wk($s, 'employee', 'show', ['page' => 'by-admin'])[1]['updated_at'];
        foreach (['admin', 'manager', 'employee'] as $who) {
            assert_eq(200, _wk($s, $who, 'index')[0], "index $who");
            assert_eq(200, _wk($s, $who, 'show', ['page' => 'by-admin'])[0], "show $who");
            assert_eq(200, _wk($s, $who, 'categories')[0], "categories $who");
        }
        assert_eq(403, _wk($s, 'employee', 'update', ['page' => 'by-admin'], ['title' => 'x', 'base_version' => $v])[0]);
        assert_eq(403, _wk($s, 'employee', 'destroy', ['page' => 'by-admin'])[0]);
        assert_eq(403, _wk($s, 'manager', 'destroy', ['page' => 'by-admin'])[0]);
        assert_eq(204, _wk($s, 'admin', 'destroy', ['page' => 'by-admin'])[0]);
        assert_eq(404, _wk($s, 'admin', 'show', ['page' => 'by-admin'])[0]);
    } finally { _de_cleanup($s); }
});

it('a missing wiki page is 404 for every method, by slug and by id', function () {
    $s = _wk_setup();
    try {
        foreach (['nope', '999'] as $ref) {
            assert_eq(404, _wk($s, 'admin', 'show', ['page' => $ref])[0]);
            assert_eq(404, _wk($s, 'admin', 'update', ['page' => $ref], ['title' => 'x', 'base_version' => 'v'])[0]);
            assert_eq(404, _wk($s, 'admin', 'destroy', ['page' => $ref])[0]);
        }
    } finally { _de_cleanup($s); }
});

it('create returns the full page and logs knowledge.page.created like the web', function () {
    $s = _wk_setup();
    try {
        [$code, $p] = _wk($s, 'manager', 'create', [], [
            'title' => ' Guide ', 'body_md' => '# Hi', 'category' => 'guides', 'tags' => ['HowTo'],
        ]);
        assert_eq(201, $code);
        assert_eq(['guide', 'Guide', '# Hi', 'guides'], [$p['slug'], $p['title'], $p['body_md'], $p['category']['slug']]);
        assert_eq('howto', $p['tags'][0]['name']);
        assert_eq('Manager', $p['author']['name']);
        assert_true(str_ends_with($p['url'], '/knowledge/guide'));
        assert_eq([0, 0], [$p['comments_count'], $p['versions_count']]);
        assert_eq(1, (int)$s['pdo']->query("SELECT COUNT(*) FROM activity_log WHERE event = 'knowledge.page.created'")->fetchColumn());
        assert_eq($p['id'], _wk($s, 'admin', 'show', ['page' => (string)$p['id']])[1]['id']);
    } finally { _de_cleanup($s); }
});

it('partial update keeps other fields, makes no snapshot, and refuses a stale base_version', function () {
    $s = _wk_setup();
    try {
        $p = _wk($s, 'admin', 'create', [], ['title' => 'Guide', 'body_md' => 'v1', 'category' => $s['cat'], 'tags' => [$s['tag']]])[1];
        [$code, $u] = _wk($s, 'manager', 'update', ['page' => 'guide'], ['body_md' => 'v2', 'base_version' => $p['updated_at']]);
        assert_eq(200, $code);
        assert_eq(['Guide', 'v2', 'guides', 1], [$u['title'], $u['body_md'], $u['category']['slug'], count($u['tags'])]);
        assert_eq(0, $u['versions_count'], 'snapshots stay explicit, as in the web editor');

        [$code, $err] = _wk($s, 'admin', 'update', ['page' => 'guide'], ['body_md' => 'v3', 'base_version' => $p['updated_at']]);
        assert_eq([409, 'conflict'], [$code, $err['error']]);
        assert_eq('v2', $s['services']['knowledge_pages']->findById($p['id'])['body_md']);
        assert_eq(422, _wk($s, 'admin', 'update', ['page' => 'guide'], ['body_md' => 'v3'])[0], 'no base_version');

        [$code] = _wk($s, 'admin', 'update', ['page' => 'guide'], ['tags' => [], 'base_version' => $p['updated_at']]);
        assert_eq([409, 1], [$code, count(_wk($s, 'admin', 'show', ['page' => 'guide'])[1]['tags'])], 'tags alone with a stale version');

        $c = _wk($s, 'admin', 'update', ['page' => 'guide'], ['category' => null, 'tags' => [], 'base_version' => $u['updated_at']])[1];
        assert_eq([null, [], 'v2'], [$c['category'], $c['tags'], $c['body_md']]);
    } finally { _de_cleanup($s); }
});

it('slugs do not collide and fit the column', function () {
    $s = _wk_setup();
    try {
        $make = fn(string $t) => _wk($s, 'admin', 'create', [], ['title' => $t])[1]['slug'];
        assert_eq(['same', 'same-2'], [$make('Same'), $make('Same')]);
        assert_eq('page-2026', $make('2026'), 'the API reads a bare number as an id');
        // 240 Cyrillic letters transliterate to ~960 characters; the column holds 200.
        $long = str_repeat('щ', 240);
        foreach ([$make($long), $make($long)] as $slug) assert_true(strlen($slug) <= 200, 'slug length ' . strlen($slug));
    } finally { _de_cleanup($s); }
});

it('bad input is 422 with the broken key', function () {
    $s = _wk_setup();
    try {
        $cases = [
            'title'    => [[], ['title' => 5], ['title' => '  '], ['title' => ['a']], ['title' => str_repeat('a', 241)]],
            'body_md'  => [['title' => 't', 'body_md' => 1], ['title' => 't', 'body_md' => null], ['title' => 't', 'body_md' => str_repeat('a', 1_000_001)]],
            'category' => [['title' => 't', 'category' => 'nope'], ['title' => 't', 'category' => 999], ['title' => 't', 'category' => ['x']], ['title' => 't', 'category' => true]],
            'tags'     => [['title' => 't', 'tags' => 'howto'], ['title' => 't', 'tags' => ['nope']], ['title' => 't', 'tags' => [[1]]], ['title' => 't', 'tags' => null]],
        ];
        foreach ($cases as $key => $bodies) {
            foreach ($bodies as $i => $body) {
                [$code, $r] = _wk($s, 'admin', 'create', [], $body);
                assert_eq(422, $code, "$key #$i");
                assert_true(isset($r['fields'][$key]), "$key #$i names the key");
            }
        }
        assert_eq(0, $s['services']['knowledge_pages']->categoryCounts()['total']);
        assert_eq(422, _wk($s, 'admin', 'index', [], null, ['q' => ['a']])[0]);
    } finally { _de_cleanup($s); }
});

it('the cursor walk returns every page once, without bodies; filters narrow it', function () {
    $s = _wk_setup();
    try {
        $ids = [];
        for ($i = 0; $i < 7; $i++) {
            $ids[] = _wk($s, 'admin', 'create', [], ['title' => "P$i", 'body_md' => $i === 3 ? 'needle' : 'x']
                + ($i < 2 ? ['category' => 'guides', 'tags' => ['howto']] : []))[1]['id'];
        }
        $walk = function (array $query) use ($s): array {
            $got = [];
            $after = 0;
            do {
                [$code, $r] = _wk($s, 'employee', 'index', [], null, $query + ['after' => $after]);
                assert_eq(200, $code);
                foreach ($r['items'] as $item) {
                    assert_true(!isset($item['body_md']), 'no body in the list');
                    $got[] = $item['id'];
                }
                $after = $r['next_cursor'];
            } while ($after !== null);
            return $got;
        };
        assert_eq($ids, $walk(['limit' => 3]));
        assert_eq([$ids[3]], $walk(['q' => 'NEEDLE']));
        assert_eq([$ids[0], $ids[1]], $walk(['category' => 'guides', 'limit' => 1]));
        assert_eq([$ids[0], $ids[1]], $walk(['category' => (string)$s['cat']]));
        assert_eq([$ids[0], $ids[1]], $walk(['tag' => 'howto']));
        assert_eq([], $walk(['category' => 'nope']));
        assert_eq([], $walk(['tag' => 'nope']));
    } finally { _de_cleanup($s); }
});

it('HTML in the body is stored as written and the web page stays sanitized', function () {
    $s = _wk_setup();
    try {
        $md = "<script>alert(1)</script>\n\n[x](javascript:alert(2)) <img src=x onerror=alert(3)>";
        assert_eq($md, _wk($s, 'admin', 'create', [], ['title' => 'Xss', 'body_md' => $md])[1]['body_md']);
        $html = _web_call($s, $s['employee'], 'Knowledge', 'show', ['slug' => 'xss']);
        assert_true(str_contains($html, 'Xss'), 'rendered');
        foreach (['<script>alert', 'href="javascript:', '<img src=x onerror'] as $bad) {
            assert_true(!str_contains($html, $bad), $bad);
        }
    } finally { _de_cleanup($s); }
});

it('wiki comments: any user lists and adds them, deleting is author or admin', function () {
    $s = _wk_setup();
    try {
        $id = _wk($s, 'admin', 'create', [], ['title' => 'Guide'])[1]['id'];
        // A project with the page's id must not decide anything about its comments.
        while (!$s['services']['projects']->findById($id)) {
            $s['services']['projects']->create('Other', null, (int)$s['admin']['id']);
        }
        $post = fn(array $b) => _wk($s, 'employee', 'create', [], $b, [], 'CommentsHandler');
        [$code, $c] = $post(['entity' => 'knowledge_page', 'entity_id' => $id, 'body' => 'hi']);
        assert_eq([201, 'knowledge_page', $id], [$code, $c['entity_type'], $c['entity_id']]);
        assert_eq(404, $post(['entity' => 'knowledge_page', 'entity_id' => 999, 'body' => 'hi'])[0]);

        $list = fn(string $ref) => _wk($s, 'manager', 'indexForWiki', ['page' => $ref], null, [], 'CommentsHandler');
        assert_eq('hi', $list('guide')[1]['items'][0]['body']);
        assert_eq('hi', $list((string)$id)[1]['items'][0]['body']);
        assert_eq(404, $list('nope')[0]);
        assert_eq(1, _wk($s, 'admin', 'show', ['page' => 'guide'])[1]['comments_count']);

        $del = fn(string $who) => _wk($s, $who, 'destroy', ['id' => $c['id']], null, [], 'CommentsHandler')[0];
        assert_eq(403, $del('manager'));
        assert_eq(204, $del('employee'), 'the author, who is not in that project');
        assert_eq(0, count($s['recorded']), 'no events, as on the web');
    } finally { _de_cleanup($s); }
});

it('the kernel routes wiki ids and slugs', function () {
    $ref = new ReflectionClass(\App\Api\V1\ApiKernel::class);
    $kernel = $ref->newInstanceWithoutConstructor();
    foreach (['register', 'compile'] as $m) $ref->getMethod($m)->invoke($kernel);
    $match = fn(string $method, string $path) => $ref->getMethod('matchRoute')->invoke($kernel, $method, $path);
    assert_eq(['page' => 'my-guide'], $match('GET', '/api/v1/wiki/my-guide')['params']);
    assert_eq(['page' => '12'], $match('PATCH', '/api/v1/wiki/12')['params']);
    assert_eq('indexForWiki', $match('GET', '/api/v1/wiki/my-guide/comments')['action']);
    assert_eq('categories', $match('GET', '/api/v1/wiki-categories')['action']);
    assert_eq(null, $match('GET', '/api/v1/wiki/a/b'));
});
