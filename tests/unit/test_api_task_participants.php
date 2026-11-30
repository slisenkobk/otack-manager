<?php
declare(strict_types=1);

// API v1: `participants` on task show/list (read) and on create/PATCH (write).
// Same rules as the web endpoint POST /api/tasks/{id}/participants, shared
// through App\Service\TaskParticipants.

use App\Http\Request;

require_once __DIR__ . '/domain_events_helpers.php';

/** _de_setup() with Bob a project member and Carol an outsider. @return array<string,mixed> */
function _atp_setup(): array
{
    $s = _de_setup();
    $s['services']['members']->add($s['pid'], $s['bobId'], 'member');
    $s['carolId'] = $s['services']['users']->create('carol@x', 'h', 'Carol');
    $s['pdo']->prepare("UPDATE users SET status = 'approved' WHERE id = ?")->execute([$s['carolId']]);
    return $s;
}

function _atp_body(array $resp): array { return (array)json_decode($resp['body'], true); }

function _atp_patch(array $s, array $body, ?int $taskId = null): array
{
    [$resp] = _de_with_body($body, fn() => _de_api($s, 'TasksHandler')
        ->update(_de_req('PATCH', '/api/v1/tasks/x'), ['id' => $taskId ?? $s['taskId']]));
    return $resp;
}

it('API task show carries participants as {user_id,name} without the assignee', function () {
    $s = _atp_setup();
    try {
        $adminId = (int)$s['admin']['id'];
        $s['services']['tasks']->update($s['taskId'], ['assignee_id' => $adminId]);
        $s['services']['task_participants']->set($s['taskId'], [$s['bobId'], $adminId]);
        $resp = _de_api($s, 'TasksHandler')->show(_de_req('GET', '/api/v1/tasks/x'), ['id' => $s['taskId']]);
        assert_eq(200, $resp['status']);
        assert_eq([['user_id' => $s['bobId'], 'name' => 'Bob']], _atp_body($resp)['participants']);
    } finally { _de_cleanup($s); }
});

it('API task without participants returns an empty array', function () {
    $s = _atp_setup();
    try {
        $resp = _de_api($s, 'TasksHandler')->show(_de_req('GET', '/api/v1/tasks/x'), ['id' => $s['taskId']]);
        assert_eq([], _atp_body($resp)['participants']);
    } finally { _de_cleanup($s); }
});

it('API lists (project and cross-project) carry participants, fetched with one participants query', function () {
    $s = _atp_setup();
    try {
        $x = $s['services'];
        $adminId = (int)$s['admin']['id'];
        $t2 = $x['tasks']->create($s['pid'], (int)$s['todo']['id'], 'Second', $adminId);
        $x['tasks']->update($s['taskId'], ['assignee_id' => $adminId]);
        $x['tasks']->update($t2, ['assignee_id' => $adminId]);
        $x['task_participants']->set($s['taskId'], [$s['bobId']]);
        $x['task_participants']->set($t2, [$s['bobId'], $adminId]);

        $calls = 0;
        // Read handlers only call listForTasks(); a per-task listForTask()
        // would make this counting stand-in throw (N+1 guard).
        $x['task_participants'] = new class($x['task_participants'], $calls) {
            public function __construct(private object $inner, public int &$n) {}
            public function listForTasks(array $taskIds): array { $this->n++; return $this->inner->listForTasks($taskIds); }
        };
        $s['services'] = $x;

        $resp = _de_api($s, 'TasksHandler')->indexForProject(_de_req('GET', '/api/v1/projects/x/tasks'), ['id' => $s['pid']]);
        assert_eq(200, $resp['status']);
        $items = array_column(_atp_body($resp)['items'], null, 'id');
        assert_eq([['user_id' => $s['bobId'], 'name' => 'Bob']], $items[$s['taskId']]['participants']);
        assert_eq([['user_id' => $s['bobId'], 'name' => 'Bob']], $items[$t2]['participants'], 'assignee excluded');
        assert_eq(1, $calls, 'one listForTasks call for the page, no per-task queries');

        $calls = 0;
        $resp = _de_api($s, 'TasksHandler')->index(_de_req('GET', '/api/v1/tasks'));
        assert_eq(200, $resp['status']);
        $items = array_column(_atp_body($resp)['items'], null, 'id');
        assert_eq(2, count($items));
        assert_eq('Bob', $items[$t2]['participants'][0]['name']);
        assert_eq(1, $calls);
    } finally { _de_cleanup($s); }
});

