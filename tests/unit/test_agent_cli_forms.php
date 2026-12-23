<?php
declare(strict_types=1);

// `otack forms / form / form-create / form-update`; helpers live in test_agent_cli.php.
require_once __DIR__ . '/test_agent_cli.php';

it('form-create posts the JSON from stdin, form-update patches, forms and form read', function () {
    _cliFixtureServer([
        'GET /api/v1/forms'     => [['status' => 200, 'body' => json_encode(['items' => [['id' => 5]]])]],
        'GET /api/v1/forms/5'   => [['status' => 200, 'body' => json_encode(['id' => 5, 'url' => 'http://x/f/h'])]],
        'POST /api/v1/forms'    => [['status' => 201, 'body' => json_encode(['id' => 6])]],
        'PATCH /api/v1/forms/6' => [['status' => 200, 'body' => json_encode(['id' => 6])]],
    ], function (int $port, string $log) {
        $home = _cliManagerHome($port);
        assert_eq(5, json_decode(_cli('forms', $home, '', 'manager')['out'], true)['items'][0]['id']);
        assert_eq('http://x/f/h', json_decode(_cli('form 5', $home, '', 'manager')['out'], true)['url']);
        $r = _cli('form-create', $home, '{"title":"Квіз","kind":"quiz"}', 'manager');
        assert_eq(0, $r['code'], $r['err']);
        assert_eq(0, _cli('form-update 6', $home, '{"promo_code":"A","embed_domains":["a.com"]}', 'manager')['code']);
        $writes = array_values(array_filter(_requestLog($log), fn($q) => $q['method'] !== 'GET'));
        assert_eq([['title' => 'Квіз', 'kind' => 'quiz'], ['promo_code' => 'A', 'embed_domains' => ['a.com']]], array_column($writes, 'body'));
    });
});

it('form commands refuse the bot scope, bad JSON and tokens before any request', function () {
    _cliFixtureServer([], function (int $port, string $log) {
        $home = _cliManagerHome($port);
        foreach (['forms', 'form 5', 'form-create', 'form-update 6'] as $c) {
            assert_eq(2, _cli($c, $home, '{"title":"x"}', 'agent')['code'], $c);
        }
        foreach (['', 'nope', '[]', '[{"title":"x"}]'] as $body) {
            assert_true(_cli('form-create', $home, $body, 'manager')['code'] !== 0, "body: $body");
        }
        foreach (['otk_owner', '\u006ftk_owner', 'line\notk_ABCDEFGH12345678', 'x\nOTACK_API_TOKEN=zzz'] as $token) {
            assert_eq(2, _cli('form-create', $home, '{"title":"' . $token . '"}', 'manager')['code'], $token);
        }
        assert_eq(2, _cli('form-create 5', $home, '{"title":"x"}', 'manager')['code']);
        assert_eq([], _requestLog($log));
    });
});

it('a 422 from the server names the broken field', function () {
    _cliFixtureServer(['POST /api/v1/forms' => [['status' => 422, 'body' => json_encode(['error' => 'validation_failed', 'fields' => ['fields[0].type' => 'unknown']])]]], function (int $port) {
        $r = _cli('form-create', _cliManagerHome($port), '{"title":"x"}', 'manager');
        assert_eq(1, $r['code']);
        assert_true(str_contains($r['err'], 'fields[0].type'), $r['err']);
    });
});
