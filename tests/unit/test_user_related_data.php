<?php
declare(strict_types=1);

// UserRepository::hasRelatedData must know every foreign key that would make
// DELETE FROM users fail. The list of keys comes from the migrated schema.

require_once __DIR__ . '/crm_helpers.php';

it('every foreign key to users without ON DELETE counts as related data', function () {
    $s = _crm_setup();
    try {
        $pdo = $s['pdo'];
        $keys = [];
        foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            foreach ($pdo->query('PRAGMA foreign_key_list(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC) as $fk) {
                if ($fk['table'] === 'users' && in_array($fk['on_delete'], ['NO ACTION', 'RESTRICT'], true)) $keys[] = [$table, $fk['from']];
            }
        }
        assert_true(count($keys) >= 6, 'schema read');
        // Content that would vanish or lose its author without an error.
        array_push($keys, ['knowledge_pages', 'author_id'], ['knowledge_page_versions', 'snapshot_by'], ['forms', 'created_by'], ['polls', 'created_by'], ['short_links', 'created_by']);
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $users = $s['services']['users'];
        foreach ($keys as [$table, $column]) {
            $uid = $users->create("$table.$column@x", 'h', 'U');
            assert_eq(false, $users->hasRelatedData($uid), "fresh user, $table.$column");
            // Smallest row that points at the user: every other NOT NULL column gets a filler.
            $set = [$column => $uid];
            foreach ($pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                if ($c['notnull'] && $c['dflt_value'] === null && !$c['pk'] && !isset($set[$c['name']])) $set[$c['name']] = '9' . $uid;
            }
            $pdo->prepare("INSERT INTO $table (" . implode(',', array_keys($set)) . ') VALUES (' . rtrim(str_repeat('?,', count($set)), ',') . ')')
                ->execute(array_values($set));
            assert_eq(true, $users->hasRelatedData($uid), "$table.$column");
        }
    } finally { _de_cleanup($s); }
});

it('deleting a user: refused with an explanation for a task author, done for an unused account', function () {
    require_once __DIR__ . '/web_app_helpers.php';
    $s = _crm_setup();
    try {
        $x = $s['services'];
        $x['tasks']->create($s['pid'], (int)$s['todo']['id'], 'By employee', (int)$s['employee']['id']);
        assert_true(_web_json($s, $s['admin'], 'User', 'delete', ['id' => (int)$s['employee']['id']])['has_data'] === true);
        assert_true($x['users']->findById((int)$s['employee']['id']) !== null);
        assert_true(_web_json($s, $s['admin'], 'User', 'delete', ['id' => (int)$s['manager2']['id']])['ok']);
        assert_eq(null, $x['users']->findById((int)$s['manager2']['id']));
    } finally { _de_cleanup($s); }
});
