<?php
declare(strict_types=1);

// Behaviour only a real MySQL server shows: left-to-right assignments in
// ON DUPLICATE KEY UPDATE and row locks. Needs a migrated database in DB_DSN
// (the unit-mysql CI job); without one the file adds no tests.

use App\Api\V1\RateLimiter;
use App\Database\Connection;
use App\Repository\{AttachmentRepository, UserRepository};
use App\Service\AttachmentRemover;

if (!str_starts_with((string)getenv('DB_DSN'), 'mysql:')) return;

it('mysql: the rate limit window resets and counts from 1 again', function () {
    $pdo = Connection::openFromEnv();
    $token = 990001;
    $drop = fn() => $pdo->exec("DELETE FROM api_rate_limits WHERE token_id = $token");
    $drop();
    try {
        $rl = new RateLimiter($pdo, max: 2, windowSeconds: 60);
        $seen = [];
        for ($i = 0; $i < 3; $i++) $seen[] = $rl->check($token)['allowed'];
        assert_eq([true, true, false], $seen);
        $pdo->exec('UPDATE api_rate_limits SET window_start = ' . (time() - 61) . " WHERE token_id = $token");
        $r = $rl->check($token);
        assert_eq([true, 1], [$r['allowed'], $r['count']], 'new window');
        assert_eq(2, $rl->check($token)['count']);
    } finally { $drop(); }
});

it('mysql: a file is not deleted while an uncommitted copy of its row exists', function () {
    $copier = Connection::openFromEnv();
    $deleter = Connection::openFromEnv();
    $deleter->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $dir = sys_get_temp_dir() . '/otack-live-' . uniqid();
    mkdir($dir . '/uploads', 0777, true);
    $file = 'uploads/' . uniqid('live') . '.txt';
    file_put_contents("$dir/$file", 'abc');
    $uid = (new UserRepository($copier))->createAdmin('Live', uniqid('live') . '@x', 'h');
    // entity_type 'live_test' belongs to no project, so nothing else is touched.
    $rows = new AttachmentRepository($deleter);
    try {
        $row = $rows->findById($rows->create(['entity_type' => 'live_test', 'entity_id' => 1, 'filename' => $file,
            'original_name' => 'a.txt', 'mime' => 'text/plain', 'size' => 3, 'is_image' => false, 'uploaded_by' => $uid]));
        $remover = new AttachmentRemover($rows, $dir);

        $copier->beginTransaction();
        (new AttachmentRepository($copier))->copyRows([$row], 'live_test', 2);
        $waited = false;
        try { $remover->remove($row); } catch (PDOException $e) { $waited = str_contains($e->getMessage(), '1205'); }
        assert_true($waited, 'the delete waits for the copy');
        assert_true(is_file("$dir/$file"));

        $copier->commit();
        $remover->remove($row);
        assert_true(is_file("$dir/$file"), 'the committed copy still uses the file');
        assert_eq([], $rows->listFor('live_test', 1));

        // The other order: the row went first, so there is nothing to copy.
        $copier->beginTransaction();
        $copy = $rows->listFor('live_test', 2)[0];
        assert_eq(1, count((new AttachmentRepository($copier))->listFor('live_test', 2)), 'snapshot taken before the delete');
        $remover->remove($copy);
        assert_true(!is_file("$dir/$file"), 'last row, file gone');
        assert_eq(0, (new AttachmentRepository($copier))->copyRows([$copy], 'live_test', 3));
        $copier->commit();
    } finally {
        if ($copier->inTransaction()) $copier->rollBack();
        $copier->exec("DELETE FROM attachments WHERE entity_type = 'live_test'");
        $copier->exec("DELETE FROM users WHERE id = $uid");
        @unlink("$dir/$file"); rmdir("$dir/uploads"); rmdir($dir);
    }
});
