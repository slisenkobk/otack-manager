<?php
declare(strict_types=1);

// "My tasks" scope (R20) and the done_at moment behind "closed this week" (R12).

require_once __DIR__ . '/web_app_helpers.php';

use App\Database\Migrations;
use App\Database\SchemaBootstrap;

function _td_done(array $s, int $taskId): ?string
{
    return $s['services']['tasks']->findById($taskId)['done_at'];
}

it('my tasks: no archived projects, no projects the user left; an admin needs no membership', function () {
    $s = _crm_setup();
    try {
        $x = $s['services'];
        $me = (int)$s['employee']['id'];
        $add = function (string $name, bool $member, int $assignee) use ($s, $x): int {
            [$pid, $cols] = _web_project($s, $s['manager'], $name);
            if ($member) $x['members']->add($pid, (int)$s['employee']['id'], 'member');
            $x['tasks']->create($pid, (int)$cols['todo']['id'], "in $name", (int)$s['manager']['id'], null, $assignee);
            return $pid;
        };
        $add('Live', true, $me);
        $add('Left', false, $me);
        $s['pdo']->prepare("UPDATE projects SET status = 'archived' WHERE id = ?")->execute([$add('Archive', true, $me)]);
        $add('Admin', false, (int)$s['admin']['id']);

        $titles = fn(array $rows) => array_column($rows, 'title');
        assert_eq(['in Live'], $titles($x['tasks']->listForAssignee($me)));
        assert_eq(1, $x['tasks']->countOpenForAssignee($me));
        $adminId = (int)$s['admin']['id'];
        assert_eq(['in Admin'], $titles($x['tasks']->listForAssignee($adminId, 6, true)));
        assert_eq(1, $x['tasks']->countOpenForAssignee($adminId, true));
    } finally { _de_cleanup($s); }
});

it('done_at is set on entering a done column, kept inside, cleared on leaving — repository, web, API', function () {
    $s = _crm_setup();
    try {
        [$pid, $cols] = _web_project($s, $s['admin'], 'P');
        $x = $s['services'];
        $todo = (int)$cols['todo']['id']; $done = (int)$cols['done']['id'];
        $new = fn(int $col) => $x['tasks']->create($pid, $col, 'T', (int)$s['admin']['id']);

        $t = $new($todo);
        assert_eq(null, _td_done($s, $t));
        assert_true(_td_done($s, $new($done)) !== null, 'created already done');

        $x['tasks']->move($t, $done, 0);
        $at = _td_done($s, $t);
        assert_true($at !== null, 'move in');
        $x['tasks']->move($t, $done, 1);
        $x['tasks']->update($t, ['title' => 'Edited later']);
        assert_eq($at, _td_done($s, $t), 'reorder and edit keep it');
        $x['tasks']->update($t, ['column_id' => $todo]);
        assert_eq(null, _td_done($s, $t), 'update out');

        // Web: drag on the board.
        _web_json($s, $s['admin'], 'TaskBoard', 'move', ['id' => $t], ['column_id' => $done, 'position' => 0]);
        assert_true(_td_done($s, $t) !== null, 'web move');

        // API: PATCH column_id both ways.
        $api = _de_api($s, 'TasksHandler');
        _de_with_body(['column_id' => $todo], fn() => $api->update(_de_req('PATCH', '/'), ['id' => $t]));
        assert_eq(null, _td_done($s, $t), 'API out');
        _de_with_body(['column_id' => $done], fn() => $api->update(_de_req('PATCH', '/'), ['id' => $t]));
        assert_true(_td_done($s, $t) !== null, 'API in');
    } finally { _de_cleanup($s); }
});

