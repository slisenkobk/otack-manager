<?php
declare(strict_types=1);

// Server-side paging of forms, polls, links, wiki versions, app history and the API cursors.

require_once __DIR__ . '/crm_helpers.php';

use App\Controller\{FormController, KnowledgeController, LinkController, PollController};
use App\Http\Request;
use App\Repository\{AppBackupRepository, AppVersionRepository, FormRepository, KnowledgePageRepository,
    KnowledgePageVersionRepository, PollRepository, PollVoteRepository, ShortLinkRepository, ShortLinkVisitRepository};
use App\Service\{FormWriter, RolePolicy};
use App\View\Pager;

/** @return array<string,mixed> _crm_setup() + list repositories */
function _lp_setup(): array
{
    $s = _crm_setup();
    $pdo = $s['pdo'];
    $s['forms']  = new FormRepository($pdo);
    $s['polls']  = $s['services']['polls'];
    $s['votes']  = new PollVoteRepository($pdo);
    $s['links']  = new ShortLinkRepository($pdo);
    $s['visits'] = new ShortLinkVisitRepository($pdo);
    return $s;
}

/** Distinct, shuffled-against-id dates so the order under test is not the insert order. */
function _lp_date(int $i): string { return sprintf('2026-01-%02dT%02d:00:00Z', 1 + ($i * 7) % 28, $i % 24); }

/** 60 rows each of forms, polls and links spread over three owners. */
function _lp_seed(array $s): void
{
    $owners = [(int)$s['admin']['id'], (int)$s['manager']['id'], (int)$s['employee']['id']];
    $set = fn(string $t, int $id, int $i) => $s['pdo']->prepare("UPDATE $t SET created_at = ? WHERE id = ?")->execute([_lp_date($i), $id]);
    for ($i = 0; $i < 60; $i++) {
        $owner = $owners[$i % 3];
        $name  = ($i % 4 === 0 ? 'Alpha ' : 'Beta ') . $i;
        $kind  = $i % 5 === 0 ? 'quiz' : 'form';
        $set('forms', $s['forms']->create($name, null, [], [], $owner, definition: ['kind' => $kind]), $i);
        $pid = $s['polls']->create($name, null, [], [], $owner);
        $set('polls', $pid, $i);
        if ($i % 2) $s['polls']->activate($pid);
        for ($v = 0; $v < $i % 3; $v++) $s['votes']->record($pid, "v$v@x", "v$v@x", 'opt_1');
        $lid = $s['links']->create('https://example.com/' . $i, $name, $owner);
        $set('short_links', $lid, $i);
        for ($v = 0; $v < $i % 4; $v++) $s['visits']->log($lid, $v === 2 ? null : 'ip' . ($v % 2), null, null);
    }
}

function _lp_ids(array $rows): array { return array_map(fn($r) => (int)$r['id'], $rows); }

/** Renders a list page through its controller. */
function _lp_get(object $controller, string $action, array $query, array $params = []): string
{
    [, $out] = _de_with_body([], fn() => $controller->$action(new Request('GET', '/x', $query, [], [], [], []), $params));
    return $out;
}

function _lp_controller(array $s, string $what, array $user): object
{
    $x = $s['services'];
    // What the layout around a list page reads from the container.
    \App\App::singleton('csrf', fn() => new class { public function token(): string { return 't'; } });
    \App\App::singleton('projects', fn() => $x['projects']);
    \App\App::singleton('form_submissions', fn() => $x['form_submissions']);
    \App\App::singleton('updater', fn() => new class { public function cachedPayload(): array { return []; } });
    $log = new \App\Repository\ActivityLogRepository($s['pdo']);
    return match ($what) {
        'forms' => new FormController(_de_view(), $user, $s['forms'], $x['projects'],
            new FormWriter($s['forms'], $x['projects'], $x['members'], new \App\Repository\SettingsRepository($s['pdo']), $log, new \App\Service\EventBus()),
            $log, new \App\Service\EventBus()),
        'polls' => new PollController(_de_view(), $user, $s['polls'], $s['votes'], $x['projects'], $x['members']),
        'links' => new LinkController(_de_view(), $user, $s['links'], $s['visits'], $log),
    };
}

