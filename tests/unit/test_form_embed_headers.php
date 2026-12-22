<?php
// Public form / poll embedding (iframe on neoweblab.eu and the Otack Shop landings): only /f/{hash} and
// /p/{hash} — GET page and POST result (errors, vote stage, thank-you) share
// the path — get the allowlist; everything else keeps frame-ancestors 'none'.
// HTTP-level coverage of the real headers: tests/api/test_security_headers.php.
use App\Http\FrameEmbed;

const FE_ALLOW = "'self' https://neoweblab.eu https://*.neoweblab.eu"
    . ' https://shop.otack.com.ua https://*.shop.otack.com.ua https://shop.otack.eu https://*.shop.otack.eu';

it('frame embed: public form and poll paths get the parent-site allowlist', function () {
    foreach (['/f/AbCdEf12', '/f/hash-8001', '/p/Poll_hash-1', '/p/abcdefgh'] as $p) {
        assert_true(FrameEmbed::isEmbeddablePath($p), "$p must be embeddable");
        assert_eq(FE_ALLOW, FrameEmbed::frameAncestors($p), $p);
    }
});

it("frame embed: admin, auth, API, short links and odd paths stay 'none'", function () {
    foreach ([
        '/', '/login', '/register', '/dashboard', '/forms', '/forms/1', '/polls/3',
        '/api/v1/ping', '/api/v1/forms', '/s/slug', '/install', '/admin/settings',
        '/f/', '/p/', '/f', '/f/abc/extra', '/f/../dashboard', '/f/abc/../../login',
        '/f/abc%2F..', '/forms-data/1', '/fx/abc', '/x/f/abc', '/F/abc',
    ] as $p) {
        assert_true(!FrameEmbed::isEmbeddablePath($p), "$p must not be embeddable");
        assert_eq("'none'", FrameEmbed::frameAncestors($p), $p);
    }
});

it('frame embed: script tag hands the same allowlist and the event to embed-bridge.js', function () {
    $tag = FrameEmbed::scriptTag('nwl-brief-submitted');
    assert_true(str_contains($tag, '/assets/js/embed-bridge.js'), $tag);
    assert_true(str_contains($tag, 'data-domains="' . implode(' ', FrameEmbed::PARENT_DOMAINS) . '"'), $tag);
    assert_true(str_contains($tag, 'data-event="nwl-brief-submitted"'), $tag);
    assert_true(!str_contains(FrameEmbed::scriptTag(), 'data-event'), 'no event without argument');
});

it('frame embed: public views load the bridge (thank-you screens post, forms only remember)', function () {
    $v = dirname(__DIR__, 2) . '/views/public/';
    assert_true(str_contains(file_get_contents($v . 'form.php'), 'FrameEmbed::scriptTag()'), 'form.php');
    assert_true(str_contains(file_get_contents($v . 'poll.php'), 'FrameEmbed::scriptTag()'), 'poll.php');
    assert_true(str_contains(file_get_contents($v . 'form-thanks.php'), "(\$saved ?? true) ? 'nwl-brief-submitted' : null"), 'form-thanks.php');
    assert_true(str_contains(file_get_contents($v . 'poll-thanks.php'), "'nwl-poll-voted'"), 'poll-thanks.php');
});

it('frame embed: silent rejects (honeypot, time-trap) render thanks without the submitted event', function () {
    $c = dirname(__DIR__, 2) . '/system/Controller/';
    $form = file_get_contents($c . 'PublicFormController.php');
    assert_eq(substr_count($form, 'renderThanks($form, false)'), 1, 'form silent reject');
    assert_eq(substr_count($form, 'renderThanks($form, true'), 1, 'only a saved submission reports success');
    assert_eq(substr_count(file_get_contents($c . 'PublicPollController.php'), 'renderThanks($poll, false)'), 2, 'poll silent rejects');
});
