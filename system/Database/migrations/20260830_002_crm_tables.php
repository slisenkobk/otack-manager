<?php
declare(strict_types=1);

use App\Database\Schema\Blueprint;
use App\Database\Schema\Schema;

// Client pipeline (CRM, #88). A client project is an ordinary projects row
// plus a 1:1 project_crm row — no second project store, ProjectRepository and
// the projects API stay untouched. Conventions shared by every table below:
//   • FK columns are bigInteger so MySQL accepts them against id()'s BIGINT
//     UNSIGNED;
//   • money is an integer in minor units (amount_minor), the currency lives
//     on project_crm (payments inherit it) and totals are never mixed across
//     currencies;
//   • calendar dates are string(10) 'YYYY-MM-DD' (no time, no timezone —
//     compared as strings, date math in PHP), timestamps are ISO UTC like
//     the rest of the schema.
// createTableIfNotExists keeps a half-applied run re-runnable.
return function (Schema $schema): void {
    // Board columns. phase drives the money maths (D7): lead (before the
    // order) / active (order received) / won (closed with payment) / lost /
    // on_hold — the last two never count towards pipeline sums.
    $schema->createTableIfNotExists('crm_stages', function (Blueprint $t) {
        $t->id();
        $t->string('name', 120);
        $t->string('color', 16)->default('#8B7C68');
        $t->integer('position')->default(0);
        $t->string('phase', 16)->default('lead');
        $t->timestamp('created_at');
        $t->index(['position'])->name('idx_crm_stages_position');
    });

    $schema->createTableIfNotExists('crm_project_types', function (Blueprint $t) {
        $t->id();
        $t->string('name', 120);
        $t->integer('position')->default(0);
    });

    $schema->createTableIfNotExists('crm_clients', function (Blueprint $t) {
        $t->id();
        $t->string('name', 200);
        $t->string('kind', 16)->default('company'); // company | person
        $t->string('tax_id', 64)->nullable();
        $t->text('address')->nullable();
        $t->string('website', 255)->nullable();
        $t->text('notes')->nullable();
        $t->bigInteger('created_by')->nullable();
        $t->timestamp('created_at');
        $t->timestamp('updated_at');
        $t->index(['name'])->name('idx_crm_clients_name');
        $t->foreign('created_by')->references('id')->on('users')->onDelete('SET NULL');
    });

    $schema->createTableIfNotExists('crm_contacts', function (Blueprint $t) {
        $t->id();
        $t->bigInteger('client_id');
        $t->string('name', 200);
        $t->string('role', 120)->nullable();
        $t->string('phone', 64)->nullable();
        $t->string('email', 190)->nullable();
        $t->boolean('is_primary')->default(false);
        $t->integer('position')->default(0);
        $t->index(['client_id'])->name('idx_crm_contacts_client');
        $t->foreign('client_id')->references('id')->on('crm_clients')->onDelete('CASCADE');
    });

    // stage_id has a plain FK (no cascade, no SET NULL): a stage with cards
    // can't vanish under them — CrmStageRepository::delete moves the cards
    // first, inside one transaction. stage_position is fractional like
    // tasks.position (TaskRepository::computePosition).
    $schema->createTableIfNotExists('project_crm', function (Blueprint $t) {
        $t->bigInteger('project_id');
        $t->bigInteger('client_id')->nullable();
        $t->bigInteger('contact_id')->nullable();
        $t->bigInteger('type_id')->nullable();
        $t->bigInteger('stage_id');
        $t->real('stage_position')->default(0);
        $t->bigInteger('owner_id')->nullable();
        $t->bigInteger('amount_minor')->default(0);
        $t->string('currency', 3)->default('PLN');
        $t->string('deadline', 10)->nullable();
        $t->string('url_brief', 500)->nullable();
        $t->string('url_mockup', 500)->nullable();
        $t->string('url_staging', 500)->nullable();
        $t->string('url_live', 500)->nullable();
        $t->timestamp('created_at');
        $t->timestamp('updated_at');
        $t->primary(['project_id']);
        $t->index(['stage_id', 'stage_position'])->name('idx_project_crm_stage');
        $t->index(['client_id'])->name('idx_project_crm_client');
        $t->foreign('project_id')->references('id')->on('projects')->onDelete('CASCADE');
        $t->foreign('client_id')->references('id')->on('crm_clients')->onDelete('SET NULL');
        $t->foreign('contact_id')->references('id')->on('crm_contacts')->onDelete('SET NULL');
        $t->foreign('type_id')->references('id')->on('crm_project_types')->onDelete('SET NULL');
        $t->foreign('stage_id')->references('id')->on('crm_stages');
        $t->foreign('owner_id')->references('id')->on('users')->onDelete('SET NULL');
    });

    // Planned and received money. paid_date NULL = not paid yet. A project
    // with any paid row can't be deleted (D8, EntityLifecycle::deleteProject).
    $schema->createTableIfNotExists('crm_payments', function (Blueprint $t) {
        $t->id();
        $t->bigInteger('project_id');
        $t->string('label', 200);
        $t->bigInteger('amount_minor')->default(0);
        $t->string('planned_date', 10)->nullable();
        $t->string('paid_date', 10)->nullable();
        $t->text('note')->nullable();
        $t->bigInteger('created_by')->nullable();
        $t->timestamp('created_at');
        $t->index(['project_id'])->name('idx_crm_payments_project');
        $t->index(['planned_date'])->name('idx_crm_payments_planned');
        $t->foreign('project_id')->references('id')->on('projects')->onDelete('CASCADE');
        $t->foreign('created_by')->references('id')->on('users')->onDelete('SET NULL');
    });

    // "Next action" = the earliest open reminder of a project (A3).
    $schema->createTableIfNotExists('crm_reminders', function (Blueprint $t) {
        $t->id();
        $t->bigInteger('project_id');
        $t->bigInteger('user_id');
        $t->string('text', 500);
        $t->string('due_date', 10);
        $t->timestamp('done_at')->nullable();
        $t->bigInteger('created_by')->nullable();
        $t->timestamp('created_at');
        $t->index(['project_id', 'due_date'])->name('idx_crm_reminders_project');
        $t->index(['user_id', 'due_date'])->name('idx_crm_reminders_user');
        $t->foreign('project_id')->references('id')->on('projects')->onDelete('CASCADE');
        $t->foreign('user_id')->references('id')->on('users')->onDelete('CASCADE');
        $t->foreign('created_by')->references('id')->on('users')->onDelete('SET NULL');
    });

    // Append-only journal of stage moves, entering the pipeline included
    // (from_stage_id NULL). No FK to crm_stages on purpose — stages can be
    // deleted; the name and phase snapshots keep analytics (conversion,
    // time on stage) readable for the whole period.
    $schema->createTableIfNotExists('crm_stage_history', function (Blueprint $t) {
        $t->id();
        $t->bigInteger('project_id');
        $t->bigInteger('from_stage_id')->nullable();
        $t->bigInteger('to_stage_id');
        $t->string('to_stage_name', 120);
        $t->string('to_phase', 16);
        $t->bigInteger('actor_id')->nullable();
        $t->timestamp('created_at');
        $t->index(['project_id', 'id'])->name('idx_crm_stage_history_project');
        $t->foreign('project_id')->references('id')->on('projects')->onDelete('CASCADE');
        $t->foreign('actor_id')->references('id')->on('users')->onDelete('SET NULL');
    });
};
