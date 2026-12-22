<?php
declare(strict_types=1);

// `otack projects` — included by agent/bin/otack inside its command switch and
// ends the process itself; uses that file's $client, $cfg, $scope, $argvRest
// and the closures $self, $localFor, $agentOnly, $managerOnly.

$items = $client->getAll('/projects', ['limit' => 100]);
// Bot scope sees only what projects.json lists — same boundary
// as every other command; the owner's scope sees everything its
// token can, with `local` null for unlisted projects.
if ($scope === 'agent') {
    $items = array_values(array_filter($items, fn($p) => $cfg->projectPath((int)$p['id']) !== null));
}
out(['items' => array_map(fn($p) => [
    'id'             => (int)$p['id'],
    'name'           => (string)($p['name'] ?? ''),
    'slug'           => $p['slug'] ?? null,
    'status'         => $p['status'] ?? null,
    'repo_url'       => is_string($p['repo_url'] ?? null) ? redactUrl($p['repo_url']) : null,
    'default_branch' => $p['default_branch'] ?? null,
    'local'          => $cfg->projectPath((int)$p['id']),
], $items)]);
