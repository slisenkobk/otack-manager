<?php
declare(strict_types=1);

// `embed_domains` of forms and polls: migration, saving in the builders, copies.
// Parsing and the header value: test_form_embed_headers.php.

require_once __DIR__ . '/crm_helpers.php';
require_once __DIR__ . '/web_app_helpers.php';
require_once __DIR__ . '/form_quiz_helpers.php';

use App\Controller\PollSaveController;
use App\Database\Connection;
use App\Database\Driver\MysqlDriver;
use App\Database\Schema\Schema;
use App\Http\FrameEmbed;
use App\Repository\ActivityLogRepository;

const EMB_MIGRATION = APP_ROOT . '/system/Database/migrations/20261223_010_embed_domains.php';
const EMB_BEFORE = ['neoweblab.eu', 'shop.otack.com.ua', 'shop.otack.eu'];

function _emb_list(array $s, string $table, int $id): ?string
{
    $st = $s['pdo']->prepare("SELECT embed_domains FROM $table WHERE id = ?");
    $st->execute([$id]);
    return $st->fetchColumn();
}

/** JSON answer of the poll builder's save ($id = null creates) or copy. */
function _emb_poll(array $s, string $action, array $over = [], ?int $id = null): array
{
    $x = $s['services'];
    $c = new PollSaveController(_de_view(), $s['admin'], $x['polls'], $x['projects'], $x['members'],
        $s['settings'], new ActivityLogRepository($s['pdo']), $s['bus']);
    [, $out] = _de_with_body($over + ['title' => 'P', 'fields' => App\Repository\PollRepository::defaultFields()],
        fn() => $c->$action(_de_req('POST', '/polls'), $id ? ['id' => $id] : []));
    return json_decode($out, true);
}

