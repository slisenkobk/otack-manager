<?php
declare(strict_types=1);

// Server rules of a public submission — one block per rule.

use App\Service\FormSubmissionValidator as V;

function _fv(string $key, string $type = 'text', array $more = []): array
{
    return $more + ['key' => $key, 'type' => $type, 'label' => "L $key", 'required' => false, 'options' => []];
}

/** Quiz used by most cases: optional s1 with a condition, optional s2, required s3, contacts. */
function _fv_quiz(): array
{
    $steps = [];
    foreach (['s1' => false, 's2' => false, 's3' => true, 'c' => true] as $id => $req) {
        $steps[] = ['id' => $id, 'title' => $id, 'required' => $req, 'contact' => $id === 'c', 'note' => ''];
    }
    return [[
        _fv('goods', 'radio', ['step' => 's1', 'required' => true, 'options' => ['Одяг', 'Інше']]),
        _fv('other', 'text', ['step' => 's1', 'required' => true, 'show_if' => ['field' => 'goods', 'option' => 'Інше']]),
        _fv('size', 'select', ['step' => 's2', 'required' => true, 'options' => ['до 50', '500+']]),
        _fv('orders', 'number', ['step' => 's2']),
        _fv('prio', 'checkbox', ['step' => 's3', 'options' => ['Оплата', 'Доставка']]),
        _fv('pain', 'textarea', ['step' => 's3']),
        _fv('name', 'text', ['step' => 'c']),
        _fv('email', 'email', ['step' => 'c', 'required' => true]),
        _fv('phone', 'phone', ['step' => 'c']),
    ], $steps];
}

const _FV_MIN = ['prio' => ['Оплата'], 'email' => 'a@shop.com'];

it('validator: one-page form — required and email as before, texts trimmed', function () {
    $fields = [_fv('name', 'text', ['required' => true]), _fv('mail', 'email'), _fv('need', 'email', ['required' => true]),
               _fv('one', 'radio', ['required' => true, 'options' => ['A']]), _fv('many', 'checkbox', ['required' => true, 'options' => ['A']])];
    [$data, $errors] = V::validate($fields, [], ['name' => '  Ann ', 'mail' => 'nope']);
    assert_eq(['name' => 'Ann', 'mail' => 'nope', 'need' => '', 'one' => '', 'many' => []], $data);
    assert_eq(['mail' => V::ERR_EMAIL_INVALID, 'need' => V::ERR_EMAIL_REQUIRED, 'one' => V::ERR_CHOICE, 'many' => V::ERR_CHOICES], $errors);
    assert_eq(['name' => V::ERR_REQUIRED], V::validate([$fields[0]], [], [])[1]);
});

it('validator: one-page form with nothing required accepts an empty submission', function () {
    assert_eq([], V::validate([_fv('a')], [], [])[1]);
});

it('validator: choices outside the options are dropped, unknown inputs ignored', function () {
    [$fields, $steps] = _fv_quiz();
    [$data, $errors] = V::validate($fields, $steps, [
        'goods' => '<script>', 'size' => ['до 50'], 'prio' => ['Доставка', 'hack', ['x'], 'Доставка', 'Оплата'],
        'email' => 'a@shop.com', 'evil' => '1',
    ]);
    assert_eq('', $data['goods']);
    assert_eq('', $data['size']);
    assert_eq(['Оплата', 'Доставка'], $data['prio'], 'option order, no duplicates');
    assert_true(!array_key_exists('evil', $data));
    assert_eq([], $errors);
});

it('validator: wrong input shapes and broken UTF-8 do not break saving', function () {
    [$data] = V::validate([_fv('a'), _fv('b', 'checkbox', ['options' => ['X']]), _fv('c')], [], ['a' => ['x'], 'b' => 'X', 'c' => "ok\xC3"]);
    assert_eq('', $data['a']);
    assert_eq([], $data['b']);
    assert_true(json_encode($data) !== false, 'must stay encodable');
});

it('validator: hidden field is not checked and is stored empty', function () {
    [$fields, $steps] = _fv_quiz();
    [$data, $errors] = V::validate($fields, $steps, _FV_MIN + ['goods' => 'Одяг', 'other' => 'left over']);
    assert_eq([], $errors);
    assert_eq('', $data['other']);

    [, $errors] = V::validate($fields, $steps, _FV_MIN + ['goods' => 'Інше']);
    assert_eq(['other' => V::ERR_REQUIRED], $errors, 'shown by the answer → required');
    [$data] = V::validate($fields, $steps, _FV_MIN + ['goods' => 'Інше', 'other' => 'Квіти']);
    assert_eq('Квіти', $data['other']);
});

