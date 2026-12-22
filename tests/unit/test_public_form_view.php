<?php
declare(strict_types=1);

// Markup of the public form pages, rendered without a database: what the script
// relies on, escaping, and no promo code before a saved submission.

function _pfv(string $view, array $data): string
{
    $locale = $GLOBALS['__i18n_locale_resolved__'] ?? null;
    i18n_reset_cache();
    $GLOBALS['__i18n_locale_resolved__'] = 'uk';
    try {
        return @(new App\View\Renderer(APP_ROOT . '/views'))->render('public/' . $view, $data);
    } finally {
        i18n_reset_cache();
        if ($locale !== null) $GLOBALS['__i18n_locale_resolved__'] = $locale;
    }
}

function _pfv_form(array $over = []): string
{
    return _pfv('form', $over + [
        'form' => ['title' => 'Бриф', 'hash' => 'abcdefgh', 'description' => '<p>Опис</p>'],
        'fields' => [
            ['key' => 'kind', 'type' => 'radio', 'label' => 'Що зробити?', 'required' => true, 'options' => ['Сайт', 'Інше']],
            ['key' => 'other', 'type' => 'text', 'label' => 'Що саме?', 'required' => false, 'options' => [], 'show_if' => ['field' => 'kind', 'option' => 'Інше']],
            ['key' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => true, 'options' => []],
            ['key' => 'phone', 'type' => 'phone', 'label' => 'Телефон', 'required' => false, 'options' => []],
        ],
        'steps' => [], 'contact' => [['label' => 'Email', 'value' => 'hi@shop.com', 'kind' => 'email']],
        'errors' => [], 'values' => [], 'openStep' => null, 'notice' => null, 'hasPromo' => false,
        'honeypot' => 'hp', 'trap' => ['ts' => 1, 'sig' => 'x'],
    ]);
}

function _pfv_quiz(array $over = []): string
{
    $f = fn(string $key, string $step, string $type = 'text') => ['key' => $key, 'type' => $type, 'label' => $key, 'required' => false, 'options' => [], 'step' => $step];
    return _pfv_form($over + [
        'fields' => [$f('a', 's1'), $f('b', 's2', 'textarea')],
        'steps' => [
            ['id' => 's1', 'title' => 'Перший', 'required' => false, 'note' => ''],
            ['id' => 's2', 'title' => 'Другий', 'required' => true, 'note' => 'Умови: https://shop.otack.com.ua/terms'],
        ],
        'hasPromo' => true,
    ]);
}

function _pfv_thanks(array $over = []): string
{
    return _pfv('form-thanks', $over + [
        'form' => ['title' => 'Бриф', 'hash' => 'abcdefgh'], 'saved' => true,
        'promo_code' => null, 'promo_label' => null, 'answers' => [['label' => 'Email', 'value' => 'a@b.com']],
    ]);
}

it('public page: a plain form is one section, no progress, no script inline', function () {
    $html = _pfv_form();
    assert_eq(1, substr_count($html, '<section class="pf-step'));
    assert_true(str_contains($html, 'data-plain'));
    assert_true(!str_contains($html, 'role="progressbar"') && !str_contains($html, 'data-back') && !str_contains($html, 'data-staged'));
    assert_true(str_contains($html, 'Ваші відповіді') && str_contains($html, '<span>Надіслати</span>'));
    assert_true(str_contains($html, 'data-when="kind" data-option="Інше"'));
    assert_true(str_contains($html, '<div class="pf-pair">'), 'email and phone share a row');
    assert_true(str_contains($html, 'href="mailto:hi@shop.com"'));
    assert_true(preg_match('/<script(?![^>]*\ssrc=)/', $html) === 0 && !str_contains($html, 'onclick') && !str_contains($html, 'style="'));
    assert_true(!str_contains($html, 'forms.css') && !str_contains($html, 'fonts.googleapis'));
});

