<?php
// The CSP header of real public pages for forms and polls with their own `embed_domains`.
// Sorted after the two files it takes helpers from: run.php requires each file once.

require_once __DIR__ . '/test_forms_write.php';
require_once __DIR__ . '/test_security_headers.php';

const EMB_LIST   = ['example.com', 'localhost'];
const EMB_HEADER = "'self' https://example.com https://*.example.com http://localhost:* https://localhost:*";

/** Published form with this list; returns its path. */
function emb_form(string $token, array $domains, array $over = []): string {
    $r = fw_call('POST', '/forms', $token, $over + ['title' => 'Embed', 'locale' => 'en', 'embed_domains' => $domains,
        'fields' => [['key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true]]]);
    assert_eq(201, $r['status']);
    return '/f/' . $r['json']['hash'];
}

/** Poll with this list; returns its path. */
function emb_poll(\PDO $pdo, array $domains, string $status = 'active'): string {
    $repo = new \App\Repository\PollRepository($pdo);
    $id = $repo->create('Embed', null, \App\Repository\PollRepository::defaultFields(), [], 1, 'en', 'email', null, null, $domains);
    $pdo->prepare('UPDATE polls SET status = ? WHERE id = ?')->execute([$status, $id]);
    return '/p/' . $repo->findById($id)['hash'];
}

/** Signed time-trap of a page opened a minute ago. */
function emb_trap(string $path, string $fallback): array {
    $ts = time() - 60;
    $secret = app_secret() !== '' ? app_secret() : $fallback;
    return ['ts' => $ts, 'ts_sig' => hash_hmac('sha256', $ts . '|' . substr($path, 3), $secret)];
}

/** Checks one answer: a single policy, the expected frame-ancestors, a marker in the page. */
function emb_expect(string $want, string $method, string $path, array $post = [], string $marker = ''): array {
    $h = sec_headers($method, $path, $post);
    assert_eq($want, sec_frame_ancestors($h['csp']), "$method $path $marker");
    assert_eq(1, $h['count'], "$method $path: one policy");
    assert_eq(null, $h['xfo'], "$method $path X-Frame-Options");
    assert_true(str_contains($h['csp'], "form-action 'self'") && str_contains($h['csp'], "default-src 'self'"), $h['csp']);
    assert_true($marker === '' || str_contains($h['body'], $marker), "$method $path: no '$marker' in the page");
    return $h;
}

api_it('a public form opens for its own sites: page, errors, thanks', function () {
    [$pdo, $tok] = forms_setup();
    $pdo->exec('UPDATE form_submissions SET remote_ip = NULL'); // the per-IP limit test_forms.php has used up
    $path = emb_form($tok, EMB_LIST);
    $trap = emb_trap($path, 'otack-form-time-trap-fallback');
    $h = emb_expect(EMB_HEADER, 'GET', $path, [], 'data-domains="example.com localhost"');
    preg_match("/script-src 'self' 'nonce-([^']+)'/", $h['csp'], $m);
    assert_true(!empty($m[1]) && str_contains($h['csp'], "style-src-elem 'self' 'nonce-{$m[1]}'"), 'one nonce per answer');
    emb_expect(EMB_HEADER, 'POST', $path, $trap, 'pf-notice');
    emb_expect(EMB_HEADER, 'POST', $path, $trap + ['name' => 'Ann'], 'data-event="nwl-brief-submitted"');
    emb_expect(EMB_HEADER, 'POST', $path, ['ts' => 0], 'data-pf-thanks');
});

api_it('two forms do not share their sites; an empty list means our own pages only', function () {
    [$pdo, $tok] = forms_setup();
    $a = emb_form($tok, ['a.com']);
    $b = emb_form($tok, ['b.com'], fw_quiz());
    $none = emb_form($tok, []);
    emb_expect("'self' https://a.com https://*.a.com", 'GET', $a);
    emb_expect("'self' https://b.com https://*.b.com", 'GET', $b);
    emb_expect("'self'", 'GET', $none, [], 'data-domains=""');
    emb_expect("'self'", 'POST', $none);

    // Even a row spoiled behind the app's back adds nothing to the header.
    $pdo->prepare('UPDATE forms SET embed_domains = ? WHERE hash = ?')
        ->execute([json_encode(["x.com; script-src *", "y.com\r\nX-Evil: 1"]), substr($none, 3)]);
    emb_expect("'self'", 'GET', $none);
    // An archived form is a 404 page.
    $pdo->prepare("UPDATE forms SET status = 'archived' WHERE hash = ?")->execute([substr($a, 3)]);
    emb_expect("'none'", 'GET', $a);
});

api_it('a public poll opens for its own sites on every stage, also when closed', function () {
    [$pdo] = forms_setup();
    $pdo->exec('DELETE FROM poll_votes');
    $path = emb_poll($pdo, EMB_LIST);
    $trap = emb_trap($path, 'otack-poll-time-trap-fallback');
    emb_expect(EMB_HEADER, 'GET', $path, [], 'data-domains="example.com localhost"');
    emb_expect(EMB_HEADER, 'POST', $path, $trap + ['contact' => 'nope'], 'pf-field--invalid');
    $vote = emb_expect(EMB_HEADER, 'POST', $path, $trap + ['contact' => 'v@example.com'], 'contact_token')['body'];
    $value = fn(string $n) => preg_match('/name="' . $n . '"\s+value="([^"]*)"/', $vote, $m) ? $m[1] : '';
    $ballot = $trap + ['contact' => 'v@example.com', 'contact_token' => $value('contact_token'), 'contact_token_ts' => $value('contact_token_ts')];
    emb_expect(EMB_HEADER, 'POST', $path, $ballot + ['choice' => 'nope'], 'pf-error');
    emb_expect(EMB_HEADER, 'POST', $path, $ballot + ['choice' => 'opt_1'], 'data-event="nwl-poll-voted"');
    emb_expect(EMB_HEADER, 'POST', $path, $trap + ['contact' => 'v@example.com'], 'fa-circle-info');

    foreach (['closed', 'draft'] as $status) {
        $p = emb_poll($pdo, ['b.com'], $status);
        emb_expect("'self' https://b.com https://*.b.com", 'GET', $p);
        emb_expect("'self' https://b.com https://*.b.com", 'POST', $p);
    }
    emb_expect("'self'", 'GET', emb_poll($pdo, []));
});

api_it('an exception on a public form page closes it again', function () {
    [$pdo, $tok] = forms_setup();
    $pdo->exec('UPDATE form_submissions SET remote_ip = NULL');
    $path = emb_form($tok, EMB_LIST);
    // The page is opened for its sites first; saving the answer then fails.
    $pdo->exec("CREATE TRIGGER emb_fail BEFORE INSERT ON form_submissions BEGIN SELECT RAISE(ABORT, 'emb test'); END");
    try {
        emb_expect("'none'", 'POST', $path, emb_trap($path, 'otack-form-time-trap-fallback') + ['name' => 'Ann']);
    } finally { $pdo->exec('DROP TRIGGER emb_fail'); }
});
