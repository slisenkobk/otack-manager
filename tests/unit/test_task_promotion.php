<?php
declare(strict_types=1);

// #95 "Create a project from a task": what is copied, what happens to the
// task, one project per task, rollback, and the files both sides share.

require_once __DIR__ . '/crm_helpers.php';

use App\Service\{AttachmentRemover, TaskPromotion};

/** @return array<string,mixed> attachment row */
function _promo_file(array $s, string $type, int $id, string $file, ?int $by = null): array
{
    $repo = $s['services']['attachments'];
    return $repo->findById($repo->create([
        'entity_type' => $type, 'entity_id' => $id, 'filename' => $file, 'original_name' => basename($file),
        'mime' => 'text/plain', 'size' => 3, 'is_image' => false, 'uploaded_by' => $by ?? (int)$s['admin']['id'],
    ]));
}

/** _crm_setup() + the task filled with everything that has to survive the copy. */
function _promo_setup(): array
{
    $s = _crm_setup();
    $x = $s['services'];
    [$task, $emp, $mgr] = [$s['taskId'], (int)$s['employee']['id'], (int)$s['manager']['id']];
    foreach ([$emp, $mgr, $s['bobId']] as $u) $x['members']->add($s['pid'], $u);
    $x['tasks']->update($task, ['assignee_id' => $emp, 'description' => '<p>Plan</p>']);
    $s['pdo']->prepare('INSERT INTO task_participants (task_id, user_id, created_at) VALUES (?, ?, ?)')
        ->execute([$task, $mgr, iso_now_utc()]);

    $s['c1'] = $x['comments']->create('task', $task, $emp, 'First');
    $s['c2'] = $x['comments']->create('task', $task, $mgr, 'Reply', $s['c1']);
    $s['c3'] = $x['comments']->create('task', $task, $emp, 'Second');
    foreach ([$s['c1'] => '2026-01-01', $s['c2'] => '2026-01-02', $s['c3'] => '2026-01-03'] as $id => $day)
        $s['pdo']->prepare('UPDATE comments SET created_at = ? WHERE id = ?')->execute([$day . 'T10:00:00.000000Z', $id]);
    _promo_file($s, 'task', $task, 'uploads/spec.txt', $emp);
    _promo_file($s, 'comment', $s['c2'], 'uploads/reply.txt', $mgr);
    $x['tags']->attachToTask($task, $x['tags']->create('task', 'urgent', '#112233'));
    $s['recorded']->exchangeArray([]);
    $s['pdo']->exec('DELETE FROM activity_log');
    return $s;
}

function _promo_count(array $s, string $table): int
{
    return (int)$s['pdo']->query("SELECT COUNT(*) FROM $table")->fetchColumn();
}

function _promo_done_column(array $s): int
{
    foreach ($s['services']['columns']->listForProject($s['pid']) as $c) if ((int)$c['is_done'] === 1) return (int)$c['id'];
    throw new RuntimeException('no done column');
}

it('promote: comments with authors, dates, replies and files, task files, tags, people; the task goes to Done', function () {
    $s = _promo_setup(); $x = $s['services'];
    try {
        $res = $x['task_promotion']->promote($s['admin'], $s['taskId']);
        $pid = $res['project_id'];
        assert_eq(['project_id' => $pid, 'url' => "/projects/$pid?tab=overview", 'created' => true, 'source_task_state' => 'done'], $res);
        $p = $x['projects']->findById($pid);
        assert_eq(['Ship it', '<p>Plan</p>', $s['taskId']], [$p['name'], $p['description'], (int)$p['source_task_id']]);

        $rows = $x['comments']->listFor('project', $pid);
        usort($rows, fn($a, $b) => $a['id'] <=> $b['id']);
        assert_eq([
            ['First',  (int)$s['employee']['id'], '2026-01-01T10:00:00.000000Z', null],
            ['Reply',  (int)$s['manager']['id'],  '2026-01-02T10:00:00.000000Z', (int)$rows[0]['id']],
            ['Second', (int)$s['employee']['id'], '2026-01-03T10:00:00.000000Z', null],
        ], array_map(fn($c) => [$c['body'], (int)$c['user_id'], $c['created_at'], $c['parent_id'] === null ? null : (int)$c['parent_id']], $rows));
        assert_true(!in_array((int)$rows[1]['parent_id'], [$s['c1'], $s['c2'], $s['c3']], true), 'reply points at the copy');

        $files = $x['attachments']->listFor('comment', (int)$rows[1]['id']);
        assert_eq([['uploads/reply.txt', (int)$s['manager']['id']]], array_map(fn($a) => [$a['filename'], (int)$a['uploaded_by']], $files));
        assert_eq(['uploads/spec.txt'], array_column($x['attachments']->listFor('project', $pid), 'filename'));
        assert_eq(['urgent'], array_column($x['tags']->listForProject($pid), 'name'));

        $roles = array_column($x['members']->list($pid), 'role', 'id');
        ksort($roles);
        assert_eq([(int)$s['admin']['id'] => 'owner', (int)$s['manager']['id'] => 'member', (int)$s['employee']['id'] => 'member'], $roles,
            'owner + assignee + participant; bob is only a member of the source project');
        assert_eq(4, count($x['columns']->listForProject($pid)), 'default columns');

        $task = $x['tasks']->findById($s['taskId']);
        assert_eq([$s['pid'], _promo_done_column($s)], [(int)$task['project_id'], (int)$task['column_id']], 'task stays, in Done');
        assert_eq(3, count($x['comments']->listFor('task', $s['taskId'])), 'the source keeps its thread');
    } finally { _de_cleanup($s); }
});

