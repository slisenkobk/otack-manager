<?php
declare(strict_types=1);

// Migration, save, copy and API shape of quizzes and staged forms.

require_once __DIR__ . '/form_quiz_helpers.php';

use App\Database\Connection;
use App\Database\Driver\MysqlDriver;
use App\Database\Schema\Schema;

const FQ_MIGRATION = APP_ROOT . '/system/Database/migrations/20261222_010_forms_quiz.php';

it('quiz migration: old rows become plain forms; a re-run and a half-applied run are safe', function () {
    $file = sys_get_temp_dir() . '/otack-fq-' . uniqid() . '.sqlite';
    $pdo = Connection::open($file);
    try {
        foreach (glob(dirname(FQ_MIGRATION) . '/*.php') as $m) if ($m !== FQ_MIGRATION) apply_migration($pdo, $m);
        $pdo->exec("INSERT INTO forms (hash, title, created_by, created_at, updated_at) VALUES ('oldform01', 'Old', 1, 'x', 'x')");
        $pdo->exec("ALTER TABLE forms ADD COLUMN steps_json TEXT NULL"); // a run that died halfway
        apply_migration($pdo, FQ_MIGRATION);
        apply_migration($pdo, FQ_MIGRATION);
        assert_eq(['kind' => 'form', 'steps_json' => null, 'promo_code' => null, 'promo_label' => null],
            $pdo->query("SELECT kind, steps_json, promo_code, promo_label FROM forms")->fetch(PDO::FETCH_ASSOC));
    } finally {
        $pdo = null;
        @unlink($file); @unlink($file . '-wal'); @unlink($file . '-shm');
    }
});

it('quiz migration: MySQL path checks information_schema and adds only missing columns (offline)', function () {
    // SQLite stands in for the server: an attached information_schema and a
    // DATABASE() function are enough to run the MySQL branch for real.
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->sqliteCreateFunction('DATABASE', fn() => 'app');
    $pdo->exec("ATTACH ':memory:' AS information_schema");
    $pdo->exec('CREATE TABLE information_schema.columns (TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME)');
    $pdo->exec("INSERT INTO information_schema.columns VALUES ('app', 'forms', 'kind'), ('other', 'forms', 'promo_code')");
    $pdo->exec('CREATE TABLE forms (id INTEGER, kind TEXT)');
    (require FQ_MIGRATION)(new Schema($pdo, new MysqlDriver('mysql:host=x;dbname=app', null, null)));
    $sql = (string)$pdo->query("SELECT sql FROM main.sqlite_master WHERE name = 'forms'")->fetchColumn();
    assert_true(str_contains($sql, '`steps_json` MEDIUMTEXT'), $sql);
    assert_true(str_contains($sql, '`promo_code` VARCHAR(64)'), $sql);
    assert_true(str_contains($sql, '`promo_label` VARCHAR(200)'), $sql);
    assert_true(!str_contains($sql, '`kind`'), 'existing column skipped: ' . $sql);
});

it('quiz save: stored row and answer carry the normalised definition', function () {
    $s = _fq_setup();
    try {
        $res = _fq_save($s, _fq_quiz_payload());
        assert_eq(true, $res['ok']);
        assert_eq(['ok', 'id', 'kind', 'steps', 'fields', 'promo_code', 'promo_label'], array_keys($res));
        assert_eq(['goods', 'other', 'pain', 'name', 'email', 'phone'], array_column($res['fields'], 'key'));
        assert_eq(['s1', 's2', 's3'], array_column($res['steps'], 'id'));
        assert_eq('Умови: https://shop.otack.com.ua/terms', $res['steps'][2]['note']);
        $row = $s['forms']->findById($res['id']);
        assert_eq('quiz', $row['kind']);
        assert_eq('OTACK-SECRET-20', $row['promo_code']);
        assert_eq($res['steps'], json_decode($row['steps_json'], true));
        assert_eq($res['fields'], json_decode($row['fields_json'], true));

        // Back to a plain form: steps go, fields and their order stay.
        $res2 = _fq_save($s, ['kind' => 'form', 'steps' => null, 'promo_code' => ''] + _fq_quiz_payload(['fields' => $res['fields']]), $res['id']);
        assert_eq(null, $res2['steps']);
        assert_eq(array_column($res['fields'], 'key'), array_column($res2['fields'], 'key'));
        $row = $s['forms']->findById($res['id']);
        assert_eq(['form', null, null], [$row['kind'], $row['steps_json'], $row['promo_code']]);
    } finally { _de_cleanup($s); }
});

it('quiz save: the payload of the old builder still makes a plain form', function () {
    $s = _fq_setup();
    try {
        $res = _fq_save($s, ['title' => 'Old', 'locale' => 'en', 'fields' => [['key' => 'email_address', 'type' => 'email', 'label' => 'Email address', 'required' => true, 'options' => []]]]);
        $row = $s['forms']->findById($res['id']);
        assert_eq(['form', null, null, null], [$row['kind'], $row['steps_json'], $row['promo_code'], $row['promo_label']]);
        assert_eq('[{"key":"email_address","type":"email","label":"Email address","required":true,"options":[]}]', $row['fields_json']);
    } finally { _de_cleanup($s); }
});

it('quiz copy: kind, steps, conditions and promo code come along under a new hash', function () {
    $s = _fq_setup();
    try {
        $id = _fq_save($s, _fq_quiz_payload())['id'];
        [, $out] = _de_with_body([], fn() => _fq_admin($s)->copy(_de_req('POST', "/forms/$id/copy"), ['id' => $id]));
        $src  = $s['forms']->findById($id);
        $copy = $s['forms']->findById(json_decode($out, true)['id']);
        foreach (['kind', 'steps_json', 'fields_json', 'promo_code', 'promo_label', 'locale'] as $col) assert_eq($src[$col], $copy[$col], $col);
        assert_true($src['hash'] !== $copy['hash']);
    } finally { _de_cleanup($s); }
});
