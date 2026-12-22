<?php
declare(strict_types=1);

// Forms Data list: a manager sees, counts and searches only own forms.

require_once __DIR__ . '/web_app_helpers.php';

function _fd_form(array $s, array $owner, string $title): int
{
    return (new \App\Repository\FormRepository($s['pdo']))->create($title, null, [], [], (int)$owner['id']);
}

it('manager gets own forms in the list, the counters, the filter and the badge; admin gets all', function () {
    $s = _crm_setup();
    try {
        $subs = $s['services']['form_submissions'];
        $a = _fd_form($s, $s['manager'], 'Alpha form');
        $b = _fd_form($s, $s['manager2'], 'Beta form');
        $subs->create($a, ['n' => 'x'], []);
        $done = $subs->create($b, ['n' => 'y'], []);
        $subs->create($b, ['n' => 'z'], []);
        $subs->setStatus($done, 'done');
        $m = (int)$s['manager']['id'];

        assert_eq([1, 3], [$subs->countAll(null, null, '', $m), $subs->countAll()]);
        assert_eq([1, 2], [$subs->countNew($m), $subs->countNew()]);
        assert_eq([0, 1], [$subs->countByStatus($m)['done'] ?? 0, $subs->countByStatus()['done']]);
        assert_eq([], $subs->listAll($b, null, '', $m), 'a foreign form id in the URL');

        $html = _web_call($s, $s['manager'], 'FormData', 'index');
        assert_true(str_contains($html, 'Alpha form') && !str_contains($html, 'Beta form'), 'manager page');
        $html = _web_call($s, $s['admin'], 'FormData', 'index');
        assert_true(str_contains($html, 'Alpha form') && str_contains($html, 'Beta form'), 'admin page');
    } finally { _de_cleanup($s); }
});

it('search ignores the case of Cyrillic; pages hold 50', function () {
    $s = _crm_setup();
    try {
        $subs = $s['services']['form_submissions'];
        $f = _fd_form($s, $s['manager'], 'Замовлення ЇЖІ');
        for ($i = 0; $i < 50; $i++) $subs->create($f, ['n' => "row $i"], []);
        $subs->create($f, ['name' => 'Ярослава ЄВРОПА'], []);
        assert_eq(1, $subs->countAll(null, null, 'європа'));
        assert_eq(51, $subs->countAll(null, null, 'ЗАМОВЛЕННЯ їжі'));

        $links = fn(string $html) => preg_match_all('#href="/forms-data/\d+"#', $html);
        $p1 = _web_call($s, $s['manager'], 'FormData', 'index');
        assert_eq(50, $links($p1));
        assert_true(str_contains($p1, 'class="pager"'));
        assert_eq(1, $links(_web_call($s, $s['manager'], 'FormData', 'index', [], [], ['page' => '2'])));
        assert_eq(1, $links(_web_call($s, $s['manager'], 'FormData', 'index', [], [], ['page' => '99'])), 'past the end = last page');
    } finally { _de_cleanup($s); }
});
