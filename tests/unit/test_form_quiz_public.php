<?php
declare(strict_types=1);

// Public page end to end (controller + views): saving, errors, spam guard,
// expired page, rate limit, promo code never before the submission.

require_once __DIR__ . '/form_quiz_helpers.php';

use App\Service\FormSpamGuard;

const FQ_CODE = 'OTACK-SECRET-20';

/** Quiz saved through the builder; returns [setup, hash]. */
function _fq_open(array $over = []): array
{
    $s = _fq_setup();
    $id = _fq_save($s, _fq_quiz_payload($over))['id'];
    return [$s, $s['forms']->findById($id)['hash']];
}

/** What the controller hands to the view, read from the page itself. */
function _fq_input_value(string $html, string $name): ?string
{
    return preg_match('/name="' . preg_quote($name, '/') . '"[^>]*value="([^"]*)"/', $html, $m) ? html_entity_decode($m[1], ENT_QUOTES) : null;
}

it('public quiz: the page works and does not give the promo code away', function () {
    [$s, $hash] = _fq_open();
    try {
        $html = _fq_public($s, $hash);
        foreach (['goods', 'other', 'pain', 'name', 'email', 'phone', 'ts', 'ts_sig', FormSpamGuard::HONEYPOT_FIELD] as $n) {
            assert_true(str_contains($html, 'name="' . $n . '"'), "input $n");
        }
        assert_true(!str_contains($html, 'name="email_address"'), 'old honeypot is gone');
        assert_true(!str_contains($html, FQ_CODE), 'promo code in the form HTML');

        $bad = _fq_public($s, $hash, _fq_tokens($hash) + ['goods' => 'Одяг']);
        assert_true(!str_contains($bad, FQ_CODE), 'promo code on the error page');
        assert_true(str_contains($bad, 'Вкажіть email'), 'error text in the form language');
        assert_true(str_contains($bad, 'Перевірте позначені поля'));
        assert_eq([], _fq_submissions($s));
    } finally { _de_cleanup($s); }
});

it('public quiz: views get steps, errors, openStep and notice; the row they get has no promo code', function () {
    [$s, $hash] = _fq_open();
    try {
        // Same controller, but the template prints its variables.
        $dir = sys_get_temp_dir() . '/otack-fq-views-' . uniqid();
        mkdir($dir . '/public', 0777, true);
        foreach (['form', 'form-thanks'] as $v) {
            file_put_contents("$dir/public/$v.php", '<?php $v = get_defined_vars(); unset($v["data"], $v["path"], $v["template"], $v["this"]); echo json_encode($v);');
        }
        $x = $s['services'];
        $c = new App\Controller\PublicFormController(new App\View\Renderer($dir), null, $s['forms'], $x['form_submissions'], $s['settings'],
            $x['projects'], $x['columns'], $x['tasks'], new App\Repository\ActivityLogRepository($s['pdo']), $s['bus']);
        $post = function (array $data) use ($c, $hash): array {
            $req = new App\Http\Request('POST', '/f/' . $hash, [], $data, [], [], []);
            try { [, $out] = _de_with_body([], fn() => $c->submit($req, ['hash' => $hash])); } finally { i18n_reset_cache(); }
            return json_decode($out, true);
        };

        $v = $post(_fq_tokens($hash) + ['goods' => 'Інше', 'other' => 'Квіти']);
        assert_eq('s2', $v['openStep']);
        assert_eq(['pain', 'email'], array_keys($v['errors']));
        assert_eq('Квіти', $v['values']['other']);
        assert_eq(3, count($v['steps']));
        assert_eq(true, $v['hasPromo']);
        assert_eq('Перевірте позначені поля', $v['notice']);
        assert_true(!str_contains(json_encode($v), FQ_CODE), 'promo code reaches the form template');

        $v = $post(_fq_tokens($hash, 4000) + ['pain' => 'x', 'email' => 'a@shop.com']);
        assert_eq(['s3', []], [$v['openStep'], $v['errors']], 'nothing wrong → open the last step, ready to send');

        $v = $post(_fq_tokens($hash) + ['pain' => 'x', 'email' => 'a@shop.com']);
        assert_eq([true, FQ_CODE, 'Ваш промокод на знижку 20%'], [$v['saved'], $v['promo_code'], $v['promo_label']]);
        assert_eq([['label' => 'Що не подобається?', 'value' => 'x'], ['label' => 'Email', 'value' => 'a@shop.com']], $v['answers']);
        assert_true(!isset($v['form']['promo_code']), 'code only through promo_code');

        $v = $post([FormSpamGuard::HONEYPOT_FIELD => 'bot'] + _fq_tokens($hash));
        assert_eq([false, null, null, []], [$v['saved'], $v['promo_code'], $v['promo_label'], $v['answers']]);
        assert_true(!str_contains(json_encode($v), FQ_CODE), 'a bot must not get the code');
    } finally {
        foreach (['form', 'form-thanks'] as $n) @unlink("$dir/public/$n.php");
        @rmdir("$dir/public"); @rmdir($dir);
        _de_cleanup($s);
    }
});

