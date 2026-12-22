<?php
declare(strict_types=1);

// Telegram drops a link whose address has no domain, so every form message
// must carry an absolute url: created, copied, updated, new submission.

require_once __DIR__ . '/form_quiz_helpers.php';

use App\Events\TelegramListeners;
use App\Repository\NotificationLogRepository;
use App\Service\{NotificationLogger, TelegramNotifier};

it('telegram: form messages link to the builder, a new submission links to itself', function () {
    $s = _fq_setup();
    $appUrl = $_ENV['APP_URL'] ?? null;
    $_ENV['APP_URL'] = 'https://manager.test';
    try {
        $logger = new NotificationLogger(new TelegramNotifier('', ''), new NotificationLogRepository($s['pdo']));
        (new TelegramListeners($logger))->register($s['bus']);

        $form = ['title' => 'Lead', 'locale' => 'en', 'fields' => [['key' => 'name', 'type' => 'text', 'label' => 'Name']]];
        $id = _fq_save($s, $form)['id'];
        _fq_save($s, $form, $id);
        [, $out] = _de_with_body([], fn() => _fq_admin($s)->copy(_de_req('POST', "/forms/$id/copy"), ['id' => $id]));
        $copyId = json_decode($out, true)['id'];
        $hash = $s['forms']->findById($id)['hash'];
        _fq_public($s, $hash, _fq_tokens($hash) + ['name' => 'Ann']);
        $subId = (int)$s['pdo']->query('SELECT MAX(id) FROM form_submissions')->fetchColumn();

        $q = new ReflectionProperty($logger, 'queue');
        $q->setAccessible(true);
        $items = $q->getValue($logger);
        $q->setValue($logger, []);
        assert_eq([
            ['form.created', abs_url("/forms/$id")],
            ['form.updated', abs_url("/forms/$id")],
            ['form.created', abs_url("/forms/$copyId")],
            ['form.submitted', abs_url("/forms-data/$subId")],
        ], array_map(fn($i) => [$i['event'], $i['url']], $items));
        foreach ($items as $i) assert_true((bool)preg_match('#^https?://[^/]+/#', $i['url']), $i['url']);

        // Anyone can submit a form: without APP_URL their Host header must not become the link.
        $_ENV['APP_URL'] = '';
        $_SERVER['HTTP_HOST'] = 'evil.test';
        assert_eq(null, configured_url('/forms-data/1'));
        _fq_public($s, $hash, _fq_tokens($hash) + ['name' => 'Eve']);
        assert_eq([null], array_map(fn($i) => $i['url'], $q->getValue($logger)));
        $q->setValue($logger, []);
    } finally {
        unset($_SERVER['HTTP_HOST'], $_ENV['APP_URL']);
        if ($appUrl !== null) $_ENV['APP_URL'] = $appUrl;
        _de_cleanup($s);
    }
});
