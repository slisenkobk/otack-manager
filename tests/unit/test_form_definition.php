<?php
declare(strict_types=1);

// Builder payload → stored form definition: keys, steps, conditions, contacts.

use App\Service\FormDefinition;
use App\Service\FormSpamGuard;

/** Shorthand builder field. */
function _fd(string $key, array $more = []): array
{
    return $more + ['key' => $key, 'type' => 'text', 'label' => "L $key", 'required' => false, 'options' => []];
}

function _fd_norm(array $payload, string $locale = 'en'): array
{
    return FormDefinition::normalise($payload, $locale);
}

function _fd_field(array $def, string $key): array
{
    foreach ($def['fields'] as $f) if ($f['key'] === $key) return $f;
    throw new RuntimeException("no field $key in " . implode(',', array_column($def['fields'], 'key')));
}

it('form definition: a plain form keeps its shape and gets no new attributes', function () {
    $def = _fd_norm(['fields' => [
        _fd('name', ['required' => true, 'step' => 's9']),
        _fd('kind', ['type' => 'radio', 'options' => [' A ', 'B', '', 'A']]),
        _fd('broken', ['type' => 'nope']), _fd('blank', ['label' => '  ']), 'junk',
    ]]);
    assert_eq(['kind' => 'form', 'steps' => null, 'fields' => [
        ['key' => 'name', 'type' => 'text', 'label' => 'L name', 'required' => true, 'options' => []],
        ['key' => 'kind', 'type' => 'radio', 'label' => 'L kind', 'required' => false, 'options' => ['A', 'B']],
    ], 'promo_code' => null, 'promo_label' => null], $def);
});

it('form definition: garbage payload does not crash', function () {
    foreach ([[], ['fields' => 'x', 'steps' => 5, 'kind' => ['quiz']], ['fields' => [['type' => ['text'], 'label' => 'x']], 'promo_code' => ['a']]] as $p) {
        $def = _fd_norm($p);
        assert_eq([], $def['fields']);
        assert_eq('form', $def['kind']);
        assert_eq(null, $def['steps']);
        assert_eq(null, $def['promo_code']);
    }
});

it('form definition: reserved input names get a suffix', function () {
    $def = _fd_norm(['fields' => [_fd('ts'), _fd('ts_sig'), _fd(FormSpamGuard::HONEYPOT_FIELD), _fd('email_address')]]);
    assert_eq(['ts_2', 'ts_sig_2', FormSpamGuard::HONEYPOT_FIELD . '_2', 'email_address'], array_column($def['fields'], 'key'),
        'email_address used to be the honeypot and is an ordinary key now');
});

it('form definition: a duplicate never takes the key of a later field', function () {
    $def = _fd_norm(['fields' => [_fd('a'), _fd('A'), _fd('a_2'), _fd(''), _fd('field_4')]]);
    assert_eq(['a', 'a_3', 'a_2', 'field_4_2', 'field_4'], array_column($def['fields'], 'key'));
});

it('form definition: key map — show_if follows a renamed field', function () {
    $goods = _fd('ts', ['type' => 'radio', 'options' => ['X', 'Other']]);
    $def = _fd_norm(['fields' => [$goods, _fd('what', ['show_if' => ['field' => 'ts', 'option' => 'Other']])]]);
    assert_eq(['field' => 'ts_2', 'option' => 'Other'], _fd_field($def, 'what')['show_if']);

    $def = _fd_norm(['fields' => [
        ['key' => 'Що ви продаєте', 'type' => 'radio', 'label' => 'Q', 'options' => ['Інше']],
        _fd('what', ['show_if' => ['field' => 'Що ви продаєте', 'option' => 'Інше']]),
    ]]);
    assert_eq($def['fields'][0]['key'], $def['fields'][1]['show_if']['field']);
});

