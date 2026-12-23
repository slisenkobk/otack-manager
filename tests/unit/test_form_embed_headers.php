<?php
// FrameEmbed: what may be typed as a site, and what a stored list turns into in
// the CSP and in embed-bridge.js. Saving and the migration: test_embed_domains.php;
// real responses: tests/api/test_security_headers_embed.php.
use App\Http\ContentSecurityPolicy;
use App\Http\FrameEmbed;

function _fe_row(mixed $domains): array {
    return ['embed_domains' => is_string($domains) || $domains === null ? $domains : json_encode($domains)];
}

it('frame embed: typed entries become bare hosts', function () {
    foreach ([
        'example.com'                              => 'example.com',
        'https://example.com'                      => 'example.com',
        'HTTP://WWW.Example.COM:8443/a/b?c=d#e'    => 'example.com',
        '//example.com/x'                          => 'example.com',
        'example.com?utm=1'                        => 'example.com',
        'example.com.'                             => 'example.com',
        '*.example.com'                            => 'example.com',
        '*.www.example.com'                        => 'example.com',
        'www.www.example.com'                      => 'example.com',
        'www.com'                                  => 'www.com',
        'shop.example-site.com.ua'                 => 'shop.example-site.com.ua',
        'localhost'                                => 'localhost',
        'LOCALHOST.'                               => 'localhost',
        'http://localhost:3000/page'               => 'localhost',
        '127.0.0.1:8080'                           => '127.0.0.1',
        'https://приклад.укр/шлях'                 => 'xn--80aikifvh.xn--j1amh',
        '*.Приклад.УКР'                            => 'xn--80aikifvh.xn--j1amh',
        'xn--80aikifvh.xn--j1amh'                  => 'xn--80aikifvh.xn--j1amh',
    ] as $typed => $host) {
        assert_eq([[$host], null], FrameEmbed::parse($typed), $typed);
        assert_eq([[$host], null], FrameEmbed::parse([$typed]), "array: $typed");
        assert_eq([[$host], null], FrameEmbed::parse($host), "stored host parses to itself: $host");
    }
});

it('frame embed: a list is split by lines, commas, semicolons and spaces, without repeats', function () {
    assert_eq([['a.com', 'b.com', 'c.com', 'localhost'], null],
        FrameEmbed::parse(" a.com\r\nb.com, https://www.a.com/;c.com\t\n\n localhost;"));
    foreach (['', " \n , ; ", [], ['']] as $empty) assert_eq([[], null], FrameEmbed::parse($empty));
    $twenty = array_map(fn($n) => "s$n.com", range(1, 20));
    assert_eq([$twenty, null], FrameEmbed::parse([...$twenty, 's1.com']), 'a repeat does not count');
    assert_eq([[], ['code' => 'too_many', 'at' => null, 'entry' => '']], FrameEmbed::parse([...$twenty, 's21.com']));
});

it('frame embed: everything that is not a domain is refused by name', function () {
    foreach ([
        'example', 'com.', '*', '*.com', 'ex*mple.com', '*.*.example.com', '*.localhost', 'www.localhost', 'a.localhost',
        '1.2.3.4', '127.0.0.2', '127.1', '0x7f.1', '[::1]', 'http://[::1]:80/', '１２７.0.0.2',
        '-a.com', 'a-.com', 'a..com', '.com', 'a_b.com', str_repeat('a', 64) . '.com', str_repeat('a.', 130) . 'com',
        'user@example.com', 'https://user:pass@example.com', 'example.com:port', 'example.com:*', 'ftp://example.com',
        'javascript:alert(1)', 'data:text/html', 'https://', '\\\\example.com', 'example.com\\x', 'example.com%0d%0aX',
        "'none'", "'self'", '"example.com"', '<b>.com', "example.com'", "example.com\0.com", 'http:', 'https:',
    ] as $bad) {
        [$hosts, $error] = FrameEmbed::parse(['good.com', $bad]);
        assert_eq([[], 'invalid', 1, $bad], [$hosts, $error['code'] ?? null, $error['at'] ?? null, $error['entry'] ?? null], var_export($bad, true));
    }
    // One array entry is one site: separators inside it are not split, so nothing slips through.
    foreach (['a.com b.com', "a.com\r\nSet-Cookie: x=1", 'a.com; script-src *', 'a.com,b.com', "a.com\u{00A0}b.com"] as $bad) {
        assert_eq('invalid', FrameEmbed::parse([$bad])[1]['code'] ?? null, var_export($bad, true));
    }
    foreach ([[['a.com']], [5], [null], [true], 5, null, true] as $bad) {
        assert_eq('invalid', FrameEmbed::parse($bad)[1]['code'] ?? null, var_export($bad, true));
    }
    assert_eq('script-src', FrameEmbed::parse("a.com; script-src *")[1]['entry']);
    assert_true(str_contains(FrameEmbed::message(FrameEmbed::parse('a.com foo')[1]), ': foo'), 'the message names the entry');
    assert_true(str_contains(FrameEmbed::message(['code' => 'too_many', 'at' => null, 'entry' => '']), '20'), 'the limit is in the message');
});