/** Ids of the rows rendered on a list page, in order. */
function _lp_shown(string $html, string $attr): array
{
    preg_match_all('/data-' . $attr . '-id="(\d+)"/', $html, $m);
    return array_map('intval', $m[1]);
}

it('Pager clamps bad page numbers and keeps the other query parameters', function () {
    foreach ([null => 1, 'abc' => 1, '-4' => 1, '0' => 1, '2' => 2, '99' => 3, '99999999999999999999' => 3] as $raw => $want) {
        assert_eq($want, Pager::of(51, 25, '/x', ['page' => $raw === '' ? null : (string)$raw])['page'], "page=$raw");
    }
    assert_eq(1, Pager::of(51, 25, '/x', ['page' => ['2']])['page']);
    assert_eq(1, Pager::of(0, 25, '/x', ['page' => '5'])['pages']);
    $p = Pager::of(51, 25, '/forms', ['kind' => 'quiz', 'view' => 'list', 'q' => 'a&b', 'page' => '2']);
    assert_eq(25, $p['offset']);
    assert_eq('/forms?kind=quiz&view=list&q=a%26b&page=3', ($p['hrefBuilder'])(3));
});

it('forms, polls, links: paged rows equal the old visibility rules for every role', function () {
    $s = _lp_setup(); _lp_seed($s);
    $pdo = $s['pdo'];
    $all = fn(string $t) => $pdo->query("SELECT * FROM $t ORDER BY created_at DESC, id DESC")->fetchAll();
    foreach (['admin', 'manager', 'employee'] as $role) {
        $u = $s[$role]; $uid = (int)$u['id']; $isAdmin = $role === 'admin';
        $mine = fn(array $r) => $isAdmin || (int)$r['created_by'] === $uid;
        foreach (['', 'Alpha'] as $q) {
            $match = fn(array $r) => $mine($r) && ($q === '' || str_contains($r['title'], $q));
            foreach (['', 'form', 'quiz'] as $kind) {
                $want = array_values(array_filter($all('forms'), fn($r) => $match($r) && ($kind === '' || $r['kind'] === $kind)));
                $owner = $isAdmin ? null : $uid;
                assert_eq(count($want), $s['forms']->countByKind($q, $owner)[$kind], "forms count $role $kind $q");
                $got = [];
                for ($o = 0; $o < count($want) + 25; $o += 25) array_push($got, ...$s['forms']->listAll($q, $owner, $kind, 25, $o));
                assert_eq(_lp_ids($want), _lp_ids($got), "forms rows $role $kind $q");
            }
            foreach ([null, 'draft', 'active'] as $status) {
                $want = array_values(array_filter($all('polls'), fn($r) => $match($r) && ($status === null || $r['status'] === $status)));
                assert_eq(count($want), $s['polls']->countForUser($uid, $isAdmin, $status, $q), "polls count $role $status $q");
                $got = [];
                for ($o = 0; $o < count($want) + 25; $o += 25) array_push($got, ...$s['polls']->listForUser($uid, $isAdmin, $status, $q, 25, $o));
                assert_eq(_lp_ids($s['polls']->listForUser($uid, $isAdmin, $status, $q)), _lp_ids($got), "polls rows $role $status $q");
                assert_eq(count($want), count($got));
            }
            $want = array_values(array_filter($all('short_links'), $match));
            assert_eq(count($want), $s['links']->countForUser($uid, $isAdmin, $q), "links count $role $q");
            $got = [];
            for ($o = 0; $o < count($want) + 25; $o += 25) array_push($got, ...$s['links']->listForUser($uid, $isAdmin, $q, 25, $o));
            assert_eq(_lp_ids($want), _lp_ids($got), "links rows $role $q");
        }
    }
    // Employees never reach these pages: the controllers refuse them.
    assert_true(!RolePolicy::canManageForms($s['employee']) && !RolePolicy::canManagePolls($s['employee'])
        && !RolePolicy::canManageLinks($s['employee']));
});

