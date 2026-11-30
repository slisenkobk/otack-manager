<?php
declare(strict_types=1);

use App\Database\Schema\Blueprint;
use App\Database\Schema\Schema;

// Task participants: any number of project members working on a task next to
// the single responsible person (tasks.assignee_id). Same pivot shape as
// task_tag_map — composite PK, ON DELETE CASCADE on both sides, so deleting a
// task (directly or via its project's cascade) or a user clears the rows on
// SQLite (foreign_keys=ON) and MySQL alike. bigInteger matches id()'s
// BIGINT UNSIGNED so MySQL accepts the FKs.
return function (Schema $schema): void {
    $schema->createTableIfNotExists('task_participants', function (Blueprint $t) {
        $t->bigInteger('task_id');
        $t->bigInteger('user_id');
        $t->timestamp('created_at');
        $t->primary(['task_id', 'user_id']);
        $t->index(['user_id'])->name('idx_task_participants_user');
        $t->foreign('task_id')->references('id')->on('tasks')->onDelete('CASCADE');
        $t->foreign('user_id')->references('id')->on('users')->onDelete('CASCADE');
    });
};
