<?php
// Pins the Content-Security-Policy header sent by public/index.php. Regression
// coverage for Fix 1 (agreed 2026-08-27): `form-action` and `base-uri` were
// missing — neither falls back to `default-src`, so without them an injected
// <form action="https://evil"> could post off-site and an injected
// <base href="https://evil"> could re-point every relative URL on the page.
api_it('CSP header includes form-action and base-uri (and every prior directive)', function () {
    $ctx = stream_context_create([
        'http' => ['method' => 'GET', 'ignore_errors' => true, 'timeout' => 5],
    ]);
    $body = @file_get_contents('http://localhost:8765/login', false, $ctx);
    assert_true($body !== false, 'GET /login should respond');
    $meta = $http_response_header ?? [];
    $csp = null;
    foreach ($meta as $h) {
        if (stripos($h, 'content-security-policy:') === 0) {
            $csp = trim(substr($h, strlen('content-security-policy:')));
        }
    }
    assert_true($csp !== null, 'Content-Security-Policy header must be present');

    $directives = array_map('trim', explode(';', (string)$csp));
    $names = array_map(function (string $d) {
        return trim(explode(' ', $d, 2)[0]);
    }, $directives);

    foreach ([
        'default-src', 'img-src', 'style-src-elem', 'style-src-attr',
        'script-src', 'font-src', 'connect-src', 'frame-ancestors',
        'form-action', 'base-uri',
    ] as $expected) {
        assert_true(in_array($expected, $names, true), "CSP missing directive: $expected (got: $csp)");
    }

    assert_true(str_contains((string)$csp, "form-action 'self'"), "form-action must be 'self' (got: $csp)");
    assert_true(str_contains((string)$csp, "base-uri 'self'"), "base-uri must be 'self' (got: $csp)");
});

// Public form / poll embedding: /f/{hash} and /p/{hash} (GET page + POST
// result incl. thank-you, same path) allow framing by FrameEmbed::PARENT_DOMAINS; every other
// surface keeps frame-ancestors 'none'. No X-Frame-Options anywhere (CSP
// frame-ancestors supersedes it, and the app never sent one).
function sec_headers(string $method, string $path): array {
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'ignore_errors' => true, 'timeout' => 5, 'follow_location' => 0,
        'header' => ['Content-Type: application/x-www-form-urlencoded'],
        'content' => $method === 'POST' ? 'ts=0' : '',
    ]]);
    @file_get_contents('http://localhost:8765' . $path, false, $ctx);
    $out = ['csp' => null, 'xfo' => null];
    foreach ($http_response_header ?? [] as $h) {
        if (stripos($h, 'content-security-policy:') === 0) $out['csp'] = trim(substr($h, 24));
        if (stripos($h, 'x-frame-options:') === 0) $out['xfo'] = trim(substr($h, 16));
    }
    return $out;
}

function sec_frame_ancestors(?string $csp): ?string {
    foreach (array_map('trim', explode(';', (string)$csp)) as $d) {
        if (str_starts_with($d, 'frame-ancestors ')) return substr($d, 16);
    }
    return null;
}

api_it('public form + poll pages (GET, POST/thank-you) allow framing by our own sites only', function () {
    $allow = "'self' https://neoweblab.eu https://*.neoweblab.eu"
        . ' https://shop.otack.com.ua https://*.shop.otack.com.ua https://shop.otack.eu https://*.shop.otack.eu';
    foreach ([['GET', '/f/hash-embed1'], ['POST', '/f/hash-embed1'], ['GET', '/p/poll-embed1'], ['POST', '/p/poll-embed1']] as [$m, $p]) {
        $h = sec_headers($m, $p);
        assert_eq($allow, sec_frame_ancestors($h['csp']), "$m $p frame-ancestors");
        assert_true(str_contains((string)$h['csp'], "form-action 'self'"), "$m $p form-action");
        assert_eq(null, $h['xfo'], "$m $p must not send X-Frame-Options");
    }
});

api_it("login, admin pages and the API keep frame-ancestors 'none'", function () {
    foreach ([['GET', '/login'], ['GET', '/dashboard'], ['GET', '/forms'], ['GET', '/api/v1/ping'], ['GET', '/f/x/../../login']] as [$m, $p]) {
        $h = sec_headers($m, $p);
        assert_eq("'none'", sec_frame_ancestors($h['csp']), "$m $p frame-ancestors");
        assert_eq(null, $h['xfo'], "$m $p X-Frame-Options (app never sent one)");
    }
});
