<?php
declare(strict_types=1);

// Cards / List switch of forms, submissions, polls and links: the choice, its links and the shared table.

require_once __DIR__ . '/crm_helpers.php';

use App\View\ListMode;

it('ListMode: ?view= wins and is remembered; then the cookie of that page; else cards', function () {
    assert_eq(['list', true], ListMode::choose('forms', ['view' => 'list'], ['view_forms' => 'cards']));
    assert_eq(['list', false], ListMode::choose('forms', [], ['view_forms' => 'list']));
    assert_eq(['list', false], ListMode::choose('forms-data', [], ['view_forms_data' => 'list']));
    assert_eq(['cards', false], ListMode::choose('forms', ['view' => 'x'], ['view_polls' => 'list', 'view_forms' => '<b>']));
    assert_eq(['cards', false], ListMode::choose('forms', ['view' => ['list']], []));
});

it('ListMode::url keeps only filled params', function () {
    assert_eq('/forms', ListMode::url('/forms', ['kind' => '', 'q' => null]));
    assert_eq('/forms?kind=quiz&q=a%26b', ListMode::url('/forms', ['kind' => 'quiz', 'q' => 'a&b']));
});

it('forms list: type tabs keep the search, rows are escaped and carry the actions', function () {
    $form = ['id' => 7, 'hash' => 'abc', 'title' => '<b>x</b>', 'kind' => 'quiz', 'description' => '<p>R&amp;D <i>text</i></p>', 'created_at' => '2026-12-22 10:00:00'];
    $in = ['forms' => [$form], 'query' => 'sh&op', 'kind' => 'quiz', 'counts' => ['' => 3, 'form' => 2, 'quiz' => 1]];
    $html = _de_view()->render('forms/index', $in + ['mode' => 'list']);
    assert_true(str_contains($html, '&lt;b&gt;x&lt;/b&gt;') && !str_contains($html, '<b>x</b>'), 'title escaped');
    assert_true(str_contains($html, 'R&amp;D text'), 'description as plain text');
    assert_true(str_contains($html, 'data-form-id="7"') && str_contains($html, 'data-action="delete-form"'), 'row actions');
    assert_true(str_contains($html, 'href="/forms?kind=form&amp;q=sh%26op"'), 'tab keeps the search');
    assert_true(str_contains($html, 'href="/forms?kind=quiz&amp;q=sh%26op&amp;view=cards"'), 'switch keeps the filter');
    assert_true(str_contains($html, 'name="kind" value="quiz"'), 'search keeps the type');
    $cards = _de_view()->render('forms/index', $in + ['mode' => 'cards']);
    assert_true(str_contains($cards, 'cards-row') && !str_contains($cards, 'll-table'), 'cards view');
});

it('empty result of a filter offers a reset, not "build your first"', function () {
    $html = _de_view()->render('forms/index', ['forms' => [], 'query' => '', 'kind' => 'quiz', 'counts' => [], 'mode' => 'cards']);
    assert_true(str_contains($html, 'href="/forms">' . e(t('common.reset'))), 'reset link');
});

it('polls, links and submissions render as a list', function () {
    $v = _de_view(); $at = '2026-12-22 10:00:00';
    $polls = $v->render('polls/index', ['polls' => [['id' => 1, 'hash' => 'h', 'title' => 'P<', 'description' => null, 'status' => 'draft', 'created_at' => $at]],
        'counts' => [1 => 4], 'status' => '', 'query' => '', 'mode' => 'list']);
    assert_true(str_contains($polls, 'P&lt;') && !str_contains($polls, 'data-action="copy-link"'), 'a draft has no public link');
    $links = $v->render('links/index', ['links' => [['id' => 2, 'slug' => 's', 'title' => '', 'target_url' => 'https://e.x/?a=1&b=2', 'is_disabled' => 1, 'created_at' => $at]],
        'stats' => [2 => ['total' => 9, 'unique' => 5]], 'query' => '', 'mode' => 'list']);
    assert_true(str_contains($links, 'is-muted') && str_contains($links, 'a=1&amp;b=2') && str_contains($links, '>9</td>'), 'link row');
    $data = $v->render('forms-data/index', ['rows' => [['id' => 3, 'form_title' => 'F', 'data_json' => '{"a":"","b":["x","<y>"]}', 'status' => 'new', 'created_at' => $at]],
        'forms' => [], 'currentForm' => null, 'currentStatus' => '', 'query' => '', 'byStatus' => [], 'page' => 1, 'pages' => 1, 'mode' => 'list']);
    assert_true(str_contains($data, 'x, &lt;y&gt;') && str_contains($data, '/forms-data/3'), 'submission row shows the first answer');
});
