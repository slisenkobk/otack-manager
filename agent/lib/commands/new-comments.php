<?php
declare(strict_types=1);

// `otack new-comments` — included by agent/bin/otack inside its command switch and
// ends the process itself; uses that file's $client, $cfg, $scope, $argvRest
// and the closures $self, $localFor, $agentOnly, $managerOnly.

use App\Agent\Triage;

$usageNc = 'usage: otack new-comments <task-id> | --project <project-id>';
if (($argvRest[1] ?? null) === '--project') {
    if (count($argvRest) !== 3) { fail($usageNc, 2); }
    $pid = positiveIntArg($argvRest[2], $usageNc);
    // Gate before any request (bot scope: projects.json only).
    $localFor($pid);
    $comments = $client->getAll("/projects/$pid/comments", ['limit' => 100]);
    out(['items' => Triage::newComments($comments, (int)$self()['id'])]);
}
$id = positiveIntArg($argvRest[1] ?? null, $usageNc);
// C3: this command used to skip the allow-list gate entirely —
// fetch the task first (purely to learn its project_id) and
// refuse before touching the comment thread at all if this
// machine isn't allowed to act on that project (spec §7.3).
$t = $client->get("/tasks/$id");
if ($t['status'] !== 200) { fail("GET /tasks/$id returned " . $t['status']); }
$localFor((int)$t['json']['project_id']);
$comments = $client->getAll("/tasks/$id/comments", ['limit' => 100]);
out(['items' => Triage::newComments($comments, (int)$self()['id'])]);
