<?php
declare(strict_types=1);

// `otack comment` — included by agent/bin/otack inside its command switch and
// ends the process itself; uses that file's $client, $cfg, $scope, $argvRest
// and the closures $self, $localFor, $agentOnly, $managerOnly.

$usageCm = 'usage: otack comment <task-id> | --project <project-id>  (body on stdin)';
$isProject = ($argvRest[1] ?? null) === '--project';
if ($isProject && count($argvRest) !== 3) { fail($usageCm, 2); }
$id = positiveIntArg($argvRest[$isProject ? 2 : 1] ?? null, $usageCm);
// The body is checked before any request: a refused body costs
// no round trip and reveals nothing to the server.
$body = readCommentBody($cfg->secretValues());

// C3: gate before writing. A project comment gates on the id
// itself; a task comment fetches the task to learn its project.
if ($isProject) {
    $localFor($id);
} else {
    $t = $client->get("/tasks/$id");
    if ($t['status'] !== 200) { fail("GET /tasks/$id returned " . $t['status']); }
    $localFor((int)$t['json']['project_id']);
}
$r = $client->post('/comments', ['entity' => $isProject ? 'project' : 'task', 'entity_id' => $id, 'body' => $body]);
if ($r['status'] !== 201) { fail('POST /comments returned ' . $r['status']); }
out($r['json']);
