<?php
declare(strict_types=1);

// `otack move` — included by agent/bin/otack inside its command switch and
// ends the process itself; uses that file's $client, $cfg, $scope, $argvRest
// and the closures $self, $localFor, $agentOnly, $managerOnly.

use App\Agent\Triage;

$id     = positiveIntArg($argvRest[1] ?? null, 'usage: otack move <id> <column-id>');
$column = positiveIntArg($argvRest[2] ?? null, 'usage: otack move <id> <column-id>');

// TaskRepository::move() writes `position` exactly as given, so
// a flat constant (the old `1024` here) collides every
// agent-moved card at the same spot the moment a second one
// lands in a column that already has one (D10). Ask the
// project for the target column's current cards and append
// past the highest position in it — same ordering the web UI's
// drag-and-drop already relies on. `column_id` filters
// server-side so this stays one small paginated fetch, not the
// whole project board.
$t = $client->get("/tasks/$id");
if ($t['status'] !== 200) { fail("GET /tasks/$id returned " . $t['status']); }
$projectId = (int)$t['json']['project_id'];
// C3: this fetch already happens for the position maths below —
// the project_id is in hand, so the allow-list gate costs
// nothing extra to add here.
$localFor($projectId);
$inColumn = $client->getAll("/projects/$projectId/tasks", ['column_id' => $column, 'limit' => 100]);
$position = Triage::nextPosition($inColumn);

$r = $client->post("/tasks/$id/move", ['column_id' => $column, 'position' => $position]);
if ($r['status'] !== 200) { fail("POST /tasks/$id/move returned " . $r['status']); }
out($r['json']);
