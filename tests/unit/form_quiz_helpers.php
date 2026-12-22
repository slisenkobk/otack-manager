<?php
declare(strict_types=1);

// Shared harness for test_form_quiz_*.php: migrated temp DB, the admin and the
// public form controllers, a ready quiz payload.

require_once __DIR__ . '/domain_events_helpers.php';

use App\Controller\FormController;
use App\Controller\PublicFormController;
use App\Http\Request;
use App\Repository\{ActivityLogRepository, FormRepository, SettingsRepository};
use App\Service\{EventBus, FormSpamGuard, FormWriter};

/** @return array<string,mixed> _de_setup() + forms, settings, fired form events */
function _fq_setup(): array
{
    $s = _de_setup();
    $s['forms']    = new FormRepository($s['pdo']);
    $s['settings'] = new SettingsRepository($s['pdo']);
    $s['bus']      = new EventBus();
    return $s;
}

function _fq_admin(array $s): FormController
{
    $x = $s['services'];
    $log = new ActivityLogRepository($s['pdo']);
    $writer = new FormWriter($s['forms'], $x['projects'], $x['members'], $s['settings'], $log, $s['bus']);
    return new FormController(_de_view(), $s['admin'], $s['forms'], $x['projects'], $writer, $log, $s['bus']);
}

/** Save through the controller like the builder does; returns the JSON answer. */
function _fq_save(array $s, array $payload, ?int $id = null): array
{
    [, $out] = _de_with_body($payload, fn() => _fq_admin($s)->save(_de_req('POST', '/forms'), $id ? ['id' => $id] : []));
    return json_decode($out, true);
}

/** Public page HTML: GET without $post, POST with it. Restores the test locale. */
function _fq_public(array $s, string $hash, ?array $post = null): string
{
    $x = $s['services'];
    $c = new PublicFormController(_de_view(), null, $s['forms'], $x['form_submissions'], $s['settings'],
        $x['projects'], $x['columns'], $x['tasks'], new ActivityLogRepository($s['pdo']), $s['bus']);
    $req = new Request($post === null ? 'GET' : 'POST', '/f/' . $hash, [], $post ?? [], [], [], []);
    try {
        [, $out] = _de_with_body([], fn() => $post === null ? $c->show($req, ['hash' => $hash]) : $c->submit($req, ['hash' => $hash]));
    } finally {
        i18n_reset_cache();
    }
    return $out;
}

/** Valid spam-guard inputs of a page rendered $age seconds ago. */
function _fq_tokens(string $hash, int $age = 60): array
{
    $ts = time() - $age;
    $secret = app_secret() !== '' ? app_secret() : 'otack-form-time-trap-fallback';
    return [FormSpamGuard::HONEYPOT_FIELD => '', 'ts' => (string)$ts, 'ts_sig' => hash_hmac('sha256', $ts . '|' . $hash, $secret)];
}

function _fq_submissions(array $s): array
{
    return array_map(fn($r) => json_decode($r['data_json'], true),
        $s['pdo']->query('SELECT data_json FROM form_submissions ORDER BY id')->fetchAll());
}

function _fq_quiz_payload(array $over = []): array
{
    return $over + [
        'title' => 'Отримайте знижку 20%', 'locale' => 'uk', 'kind' => 'quiz',
        'steps' => [
            ['id' => 's1', 'title' => 'Ваш бізнес', 'required' => false, 'note' => ''],
            ['id' => 's2', 'title' => 'Що важливо', 'required' => true, 'note' => ''],
            ['id' => 's3', 'title' => 'Контакти', 'contact' => true, 'note' => 'Умови: https://shop.otack.com.ua/terms'],
        ],
        'fields' => [
            ['key' => 'goods', 'type' => 'radio', 'label' => 'Що ви продаєте?', 'required' => true, 'options' => ['Одяг', 'Інше'], 'step' => 's1'],
            ['key' => 'other', 'type' => 'text', 'label' => 'Якщо інше — що саме?', 'step' => 's1', 'show_if' => ['field' => 'goods', 'option' => 'Інше']],
            ['key' => 'pain', 'type' => 'textarea', 'label' => 'Що не подобається?', 'step' => 's2'],
        ],
        'promo_code' => 'OTACK-SECRET-20', 'promo_label' => 'Ваш промокод на знижку 20%',
    ];
}
