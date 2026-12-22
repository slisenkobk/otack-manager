<?php
declare(strict_types=1);

use App\Database\Schema\Blueprint;
use App\Database\Schema\Schema;

// The task a project was spun off from (TaskPromotion). One column serves both
// directions: the project shows its source task, the task finds its project.
// UNIQUE is the last line of defence against a second project from the same
// task; NULLs may repeat on both drivers. The DSL can't add an FK in ALTER, so
// EntityLifecycle::deleteTask clears the column when the task is deleted.
return function (Schema $schema): void {
    if (!$schema->hasColumn('projects', 'source_task_id')) {
        $schema->alterTable('projects', function (Blueprint $t) {
            $t->bigInteger('source_task_id')->nullable();
        });
    }
    $schema->alterTable('projects', function (Blueprint $t) {
        $t->index(['source_task_id'])->unique()->ifNotExists()->name('uq_projects_source_task');
    });
};
