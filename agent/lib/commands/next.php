<?php
declare(strict_types=1);

// `otack next` — included by agent/bin/otack inside its command switch and
// ends the process itself; uses that file's $client, $cfg, $scope, $argvRest
// and the closures $self, $localFor, $agentOnly, $managerOnly.

use App\Agent\{Selection, Triage};

$agentOnly('next');
$selfId = (int)$self()['id'];

// getAll(), not get(): GET /tasks caps a page at 100 rows
// (D6) — an agent assigned more than that would otherwise only
// ever see its first 100, cursor-stable but silently partial.
$tasks = $client->getAll('/tasks', ['assignee_id' => $selfId, 'limit' => 100]);

// Only tasks whose project this machine is allowed to touch
// (spec §7.3) — existing behaviour, kept.
$tasks = array_values(array_filter(
    $tasks,
    fn($t) => $cfg->projectPath((int)$t['project_id']) !== null
));

// GET /tasks has no column filter (TaskRepository::listAssignedAfterId)
// — it returns Done and Backlog cards too, all with
// agent_state: null, which Triage::pick would read as "new".
// Drop anything not sitting in a workable column: neither the
// done column nor the backlog (ProjectsHandler::serializeOne()
// emits is_done/is_backlog per column). Fetched once per
// distinct project id, not once per task.
//
// M1: a failed or malformed GET /projects/{id} here used to
// degrade to an empty workable-column set — fail-closed on
// *picking* is right, but the result then reads identically to
// "no work to do" (reason: idle, exit 0), so a broken project
// makes the bot go permanently and silently dormant. Fail loud
// instead, the same way the comment-fetch path already does.
$workableColumns = [];
foreach (array_unique(array_map(fn($t) => (int)$t['project_id'], $tasks)) as $pid) {
    $p = $client->get("/projects/$pid");
    if ($p['status'] !== 200) {
        fail("GET /projects/$pid returned " . $p['status']);
    }
    $columns = $p['json']['columns'] ?? null;
    if (!is_array($columns)) {
        fail("GET /projects/$pid: response is missing a 'columns' array");
    }
    $ids = [];
    foreach ($columns as $c) {
        if (empty($c['is_done']) && empty($c['is_backlog'])) { $ids[] = (int)$c['id']; }
    }
    $workableColumns[$pid] = $ids;
}
$tasks = array_values(array_filter(
    $tasks,
    fn($t) => in_array((int)$t['column_id'], $workableColumns[(int)$t['project_id']] ?? [], true)
));

$counts = [];
foreach ($tasks as $t) {
    if (in_array($t['agent_state'] ?? null, ['review', 'awaiting_approval'], true)) {
        $counts[(int)$t['id']] = $countNewComments((int)$t['id'], $selfId);
    }
}

// Telegram selection mode (owner decision 2026-10-13): a task
// nobody has started is eligible only after the owner tapped it.
// Fail-closed: an unreadable selection.json, or the marker
// otack-tick leaves after a failed approval pass, approves
// nothing — work the bot already has is unaffected.
$approvedNew = null;
if ($cfg->approval['mode'] === 'telegram') {
    $agentDir = dirname($cfg->projectsFile);
    try {
        $approvedNew = Selection::load($agentDir . '/selection.json')['approved'];
    } catch (\RuntimeException $e) {
        fwrite(STDERR, 'telegram selection unreadable, starting no new task: ' . $e->getMessage() . "\n");
        $approvedNew = [];
    }
    if ($approvedNew !== [] && file_exists($agentDir . '/approval-closed')) {
        fwrite(STDERR, "the last approval pass failed (approval-closed) — starting no new task this tick\n");
        $approvedNew = [];
    }
}

// Triage::pick()'s from_form check is a second line of defence,
// not the only one (Task 3's docblock explains why): these
// $tasks came from GET /tasks list items, which never carry
// from_form at all, so pick() has nothing to filter on here.
// Verify the actual winner against the DETAIL shape before
// acting on it, and re-triage the remaining pool if it turns
// out to be a form-created task, OR — same reasoning — if it
// turns out to already be `blocked` (a race: the list item was
// fetched before a human blocked it moments later; pick()
// already filtered on the list's own agent_state, so this is
// the DETAIL payload catching what the list snapshot couldn't).
// Bounded at 10 rounds so a pathological pool (e.g. every
// remaining task form-created) cannot loop forever.
$pool = $tasks;
for ($round = 0; $round < 10; $round++) {
    $picked = Triage::pick($pool, $counts, $approvedNew);
    if ($picked === null) {
        $waiting = $approvedNew !== null && array_filter($pool, fn($t) =>
            ($t['agent_state'] ?? null) === null && !in_array((int)$t['id'], $approvedNew, true)) !== [];
        out(['task' => null, 'reason' => $waiting ? 'awaiting_owner_selection' : 'idle']);
    }

    $winnerId = (int)$picked['task']['id'];
    $detail = $client->get("/tasks/$winnerId");
    if ($detail['status'] !== 200) {
        fail("GET /tasks/$winnerId returned " . $detail['status']);
    }

    $isFormCreated = !empty($detail['json']['from_form']);
    $isBlocked     = ($detail['json']['agent_state'] ?? null) === 'blocked';
    if ($isFormCreated || $isBlocked) {
        $pool = array_values(array_filter($pool, fn($t) => (int)$t['id'] !== $winnerId));
        continue;
    }

    // The DETAIL payload is strictly richer than the list item
    // pick() worked from (it has description, tags, links,
    // comments_count, from_form) — return it instead of the
    // list-item shape so the caller never has to make a second
    // round trip just to get what it already fetched here.
    // Same for `local`: the skill needs the checkout path
    // before it can touch the repo at all, and Config already
    // has it in hand from the project-path filter above — hand
    // it over instead of making the caller run `otack project`
    // just to ask a second time.
    $projectId = (int)$detail['json']['project_id'];
    out([
        'task'   => $detail['json'],
        'reason' => $picked['reason'],
        'local'  => $cfg->projectPath($projectId),
    ]);
}

// Every candidate in 10 straight rounds turned out to be
// form-created or newly-blocked at the DETAIL stage. That is
// NOT the same situation as an empty pool (genuinely no work):
// real work may be sitting right behind the form tasks. Use a
// distinct reason so it doesn't read to the operator as "idle".
out(['task' => null, 'reason' => 'idle_form_bound_exceeded']);
