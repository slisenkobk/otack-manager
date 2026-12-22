<?php
declare(strict_types=1);

// `otack assign` — included by agent/bin/otack inside its command switch and
// ends the process itself; uses that file's $client, $cfg, $scope, $argvRest
// and the closures $self, $localFor, $agentOnly, $managerOnly.

$managerOnly('assign');
$usageAssign = 'usage: otack assign <id> <me|none|user-id>';
$id  = positiveIntArg($argvRest[1] ?? null, $usageAssign);
$who = (string)($argvRest[2] ?? '');
if ($who === 'me') {
    $assigneeId = (int)$self()['id'];
} elseif ($who === 'none') {
    $assigneeId = null;
} elseif (ctype_digit($who) && (int)$who > 0) {
    $assigneeId = (int)$who;
} else {
    fail($usageAssign, 2);
}
$t = $client->get("/tasks/$id");
if ($t['status'] !== 200) { fail("GET /tasks/$id returned " . $t['status']); }
$localFor((int)$t['json']['project_id']);
$r = $client->patch("/tasks/$id", ['assignee_id' => $assigneeId]);
if ($r['status'] !== 200) { fail("PATCH /tasks/$id returned " . $r['status']); }
out($r['json']);
