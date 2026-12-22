<?php
declare(strict_types=1);

// `otack task` — included by agent/bin/otack inside its command switch and
// ends the process itself; uses that file's $client, $cfg, $scope, $argvRest
// and the closures $self, $localFor, $agentOnly, $managerOnly.

use App\Agent\Triage;

$id = positiveIntArg($argvRest[1] ?? null, 'usage: otack task <id>');
$t = $client->get("/tasks/$id");
if ($t['status'] !== 200) { fail("GET /tasks/$id returned " . $t['status']); }
$projectId = (int)$t['json']['project_id'];
$local = $localFor($projectId);
$p = $client->get("/projects/$projectId");
$comments = $client->getAll("/tasks/$id/comments", ['limit' => 100]);
out([
    'task'     => redactUrlFields($t['json']),
    'project'  => redactUrlFields($p['json']),
    'local'    => $local,
    'comments' => $comments,
    'new_comments' => Triage::newComments($comments, (int)$self()['id']),
]);
