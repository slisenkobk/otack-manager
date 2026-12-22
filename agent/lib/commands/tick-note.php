<?php
declare(strict_types=1);

// `otack tick-note` — included by agent/bin/otack inside its command switch and
// ends the process itself; uses that file's $client, $cfg, $scope, $argvRest
// and the closures $self, $localFor, $agentOnly, $managerOnly.

$agentOnly('tick-note');
// Rewrites agent.lock with which task/phase the running tick is
// on, so the *next* tick — if this one wedges — can say
// something useful instead of a bare "still running" (spec
// §5.1, D7). The lock's mutual exclusion is `flock`, held by
// otack-tick for the session's whole lifetime (Task 5); this
// command only edits the JSON payload inside that same file, it
// does not take or need the lock itself — there is only ever
// one live session to race against, and that session is the one
// calling this command. (Taking a fresh flock() here would
// deadlock against the parent otack-tick process, which already
// holds LOCK_EX on this exact file for the whole session.)
$id    = positiveIntArg($argvRest[1] ?? null, 'usage: otack tick-note <id> <phase>');
$phase = (string)($argvRest[2] ?? '');
if ($phase === '') { fail('usage: otack tick-note <id> <phase>'); }
if (!in_array($phase, PHASES, true)) {
    fail('unknown phase "' . $phase . '" — valid: ' . implode('|', PHASES));
}
// M3 (adversarial review of 8144dfe): this command used to
// validate only that <id> is a positive integer — every other
// write here gates on the allow-list ($localFor, since b4a4c4f),
// but tick-note took the id at face value and rewrote
// agent.lock's task_id/phase for a task in a project this
// machine isn't even allowed to touch. Same fetch-then-check
// shape as `state`/`comment`/`move` above.
$t = $client->get("/tasks/$id");
if ($t['status'] !== 200) { fail("GET /tasks/$id returned " . $t['status']); }
$localFor((int)$t['json']['project_id']);
$lockPath = rtrim(getenv('HOME') ?: '', '/') . '/.claude/otack-agent/agent.lock';
if (!is_file($lockPath)) {
    fail("no agent.lock at $lockPath — tick-note must run inside an otack-tick session");
}
$info = json_decode((string)file_get_contents($lockPath), true);
if (!is_array($info)) {
    fail("$lockPath is not valid JSON");
}
$info['task_id'] = $id;
$info['phase']   = $phase;
$encoded = json_encode($info, JSON_PRETTY_PRINT);
if ($encoded === false) {
    fail('failed to encode agent.lock payload as JSON: ' . json_last_error_msg());
}
if (file_put_contents($lockPath, $encoded) === false) {
    fail("failed to write $lockPath");
}
out(['task_id' => $id, 'phase' => $phase]);
