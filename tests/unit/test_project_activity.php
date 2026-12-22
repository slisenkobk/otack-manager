<?php
declare(strict_types=1);

// projects.last_activity_at (writers, backfill, re-run of the migrations) and
// the input limits of projects and tasks shared by the web and the API.

require_once __DIR__ . '/crm_helpers.php';

const PX_MIGRATIONS = APP_ROOT . '/system/Database/migrations';
const PX_OLD = '2020-01-01T00:00:00.000000Z';

it('last activity: moved by project, task, comment, file and column writes, not by pinning', function () {
    $s = _de_setup(); $x = $s['services'];
    try {
        [$pid, $task, $uid] = [$s['pid'], $s['taskId'], (int)$s['admin']['id']];
        $moves = function (callable $write) use ($s, $x, $pid): array {
            $s['pdo']->prepare('UPDATE projects SET last_activity_at = ? WHERE id = ?')->execute([PX_OLD, $pid]);
            $res = $write();
            return [$x['projects']->findById($pid)['last_activity_at'] > PX_OLD, $res];
        };
        $file = fn(string $type, int $id) => ['entity_type' => $type, 'entity_id' => $id, 'filename' => 'uploads/f', 'original_name' => 'f',
            'mime' => 'text/plain', 'size' => 1, 'is_image' => false, 'uploaded_by' => $uid];
        $check = function (string $what, callable $write) use ($moves) {
            [$moved, $res] = $moves($write);
            assert_true($moved, $what);
            return $res;
        };
        $check('project update', fn() => $x['projects']->update($pid, ['name' => 'New']));
        $t2 = $check('task create', fn() => $x['tasks']->create($pid, (int)$s['todo']['id'], 'T2', $uid));
        assert_eq('T2', $x['tasks']->findById($t2)['title'], 'the id survives the touch');
        $check('task update', fn() => $x['tasks']->update($t2, ['title' => 'T2b']));
        $check('task move', fn() => $x['tasks']->move($t2, (int)$s['next']['id'], 5.0));
        $check('task delete', fn() => $x['tasks']->delete($t2));
        $c1 = $check('task comment', fn() => $x['comments']->create('task', $task, $uid, 'x'));
        $check('project comment', fn() => $x['comments']->create('project', $pid, $uid, 'x'));
        $f = $check('comment file', fn() => $x['attachments']->create($file('comment', $c1)));
        $check('file delete', fn() => $x['attachments']->delete($f));
        $check('task file', fn() => $x['attachments']->create($file('task', $task)));
        $check('comment delete', fn() => $x['comments']->delete($c1));
        $check('column delete', fn() => $x['columns']->delete((int)$s['todo']['id'], (int)$s['next']['id']));
        assert_eq(false, $moves(fn() => $x['projects']->setPinned($pid, true))[0], 'pinning is not activity');
        // An entity outside projects must not break the write.
        $x['attachments']->create($file('page', 1));
        $s['pdo']->prepare('UPDATE projects SET last_activity_at = ?')->execute([PX_OLD]);
    } finally { _de_cleanup($s); }
});

it('last activity: the project list is ordered by it, pinned first', function () {
    $s = _de_setup(); $p = $s['services']['projects']; $uid = (int)$s['admin']['id'];
    try {
        $b = $p->create('B', null, $uid); $c = $p->create('C', null, $uid);
        $s['services']['tasks']->update($s['taskId'], ['title' => 'Touched']);
        $list = new \App\Repository\ProjectListQuery($s['pdo']);
        $ids = fn() => array_column($list->page($s['admin'], [])['rows'], 'id');
        assert_eq([$s['pid'], $c, $b], $ids());
        $p->setPinned($b, true);
        assert_eq([$b, $s['pid'], $c], $ids());
        assert_eq($ids(), array_map(fn($r) => (int)$r['id'], $p->recentForUser($uid, true, 3)));
    } finally { _de_cleanup($s); }
});

it('migrations 020/030: backfill takes the newest date of any source and are safe to run again', function () {
    $s = _de_setup(); $x = $s['services']; $pdo = $s['pdo'];
    try {
        [$pid, $task, $uid] = [$s['pid'], $s['taskId'], (int)$s['admin']['id']];
        $quiet = $x['projects']->create('Quiet', null, $uid);
        $done  = $x['projects']->create('Done', null, $uid);
        $c = $x['comments']->create('task', $task, $uid, 'x');
        $f = $x['attachments']->create(['entity_type' => 'comment', 'entity_id' => $c, 'filename' => 'f', 'original_name' => 'f',
            'mime' => 'x', 'size' => 1, 'is_image' => false, 'uploaded_by' => $uid]);
        $pdo->exec("UPDATE projects SET updated_at = '2026-01-01 10:00:00', last_activity_at = NULL, status_changed_at = NULL");
        $pdo->exec("UPDATE tasks SET updated_at = '2026-02-01T10:00:00.000000Z'");
        $pdo->exec("UPDATE comments SET created_at = '2026-03-01T10:00:00.000000Z' WHERE id = $c");
        $pdo->exec("UPDATE attachments SET created_at = '2026-04-01T10:00:00+02:00' WHERE id = $f");
        $pdo->exec("UPDATE projects SET last_activity_at = '" . PX_OLD . "' WHERE id = $done");
        $pdo->exec("UPDATE projects SET status = 'on_hold' WHERE id = $quiet");

        $read = fn() => $pdo->query('SELECT id, last_activity_at, status_changed_at FROM projects ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        foreach ([1, 2] as $run) {
            apply_migration($pdo, PX_MIGRATIONS . '/20261222_020_projects_activity_status.php');
            apply_migration($pdo, PX_MIGRATIONS . '/20261222_030_projects_source_task.php');
            $rows = array_column($read(), null, 'id');
            assert_eq(['2026-04-01T08:00:00.000000Z', '2026-01-01T10:00:00.000000Z', PX_OLD],
                [$rows[$pid]['last_activity_at'], $rows[$quiet]['last_activity_at'], $rows[$done]['last_activity_at']], "run $run");
            $first ??= $rows;
            assert_eq($first, $rows, 'the second run changes nothing');
        }
        assert_true($rows[$quiet]['status_changed_at'] !== null && $rows[$pid]['status_changed_at'] === null, 'only on_hold rows get a start date');
    } finally { _de_cleanup($s); }
});