it('API PATCH participants replaces the set and fires task.participants_changed once with names', function () {
    $s = _atp_setup();
    try {
        $adminId = (int)$s['admin']['id'];
        $resp = _atp_patch($s, ['participants' => [$s['bobId'], (string)$s['bobId']]]);
        assert_eq(200, $resp['status']);
        assert_eq([['user_id' => $s['bobId'], 'name' => 'Bob']], _atp_body($resp)['participants']);
        $fired = _de_fired($s, 'task.participants_changed');
        assert_eq(1, count($fired));
        assert_eq([$s['bobId']], $fired[0]['added']);
        assert_eq(['Bob'], $fired[0]['added_names']);

        _atp_patch($s, ['participants' => [$s['bobId']]]);
        assert_eq(1, count(_de_fired($s, 'task.participants_changed')), 'unchanged set stays silent');

        $resp = _atp_patch($s, ['participants' => []]);
        assert_eq([], _atp_body($resp)['participants']);
        $fired = _de_fired($s, 'task.participants_changed');
        assert_eq(2, count($fired));
        assert_eq(['Bob'], $fired[1]['removed_names']);
        assert_true($adminId > 0);
    } finally { _de_cleanup($s); }
});

it('API PATCH participants: non-member and malformed values give 422 without writing', function () {
    $s = _atp_setup();
    try {
        $resp = _atp_patch($s, ['title' => 'Renamed', 'participants' => [$s['bobId'], $s['carolId']]]);
        assert_eq(422, $resp['status']);
        $b = _atp_body($resp);
        assert_eq('validation_failed', $b['error']);
        assert_eq([$s['carolId']], $b['fields']['invalid_user_ids']);
        assert_eq('Ship it', $s['services']['tasks']->findById($s['taskId'])['title'], 'nothing written on 422');
        assert_eq([], $s['services']['task_participants']->userIds($s['taskId']));

        foreach ([['participants' => 'bob'], ['participants' => null], ['participants' => [0]],
                  ['participants' => ['x']], ['participants' => ['a' => 1]]] as $body) {
            assert_eq(422, _atp_patch($s, $body)['status'], json_encode($body));
        }
        assert_eq(0, count(_de_fired($s, 'task.participants_changed')));
    } finally { _de_cleanup($s); }
});

it('API PATCH participants silently drops the (new) assignee', function () {
    $s = _atp_setup();
    try {
        $adminId = (int)$s['admin']['id'];
        $resp = _atp_patch($s, ['assignee_id' => $s['bobId'], 'participants' => [$s['bobId'], $adminId]]);
        assert_eq(200, $resp['status']);
        $b = _atp_body($resp);
        assert_eq($s['bobId'], $b['assignee_id']);
        assert_eq([['user_id' => $adminId, 'name' => 'Owner']], $b['participants']);
        assert_eq([$adminId], $s['services']['task_participants']->userIds($s['taskId']));
    } finally { _de_cleanup($s); }
});

it('API PATCH assignee_id to a participant removes them from participants', function () {
    $s = _atp_setup();
    try {
        $s['services']['task_participants']->set($s['taskId'], [$s['bobId'], (int)$s['admin']['id']]);
        $resp = _atp_patch($s, ['assignee_id' => $s['bobId']]);
        assert_eq(200, $resp['status']);
        assert_eq([(int)$s['admin']['id']], $s['services']['task_participants']->userIds($s['taskId']));
        assert_eq(1, count(_de_fired($s, 'task.assignee_changed')));
    } finally { _de_cleanup($s); }
});

it('API POST create accepts participants and 422s on a non-member before creating anything', function () {
    $s = _atp_setup();
    try {
        $mk = fn(array $body) => _de_with_body($body, fn() => _de_api($s, 'TasksHandler')
            ->createInProject(_de_req('POST', '/api/v1/projects/x/tasks'), ['id' => $s['pid']]))[0];
        $count = fn() => (int)$s['pdo']->query('SELECT COUNT(*) FROM tasks')->fetchColumn();
        $before = $count();

        $resp = $mk(['title' => 'Bad', 'participants' => [$s['carolId']]]);
        assert_eq(422, $resp['status']);
        assert_eq($before, $count(), 'no task created on 422');

        $resp = $mk(['title' => 'Good', 'assignee_id' => $s['bobId'], 'participants' => [$s['bobId'], (int)$s['admin']['id']]]);
        assert_eq(201, $resp['status']);
        $b = _atp_body($resp);
        assert_eq([['user_id' => (int)$s['admin']['id'], 'name' => 'Owner']], $b['participants']);
        assert_eq(1, count(_de_fired($s, 'task.participants_changed')));
    } finally { _de_cleanup($s); }
});