it('grouped counters equal the per-row ones', function () {
    $s = _lp_setup(); _lp_seed($s);
    $ids = _lp_ids($s['pdo']->query('SELECT id FROM short_links')->fetchAll());
    $stats = $s['visits']->statsForLinks($ids);
    foreach ($ids as $id) {
        assert_eq([$s['visits']->countTotal($id), $s['visits']->countUnique($id)],
            [$stats[$id]['total'] ?? 0, $stats[$id]['unique'] ?? 0], "link $id");
    }
    $ids = _lp_ids($s['pdo']->query('SELECT id FROM polls')->fetchAll());
    $counts = $s['votes']->countByPolls($ids);
    foreach ($ids as $id) assert_eq($s['votes']->countTotal($id), $counts[$id] ?? 0, "poll $id");
    assert_eq([], $s['visits']->statsForLinks([]));
    assert_eq([], $s['votes']->countByPolls([]));
});

it('list pages: 25 rows in cards and list, last page clamped, filters and view kept in page links', function () {
    $s = _lp_setup(); _lp_seed($s);
    $admin = $s['admin'];
    foreach (['forms' => ['form', ['kind' => 'form', 'q' => 'Beta']], 'polls' => ['poll', ['status' => 'active', 'q' => 'Beta']],
              'links' => ['link', ['q' => 'Beta']]] as $page => [$attr, $filter]) {
        foreach (['cards', 'list'] as $view) {
            $ctl = _lp_controller($s, $page, $admin);
            $first = _lp_get($ctl, 'index', ['view' => $view]);
            assert_eq(25, count(array_unique(_lp_shown($first, $attr))), "$page $view first page");
            assert_true(str_contains($first, 'href="/' . $page . '?view=' . $view . '&amp;page=2"'), "$page $view pager");
            $last = _lp_shown(_lp_get($ctl, 'index', ['view' => $view, 'page' => '999']), $attr);
            assert_eq(10, count(array_unique($last)), "$page $view clamped to the last page");

            $html = _lp_get($ctl, 'index', $filter + ['view' => $view, 'page' => 'x']);
            assert_true(count(_lp_shown($html, $attr)) > 0, "$page $view filtered");
            if (str_contains($html, 'class="pager"')) {
                assert_true(str_contains($html, e(http_build_query($filter + ['view' => $view, 'page' => 2]))), "$page $view filtered pager");
            }
        }
    }
    $mine = _lp_shown(_lp_get(_lp_controller($s, 'links', $s['manager']), 'index', []), 'link');
    assert_eq(_lp_ids($s['links']->listForUser((int)$s['manager']['id'], false)), array_values(array_unique($mine)));
});

it('wiki versions: pages of 20 without the body', function () {
    $s = _lp_setup();
    $pages = new KnowledgePageRepository($s['pdo']);
    $versions = new KnowledgePageVersionRepository($s['pdo']);
    $pid = $pages->create('Foo', 'body', null, (int)$s['admin']['id']);
    for ($i = 0; $i < 45; $i++) $versions->append($pid, 'Foo', 'body', "n$i", (int)$s['admin']['id']);
    $first = $versions->listForPage($pid, 20);
    assert_eq(20, count($first));
    assert_true(!array_key_exists('body_md', $first[0]));
    assert_eq(5, count($versions->listForPage($pid, 20, 40)));
    $view = _de_view()->render('knowledge/versions', ['page' => $pages->findById($pid), 'versions' => $first,
        'csrfToken' => 't', 'canEdit' => false] + ['pageNo' => 1, 'pages' => 3,
        'hrefBuilder' => Pager::of(45, 20, '/knowledge/foo/versions', [])['hrefBuilder']]);
    assert_true(str_contains($view, 'href="/knowledge/foo/versions?page=3"'));
});

