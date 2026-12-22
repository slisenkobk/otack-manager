<?php
declare(strict_types=1);

// `otack state` — included by agent/bin/otack inside its command switch and
// ends the process itself; uses that file's $client, $cfg, $scope, $argvRest
// and the closures $self, $localFor, $agentOnly, $managerOnly.

$id    = positiveIntArg($argvRest[1] ?? null, 'usage: otack state <id> <phase>');
$phase = (string)($argvRest[2] ?? '');
if (!in_array($phase, PHASES, true)) {
    fail('unknown phase "' . $phase . '" — valid: ' . implode('|', PHASES));
}
// C3: gate before writing. Same fetch-then-check shape as
// new-comments above.
$t = $client->get("/tasks/$id");
if ($t['status'] !== 200) { fail("GET /tasks/$id returned " . $t['status']); }
$localFor((int)$t['json']['project_id']);
$r = $client->patch("/tasks/$id", ['agent_state' => $phase]);
if ($r['status'] !== 200) { fail("PATCH /tasks/$id returned " . $r['status']); }
out($r['json']);
