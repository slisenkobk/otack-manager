<?php
declare(strict_types=1);

use App\Database\Schema\Blueprint;
use App\Database\Schema\Schema;

// projects.last_activity_at — when anything last happened in the project: the
// row itself, its tasks, comments or files (written by ProjectActivity). Drives
// the order of the project list. Pinning is not activity.
// projects.status_changed_at — when the project entered its current status;
// ProjectAutoArchive counts the on-hold period from it. NULL = entered before
// this column existed.
//
// Re-runnable: columns are added only when missing, the backfill touches only
// rows that still have NULL.
return function (Schema $schema): void {
    foreach (['last_activity_at', 'status_changed_at'] as $col) {
        if ($schema->hasColumn('projects', $col)) continue;
        $schema->alterTable('projects', function (Blueprint $t) use ($col) {
            $t->timestamp($col)->nullable();
        });
    }

    $pdo = $schema->pdo();

    // Newest timestamp per project from every source. Compared in PHP: a
    // two-argument MAX() exists only on SQLite and GREATEST() only on MySQL.
    $sources = [
        'SELECT id AS pid, updated_at AS seen_at FROM projects WHERE last_activity_at IS NULL',
        'SELECT project_id AS pid, MAX(updated_at) AS seen_at FROM tasks GROUP BY project_id',
        "SELECT entity_id AS pid, MAX(created_at) AS seen_at FROM comments WHERE entity_type = 'project' GROUP BY entity_id",
        "SELECT t.project_id AS pid, MAX(c.created_at) AS seen_at FROM comments c
         INNER JOIN tasks t ON t.id = c.entity_id WHERE c.entity_type = 'task' GROUP BY t.project_id",
        "SELECT entity_id AS pid, MAX(created_at) AS seen_at FROM attachments WHERE entity_type = 'project' GROUP BY entity_id",
        "SELECT t.project_id AS pid, MAX(a.created_at) AS seen_at FROM attachments a
         INNER JOIN tasks t ON t.id = a.entity_id WHERE a.entity_type = 'task' GROUP BY t.project_id",
        "SELECT c.entity_id AS pid, MAX(a.created_at) AS seen_at FROM attachments a
         INNER JOIN comments c ON c.id = a.entity_id
         WHERE a.entity_type = 'comment' AND c.entity_type = 'project' GROUP BY c.entity_id",
        "SELECT t.project_id AS pid, MAX(a.created_at) AS seen_at FROM attachments a
         INNER JOIN comments c ON c.id = a.entity_id
         INNER JOIN tasks t ON t.id = c.entity_id
         WHERE a.entity_type = 'comment' AND c.entity_type = 'task' GROUP BY t.project_id",
    ];
    $utc = new \DateTimeZone('UTC');
    $latest = [];
    foreach ($sources as $sql) {
        foreach ($pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            // Old rows carry other formats than iso_now_utc(); bring them to it.
            try { $at = (new \DateTimeImmutable((string)$r['seen_at'], $utc))->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'); }
            catch (\Throwable) { continue; }
            $pid = (int)$r['pid'];
            if (!isset($latest[$pid]) || $at > $latest[$pid]) $latest[$pid] = $at;
        }
    }
    $upd = $pdo->prepare('UPDATE projects SET last_activity_at = ? WHERE id = ? AND last_activity_at IS NULL');
    foreach ($latest as $pid => $at) $upd->execute([$at, $pid]);

    // The API used to accept any status, so on_hold rows may already exist.
    // Their real start is unknown: count the six months from now.
    $pdo->prepare("UPDATE projects SET status_changed_at = ? WHERE status = 'on_hold' AND status_changed_at IS NULL")
        ->execute([iso_now_utc()]);
};
