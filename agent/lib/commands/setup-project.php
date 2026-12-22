<?php
declare(strict_types=1);

// `otack setup-project` — included by agent/bin/otack inside its command switch and
// ends the process itself; uses that file's $client, $cfg, $scope, $argvRest
// and the closures $self, $localFor, $agentOnly, $managerOnly.

use App\Agent\{Board, Config, ProjectSetup};

$managerOnly('setup-project');
$usageSetup = 'usage: otack setup-project <project-id> --root <name> [--folder <name>] [--write] [--clone] '
    . '[--test-cmd <cmd>] [--in-progress <column>] [--review <column>] [--default-branch <branch>] [--replace]';
$pid = positiveIntArg($argvRest[1] ?? null, $usageSetup);
$o = parseOpts(array_slice($argvRest, 2),
    ['root', 'folder', 'test-cmd', 'in-progress', 'review', 'default-branch'],
    ['write', 'clone', 'replace']);
if (!isset($o['root'])) { fail($usageSetup, 2); }

// 1. Validate everything before creating anything.
$root = $cfg->roots[$o['root']] ?? null;
if ($root === null) {
    fail('unknown root "' . $o['root'] . '" — configured: '
        . ($cfg->roots === [] ? '(none — add "roots" to projects.json)' : implode(', ', array_keys($cfg->roots))));
}
if ($cfg->projectPath($pid) !== null && empty($o['replace'])) {
    fail("project $pid is already in projects.json — pass --replace to overwrite its entry");
}
$project = Board::project($client, $pid);
$folder = $o['folder'] ?? ProjectSetup::folderName($project);
if (!preg_match(ProjectSetup::FOLDER_PATTERN, $folder)) {
    fail("folder name \"$folder\" must match [a-z0-9][a-z0-9._-]* (lowercase, no slashes)");
}
$path = $root . '/' . $folder;
if (!preg_match(ProjectSetup::RULE_SAFE_PATH, $path)) {
    fail("$path contains characters the bot's permission rules cannot carry — choose a root/folder made of [A-Za-z0-9_./-]");
}
if (isset($o['test-cmd']) && $o['test-cmd'] !== '' && !preg_match(Config::TEST_CMD_PATTERN, $o['test-cmd'])) {
    fail('test_cmd may contain only [A-Za-z0-9 _./-] (a ")" or ":" would inject permission rules)');
}
$columns = $project['columns'];
$colRef = function (?string $v) use ($columns): int|string|null {
    if ($v === null) { return null; }
    foreach ($columns as $c) {
        if (ctype_digit($v) && (int)$c['id'] === (int)$v) { return (int)$v; }
        if ((string)$c['name'] === $v) { return $v; }
    }
    fail("no column \"$v\" on this board — existing: "
        . implode(', ', array_map(fn($c) => $c['id'] . ' "' . $c['name'] . '"', $columns)));
};
$entry = ['path' => $path, 'write' => !empty($o['write'])];
if (isset($o['test-cmd']) && $o['test-cmd'] !== '') { $entry['test_cmd'] = $o['test-cmd']; }
$inProgress = $colRef($o['in-progress'] ?? null);
if ($inProgress !== null) { $entry['in_progress_column'] = $inProgress; }
$review = $colRef($o['review'] ?? null);
if ($review !== null) { $entry['review_column'] = $review; }
// Same rule as otack-tick: a branch it rejects would stop the tick for every project.
// Throws (not fail()) so a refusal after a clone still rolls it back.
$checkBranch = function (string $branch, string $source): void {
    if (strlen($branch) > 100 || !Config::isSafeBranchName($branch)) {
        throw new \RuntimeException("invalid default branch \"$branch\" (letters, digits, . _ / -; starts with a letter or digit; no \"..\")"
            . ($source === 'option' ? '' : " — it comes from the $source; pass --default-branch"));
    }
};
$branch = $o['default-branch'] ?? ($project['default_branch'] ?? null);
if (is_string($branch) && $branch !== '') {
    $checkBranch($branch, isset($o['default-branch']) ? 'option' : 'server');
    $entry['default_branch'] = $branch;
}
// A write-enabled project needs its default branch (the tick refuses
// to start without one). With none from the server or the option,
// take the checkout's origin/HEAD — read below, once the folder is
// known to be (or has just become) a checkout.
$branchFromRepo = $entry['write'] && !isset($entry['default_branch']);
$noBranchMsg = "project $pid has no default_branch on the server and %s — pass --default-branch <branch>";
$resolveBranch = function (string $dir) use ($checkBranch, $noBranchMsg, &$entry): void {
    $b = ProjectSetup::originHead($dir);
    if ($b === null) {
        throw new \RuntimeException(sprintf($noBranchMsg, "$dir has no origin/HEAD (`git remote set-head origin -a` sets it)"));
    }
    $checkBranch($b, 'checkout\'s origin/HEAD');
    $entry['default_branch'] = $b;
};
$repoUrl = is_string($project['repo_url'] ?? null) && $project['repo_url'] !== '' ? $project['repo_url'] : null;
$wantClone = !empty($o['clone']);
if ($wantClone && $repoUrl === null) {
    fail("project $pid has no repo_url — fill it in Otack Manager or drop --clone");
}

