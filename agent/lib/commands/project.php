<?php
declare(strict_types=1);

// `otack project` — included by agent/bin/otack inside its command switch and
// ends the process itself; uses that file's $client, $cfg, $scope, $argvRest
// and the closures $self, $localFor, $agentOnly, $managerOnly.

use App\Agent\Triage;

$id = positiveIntArg($argvRest[1] ?? null, 'usage: otack project <id>');
$local = $localFor($id);
$p = $client->get("/projects/$id");
if ($p['status'] !== 200) { fail("GET /projects/$id returned " . $p['status']); }
// The project at the same depth as `task`: its own comment
// thread (all pages, getAll — same reason as countNewComments),
// the files attached to the project, and its tags. Everything
// else the API has per project is either in the payload above
// (columns, members, repo/branches, agent_instructions) or a
// separate command (todo --project for its open tasks).
$comments = $client->getAll("/projects/$id/comments", ['limit' => 100]);
$att = $client->get("/projects/$id/attachments");
if ($att['status'] !== 200) { fail("GET /projects/$id/attachments returned " . $att['status']); }
$ownFiles = is_array($att['json']['items'] ?? null) ? $att['json']['items'] : [];
$tags = $client->get("/projects/$id/tags");
if ($tags['status'] !== 200) { fail("GET /projects/$id/tags returned " . $tags['status']); }
out([
    'project'      => redactUrlFields($p['json']),
    'local'        => $local,
    'comments'     => $comments,
    'new_comments' => Triage::newComments($comments, (int)$self()['id']),
    'attachments'  => array_merge(markSource($ownFiles, 'project'), commentAttachments($comments)),
    'tags'         => $tags['json']['items'] ?? [],
]);