it('updates tab: history and backups page on their own parameters', function () {
    $s = _lp_setup();
    $versions = new AppVersionRepository($s['pdo']);
    $backups = new AppBackupRepository($s['pdo']);
    $s['pdo']->exec('DELETE FROM app_versions');
    for ($i = 0; $i < 23; $i++) {
        $versions->log("9.0.$i", AppVersionRepository::SOURCE_UPDATE);
        $backups->create("8.0.$i", "9.0.$i", 'c', null, 1);
    }
    assert_eq(23, $versions->count());
    assert_eq(23, $backups->count());
    assert_eq(3, count($versions->listRecent(20, 20)));
    assert_eq(3, count($backups->listAll(20, 20)));
    assert_eq(23, count($backups->listAll()));
    $query = ['tab' => 'updates', 'history_page' => '2'];
    $h = Pager::of(23, 20, '/admin/settings', $query, 'history_page');
    $b = Pager::of(23, 20, '/admin/settings', $query, 'backups_page');
    $html = _de_view()->render('admin/updates-tab', ['updates' => null, 'currentVersion' => null, 'csrfToken' => 't',
        'versionHistory' => $versions->listRecent(20, $h['offset']), 'backups' => $backups->listAll(20, $b['offset']),
        'historyPager' => $h, 'backupsPager' => $b]);
    assert_true(str_contains($html, 'href="/admin/settings?tab=updates&amp;history_page=1"'), 'history pager');
    assert_true(str_contains($html, 'href="/admin/settings?tab=updates&amp;history_page=2&amp;backups_page=2"'), 'backups pager');
});

/** Walks ?after= to the end; returns all ids in the order served. */
function _lp_walk(array $s, string $class, string $action, array $params, int $limit, array $query = [], ?array $user = null): array
{
    $handler = $user === null ? _de_api($s, $class) : new ('App\\Api\\V1\\Handlers\\' . $class)($s['pdo'], $s['services'], ['user' => $user, 'token' => ['id' => 1]]);
    $ids = []; $after = null;
    for ($i = 0; $i < 100; $i++) {
        $q = $query + ['limit' => (string)$limit] + ($after === null ? [] : ['after' => (string)$after]);
        $res = $handler->$action(new Request('GET', '/api', $q, [], [], [], []), $params);
        assert_eq(200, $res['status']);
        $body = json_decode($res['body'], true);
        assert_true(count($body['items']) <= $limit);
        array_push($ids, ..._lp_ids($body['items']));
        $after = $body['next_cursor'];
        if ($after === null) return $ids;
    }
    throw new RuntimeException('cursor never ended');
}

it('API cursors: walking every page gives every row exactly once, in the same order', function () {
    $s = _lp_setup();
    $x = $s['services'];
    $admin = (int)$s['admin']['id'];
    $emp = (int)$s['employee']['id'];
    for ($i = 0; $i < 11; $i++) {
        $pid = $x['projects']->create("P$i", null, $i === 0 ? $emp : $admin);
        if ($i % 2) $x['members']->add($pid, $emp);
        $x['comments']->create('project', $s['pid'], $admin, "c$i");
    }
    $all = _lp_ids($s['pdo']->query('SELECT id FROM projects ORDER BY id')->fetchAll());
    assert_eq($all, _lp_walk($s, 'ProjectsHandler', 'index', [], 4));
    $member = _lp_ids($s['pdo']->query("SELECT project_id AS id FROM project_members WHERE user_id = $emp ORDER BY project_id")->fetchAll());
    assert_eq($member, _lp_walk($s, 'ProjectsHandler', 'index', [], 2, [], $s['employee']));

    $want = _lp_ids($x['comments']->listFor('project', $s['pid']));
    assert_eq($want, _lp_walk($s, 'CommentsHandler', 'indexForProject', ['id' => $s['pid']], 4));

    $forms = new FormRepository($s['pdo']);
    $fid = $forms->create('F', null, [], [], $admin);
    for ($i = 0; $i < 11; $i++) {
        $sid = $x['form_submissions']->create($fid, ['a' => $i], []);
        if ($i % 3 === 0) $x['form_submissions']->setStatus($sid, 'done');
    }
    $svc = $s; $svc['services']['forms'] = $forms;
    foreach ([[], ['status' => 'done']] as $q) {
        $want = _lp_ids($x['form_submissions']->listAll($fid, $q['status'] ?? null));
        assert_eq($want, _lp_walk($svc, 'FormsHandler', 'submissions', ['id' => $fid], 3, $q));
    }
});
