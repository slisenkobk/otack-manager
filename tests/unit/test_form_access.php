<?php
declare(strict_types=1);

// Forms pages: a manager opens and lists only own forms, same as the write
// actions and the API. Another manager's quiz carries a promo code.

require_once __DIR__ . '/web_app_helpers.php';

function _fa_quiz(array $s, array $owner, string $title, string $promo): int
{
    return (new \App\Repository\FormRepository($s['pdo']))->create($title, null, [], [], (int)$owner['id'],
        definition: ['kind' => 'quiz', 'steps' => [], 'promo_code' => $promo, 'promo_label' => 'Your code']);
}

it('form builder: another manager gets 403 without the promo code; the owner and an admin get the form', function () {
    $s = _crm_setup();
    try {
        $id = _fa_quiz($s, $s['manager'], 'Alpha quiz', 'SECRET-20');
        $foreign = _web_call($s, $s['manager2'], 'Form', 'builder', ['id' => $id]);
        assert_true(!str_contains($foreign, 'SECRET-20') && !str_contains($foreign, 'Alpha quiz'), 'foreign form leaked');
        assert_true(str_contains($foreign, '403'), 'answers 403');
        foreach (['manager', 'admin'] as $who) {
            assert_true(str_contains(_web_call($s, $s[$who], 'Form', 'builder', ['id' => $id]), 'SECRET-20'), $who);
        }
        assert_true(!str_contains(_web_call($s, $s['manager2'], 'Form', 'builder'), '403'), 'a new form is open to every manager');
    } finally { _de_cleanup($s); }
});

it('forms list: a manager sees and finds own forms only, an admin sees all', function () {
    $s = _crm_setup();
    try {
        _fa_quiz($s, $s['manager'], 'Alpha quiz', 'A');
        _fa_quiz($s, $s['manager2'], 'Beta quiz', 'B');
        foreach ([[], ['q' => 'quiz']] as $query) {
            $html = _web_call($s, $s['manager'], 'Form', 'index', [], [], $query);
            assert_true(str_contains($html, 'Alpha quiz') && !str_contains($html, 'Beta quiz'), 'manager ' . json_encode($query));
            $html = _web_call($s, $s['admin'], 'Form', 'index', [], [], $query);
            assert_true(str_contains($html, 'Alpha quiz') && str_contains($html, 'Beta quiz'), 'admin ' . json_encode($query));
        }
    } finally { _de_cleanup($s); }
});
