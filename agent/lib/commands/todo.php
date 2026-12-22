<?php
declare(strict_types=1);

// `otack todo` — included by agent/bin/otack inside its command switch and
// ends the process itself; uses that file's $client, $cfg, $scope, $argvRest
// and the closures $self, $localFor, $agentOnly, $managerOnly.

use App\Agent\{Board, Rank};

$usageTodo = 'usage: otack todo [--project <id>] [--assignee me|any]';
$o = parseOpts(array_slice($argvRest, 1), ['project', 'assignee']);
// Validate before any network call: a bad value must not cost a
// round trip (or a project fetch) first.
if (isset($o['assignee']) && !in_array($o['assignee'], ['me', 'any'], true)) { fail($usageTodo, 2); }
if (isset($o['project']) && (!ctype_digit($o['project']) || (int)$o['project'] <= 0)) { fail($usageTodo, 2); }
$selfId = (int)$self()['id'];
$byProject = [];
$projects = [];
if (isset($o['project'])) {
    $pid = positiveIntArg($o['project'], $usageTodo);
    $localFor($pid);
    $assignee = $o['assignee'] ?? 'any';
    $projects[$pid] = Board::project($client, $pid);
    $byProject[$pid] = Board::openTasks($client, $projects[$pid]);
} else {
    $assignee = $o['assignee'] ?? 'me';
    if ($assignee !== 'me') { fail('without --project, todo lists only your own tasks (--assignee me)', 2); }
    foreach ($client->getAll('/tasks', ['assignee_id' => $selfId, 'limit' => 100]) as $t) {
        $byProject[(int)$t['project_id']][] = $t;
    }
    foreach (array_keys($byProject) as $pid) {
        if ($scope === 'agent' && $cfg->projectPath($pid) === null) { unset($byProject[$pid]); continue; }
        $projects[$pid] = Board::project($client, $pid);
        $cols = Board::workableColumnIds($projects[$pid]);
        $byProject[$pid] = array_values(array_filter($byProject[$pid], fn($t) => in_array((int)$t['column_id'], $cols, true)));
    }
}

$now = new \DateTimeImmutable('now');
$items = [];
foreach ($byProject as $pid => $rows) {
    if ($assignee === 'me') {
        $rows = array_values(array_filter($rows, fn($t) => (int)($t['assignee_id'] ?? 0) === $selfId));
    }
    if ($rows === []) { continue; }
    $critical = Board::criticalTaskIds($client, $pid, $cfg->approval['critical_tags']);
    foreach (Rank::sort($rows, $critical, $now) as $t) {
        $rank = $t['rank'];
        unset($t['rank']);
        $items[] = [
            'task'    => $t,
            'project' => ['id' => $pid, 'name' => (string)($projects[$pid]['name'] ?? '')],
            'rank'    => $rank,
            'local'   => $cfg->projectPath($pid) !== null,
        ];
    }
}
usort($items, fn($a, $b) => [$b['rank']['score'], (int)$a['task']['id']] <=> [$a['rank']['score'], (int)$b['task']['id']]);
out(['items' => $items, 'count' => count($items)]);
