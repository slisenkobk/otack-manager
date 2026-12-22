<?php
declare(strict_types=1);

// `otack download` — included by agent/bin/otack inside its command switch and
// ends the process itself; uses that file's $client, $cfg, $scope, $argvRest
// and the closures $self, $localFor, $agentOnly, $managerOnly.

use App\Agent\Attachments;

$usageDl = 'usage: otack download <task-id> [<attachment-id>…] | --project <project-id> [<attachment-id>…]';
$isProject = ($argvRest[1] ?? null) === '--project';
$rest = $isProject ? array_slice($argvRest, 2) : array_slice($argvRest, 1);
$id = positiveIntArg($rest[0] ?? null, $usageDl);
$wanted = [];
foreach (array_slice($rest, 1) as $a) { $wanted[] = positiveIntArg((string)$a, $usageDl); }
$wanted = array_values(array_unique($wanted));
$home = getenv('HOME') ?: '';

if ($isProject) {
    // Gate before any request (bot scope: projects.json only).
    $localFor($id);
    out(downloadAttachments($client, entityFiles($client, 'project', $id), $wanted, $home,
        Attachments::projectDir($home, $scope, $id), 'not attached to this project'));
}

$t = $client->get("/tasks/$id");
if ($t['status'] !== 200) { fail("GET /tasks/$id returned " . $t['status']); }
$localFor((int)$t['json']['project_id']);
out(downloadAttachments($client, entityFiles($client, 'task', $id), $wanted, $home,
    Attachments::taskDir($home, $scope, $id), 'not attached to this task'));