it('form definition: show_if needs an unconditional choice field above with that option', function () {
    $q = _fd('q', ['type' => 'checkbox', 'options' => ['A', 'B']]);
    $if = fn(string $f, string $o) => ['show_if' => ['field' => $f, 'option' => $o]];
    $def = _fd_norm(['fields' => [
        _fd('before', $if('q', 'A')),
        $q,
        _fd('ok', $if('q', 'A')),
        _fd('bad_option', $if('q', 'Z')),
        _fd('unknown', $if('zzz', 'A')),
        _fd('text_target', $if('ok', 'A')),
        _fd('self', ['type' => 'radio', 'options' => ['A']] + $if('self', 'A')),
        _fd('mid', ['type' => 'radio', 'options' => ['A']] + $if('q', 'B')),
        _fd('chain', $if('mid', 'A')),
        _fd('junk', ['show_if' => 'q']),
    ]]);
    $with = array_column(array_filter($def['fields'], fn($f) => isset($f['show_if'])), 'key');
    assert_eq(['ok', 'mid'], $with);
});

it('form definition: conditions stay inside a step, but span a one-page form', function () {
    $fields = [
        _fd('q', ['type' => 'radio', 'options' => ['A'], 'step' => 's1']),
        _fd('x', ['step' => 's2', 'show_if' => ['field' => 'q', 'option' => 'A']]),
    ];
    $steps = [['id' => 's1', 'title' => 'One'], ['id' => 's2', 'title' => 'Two']];
    assert_true(!isset(_fd_field(_fd_norm(['fields' => $fields, 'steps' => $steps]), 'x')['show_if']), 'other step');
    $plain = _fd_norm(['fields' => $fields, 'steps' => null]);
    assert_eq(['field' => 'q', 'option' => 'A'], _fd_field($plain, 'x')['show_if']);
    assert_true(!isset($plain['fields'][0]['step']), 'step removed from a one-page form');
});

it('form definition: fields are sorted by step, strays go to the first, empty steps vanish', function () {
    $def = _fd_norm([
        'steps' => [
            ['id' => 'b', 'title' => " Two\nlines ", 'required' => 1, 'note' => ' see https://x.y '],
            ['id' => 'empty', 'title' => 'Empty'],
            ['id' => 'a', 'title' => ''],
        ],
        'fields' => [_fd('f1', ['step' => 'a']), _fd('f2', ['step' => 'gone']), _fd('f3', ['step' => 'b']), _fd('f4', ['step' => 'a']), _fd('f5')],
    ]);
    assert_eq(['f2', 'f3', 'f5', 'f1', 'f4'], array_column($def['fields'], 'key'));
    assert_eq(['b', 'b', 'b', 'a', 'a'], array_column($def['fields'], 'step'));
    assert_eq([
        ['id' => 'b', 'title' => 'Two lines', 'required' => true, 'contact' => false, 'note' => 'see https://x.y'],
        ['id' => 'a', 'title' => 'Step 2', 'required' => false, 'contact' => false, 'note' => ''],
    ], $def['steps']);
});

it('form definition: bad and duplicate step ids are replaced; steps for a one-page form appear as one required step', function () {
    $def = _fd_norm(['steps' => [['id' => '1 x', 'title' => 'A'], ['id' => 's1', 'title' => 'B'], ['id' => 's1', 'title' => 'C']],
        'fields' => [_fd('a'), _fd('b', ['step' => 's1'])]]);
    assert_eq(['s2', 's1'], array_column($def['steps'], 'id'));

    $def = _fd_norm(['steps' => [], 'fields' => [_fd('a', ['required' => true])]], 'uk');
    assert_eq([['id' => 's1', 'title' => 'Етап 1', 'required' => true, 'contact' => false, 'note' => '']], $def['steps']);
    assert_eq([], _fd_norm(['steps' => [], 'fields' => []])['steps'], 'the switch stays on while there are no fields yet');
});

it('form definition: a staged form gets no contact step', function () {
    $def = _fd_norm(['steps' => [['id' => 's1', 'title' => 'A', 'contact' => true]], 'fields' => [_fd('email', ['step' => 's1'])]]);
    assert_eq([false], array_column($def['steps'], 'contact'));
    assert_eq(['email'], array_column($def['fields'], 'key'));
    assert_eq('text', $def['fields'][0]['type'], 'the author picks the type');
});