it('embed migration: rows of that moment get the sites that worked before, later rows do not', function () {
    $file = sys_get_temp_dir() . '/otack-emb-' . uniqid() . '.sqlite';
    $pdo = Connection::open($file);
    try {
        foreach (glob(dirname(EMB_MIGRATION) . '/*.php') as $m) if ($m !== EMB_MIGRATION) apply_migration($pdo, $m);
        foreach (['forms', 'polls'] as $t) $pdo->exec("INSERT INTO $t (hash, title, created_by, created_at, updated_at) VALUES ('oldhash01', 'Old', 1, 'x', 'x')");
        $pdo->exec('ALTER TABLE forms ADD COLUMN embed_domains TEXT NULL'); // a run that died before the UPDATE
        apply_migration($pdo, EMB_MIGRATION);
        $forms = new App\Repository\FormRepository($pdo);
        $new = $forms->create('New', null, [], [], 1);
        (new App\Repository\PollRepository($pdo))->create('New', null, [], [], 1);
        $pdo->exec("UPDATE polls SET embed_domains = '[\"own.com\"]' WHERE id = 1");
        apply_migration($pdo, EMB_MIGRATION);
        assert_eq([[json_encode(EMB_BEFORE), 'x'], ['[]', $forms->findById($new)['updated_at']]],
            $pdo->query('SELECT embed_domains, updated_at FROM forms ORDER BY id')->fetchAll(PDO::FETCH_NUM));
        assert_eq(['["own.com"]', '[]'], $pdo->query('SELECT embed_domains FROM polls ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    } finally {
        $pdo = null;
        @unlink($file); @unlink($file . '-wal'); @unlink($file . '-shm');
    }
});

it('embed migration: old forms keep the header they had', function () {
    assert_eq("'self' https://neoweblab.eu https://*.neoweblab.eu https://shop.otack.com.ua https://*.shop.otack.com.ua https://shop.otack.eu https://*.shop.otack.eu",
        FrameEmbed::frameAncestors(['embed_domains' => json_encode(EMB_BEFORE)]));
});

it('embed migration: MySQL path (offline)', function () {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->sqliteCreateFunction('DATABASE', fn() => 'app');
    $pdo->exec("ATTACH ':memory:' AS information_schema");
    $pdo->exec('CREATE TABLE information_schema.columns (TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME)');
    $pdo->exec("INSERT INTO information_schema.columns VALUES ('app', 'forms', 'embed_domains')");
    $pdo->exec('CREATE TABLE forms (id INTEGER, embed_domains TEXT)');
    $pdo->exec('CREATE TABLE polls (id INTEGER)');
    $pdo->exec("INSERT INTO forms VALUES (1, NULL), (2, '[]')");
    $pdo->exec('INSERT INTO polls VALUES (1)');
    (require EMB_MIGRATION)(new Schema($pdo, new MysqlDriver('mysql:host=x;dbname=app', null, null)));
    $sql = (string)$pdo->query("SELECT sql FROM main.sqlite_master WHERE name = 'polls'")->fetchColumn();
    assert_true(str_contains($sql, '`embed_domains` MEDIUMTEXT'), $sql);
    assert_eq([json_encode(EMB_BEFORE), '[]'], $pdo->query('SELECT embed_domains FROM forms ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    assert_eq(json_encode(EMB_BEFORE), $pdo->query('SELECT embed_domains FROM polls')->fetchColumn());
});

it('embed sites of a form: saved clean, kept by an old page, refused by name, copied', function () {
    $s = _fq_setup();
    try {
        $id = _fq_save($s, _fq_quiz_payload())['id'];
        assert_eq('[]', _emb_list($s, 'forms', $id), 'a new form starts empty');

        $res = _fq_save($s, _fq_quiz_payload(['embed_domains' => "https://www.Example.com/page\nlocalhost"]), $id);
        assert_eq(['example.com', 'localhost'], $res['embed_domains'] ?? null);
        assert_eq('["example.com","localhost"]', _emb_list($s, 'forms', $id));

        _fq_save($s, _fq_quiz_payload(), $id);
        assert_eq('["example.com","localhost"]', _emb_list($s, 'forms', $id), 'no field in the request, no change');

        $bad = _fq_save($s, _fq_quiz_payload(['title' => 'Changed', 'embed_domains' => "example.com\nnot_a_site"]), $id);
        assert_true(str_contains($bad['fields']['embed_domains'] ?? '', 'not_a_site'), json_encode($bad));
        assert_true($s['forms']->findById($id)['title'] !== 'Changed', 'nothing is saved');

        [, $out] = _de_with_body([], fn() => _fq_admin($s)->copy(_de_req('POST', "/forms/$id/copy"), ['id' => $id]));
        assert_eq('["example.com","localhost"]', _emb_list($s, 'forms', json_decode($out, true)['id']));

        _fq_save($s, _fq_quiz_payload(['embed_domains' => '']), $id);
        assert_eq('[]', _emb_list($s, 'forms', $id), 'an emptied field closes the form');
    } finally { _de_cleanup($s); }
});

it('embed sites of a poll: saved clean, kept by an old page, refused by name, copied', function () {
    $s = _fq_setup();
    try {
        $id = _emb_poll($s, 'save')['id'];
        assert_eq('[]', _emb_list($s, 'polls', $id), 'a new poll starts empty');
        $second = _emb_poll($s, 'save', ['embed_domains' => 'b.com'])['id'];
        assert_eq('["b.com"]', _emb_list($s, 'polls', $second), 'on creation');

        assert_eq(['a.com'], _emb_poll($s, 'save', ['embed_domains' => '*.a.com, a.com'], $id)['embed_domains'] ?? null);
        _emb_poll($s, 'save', [], $id);
        assert_eq('["a.com"]', _emb_list($s, 'polls', $id), 'no field in the request, no change');

        $bad = _emb_poll($s, 'save', ['title' => 'Changed', 'embed_domains' => '1.2.3.4'], $id);
        assert_true(str_contains($bad['fields']['embed_domains'] ?? '', '1.2.3.4'), json_encode($bad));
        assert_eq('P', $s['services']['polls']->findById($id)['title'], 'nothing is saved');

        assert_eq('["a.com"]', _emb_list($s, 'polls', _emb_poll($s, 'copy', [], $id)['id']));
        assert_eq('["b.com"]', _emb_list($s, 'polls', $second), 'the other poll keeps its own list');
    } finally { _de_cleanup($s); }
});

it('embed sites: both builders show the stored list, a new form and poll an empty one', function () {
    $area = fn(string $html): string => preg_match('~<textarea[^>]*data-embed-domains[^>]*>(.*?)</textarea>~s', $html, $m) ? $m[1] : 'no field';
    $form = fn(?array $row) => _de_view()->render('forms/builder', ['form' => $row, 'projects' => [], 'definition' => App\Service\FormDefinition::decode($row ?? [])]);
    $poll = fn(?array $row) => _de_view()->render('polls/builder', ['poll' => $row, 'projects' => [], 'defaultFields' => App\Repository\PollRepository::defaultFields()]);
    $row = ['id' => 1, 'hash' => 'h', 'title' => 'T', 'footer_json' => '{}', 'fields_json' => '[]', 'embed_domains' => '["a.com","localhost","</textarea><b>"]'];
    foreach ([$form, $poll] as $page) {
        assert_eq('', $area($page(null)));
        assert_eq("a.com\nlocalhost", $area($page($row)));
    }
});

it('embed sites of an active poll can still change; bad input and strangers cannot change them', function () {
    $s = _crm_setup();
    try {
        $polls = $s['services']['polls'];
        $id = $polls->create('Live', null, App\Repository\PollRepository::defaultFields(), [], (int)$s['admin']['id']);
        assert_true($polls->activate($id), 'activated');
        $p = ['id' => (string)$id];
        $set = fn(array $body, ?array $who = null) => _web_json($s, $who ?? $s['admin'], 'PollLifecycle', 'updateEmbedDomains', $p, $body);
        assert_eq(['ok' => true, 'embed_domains' => ['otack.com.ua', 'localhost']], $set(['embed_domains' => "https://www.otack.com.ua/x\nlocalhost"]));
        assert_eq('["otack.com.ua","localhost"]', _emb_list($s, 'polls', $id));
        assert_true(isset($set(['embed_domains' => "a.com; 'none'"])['fields']['embed_domains']), 'named at the field');
        assert_true(isset($set([])['error']), 'no field is not an empty list');
        assert_true(!isset($set(['embed_domains' => 'evil.com'], $s['manager'])['ok']), 'someone else\'s poll');
        assert_eq('["otack.com.ua","localhost"]', _emb_list($s, 'polls', $id), 'refused requests change nothing');
        assert_eq([], $set(['embed_domains' => ''])['embed_domains'] ?? null, 'cleared');
    } finally { _de_cleanup($s); }
});
