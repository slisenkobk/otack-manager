<?php
declare(strict_types=1);

// `otack wiki / wiki-get / wiki-create / wiki-update / wiki-delete`; helpers live in test_agent_cli.php.
require_once __DIR__ . '/test_agent_cli.php';

it('wiki commands list, read, create from stdin, patch only what was given, delete', function () {
    _cliFixtureServer([
        'GET /api/v1/wiki'          => [['status' => 200, 'body' => json_encode(['items' => [['id' => 5]], 'next_cursor' => null])]],
        'GET /api/v1/wiki/guide'    => [['status' => 200, 'body' => json_encode(['id' => 5, 'body_md' => '# x'])]],
        'POST /api/v1/wiki'         => [['status' => 201, 'body' => json_encode(['id' => 6])]],
        'PATCH /api/v1/wiki/6'      => [['status' => 200, 'body' => json_encode(['id' => 6])]],
        'DELETE /api/v1/wiki/guide' => [['status' => 204, 'body' => '']],
    ], function (int $port, string $log) {
        $home = _cliManagerHome($port);
        $run = fn(string $c, string $in = '') => _cli($c, $home, $in, 'manager');
        assert_eq(5, json_decode($run('wiki --q x')['out'], true)['items'][0]['id']);
        assert_eq('# x', json_decode($run('wiki-get guide')['out'], true)['body_md']);
        $r = $run('wiki-create --title Guide --category 3 --tags howto,faq', "# Hi\n");
        assert_eq(0, $r['code'], $r['err']);
        assert_eq(0, $run('wiki-update 6 --base-version v1 --title New')['code']);
        assert_eq('guide', json_decode($run('wiki-delete guide')['out'], true)['deleted']);
        $writes = array_values(array_filter(_requestLog($log), fn($q) => $q['method'] !== 'GET'));
        assert_eq([
            ['title' => 'Guide', 'category' => 3, 'tags' => ['howto', 'faq'], 'body_md' => "# Hi\n"],
            ['title' => 'New', 'base_version' => 'v1'],
            null,
        ], array_column($writes, 'body'));
    });
});

it('wiki commands refuse the bot scope, a bad ref, a missing base version and tokens before any request', function () {
    _cliFixtureServer([], function (int $port, string $log) {
        $home = _cliManagerHome($port);
        foreach (['wiki', 'wiki-get 5', 'wiki-create --title x', 'wiki-update 5 --base-version v', 'wiki-delete 5'] as $c) {
            assert_eq(2, _cli($c, $home, '', 'agent')['code'], $c);
        }
        foreach (['wiki-get ../me', 'wiki-delete', 'wiki-create', 'wiki-update 5 --title x'] as $c) {
            assert_eq(2, _cli($c, $home, '', 'manager')['code'], $c);
        }
        assert_eq(2, _cli('wiki-create --title x', $home, "OTACK_API_TOKEN=zzz\n", 'manager')['code']);
        assert_eq(2, _cli('wiki-create --title otk_ABCDEFGH12345678', $home, '', 'manager')['code']);
        assert_eq([], _requestLog($log));
    });
});
