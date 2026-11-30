<?php
declare(strict_types=1);

// Task participants (U3b): table + repository, POST /api/tasks/{id}/participants,
// cascade on task/project/user delete, "my tasks" on the dashboard and the
// kanban card data the "Mine" filter reads.

require_once __DIR__ . '/domain_events_helpers.php';

use App\Controller\TaskParticipantController;

/** Fresh _de_setup() with Bob as a plain member of the board project. */
function _tp_setup(): array
{
    $s = _de_setup();
    $s['services']['members']->add($s['pid'], $s['bobId'], 'member');
    return $s;
}

function _tp_post(array $s, int $taskId, array $body): array
{
    $x = $s['services'];
    $c = new TaskParticipantController(_de_view(), $s['admin'],
        $x['tasks'], $x['members'], $x['task_participants'], $s['de']);
    [, $out] = _de_with_body($body, fn() => $c->set(_de_req('POST', '/api/tasks/x/participants'), ['id' => $taskId]));
    return (array)json_decode($out, true);
}

it('participants: set/list/isParticipant round-trip and set() returns the diff', function () {
    $s = _tp_setup();
    try {
        $r = $s['services']['task_participants'];
        $adminId = (int)$s['admin']['id'];
        assert_eq([], $r->listForTask($s['taskId']));
        assert_eq(['added' => [$adminId, $s['bobId']], 'removed' => []], $r->set($s['taskId'], [$s['bobId'], $adminId, $s['bobId'], 0]));
        $list = $r->listForTask($s['taskId']);
        assert_eq(['Bob', 'Owner'], array_column($list, 'name'), 'ordered by name');
        assert_eq([$s['bobId'], $adminId], array_column($list, 'user_id'));
        assert_true(array_key_exists('avatar', $list[0]), 'avatar field for the UI');
        assert_true($r->isParticipant($s['taskId'], $s['bobId']));

        $before = $s['pdo']->query("SELECT created_at FROM task_participants WHERE user_id = {$s['bobId']}")->fetchColumn();
        assert_eq(['added' => [], 'removed' => [$adminId]], $r->set($s['taskId'], [$s['bobId']]));
        $after = $s['pdo']->query("SELECT created_at FROM task_participants WHERE user_id = {$s['bobId']}")->fetchColumn();
        assert_eq($before, $after, 'kept participant keeps created_at');
        assert_true(!$r->isParticipant($s['taskId'], $adminId));
        assert_eq(['added' => [], 'removed' => [$s['bobId']]], $r->set($s['taskId'], []));
        assert_eq([], $r->userIds($s['taskId']));
    } finally { _de_cleanup($s); }
});

it('participants: listForTasks maps a whole board in one call, composite PK rejects duplicates', function () {
    $s = _tp_setup();
    try {
        $x = $s['services'];
        $r = $x['task_participants'];
        $t2 = $x['tasks']->create($s['pid'], (int)$s['todo']['id'], 'Second', (int)$s['admin']['id']);
        $t3 = $x['tasks']->create($s['pid'], (int)$s['todo']['id'], 'Third', (int)$s['admin']['id']);
        $r->set($s['taskId'], [$s['bobId']]);
        $r->set($t2, [$s['bobId'], (int)$s['admin']['id']]);
        $map = $r->listForTasks([$s['taskId'], $t2, $t3]);
        assert_eq([$s['taskId'], $t2], array_keys($map), 'tasks without participants are absent');
        assert_eq(2, count($map[$t2]));
        assert_eq([], $r->listForTasks([]));
        $threw = false;
        try {
            $s['pdo']->prepare('INSERT INTO task_participants (task_id, user_id, created_at) VALUES (?, ?, ?)')
                ->execute([$s['taskId'], $s['bobId'], 'x']);
        } catch (\PDOException) { $threw = true; }
        assert_true($threw, 'duplicate (task_id, user_id) must be rejected');
    } finally { _de_cleanup($s); }
});

it('participants: rows go away with the task (web delete), the project and the user', function () {
    $s = _tp_setup();
    try {
        $x = $s['services'];
        $r = $x['task_participants'];
        $count = fn() => (int)$s['pdo']->query('SELECT COUNT(*) FROM task_participants')->fetchColumn();
        $r->set($s['taskId'], [$s['bobId']]);
        [, $out] = _de_with_body([], fn() => _de_web_task($s)->delete(_de_req('POST', '/tasks/x/delete'), ['id' => $s['taskId']]));
        assert_true(!empty(json_decode($out, true)['ok']), "web delete ok: $out");
        assert_eq(0, $count(), 'task delete cascades');

        $t2 = $x['tasks']->create($s['pid'], (int)$s['todo']['id'], 'Second', (int)$s['admin']['id']);
        $r->set($t2, [$s['bobId']]);
        $x['entity_lifecycle']->deleteProject($s['pid']);
        assert_eq(0, $count(), 'project delete cascades');

        $pid = $x['projects']->create('Again', null, (int)$s['admin']['id']);
        $x['columns']->seedDefaults($pid);
        $t3 = $x['tasks']->create($pid, (int)$x['columns']->listForProject($pid)[1]['id'], 'Third', (int)$s['admin']['id']);
        $r->set($t3, [$s['bobId']]);
        $x['users']->delete($s['bobId']);
        assert_eq(0, $count(), 'user delete cascades');
    } finally { _de_cleanup($s); }
});

