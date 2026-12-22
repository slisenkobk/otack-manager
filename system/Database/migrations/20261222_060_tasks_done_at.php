<?php
declare(strict_types=1);

use App\Database\Schema\Blueprint;
use App\Database\Schema\Schema;

// When the task entered a done column (NULL while it is open). `updated_at`
// can't answer that: any later edit of a closed task moves it. Tasks closed
// before this migration get updated_at, the closest known moment.
//
// Safe to re-run: MySQL commits the ALTER on its own, so a run that died on
// the UPDATE comes back with the column already there.
return function (Schema $schema): void {
    try {
        $schema->pdo()->query('SELECT done_at FROM tasks LIMIT 1');
    } catch (\PDOException $_) {
        $schema->alterTable('tasks', function (Blueprint $t) {
            $t->timestamp('done_at')->nullable();
        });
    }
    $schema->execute(
        'UPDATE tasks SET done_at = updated_at
          WHERE done_at IS NULL
            AND column_id IN (SELECT id FROM task_columns WHERE is_done = 1)'
    );
};