// 2. Inspect what is already on disk.
$created = false;
$cloned = false;
$madeByRun = false;    // $path did not exist before this run — rollback removes it
$wasEmptyDir = false;  // $path was an empty folder we clone into — rollback empties it again
// Leave the disk as it was found: only what this run made goes.
$rollback = function (\Throwable $e) use (&$madeByRun, &$wasEmptyDir, $path): never {
    if ($madeByRun || $wasEmptyDir) { ProjectSetup::removeTree($path, $wasEmptyDir); }
    throw $e;
};
if (is_link($path)) { fail("$path is a symlink — refusing"); }
if (file_exists($path)) {
    if (!is_dir($path)) { fail("$path exists and is not a directory"); }
    $origin = ProjectSetup::originOf($path);
    if ($origin !== null && $repoUrl !== null && !ProjectSetup::sameRepo($origin, $repoUrl)) {
        fail("$path is a checkout of " . redactUrl($origin) . ", not of this project's repo_url "
            . redactUrl($repoUrl) . ' — choose another --folder');
    }
    if ($wantClone && $origin === null) {
        if (file_exists($path . '/.git')) {
            fail("$path is a git checkout without an \"origin\" remote — add origin there or choose another --folder");
        }
        if (count(scandir($path) ?: []) > 2) {
            fail("$path exists, is not empty and is not a git checkout — refusing to clone into it");
        }
        $wasEmptyDir = true;
    }
    if ($branchFromRepo && !$wasEmptyDir) { $resolveBranch($path); }
} else {
    if ($branchFromRepo && !$wantClone) {
        fail(sprintf($noBranchMsg, "$path is not a checkout yet (add --clone)"));
    }
    // mkdir() first, atomically: if anything appeared at $path since the
    // checks above it fails, and from here on every byte under $path is ours.
    if (!@mkdir($path, 0755)) { fail("cannot create $path"); }
    $madeByRun = true;
    $created = !$wantClone;
}
if ($wantClone && ($madeByRun || $wasEmptyDir)) {
    try {
        ProjectSetup::cloneInto($repoUrl, $path);   // git clones into an existing empty folder
    } catch (\Throwable $e) {
        $rollback($e);
    }
    $cloned = true;
    if ($branchFromRepo) {
        try {
            $resolveBranch($path);
        } catch (\Throwable $e) {
            $rollback($e);
        }
    }
}

// 3. Write the entry (validated again by Config with load()'s rules).
try {
    $parsed = $cfg->writeProjectEntry($pid, $entry);
} catch (\Throwable $e) {
    $rollback($e);
}
out(['project_id' => $pid, 'entry' => $parsed, 'created_folder' => $created, 'cloned' => $cloned]);
