<?php
declare(strict_types=1);

// The builder page and the forms list, rendered for a new form, a form saved
// before quizzes, and a quiz.

require_once __DIR__ . '/form_quiz_helpers.php';

use App\Service\FormDefinition;

function _fbv_builder(?array $form, ?string $kind = null): string
{
    return _de_view()->render('forms/builder', [
        'form'       => $form,
        'projects'   => [],
        'definition' => FormDefinition::decode($form ?? ['kind' => $kind]),
    ]);
}

/** The definition the page hands to form-builder.js. */
function _fbv_island(string $html): array
{
    preg_match('~<script type="application/json" id="builder-state-definition">(.*?)</script>~s', $html, $m);
    return json_decode($m[1] ?? '', true, 512, JSON_THROW_ON_ERROR);
}

function _fbv_hidden(string $html, string $attr): bool
{
    preg_match('~<[a-z0-9]+\b[^>]*' . preg_quote($attr, '~') . '[^>]*>~', $html, $m);
    assert_true(isset($m[0]), 'no element with ' . $attr);
    return str_ends_with($m[0], ' hidden>');
}

/** A warning in a view must fail the test, not print into the page. */
function _fbv_strict(callable $fn): void
{
    set_error_handler(function (int $no, string $msg, string $file, int $line) {
        throw new \ErrorException($msg, 0, $no, $file, $line);
    });
    try { $fn(); } finally { restore_error_handler(); }
}

it('builder view: a new form renders without warnings, one page, not a quiz', function () {
    _fbv_strict(function () {
        $html = _fbv_builder(null);
        $def = _fbv_island($html);
        assert_eq(['form', null, []], [$def['kind'], $def['steps'], $def['fields']]);
        assert_eq(FormDefinition::RESERVED_KEYS, $def['reserved']);
        assert_eq(false, _fbv_hidden($html, 'data-action="add-field"'));
        assert_eq(true, _fbv_hidden($html, 'data-action="add-step"'));
        assert_true(str_contains($html, 'data-promo-code'), 'promo code is offered to a plain form');
    });
});

it('builder view: ?kind=quiz opens a new quiz', function () {
    _fbv_strict(function () {
        $html = _fbv_builder(null, 'quiz');
        assert_eq('quiz', _fbv_island($html)['kind']);
        assert_eq(true, _fbv_hidden($html, 'data-action="add-field"'));
        assert_eq(false, _fbv_hidden($html, 'data-action="add-step"'));
        assert_eq(true, _fbv_hidden($html, 'data-show="form"'));
    });
});

it('builder view: a form saved before quizzes keeps its fields and stays on one page', function () {
    $s = _fq_setup();
    try {
        $id = $s['forms']->create('Old', null,
            [['key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true, 'options' => []]],
            [], (int)$s['admin']['id'], 'en');
        _fbv_strict(function () use ($s, $id) {
            $def = _fbv_island(_fbv_builder($s['forms']->findById($id)));
            assert_eq(['form', null], [$def['kind'], $def['steps']]);
            assert_eq(['name'], array_column($def['fields'], 'key'));
        });
    } finally { _de_cleanup($s); }
});

it('builder view: a saved quiz arrives with steps, conditions and promo code', function () {
    $s = _fq_setup();
    try {
        $res = _fq_save($s, _fq_quiz_payload());
        _fbv_strict(function () use ($s, $res) {
            $html = _fbv_builder($s['forms']->findById($res['id']));
            $def = _fbv_island($html);
            assert_eq($res['steps'], $def['steps']);
            assert_eq($res['fields'], $def['fields']);
            assert_true(str_contains($html, 'value="OTACK-SECRET-20"'), 'promo code in its input');
        });
        $list = _de_view()->render('forms/index', ['forms' => $s['forms']->listAll(''), 'query' => '']);
        assert_true(str_contains($list, '>' . t('forms.kind.quiz') . '</span>'), 'quiz badge in the list');
        assert_true(str_contains($list, 'href="/forms/new?kind=quiz"'), 'quiz can be created from the list');
    } finally { _de_cleanup($s); }
});

it('builder view: </script> in labels, options and footer cannot close the data islands', function () {
    $evil = '</script><img src=x onerror=alert(1)>';
    $form = [
        'id' => 1, 'hash' => 'abc', 'title' => $evil, 'description' => null, 'locale' => 'en',
        'fields_json' => json_encode([['key' => 'a', 'type' => 'radio', 'label' => $evil, 'required' => false, 'options' => [$evil]]]),
        'footer_json' => json_encode(['company_name' => $evil]),
        'promo_code' => $evil,
    ];
    $html = _fbv_builder($form);
    assert_true(!str_contains($html, '<img'), 'markup from data reached the page');
    assert_eq($evil, _fbv_island($html)['fields'][0]['label']);
    assert_eq(3, substr_count($html, '</script>'));
});
