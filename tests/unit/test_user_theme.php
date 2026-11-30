<?php
use App\Database\Connection;
use App\Database\Migrations;
use App\Database\SchemaBootstrap;
use App\Repository\UserRepository;

function _theme_db(): array {
    $tmpDb = sys_get_temp_dir() . '/otack-theme-' . uniqid() . '.sqlite';
    $pdo = Connection::open($tmpDb);
    Migrations::run(new SchemaBootstrap($pdo));
    return [$pdo, $tmpDb];
}
function _theme_cleanup(string $db): void {
    @unlink($db); @unlink($db . '-wal'); @unlink($db . '-shm');
}

it('users.theme is NULL by default and updateTheme persists/clears it', function () {
    [$pdo, $db] = _theme_db();
    $repo = new UserRepository($pdo);
    $id = $repo->create('t@x', 'h', 'T');
    assert_eq(null, $repo->findById($id)['theme']);
    $repo->updateTheme($id, 'light');
    assert_eq('light', $repo->findById($id)['theme']);
    $repo->updateTheme($id, null);
    assert_eq(null, $repo->findById($id)['theme']);
    _theme_cleanup($db);
});

it('theme_valid accepts only light/dark/auto', function () {
    assert_true(theme_valid('light') && theme_valid('dark') && theme_valid('auto'));
    assert_true(!theme_valid('purple') && !theme_valid('') && !theme_valid(null));
});

it('theme_resolve falls back to cookie then auto for guests', function () {
    $prev = $_COOKIE['theme'] ?? null;
    unset($_COOKIE['theme']);
    assert_eq('auto', theme_resolve());
    $_COOKIE['theme'] = 'dark';
    assert_eq('dark', theme_resolve());
    $_COOKIE['theme'] = 'bogus';
    assert_eq('auto', theme_resolve());
    if ($prev === null) unset($_COOKIE['theme']); else $_COOKIE['theme'] = $prev;
});
