<?php
declare(strict_types=1);

// CRM C1: tables, seeds (localized, idempotent) and the MySQL DDL the
// migration compiles to (checked offline — no MySQL server needed).

require_once __DIR__ . '/crm_helpers.php';

use App\Database\Connection;
use App\Database\Driver\MysqlDriver;
use App\Database\Schema\Schema;

const CRM_MIGRATIONS = APP_ROOT . '/system/Database/migrations';

it('crm schema: all tables exist after migrations; seeds give 12 stages and 6 types', function () {
    $s = _crm_setup();
    try {
        foreach (['crm_stages', 'crm_project_types', 'crm_clients', 'crm_contacts', 'project_crm',
                  'crm_payments', 'crm_reminders', 'crm_stage_history'] as $t) {
            $s['pdo']->query("SELECT COUNT(*) FROM $t")->fetchColumn();
        }
        $stages = $s['stages']->listAll();
        assert_eq(12, count($stages));
        assert_eq(['lead', 'lead', 'lead', 'lead', 'active', 'active', 'active', 'active', 'active', 'won', 'on_hold', 'lost'],
            array_column($stages, 'phase'));
        assert_eq('First contact', $stages[0]['name'], 'fresh test DB has no locale → English');
        assert_eq('On hold', $stages[10]['name']);
        assert_eq('Lost', $stages[11]['name']);
        assert_eq(range(0, 11), array_map('intval', array_column($stages, 'position')));
        assert_eq(['Landing Page', 'Corporate Website', 'E-commerce', 'Custom Development', 'Migration', 'Other'],
            array_column($s['types']->listAll(), 'name'));
    } finally { _de_cleanup($s); }
});

it('crm seed: localized by settings.default_locale, skipped when tables are not empty', function () {
    $file = sys_get_temp_dir() . '/otack-crm-seed-' . uniqid() . '.sqlite';
    $pdo = Connection::open($file);
    try {
        foreach (glob(CRM_MIGRATIONS . '/*.php') as $m) {
            if (basename($m) === '20260830_003_seed_crm_defaults.php') continue;
            apply_migration($pdo, $m);
        }
        $pdo->exec("INSERT INTO settings (`key`, value) VALUES ('default_locale', 'uk')");
        apply_migration($pdo, CRM_MIGRATIONS . '/20260830_003_seed_crm_defaults.php');
        $names = $pdo->query('SELECT name FROM crm_stages ORDER BY position')->fetchAll(PDO::FETCH_COLUMN);
        assert_eq('Перший контакт', $names[0]);
        assert_eq('Заморожено', $names[10]);
        assert_eq('Відмова', $names[11]);
        assert_eq('Інше', $pdo->query('SELECT name FROM crm_project_types ORDER BY position DESC LIMIT 1')->fetchColumn());

        $pdo->exec("UPDATE crm_stages SET name = 'Mine' WHERE position = 0");
        apply_migration($pdo, CRM_MIGRATIONS . '/20260830_003_seed_crm_defaults.php');
        assert_eq(12, (int)$pdo->query('SELECT COUNT(*) FROM crm_stages')->fetchColumn(), 're-run adds nothing');
        assert_eq('Mine', $pdo->query('SELECT name FROM crm_stages WHERE position = 0')->fetchColumn());
    } finally {
        $pdo = null;
        @unlink($file); @unlink($file . '-wal'); @unlink($file . '-shm');
    }
});

it('crm seed: falls back to the first admin locale (pl)', function () {
    $file = sys_get_temp_dir() . '/otack-crm-seed-' . uniqid() . '.sqlite';
    $pdo = Connection::open($file);
    try {
        foreach (glob(CRM_MIGRATIONS . '/*.php') as $m) {
            if (basename($m) === '20260830_003_seed_crm_defaults.php') continue;
            apply_migration($pdo, $m);
        }
        $pdo->exec("INSERT INTO users (email, password_hash, name, role, status, locale, created_at)
                    VALUES ('a@x', 'h', 'A', 'admin', 'approved', 'pl', '2026-01-01')");
        apply_migration($pdo, CRM_MIGRATIONS . '/20260830_003_seed_crm_defaults.php');
        assert_eq('Pierwszy kontakt', $pdo->query('SELECT name FROM crm_stages ORDER BY position LIMIT 1')->fetchColumn());
        assert_eq('Wstrzymany', $pdo->query("SELECT name FROM crm_stages WHERE phase = 'on_hold'")->fetchColumn());
    } finally {
        $pdo = null;
        @unlink($file); @unlink($file . '-wal'); @unlink($file . '-shm');
    }
});

it('crm schema: MySQL DDL — BIGINT UNSIGNED FKs, PK on project_crm via primary(), no cascade on stage_id', function () {
    $rec = new _CrmRecordingPdo();
    $closure = require CRM_MIGRATIONS . '/20260830_002_crm_tables.php';
    $closure(new Schema($rec, new MysqlDriver('mysql:host=x', 'u', 'p')));
    $all = implode("\n", $rec->sql);
    $pc = array_values(array_filter($rec->sql, fn($q) => str_contains($q, 'CREATE TABLE IF NOT EXISTS `project_crm`')))[0];
    assert_true(str_contains($pc, 'PRIMARY KEY (`project_id`)'), 'PK via primary([...])');
    assert_true(str_contains($pc, '`project_id` BIGINT UNSIGNED NOT NULL'));
    assert_true(str_contains($pc, '`amount_minor` BIGINT UNSIGNED NOT NULL DEFAULT 0'));
    assert_true(str_contains($pc, '`stage_position` DOUBLE NOT NULL DEFAULT 0'));
    assert_true(str_contains($pc, 'FOREIGN KEY (`stage_id`) REFERENCES `crm_stages`(`id`)'), 'stage FK present');
    assert_true(!preg_match('/`stage_id`\) REFERENCES `crm_stages`\(`id`\) ON DELETE/', $pc), 'stage_id FK has no ON DELETE action');
    assert_true(str_contains($pc, 'FOREIGN KEY (`project_id`) REFERENCES `projects`(`id`) ON DELETE CASCADE'));
    assert_true(str_contains($pc, 'FOREIGN KEY (`client_id`) REFERENCES `crm_clients`(`id`) ON DELETE SET NULL'));
    assert_true(str_contains($pc, '`client_id` BIGINT UNSIGNED,') || str_contains($pc, "`client_id` BIGINT UNSIGNED\n"), 'SET NULL column is nullable');
    $hist = array_values(array_filter($rec->sql, fn($q) => str_contains($q, 'CREATE TABLE IF NOT EXISTS `crm_stage_history`')))[0];
    assert_true(!str_contains($hist, '`crm_stages`'), 'history has no FK to stages');
    assert_true(str_contains($all, 'ENGINE=InnoDB'));
    // Every SET NULL FK column must be nullable, or MySQL rejects the table.
    foreach ($rec->sql as $q) {
        if (!preg_match_all('/FOREIGN KEY \(`(\w+)`\) REFERENCES `\w+`\(`id`\) ON DELETE SET NULL/', $q, $m)) continue;
        foreach ($m[1] as $col) {
            assert_true(!preg_match('/`' . $col . '` BIGINT UNSIGNED NOT NULL/', $q), "$col must be nullable for SET NULL");
        }
    }
    assert_eq(0, preg_match('/MEDIUMTEXT NOT NULL DEFAULT/', $all), 'no TEXT defaults');
});
