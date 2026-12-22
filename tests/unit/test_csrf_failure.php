<?php
declare(strict_types=1);

// The 419 answer: a page for a plain form, JSON for scripts, both translated.
// Headers and the status can't be read in CLI, only the body.

require_once __DIR__ . '/web_app_helpers.php';

use App\Http\CsrfFailure;
use App\Http\Request;

function _csrf_fail(array $s, array $headers): string
{
    return _web_run($s, $s['employee'], fn() => CsrfFailure::respond(new Request('POST', '/tasks/1', [], ['_csrf' => 'old'], [], $headers, [])));
}

it('a plain form gets a translated page with links to sign in and back', function () {
    $s = _crm_setup();
    try {
        $s['services']['users']->updateLocale((int)$s['employee']['id'], 'uk');
        $html = _csrf_fail($s, ['host' => 'tasks.test:8080', 'referer' => 'http://tasks.test:8080/knowledge/a/edit?x=1&y=2', 'accept' => 'text/html']);
        assert_true(str_contains($html, 'Сесія закінчилася'), 'title');
        assert_true(str_contains($html, 'href="/login"'), 'sign in');
        assert_true(str_contains($html, 'href="/knowledge/a/edit?x=1&amp;y=2"'), 'back');
    } finally { _de_cleanup($s); }
});

it('the back link never leaves the site', function () {
    $s = _crm_setup();
    try {
        foreach (['https://evil.test/x', 'https://tasks.test//evil.test/x', 'javascript:alert(1)', 'https://tasks.test', ''] as $ref) {
            $html = _csrf_fail($s, ['host' => 'tasks.test', 'referer' => $ref]);
            assert_true(substr_count($html, 'href="/" class="cta-underline"') === 1, $ref);
            assert_true(!str_contains($html, 'evil') && !str_contains($html, 'javascript:'), $ref);
        }
    } finally { _de_cleanup($s); }
});

it('scripts get JSON with a readable text and a code', function () {
    $s = _crm_setup();
    try {
        $s['services']['users']->updateLocale((int)$s['employee']['id'], 'pl');
        foreach ([['accept' => 'application/json'], ['x-csrf-token' => 'old'], ['x-requested-with' => 'XMLHttpRequest']] as $h) {
            $r = json_decode(_csrf_fail($s, $h), true);
            assert_eq('csrf_mismatch', $r['code'] ?? null, json_encode($h));
            assert_true(str_starts_with($r['error'], 'Sesja wygasła'), $r['error']);
        }
    } finally { _de_cleanup($s); }
});