it('promote: events once per action, none per copied comment', function () {
    $s = _promo_setup();
    try {
        $s['services']['task_promotion']->promote($s['admin'], $s['taskId']);
        $events = array_count_values(array_map(fn($r) => $r[0], $s['recorded']->getArrayCopy()));
        ksort($events);
        assert_eq(['project.created' => 1, 'task.status_changed' => 1], $events);
        assert_eq(2, _promo_count($s, 'activity_log'));
    } finally { _de_cleanup($s); }
});

it('promote: a repeated call returns the same project and changes nothing', function () {
    $s = _promo_setup(); $x = $s['services'];
    try {
        $first = $x['task_promotion']->promote($s['admin'], $s['taskId']);
        $x['tasks']->move($s['taskId'], (int)$s['todo']['id'], 1.0); // reopened since
        $before = array_map(fn($t) => _promo_count($s, $t), ['projects', 'comments', 'attachments', 'activity_log']);
        $again = $x['task_promotion']->promote($s['admin'], $s['taskId']);
        assert_eq([$first['project_id'], false, 'unchanged'], [$again['project_id'], $again['created'], $again['source_task_state']]);
        assert_eq($before, array_map(fn($t) => _promo_count($s, $t), ['projects', 'comments', 'attachments', 'activity_log']));
        assert_eq((int)$s['todo']['id'], (int)$x['tasks']->findById($s['taskId'])['column_id'], 'a reopened task is not closed again');
        assert_true(!$s['pdo']->inTransaction());

        // Whatever the code does, the database refuses a second project.
        $other = $x['projects']->create('Other', null, (int)$s['admin']['id']);
        $threw = false;
        try { $x['projects']->setSourceTask($other, $s['taskId']); } catch (PDOException) { $threw = true; }
        assert_true($threw, 'UNIQUE(source_task_id)');
    } finally { _de_cleanup($s); }
});

it('promote: without a done column the task stays where it was and the answer says so', function () {
    $s = _promo_setup(); $x = $s['services'];
    try {
        $s['pdo']->exec('UPDATE task_columns SET is_done = 0');
        $res = $x['task_promotion']->promote($s['admin'], $s['taskId']);
        assert_eq([true, 'no_done_column'], [$res['created'], $res['source_task_state']]);
        assert_eq((int)$s['todo']['id'], (int)$x['tasks']->findById($s['taskId'])['column_id']);
        assert_eq(0, count(_de_fired($s, 'task.status_changed')));
    } finally { _de_cleanup($s); }
});

