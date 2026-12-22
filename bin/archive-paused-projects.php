#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Archives projects that have been on hold for six months (see
 * App\Service\ProjectAutoArchive). Optional: the dashboard and the project
 * list run the same check once a day. Put it in cron when the site may go
 * unvisited for long, e.g. daily:
 *
 *   15 3 * * *  php /path/to/app/bin/archive-paused-projects.php
 *
 * Exit codes: 0 = done, 1 = not run from the CLI, 2 = failed.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "bin/archive-paused-projects.php must be run from the CLI\n");
    exit(1);
}

require dirname(__DIR__) . '/system/bootstrap.php';

use App\App;
use App\Bootstrap\Container;

try {
    Container::registerCore();
    $count = App::make('project_auto_archive')->run();
} catch (\Throwable $e) {
    fwrite(STDERR, 'Auto-archive failed: ' . $e->getMessage() . "\n");
    exit(2);
}
fwrite(STDOUT, "Archived projects: $count\n");
exit(0);