it('POST participants: replaces the set, drops the assignee, fires one event + activity row', function () {
    $s = _tp_setup();
    try {
        $x = $s['services'];
        $adminId = (int)$s['admin']['id'];
        $x['tasks']->update($s['taskId'], ['assignee_id' => $adminId]);
        $out = _tp_post($s, $s['taskId'], ['user_ids' => [$s['bobId'], (string)$adminId]]);
        assert_true(!empty($out['ok']), 'ok: ' . json_encode($out));
        assert_eq([$s['bobId']], array_column($out['participants'], 'user_id'), 'assignee dropped silently');
        assert_eq($adminId, $out['assignee_id']);
        $fired = _de_fired($s, 'task.participants_changed');
        assert_eq(1, count($fired));
        assert_eq(['Bob'], $fired[0]['participant_names']);
        assert_eq([$s['bobId']], $fired[0]['added']);
        $act = _de_activity($s, 'task.participants_changed');
        assert_eq(1, count($act));
        assert_eq($s['taskId'], (int)$act[0]['task_id']);
        assert_eq($s['pid'], (int)$act[0]['project_id']);

        _tp_post($s, $s['taskId'], ['user_ids' => [$s['bobId']]]);
        assert_eq(1, count(_de_fired($s, 'task.participants_changed')), 'unchanged set is silent');

        $out = _tp_post($s, $s['taskId'], ['user_ids' => []]);
        assert_eq([], $out['participants']);
        assert_eq(2, count(_de_fired($s, 'task.participants_changed')));
    } finally { _de_cleanup($s); }
});

it('POST participants: 422 for non-members and malformed bodies, 404 for a missing task', function () {
    $s = _tp_setup();
    try {
        $x = $s['services'];
        $carolId = $x['users']->create('carol@x', 'h', 'Carol');
        $out = _tp_post($s, $s['taskId'], ['user_ids' => [$s['bobId'], $carolId]]);
        assert_eq('Participants must be members of the project', $out['error'] ?? null);
        assert_eq([$carolId], $out['invalid_user_ids']);
        assert_eq([], $x['task_participants']->userIds($s['taskId']), 'nothing written on 422');
        foreach ([[], ['user_ids' => 'x'], ['user_ids' => ['a']], ['user_ids' => [0]], ['user_ids' => ['k' => 1]]] as $bad) {
            $out = _tp_post($s, $s['taskId'], $bad);
            assert_eq('user_ids must be an array of user ids', $out['error'] ?? null, json_encode($bad));
        }
        assert_eq('Not found', _tp_post($s, 999999, ['user_ids' => []])['error'] ?? null);
        assert_eq(0, count(_de_fired($s, 'task.participants_changed')));
    } finally { _de_cleanup($s); }
});

it('dashboard "my tasks" counts and lists tasks I participate in, once', function () {
    $s = _tp_setup();
    try {
        $x = $s['services'];
        $bob = $s['bobId'];
        assert_eq(0, $x['tasks']->countOpenForAssignee($bob));
        $mine = $x['tasks']->create($s['pid'], (int)$s['todo']['id'], 'Assigned', (int)$s['admin']['id']);
        $x['tasks']->update($mine, ['assignee_id' => $bob]);
        $x['task_participants']->set($s['taskId'], [$bob]);
        $x['task_participants']->set($mine, [$bob]); // both roles → still one row
        assert_eq(2, $x['tasks']->countOpenForAssignee($bob));
        $ids = array_map('intval', array_column($x['tasks']->listForAssignee($bob, 6), 'id'));
        sort($ids);
        assert_eq([$s['taskId'], $mine], $ids);
        assert_eq(0, $x['tasks']->countOpenForAssignee((int)$s['admin']['id']));
    } finally { _de_cleanup($s); }
});

it('kanban cards carry data-participant-ids for the "Mine" filter (lazy column load)', function () {
    $s = _tp_setup();
    try {
        $s['services']['task_participants']->set($s['taskId'], [$s['bobId']]);
        [, $out] = _de_with_body([], fn() =>
            _de_web_board($s)->listForColumn(_de_req('GET', '/api/x'), ['id' => $s['pid'], 'cid' => (int)$s['todo']['id']]));
        $html = (string)(json_decode($out, true)['html'] ?? '');
        assert_true(str_contains($html, 'data-participant-ids="' . $s['bobId'] . '"'), 'participant ids on card');
    } finally { _de_cleanup($s); }
});