it('promote: a failure in the middle leaves nothing behind', function () {
    $s = _promo_setup(); $x = $s['services'];
    try {
        $tables = ['projects', 'project_members', 'task_columns', 'comments', 'attachments', 'tags', 'activity_log'];
        $before = array_map(fn($t) => _promo_count($s, $t), $tables);
        // Fails on the comment file: the project, comments and task files are written by then.
        $s['pdo']->exec("CREATE TRIGGER boom BEFORE INSERT ON attachments WHEN NEW.entity_type = 'comment'
                         BEGIN SELECT RAISE(ABORT, 'boom'); END");
        $threw = false;
        try { $x['task_promotion']->promote($s['admin'], $s['taskId']); } catch (PDOException) { $threw = true; }
        assert_true($threw);
        assert_eq($before, array_map(fn($t) => _promo_count($s, $t), $tables));
        assert_eq((int)$s['todo']['id'], (int)$x['tasks']->findById($s['taskId'])['column_id']);
        assert_eq([], $s['recorded']->getArrayCopy(), 'no events for a project that does not exist');
        assert_true(!$s['pdo']->inTransaction());
        $s['pdo']->exec('DROP TRIGGER boom');
        assert_true($x['task_promotion']->promote($s['admin'], $s['taskId'])['created'], 'the next attempt works');
    } finally { _de_cleanup($s); }
});

it('promote: an assignee who left the source project does not get in through the copy', function () {
    $s = _promo_setup(); $x = $s['services'];
    try {
        $s['pdo']->prepare('DELETE FROM project_members WHERE user_id = ?')->execute([(int)$s['employee']['id']]);
        $pid = $x['task_promotion']->promote($s['admin'], $s['taskId'])['project_id'];
        assert_true(!$x['members']->isMember($pid, (int)$s['employee']['id']));
    } finally { _de_cleanup($s); }
});

it('promote: missing task and empty title are errors, not exceptions; an overlong old title is cut', function () {
    $s = _promo_setup(); $x = $s['services'];
    try {
        assert_eq(['error' => TaskPromotion::ERR_NOT_FOUND], $x['task_promotion']->promote($s['admin'], 999999));
        $s['pdo']->prepare("UPDATE tasks SET title = '  ' WHERE id = ?")->execute([$s['taskId']]);
        assert_eq(['error' => TaskPromotion::ERR_NO_TITLE], $x['task_promotion']->promote($s['admin'], $s['taskId']));
        $s['pdo']->prepare('UPDATE tasks SET title = ? WHERE id = ?')->execute([str_repeat('я', 300), $s['taskId']]);
        $pid = $x['task_promotion']->promote($s['admin'], $s['taskId'])['project_id'];
        assert_eq(255, mb_strlen($x['projects']->findById($pid)['name']));
    } finally { _de_cleanup($s); }
});

it('promote: web and API go through the same service and answer alike', function () {
    $s = _promo_setup();
    try {
        $id = $s['taskId'];
        [, $out] = _de_with_body([], fn() => _de_web_task_link($s)->promoteToProject(_de_req('POST', "/api/tasks/$id/promote-to-project"), ['id' => $id]));
        $web = json_decode($out, true);
        assert_eq([true, null, true, 'done'], [$web['ok'], $web['notice'], $web['created'], $web['source_task_state']]);

        $r = _de_api($s, 'TasksHandler')->promoteToProject(_de_req('POST', "/api/v1/tasks/$id/promote-to-project"), ['id' => $id]);
        assert_eq([200, ['project_id' => $web['project_id'], 'url' => $web['url'], 'created' => false, 'source_task_state' => 'unchanged']],
            [$r['status'], json_decode($r['body'], true)]);

        $task = json_decode(_de_api($s, 'TasksHandler')->show(_de_req('GET', "/api/v1/tasks/$id"), ['id' => $id])['body'], true);
        $proj = json_decode(_de_api($s, 'ProjectsHandler')->show(_de_req('GET', '/api/v1/projects/x'), ['id' => $web['project_id']])['body'], true);
        assert_eq([$web['project_id'], $id], [$task['promoted_project_id'], $proj['source_task_id']]);
    } finally { _de_cleanup($s); }
});

it('promote: an employee is refused in the web and in the API', function () {
    $s = _promo_setup();
    try {
        $s['admin'] = $s['employee'];
        $id = $s['taskId'];
        $r = _de_api($s, 'TasksHandler')->promoteToProject(_de_req('POST', '/x'), ['id' => $id]);
        assert_eq(403, $r['status']);
        [, $out] = _de_with_body([], fn() => _de_web_task_link($s)->promoteToProject(_de_req('POST', '/x'), ['id' => $id]));
        assert_true(isset(json_decode($out, true)['error']), $out);
        assert_eq(1, _promo_count($s, 'projects'));
    } finally { _de_cleanup($s); }
});

it('promote: deleting the task (or its column) unlinks the project instead of leaving a dead link', function () {
    $s = _promo_setup(); $x = $s['services'];
    try {
        $pid = $x['task_promotion']->promote($s['admin'], $s['taskId'])['project_id'];
        $t2  = $x['tasks']->create($s['pid'], (int)$s['next']['id'], 'Two', (int)$s['admin']['id']);
        $p2  = $x['projects']->create('Two', null, (int)$s['admin']['id']);
        $x['projects']->setSourceTask($p2, $t2);
        $x['entity_lifecycle']->deleteTask($s['taskId']);
        $x['entity_lifecycle']->deleteColumn($s['next'], null, true);
        assert_eq([null, null], [$x['projects']->findById($pid)['source_task_id'], $x['projects']->findById($p2)['source_task_id']]);
    } finally { _de_cleanup($s); }
});

it('attachments: the shared file leaves the disk only with its last row', function () {
    $s = _promo_setup(); $x = $s['services'];
    $dir = sys_get_temp_dir() . '/otack-tp-' . uniqid();
    mkdir($dir . '/uploads', 0777, true);
    file_put_contents($dir . '/uploads/spec.txt', 'abc');
    try {
        $pid = $x['task_promotion']->promote($s['admin'], $s['taskId'])['project_id'];
        $remover = new AttachmentRemover($x['attachments'], $dir);
        $remover->remove($x['attachments']->listFor('task', $s['taskId'])[0]);
        assert_true(is_file($dir . '/uploads/spec.txt'), 'the project still uses it');
        assert_eq(1, count($x['attachments']->listFor('project', $pid)));
        $remover->remove($x['attachments']->listFor('project', $pid)[0]);
        assert_true(!is_file($dir . '/uploads/spec.txt'));
    } finally {
        @unlink($dir . '/uploads/spec.txt'); rmdir($dir . '/uploads'); rmdir($dir);
        _de_cleanup($s);
    }
});

it('promote: a file deleted after it was listed is not copied', function () {
    $s = _promo_setup(); $x = $s['services'];
    try {
        $listed = $x['attachments']->listFor('task', $s['taskId']);
        $x['attachments']->delete((int)$listed[0]['id']);
        assert_eq(0, $x['attachments']->copyRows($listed, 'project', $s['pid']));
        assert_eq([], $x['attachments']->listFor('project', $s['pid']));
    } finally { _de_cleanup($s); }
});

it('task page: the promoted project is named only to those who can open it', function () {
    require_once __DIR__ . '/web_app_helpers.php';
    $s = _promo_setup(); $x = $s['services'];
    try {
        $pid = $x['task_promotion']->promote($s['admin'], $s['taskId'])['project_id'];
        $x['projects']->update($pid, ['name' => 'Secret merger']);
        $page = fn(array $user) => _web_call($s, $user, 'Task', 'show', ['id' => $s['taskId']]);
        assert_true(str_contains($page($s['employee']), 'Secret merger'), 'a member of the new project');
        $bob = $page($x['users']->findById($s['bobId']));
        assert_true(!str_contains($bob, 'Secret merger') && !str_contains($bob, "/projects/$pid"), 'name leaked');
        assert_true(str_contains($bob, 'data-promoted-project') && str_contains($bob, e(t('tasks.promoted.no_access'))), 'neutral text');
    } finally { _de_cleanup($s); }
});

it('linkable search: a number finds the task by id, other text by title', function () {
    $s = _de_setup(); $x = $s['services'];
    try {
        $b = $x['tasks']->create($s['pid'], (int)$s['todo']['id'], 'Второе дело', (int)$s['admin']['id']);
        $find = function (string $q) use ($s): array {
            $req = new \App\Http\Request('GET', '/x', ['q' => $q], [], [], [], []);
            [, $out] = _de_with_body([], fn() => _de_web_task_link($s)->searchLinkable($req, ['id' => $s['taskId']]));
            return array_column(json_decode($out, true)['tasks'], 'id');
        };
        assert_eq([[$b], [], [$b]], [array_map('intval', $find((string)$b)), $find('99999'), array_map('intval', $find('дело'))]);
    } finally { _de_cleanup($s); }
});