it('public page: a quiz has every step, progress, hidden step buttons and the promo button text', function () {
    $html = _pfv_quiz();
    assert_eq(2, substr_count($html, '<section class="pf-step'));
    assert_true(str_contains($html, '<section class="pf-step is-on">'), 'first step open');
    assert_true(str_contains($html, '<section class="pf-step" data-must>'));
    assert_true(str_contains($html, 'role="progressbar"') && str_contains($html, 'aria-valuemax="2"'));
    assert_true(preg_match('/data-back[^>]* hidden>/', $html) === 1 && preg_match('/data-skip hidden>/', $html) === 1);
    assert_true(str_contains($html, 'Отримати промокод') && str_contains($html, 'data-next="Далі"'));
    assert_true(str_contains($html, '<a href="https://shop.otack.com.ua/terms"'), 'note is linkified');
});

it('public page: errors are tied to their fields, the open step and the notice', function () {
    $html = _pfv_quiz(['errors' => ['b' => 'Заповніть це поле'], 'values' => ['b' => 'x'], 'openStep' => 's2', 'notice' => 'Перевірте позначені поля']);
    assert_true(str_contains($html, '<div class="pf-notice" role="alert">Перевірте позначені поля</div>'));
    assert_true(str_contains($html, '<section class="pf-step is-on" data-must>'));
    assert_true(str_contains($html, 'aria-describedby="e-b" aria-invalid="true"'));
    assert_true(str_contains($html, '<span>Заповніть це поле</span>'));
    assert_true(!str_contains($html, 'pf-intro-box is-open'), 'intro only on the first step');
});

it('public page: script in a label, note, option or answer stays text', function () {
    $x = '"><script>alert(1)</script>';
    $html = _pfv_quiz([
        'fields' => [['key' => 'a', 'type' => 'radio', 'label' => $x, 'required' => true, 'options' => [$x], 'step' => 's1']],
        'steps' => [['id' => 's1', 'title' => $x, 'required' => true, 'note' => $x]],
    ]) . _pfv_thanks(['answers' => [['label' => $x, 'value' => $x]]]);
    assert_true(!str_contains($html, '<script>alert'));
    assert_true(substr_count($html, '&lt;script&gt;alert') >= 6);
});

it('public page: the form never carries a promo code', function () {
    $html = _pfv_quiz(['form' => ['title' => 'T', 'hash' => 'abcdefgh', 'promo_code' => 'SECRET20'], 'promo_code' => 'SECRET20']);
    assert_true(!str_contains($html, 'SECRET20') && !str_contains($html, 'data-copy'));
});

it('public thanks: promo card only for a saved submission, otherwise the answers', function () {
    $with = _pfv_thanks(['promo_code' => 'SECRET20']);
    assert_true(str_contains($with, '<strong>SECRET20</strong>') && str_contains($with, 'Ваш промокод'));
    assert_true(str_contains($with, 'aria-live="polite"') && !str_contains($with, 'pf-sent'));
    assert_true(str_contains($with, 'nwl-brief-submitted'));

    $without = _pfv_thanks();
    assert_true(str_contains($without, 'Що ви надіслали') && str_contains($without, '<dd>a@b.com</dd>'));
    assert_true(!str_contains($without, 'data-copy'));

    $dropped = _pfv_thanks(['saved' => false, 'promo_code' => 'SECRET20', 'answers' => []]);
    assert_true(!str_contains($dropped, 'SECRET20') && !str_contains($dropped, 'data-event'));
});

it('public thanks: the author message replaces the line under the heading', function () {
    $html = _pfv_thanks(['form' => ['title' => 'T', 'success_message' => 'Свій <b>текст</b>'], 'answers' => []]);
    assert_true(str_contains($html, '<p class="pf-lead">Свій &lt;b&gt;текст&lt;/b&gt;</p>'));
    assert_true(str_contains($html, '>Дякуємо!</h2>'));
});

it('public not found: a localised page', function () {
    assert_true(str_contains(_pfv('form-not-found', []), 'Ця форма недоступна'));
    @http_response_code(200);
});