it('frame embed: without ext-intl a national domain is a clear error, its punycode form works', function () {
    $code = 'require ' . var_export(dirname(__DIR__, 2) . '/system/bootstrap.php', true) . ';'
        . 'echo json_encode([App\Http\FrameEmbed::parse("приклад.укр")[1]["code"], App\Http\FrameEmbed::parse("xn--80aikifvh.xn--j1amh")[0]]);';
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -d disable_functions=idn_to_ascii -r ' . escapeshellarg($code));
    assert_eq('["no_idn",["xn--80aikifvh.xn--j1amh"]]', $out);
});

it("frame embed: frame-ancestors is 'self' plus the sites of this row", function () {
    assert_eq("'self' https://example.com https://*.example.com http://localhost:* https://localhost:* http://127.0.0.1:* https://127.0.0.1:*",
        FrameEmbed::frameAncestors(_fe_row(['example.com', 'localhost', '127.0.0.1'])));
    foreach ([null, '', '[]', '{}', 'null', '"example.com"', 'example.com', '[1,null,["a.com"]]'] as $none) {
        assert_eq("'self'", FrameEmbed::frameAncestors(_fe_row($none)), var_export($none, true));
    }
    assert_eq("'self'", FrameEmbed::frameAncestors([]), 'a row without the column');
});

it('frame embed: a spoiled database row cannot reach the header or the page', function () {
    $row = _fe_row(['good.com', "a.com; script-src *", "b.com\r\nX-Evil: 1", "c.com\n", "'none'", '*', '*.d.com', 'e.com"', 'F.com', 'https://g.com', '1.2.3.4', '']);
    assert_eq(['good.com'], FrameEmbed::domains($row));
    assert_eq("'self' https://good.com https://*.good.com", FrameEmbed::frameAncestors($row));
    assert_true(str_contains(FrameEmbed::scriptTag($row), 'data-domains="good.com"'));
});

it('frame embed: the policy is closed by default and differs in frame-ancestors only', function () {
    $closed = ContentSecurityPolicy::build();
    assert_true(str_contains($closed, "; frame-ancestors 'none'; "), $closed);
    $open = ContentSecurityPolicy::build(FrameEmbed::frameAncestors(_fe_row(['example.com'])));
    assert_eq($closed, str_replace("frame-ancestors 'self' https://example.com https://*.example.com", "frame-ancestors 'none'", $open));
});

it('frame embed: script tag carries the list of this row and the event', function () {
    $tag = FrameEmbed::scriptTag(_fe_row(['example.com', 'localhost']), 'nwl-brief-submitted');
    assert_true(str_contains($tag, '/assets/js/embed-bridge.js'), $tag);
    assert_true(str_contains($tag, 'data-domains="example.com localhost"'), $tag);
    assert_true(str_contains($tag, 'data-event="nwl-brief-submitted"'), $tag);
    assert_true(!str_contains(FrameEmbed::scriptTag([]), 'data-event'), 'no event without argument');
});

it('frame embed: public views load the bridge (thank-you screens post, forms only remember)', function () {
    $v = dirname(__DIR__, 2) . '/views/public/';
    assert_true(str_contains(file_get_contents($v . 'form.php'), 'FrameEmbed::scriptTag($form)'), 'form.php');
    assert_true(str_contains(file_get_contents($v . 'poll.php'), 'FrameEmbed::scriptTag($poll)'), 'poll.php');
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

it('embed-bridge.js: posts only to a parent from the current list (needs node)', function () {
    if (trim((string)shell_exec('command -v node 2>/dev/null')) === '') { echo "    (no node, not checked)\n"; return; }
    $out = shell_exec('node ' . escapeshellarg(__DIR__ . '/embed_bridge_check.js')
        . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/public/assets/js/embed-bridge.js') . ' 2>&1');
    assert_eq('ok', trim((string)$out));
});
