<?php
declare(strict_types=1);

use App\Database\Schema\Blueprint;
use App\Database\Schema\Schema;

// Per-user theme preference (light | dark | auto). NULL = never chosen on the
// profile, so the layout falls back to the `theme` cookie.
return function (Schema $schema): void {
    $schema->alterTable('users', function (Blueprint $t) {
        $t->string('theme', 8)->nullable();
    });
};