it('migrations 020/030: MySQL SQL has no SQLite-only parts', function () {
    $src = file_get_contents(PX_MIGRATIONS . '/20261222_020_projects_activity_status.php') . file_get_contents(PX_MIGRATIONS . '/20261222_030_projects_source_task.php');
    $code = implode('', array_map(fn($t) => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t, token_get_all($src)));
    assert_eq(0, preg_match('/GREATEST|MAX\([^()]*,|PRAGMA|sqlite_master|AS TEXT/i', $code));
});

it('slug: a long name is cut before the uniqueness suffix and fits VARCHAR(100)', function () {
    $s = _de_setup(); $p = $s['services']['projects'];
    try {
        $slugs = [];
        for ($i = 0; $i < 3; $i++) $slugs[] = $p->findById($p->create(str_repeat('щ', 200), null, (int)$s['admin']['id']))['slug'];
        assert_eq(3, count(array_unique($slugs)));
        foreach ($slugs as $slug) assert_true(strlen($slug) <= 100, $slug);
    } finally { _de_cleanup($s); }
});

it('names and titles over 255 characters: 422 in the web and in the API, 255 is fine', function () {
    $s = _de_setup();
    $_SERVER['CONTENT_TYPE'] = 'application/json';
    try {
        [$pid, $task] = [$s['pid'], $s['taskId']];
        $web = function (object $c, string $m, array $params, array $body): array {
            return json_decode(_de_with_body($body, fn() => $c->$m(_de_req('POST', '/x'), $params))[1], true);
        };
        $api = fn(string $h, string $m, array $params, array $body) => _de_with_body($body, fn() => _de_api($s, $h)->$m(_de_req('POST', '/x'), $params))[0];
        foreach ([
            ['name',  'ProjectController', 'create', [], 'ProjectsHandler', 'create', []],
            ['name',  'ProjectController', 'update', ['id' => $pid], 'ProjectsHandler', 'update', ['id' => $pid]],
            ['title', 'TaskController', 'create', ['id' => $pid], 'TasksHandler', 'createInProject', ['id' => $pid]],
            ['title', 'TaskController', 'update', ['id' => $task], 'TasksHandler', 'update', ['id' => $task]],
        ] as [$field, $ctl, $m, $p, $h, $am, $ap]) {
            $c = $ctl === 'TaskController' ? _de_web_task($s) : _de_web_project($s);
            $body = fn(int $n) => [$field => str_repeat('ї', $n)] + ($m === 'create' && $field === 'title' ? ['column_id' => (int)$s['todo']['id']] : []);
            [$long, $ok] = [$body(256), $body(255)];
            $w = $web($c, $m, $p, $long);
            assert_eq('too_long', $w['fields'][$field] ?? null, "web $ctl::$m");
            assert_true(str_contains($w['error'], '255'), $w['error']);
            assert_true(!isset($web($c, $m, $p, $ok)['error']), "web $ctl::$m 255");
            $r = $api($h, $am, $ap, $long);
            assert_eq([422, 'too_long'], [$r['status'], json_decode($r['body'], true)['fields'][$field] ?? null], "api $h::$am");
            assert_true($api($h, $am, $ap, $ok)['status'] < 300, "api $h::$am 255");
        }
    } finally { unset($_SERVER['CONTENT_TYPE']); _de_cleanup($s); }
});

it('API: a new project has the default columns and keeps its last owner', function () {
    $s = _de_setup(); $x = $s['services'];
    try {
        $r = _de_with_body(['name' => 'Via API'], fn() => _de_api($s, 'ProjectsHandler')->create(_de_req('POST', '/x')))[0];
        $id = json_decode($r['body'], true)['id'];
        assert_eq(array_column($x['columns']->listForProject($s['pid']), 'name'), array_column($x['columns']->listForProject($id), 'name'));

        $uid = (int)$s['admin']['id'];
        $remove = fn(int $user) => _de_api($s, 'ProjectsHandler')->removeMember(_de_req('DELETE', '/x'), ['id' => $id, 'userId' => $user]);
        $r = $remove($uid);
        assert_eq([422, 'last_owner'], [$r['status'], json_decode($r['body'], true)['fields']['user_id']]);
        $x['members']->add($id, $s['bobId'], 'owner');
        assert_eq([204, 422], [$remove($uid)['status'], $remove($s['bobId'])['status']]);
        assert_true($x['members']->isOwner($id, $s['bobId']));
    } finally { _de_cleanup($s); }
});