it('deleting a column with a transfer updates done_at of the moved tasks', function () {
    $s = _crm_setup();
    try {
        [$pid, $cols] = _web_project($s, $s['admin'], 'P');
        $x = $s['services'];
        $open = $x['tasks']->create($pid, (int)$cols['todo']['id'], 'T', (int)$s['admin']['id']);
        assert_true(_web_json($s, $s['admin'], 'Column', 'delete', ['id' => (int)$cols['todo']['id']], ['move_to' => (int)$cols['done']['id']])['ok']);
        assert_true(_td_done($s, $open) !== null, 'into done');
        $second = $x['columns']->create($pid, 'Done 2', '#fff');
        $s['pdo']->prepare('UPDATE task_columns SET is_done = 1 WHERE id = ?')->execute([$second]);
        assert_true(_web_json($s, $s['admin'], 'Column', 'delete', ['id' => (int)$cols['done']['id']], ['move_to' => (int)$cols['next']['id']])['ok']);
        assert_eq(null, _td_done($s, $open), 'out of done');
    } finally { _de_cleanup($s); }
});

it('closed this week: by done_at, weeks and days start at local midnight', function () {
    $s = _crm_setup();
    try {
        [$pid, $cols] = _web_project($s, $s['manager'], 'P');
        $x = $s['services'];
        $x['tasks']->delete((int)$s['taskId']); // created "now", past the test's week
        $at = function (string $doneAt, string $updatedAt) use ($s, $x, $pid, $cols): void {
            $id = $x['tasks']->create($pid, (int)$cols['done']['id'], 'T', (int)$s['manager']['id']);
            $s['pdo']->prepare('UPDATE tasks SET created_at = ?, done_at = ?, updated_at = ? WHERE id = ?')
                ->execute(['2026-01-01T00:00:00.000000Z', $doneAt, $updatedAt, $id]);
        };
        // Wednesday noon in Kyiv (UTC+2); Monday 00:00 there is Sunday 22:00 UTC.
        $now = new DateTimeImmutable('2026-12-16 12:00', new DateTimeZone('Europe/Kyiv'));
        $at('2026-12-13T21:59:59.000000Z', '2026-12-16T09:00:00.000000Z'); // last week, edited today
        $at('2026-12-13T22:30:00.000000Z', '2026-12-13T22:30:00.000000Z'); // Monday 00:30 local
        $at('2026-12-15T23:00:00.000000Z', '2026-12-15T23:00:00.000000Z'); // Wednesday 01:00 local
        foreach ([['manager', false], ['admin', true]] as [$who, $isAdmin]) {
            $c = $x['tasks']->dashboardCounters((int)$s[$who]['id'], $isAdmin, $now);
            assert_eq([2, 0], [$c['closed_week'], $c['opened_week']], $who);
            $t = $x['tasks']->dashboardWeekTrend((int)$s[$who]['id'], $isAdmin, $now);
            // Thu, Fri, Sat, Sun, Mon, Tue, Wed
            assert_eq([0, 0, 0, 1, 1, 0, 1], $t['closed'], $who);
        }
        assert_eq(0, $x['tasks']->dashboardCounters((int)$s['employee']['id'], false, $now)['closed_week'], 'not a member');
    } finally { _de_cleanup($s); }
});

it('the done_at migration fills closed tasks from updated_at and may run twice', function () {
    $s = _crm_setup();
    $file = APP_ROOT . '/system/Database/migrations/20261222_060_tasks_done_at.php';
    try {
        [$pid, $cols] = _web_project($s, $s['admin'], 'P');
        $x = $s['services'];
        $open = $x['tasks']->create($pid, (int)$cols['todo']['id'], 'open', (int)$s['admin']['id']);
        $closed = $x['tasks']->create($pid, (int)$cols['done']['id'], 'closed', (int)$s['admin']['id']);
        $s['pdo']->exec('ALTER TABLE tasks DROP COLUMN done_at');
        $s['pdo']->prepare('UPDATE tasks SET updated_at = ? WHERE id = ?')->execute(['2026-11-01T10:00:00.000000Z', $closed]);
        apply_migration($s['pdo'], $file);
        assert_eq([null, '2026-11-01T10:00:00.000000Z'], [_td_done($s, $open), _td_done($s, $closed)]);
        // A second run must not overwrite the real moment with a later edit.
        $s['pdo']->prepare('UPDATE tasks SET updated_at = ? WHERE id = ?')->execute(['2026-12-01T10:00:00.000000Z', $closed]);
        apply_migration($s['pdo'], $file);
        assert_eq('2026-11-01T10:00:00.000000Z', _td_done($s, $closed));
    } finally { _de_cleanup($s); }
});