it('public quiz: a good submission is stored by field key, hidden answers empty', function () {
    [$s, $hash] = _fq_open();
    try {
        $html = _fq_public($s, $hash, _fq_tokens($hash) + ['goods' => 'Одяг', 'other' => 'сміття', 'pain' => 'Повільно', 'email' => 'maryna@shop.com', 'phone' => '1']);
        assert_true(str_contains($html, 'nwl-brief-submitted'), 'success event for the parent page');
        assert_eq([['goods' => 'Одяг', 'other' => '', 'pain' => 'Повільно', 'name' => '', 'email' => 'maryna@shop.com', 'phone' => '1']], _fq_submissions($s));
    } finally { _de_cleanup($s); }
});

it('public form: a field with the key email_address is an ordinary field now', function () {
    $s = _fq_setup();
    try {
        $id = _fq_save($s, ['title' => 'T', 'locale' => 'en', 'fields' => [['key' => 'email_address', 'type' => 'email', 'label' => 'Email address', 'required' => true]]])['id'];
        $hash = $s['forms']->findById($id)['hash'];
        _fq_public($s, $hash, _fq_tokens($hash) + ['email_address' => 'a@b.com']);
        assert_eq([['email_address' => 'a@b.com']], _fq_submissions($s));
    } finally { _de_cleanup($s); }
});

it('public form: honeypot, forged signature and instant submit are dropped silently', function () {
    [$s, $hash] = _fq_open();
    try {
        $ok = ['pain' => 'x', 'email' => 'a@shop.com'];
        foreach ([
            'honeypot' => [FormSpamGuard::HONEYPOT_FIELD => 'x'] + _fq_tokens($hash),
            'honeypot array' => [FormSpamGuard::HONEYPOT_FIELD => ['x']] + _fq_tokens($hash),
            'forged'   => ['ts_sig' => str_repeat('0', 64)] + _fq_tokens($hash),
            'forged expired' => ['ts' => '100'] + _fq_tokens($hash),
            'too fast' => _fq_tokens($hash, 0),
            'other form' => _fq_tokens('anotherhash'),
            'no tokens' => [],
            'array ts' => ['ts' => ['1']] + _fq_tokens($hash),
        ] as $case => $tokens) {
            $html = _fq_public($s, $hash, $tokens + $ok);
            assert_true(str_contains($html, 'data-pf-thanks'), "$case: looks like success");
            assert_true(!str_contains($html, 'data-event') && !str_contains($html, FQ_CODE), "$case: no event, no code");
        }
        assert_eq([], _fq_submissions($s));
    } finally { _de_cleanup($s); }
});

it('public form: an expired page comes back with the answers and can be sent at once', function () {
    [$s, $hash] = _fq_open();
    try {
        $answers = ['pain' => 'Дорого "дуже" <b>', 'email' => 'a@shop.com', 'name' => 'Марина'];
        $html = _fq_public($s, $hash, _fq_tokens($hash, 3700) + $answers);
        assert_eq([], _fq_submissions($s), 'not saved yet');
        assert_true(str_contains($html, 'Сторінка застаріла, надішліть ще раз'), 'notice');
        assert_true(!str_contains($html, FQ_CODE), 'no promo code');
        assert_eq('Марина', _fq_input_value($html, 'name'));
        assert_true(str_contains($html, 'Дорого &quot;дуже&quot; &lt;b&gt;'), 'answer escaped');

        // Fresh tokens from that very page, sent without waiting.
        $fresh = ['ts' => _fq_input_value($html, 'ts'), 'ts_sig' => _fq_input_value($html, 'ts_sig')];
        $html = _fq_public($s, $hash, $fresh + $answers);
        assert_true(str_contains($html, 'nwl-brief-submitted'));
        assert_eq(1, count(_fq_submissions($s)));
    } finally { _de_cleanup($s); }
});

it('public form: over the rate limit the form comes back with the answers', function () {
    [$s, $hash] = _fq_open();
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    try {
        $answers = ['pain' => 'x', 'email' => 'last@shop.com'];
        for ($i = 0; $i < 5; $i++) _fq_public($s, $hash, _fq_tokens($hash) + $answers);
        $html = _fq_public($s, $hash, _fq_tokens($hash) + $answers);
        assert_eq(5, count(_fq_submissions($s)));
        assert_true(str_contains($html, 'Забагато спроб поспіль'), 'notice');
        assert_eq('last@shop.com', _fq_input_value($html, 'email'));
        assert_true(!str_contains($html, FQ_CODE));
    } finally { unset($_SERVER['REMOTE_ADDR']); _de_cleanup($s); }
});

it('public form: author and visitor text is escaped', function () {
    $s = _fq_setup();
    try {
        $x = '"><script>alert(1)</script>';
        $id = _fq_save($s, ['title' => $x, 'locale' => 'en', 'fields' => [
            ['key' => 'a', 'type' => 'text', 'label' => $x, 'required' => false],
            ['key' => 'b', 'type' => 'radio', 'label' => 'B', 'required' => true, 'options' => [$x]],
        ]])['id'];
        $hash = $s['forms']->findById($id)['hash'];
        $html = _fq_public($s, $hash) . _fq_public($s, $hash, _fq_tokens($hash) + ['a' => $x]);
        assert_true(!str_contains($html, '<script>alert'), 'raw script in the page');
        assert_true(str_contains($html, '&lt;script&gt;alert'));
    } finally { _de_cleanup($s); }
});
