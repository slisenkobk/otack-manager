<?php
declare(strict_types=1);

// `otack attachments` — included by agent/bin/otack inside its command switch and
// ends the process itself; uses that file's $client, $cfg, $scope, $argvRest
// and the closures $self, $localFor, $agentOnly, $managerOnly.

$usageAtt = 'usage: otack attachments <task-id> | --project <project-id>';
if (($argvRest[1] ?? null) === '--project') {
    if (count($argvRest) !== 3) { fail($usageAtt, 2); }
    $pid = positiveIntArg($argvRest[2], $usageAtt);
    // Gate before any request (bot scope: projects.json only).
    $localFor($pid);
    out(['items' => entityFiles($client, 'project', $pid)]);
}
if (count($argvRest) !== 2) { fail($usageAtt, 2); }
$id = positiveIntArg($argvRest[1], $usageAtt);
// Same fetch-then-gate shape as new-comments: the task is read
// only to learn its project, the attachment list only after.
$t = $client->get("/tasks/$id");
if ($t['status'] !== 200) { fail("GET /tasks/$id returned " . $t['status']); }
$localFor((int)$t['json']['project_id']);
out(['items' => entityFiles($client, 'task', $id)]);
