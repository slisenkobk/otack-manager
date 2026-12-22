<?php
declare(strict_types=1);

// `otack folder-name` — included by agent/bin/otack inside its command switch and
// ends the process itself; uses that file's $client, $cfg, $scope, $argvRest
// and the closures $self, $localFor, $agentOnly, $managerOnly.

use App\Agent\{Board, ProjectSetup};

$managerOnly('folder-name');
$pid = positiveIntArg($argvRest[1] ?? null, 'usage: otack folder-name <project-id>');
$project = Board::project($client, $pid);
$folder = ProjectSetup::folderName($project);
$repoUrl = is_string($project['repo_url'] ?? null) && $project['repo_url'] !== '' ? $project['repo_url'] : null;
$candidates = [];
foreach ($cfg->roots as $key => $root) {
    $path = $root . '/' . $folder;
    $origin = is_dir($path) && !is_link($path) ? ProjectSetup::originOf($path) : null;
    $candidates[] = [
        'root'      => $key,
        'path'      => $path,
        'exists'    => file_exists($path) || is_link($path),
        'origin'    => redactUrl($origin),
        'same_repo' => $origin !== null && $repoUrl !== null ? ProjectSetup::sameRepo($origin, $repoUrl) : null,
    ];
}
out([
    'project' => [
        'id' => $pid, 'name' => $project['name'] ?? '', 'slug' => $project['slug'] ?? null,
        'repo_url' => redactUrl($repoUrl), 'default_branch' => $project['default_branch'] ?? null,
    ],
    'folder'     => $folder,
    'roots'      => $cfg->roots === [] ? new \stdClass() : $cfg->roots,
    'candidates' => $candidates,
    'local'      => $cfg->projectPath($pid),
    'columns'    => array_map(fn($c) => ['id' => (int)$c['id'], 'name' => (string)$c['name']], $project['columns']),
]);