it('validator: a condition on checkboxes looks for one of the picked options', function () {
    $fields = [_fv('q', 'checkbox', ['options' => ['A', 'B']]), _fv('x', 'text', ['show_if' => ['field' => 'q', 'option' => 'B']])];
    assert_eq('hi', V::validate($fields, [], ['q' => ['A', 'B'], 'x' => 'hi'])[0]['x']);
    assert_eq('', V::validate($fields, [], ['q' => ['A'], 'x' => 'hi'])[0]['x']);
});

it('validator: an optional step left blank is skipped, a partly filled one is checked in full', function () {
    [$fields, $steps] = _fv_quiz();
    assert_eq([], V::validate($fields, $steps, _FV_MIN)[1]);
    assert_eq(['size' => V::ERR_CHOICE], V::validate($fields, $steps, _FV_MIN + ['orders' => '10'])[1]);
    assert_eq([], V::validate($fields, $steps, _FV_MIN + ['goods' => 'nope', 'other' => 'x'])[1],
        'only a hidden answer → the step still counts as blank');
});

it('validator: a required step without required fields needs one answer', function () {
    [$fields, $steps] = _fv_quiz();
    assert_eq(['prio' => V::ERR_STEP], V::validate($fields, $steps, ['email' => 'a@shop.com'])[1]);
    assert_eq([], V::validate($fields, $steps, ['email' => 'a@shop.com', 'pain' => 'slow'])[1]);
    assert_eq(['prio' => V::ERR_STEP], V::validate($fields, $steps, ['email' => 'a@shop.com', 'prio' => ['fake']])[1]);
});

it('validator: extra inputs cannot skip a required step', function () {
    [$fields, $steps] = _fv_quiz();
    $post = ['skip' => ['s3', 'c'], 'step' => 's1', 'steps' => [], 'required' => '0', 'goods' => 'Одяг'];
    assert_eq(['prio' => V::ERR_STEP, 'email' => V::ERR_EMAIL_REQUIRED], V::validate($fields, $steps, $post)[1]);
    // A field whose step is unknown is checked with the first one, not let through.
    $stray = [_fv('a', 'text', ['step' => 'gone', 'required' => true])];
    assert_eq(['a' => V::ERR_REQUIRED], V::validate($stray, [['id' => 's', 'required' => true]], [])[1]);
});

it('validator: contacts of a quiz are checked by the server', function () {
    [$fields, $steps] = _fv_quiz();
    assert_eq(['email' => V::ERR_EMAIL_REQUIRED], V::validate($fields, $steps, ['prio' => ['Оплата'], 'name' => 'Ann'])[1]);
    assert_eq(['email' => V::ERR_EMAIL_INVALID], V::validate($fields, $steps, ['prio' => ['Оплата'], 'email' => 'ann@'])[1]);
});

it('validator: first bad step and answers for the thank-you screen', function () {
    [$fields, $steps] = _fv_quiz();
    assert_eq('s3', V::firstBadStep($fields, $steps, ['email' => 'x', 'prio' => 'x']));
    assert_eq(null, V::firstBadStep($fields, $steps, []));
    assert_eq(null, V::firstBadStep($fields, [], ['email' => 'x']));
    [$data] = V::validate($fields, $steps, ['goods' => 'Одяг', 'other' => 'hidden', 'prio' => ['Оплата', 'Доставка'], 'email' => 'a@shop.com']);
    assert_eq([
        ['label' => 'L goods', 'value' => 'Одяг'],
        ['label' => 'L prio', 'value' => 'Оплата, Доставка'],
        ['label' => 'L email', 'value' => 'a@shop.com'],
    ], V::answers($fields, $data));
});

it('validator: every error code has its own text', function () {
    $texts = array_map(V::message(...), [V::ERR_REQUIRED, V::ERR_CHOICE, V::ERR_CHOICES, V::ERR_EMAIL_REQUIRED, V::ERR_EMAIL_INVALID, V::ERR_STEP]);
    assert_eq(6, count(array_unique($texts)));
    foreach ($texts as $t) assert_true(!str_starts_with($t, 'public_form.'), "missing text: $t");
});