it('form definition: a quiz always ends with contacts, in the language of the form', function () {
    $before = user_locale();
    $def = _fd_norm(['kind' => 'quiz', 'fields' => [_fd('goods')]], 'uk');
    assert_eq('quiz', $def['kind']);
    assert_eq(['Етап 1', 'Контакти'], array_column($def['steps'], 'title'));
    assert_eq([false, true], array_column($def['steps'], 'contact'));
    assert_eq([true, true], array_column($def['steps'], 'required'));
    assert_eq(['goods', 'name', 'email', 'phone'], array_column($def['fields'], 'key'));
    assert_eq(['Ім’я', 'Email', 'Телефон'], array_slice(array_column($def['fields'], 'label'), 1));
    assert_eq(['text', 'email', 'phone'], array_slice(array_column($def['fields'], 'type'), 1));
    assert_eq([false, true, false], array_slice(array_column($def['fields'], 'required'), 1));
    assert_eq($before, user_locale(), 'editor locale restored');
});

it('form definition: quiz contacts keep author labels, fixed keys and types; email stays required', function () {
    $def = _fd_norm(['kind' => 'quiz',
        'steps' => [
            ['id' => 'c', 'title' => 'Куди писати', 'contact' => true, 'required' => false, 'note' => 'умови'],
            ['id' => 's1', 'title' => 'Q', 'contact' => true],
        ],
        'fields' => [
            _fd('email', ['step' => 's1']),
            _fd('q', ['step' => 'c', 'type' => 'radio', 'options' => ['A']]),
            _fd('phone', ['step' => 'c', 'label' => 'Tel', 'required' => true, 'type' => 'number']),
            _fd('email', ['step' => 'c', 'label' => 'Пошта', 'type' => 'select', 'options' => ['x'], 'show_if' => ['field' => 'q', 'option' => 'A']]),
        ],
    ], 'uk');
    assert_eq(['s1', 'c'], array_column($def['steps'], 'id'), 'contacts moved last, one contact step only');
    assert_eq([false, true], array_column($def['steps'], 'contact'));
    assert_eq(true, $def['steps'][1]['required']);
    assert_eq('умови', $def['steps'][1]['note']);
    assert_eq(['email_2', 'q', 'phone', 'email', 'name'], array_column($def['fields'], 'key'));
    assert_eq(['key' => 'email', 'type' => 'email', 'label' => 'Пошта', 'required' => true, 'options' => [], 'step' => 'c'], _fd_field($def, 'email'));
    assert_eq('phone', _fd_field($def, 'phone')['type']);
    assert_eq(true, _fd_field($def, 'phone')['required']);
});

it('form definition: saving twice changes nothing', function () {
    $payload = ['kind' => 'quiz', 'promo_code' => 'OTACK20', 'promo_label' => 'Ваш код',
        'steps'  => [['id' => 's1', 'title' => 'A'], ['id' => 's2', 'title' => 'B', 'required' => true]],
        'fields' => [
            _fd('name', ['step' => 's2']),
            _fd('goods', ['type' => 'radio', 'options' => ['A', 'Інше'], 'step' => 's1']),
            _fd('other', ['step' => 's1', 'show_if' => ['field' => 'goods', 'option' => 'Інше']]),
        ]];
    $once = _fd_norm($payload, 'uk');
    assert_eq($once, _fd_norm($once, 'uk'));
    assert_eq($once, FormDefinition::decode([
        'kind' => $once['kind'], 'fields_json' => json_encode($once['fields']), 'steps_json' => json_encode($once['steps']),
        'promo_code' => $once['promo_code'], 'promo_label' => $once['promo_label'],
    ]));
});

it('form definition: promo code is one trimmed line within the column width', function () {
    $def = _fd_norm(['promo_code' => "  OTACK\n20 ", 'promo_label' => str_repeat('я', 250)]);
    assert_eq('OTACK 20', $def['promo_code']);
    assert_eq(200, mb_strlen($def['promo_label']));
    assert_eq('0', _fd_norm(['promo_code' => '0'])['promo_code']);
    assert_eq(64, mb_strlen(_fd_norm(['promo_code' => str_repeat('x', 90)])['promo_code']));
});

it('form definition: rows saved before quizzes decode as one-page forms', function () {
    $def = FormDefinition::decode(['fields_json' => '[{"key":"a","type":"text","label":"A"}]', 'title' => 'x']);
    assert_eq('form', $def['kind']);
    assert_eq(null, $def['steps']);
    assert_eq('a', $def['fields'][0]['key']);
    assert_eq([], FormDefinition::decode([])['fields']);
});
