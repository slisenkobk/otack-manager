<?php
declare(strict_types=1);

// Lazy lists: the project board/backlog, comment threads, dashboard reminders
// and "My tasks" read one portion and still show the numbers of a full read.

require_once __DIR__ . '/web_app_helpers.php';

use App\Repository\CrmDashboardReminders;
use App\Service\CrmFinance;

/** A project with 60 tasks in the first column, 3 in the next, 40 in backlog. */
function _ll_board(array $s): array
{
    $x = $s['services'];
    [$pid, $cols] = _web_project($s, $s['admin'], 'Lazy');
    $uid = (int)$s['admin']['id'];
    foreach (['todo' => 60, 'next' => 3, 'backlog' => 40] as $key => $n) {
        for ($i = 0; $i < $n; $i++) $x['tasks']->create($pid, (int)$cols[$key]['id'], "$key $i", $uid);
    }
    return [$pid, $cols];
}

/** Ids of the cards / backlog rows in a piece of HTML, in order. */
function _ll_ids(string $html): array
{
    preg_match_all('#class="kanban-card"\s+data-task-id="(\d+)"|class="backlog__link" href="/tasks/(\d+)"#', $html, $m, PREG_SET_ORDER);
    return array_map(fn($r) => (int)($r[1] !== '' ? $r[1] : $r[2]), $m);
}

function _ll_column_html(string $page, int $columnId): string
{
    $from = strpos($page, 'data-strip-col data-column-id="' . $columnId . '"');
    $next = strpos($page, 'data-strip-col', $from + 20);
    return substr($page, $from, $next === false ? null : $next - $from);
}

it('board and backlog: first portion, full counters, lazy pages continue without gaps', function () {
    $s = _crm_setup();
    try {
        [$pid, $cols] = _ll_board($s);
        $x = $s['services'];
        $tag = $x['tags']->create('task', 'far');
        $full = $x['tasks']->listForProject($pid); // the old full read
        $x['tags']->attachToTask((int)$full[(int)$cols['todo']['id']][55]['id'], $tag);

        $board = _web_call($s, $s['admin'], 'Project', 'show', ['id' => $pid]);
        foreach (['todo' => 25, 'next' => 3] as $key => $shown) {
            $cid = (int)$cols[$key]['id'];
            $html = _ll_column_html($board, $cid);
            $all = array_map('intval', array_column($full[$cid], 'id'));
            assert_eq(array_slice($all, 0, $shown), _ll_ids($html), $key);
            assert_true(str_contains($html, 'data-loaded="' . $shown . '"'), "$key loaded");
            assert_true(str_contains($html, 'data-total="' . count($all) . '"'), "$key total");
            $got = _ll_ids($html);
            while (count($got) < count($all)) {
                $page = json_decode(_web_call($s, $s['admin'], 'TaskBoard', 'listForColumn', ['id' => $pid, 'cid' => $cid], [], ['offset' => count($got), 'limit' => 20]), true);
                assert_true($page['count'] > 0, 'empty page');
                $got = array_merge($got, _ll_ids($page['html']));
            }
            assert_eq($all, $got, "$key all pages");
        }
        assert_true(str_contains($board, 'data-tag="far"'), 'tag of an unloaded task stays in the filter');
        assert_true(str_contains($board, ' · 63</a>'), 'open tab counter');
        assert_true(str_contains($board, ' · 40</a>'), 'backlog tab counter');

        $backlog = _web_call($s, $s['admin'], 'Project', 'show', ['id' => $pid], [], ['tab' => 'backlog']);
        $all = array_map('intval', array_column($full[(int)$cols['backlog']['id']], 'id'));
        assert_eq(array_slice($all, 0, 30), _ll_ids($backlog));
        assert_true(str_contains($backlog, 'data-total="40"') && str_contains($backlog, 'data-backlog-sentinel'));
    } finally { _de_cleanup($s); }
});

/** $n comments "c0".."cN" oldest first; returns their ids. */
function _ll_comments(array $s, string $type, int $entityId, int $n): array
{
    $ids = [];
    for ($i = 0; $i < $n; $i++) $ids[] = $s['services']['comments']->create($type, $entityId, (int)$s['admin']['id'], "c$i");
    return $ids;
}

function _ll_bodies(array $thread): array
{
    return array_column($thread['comments'], 'body');
}

it('comments: newest 30, earlier portions, the range of a linked comment', function () {
    $s = _crm_setup();
    try {
        [$pid] = _web_project($s, $s['admin'], 'Talk');
        $repo = $s['services']['comments'];
        $ids = _ll_comments($s, 'project', $pid, 75);
        $reply = $repo->create('project', $pid, (int)$s['admin']['id'], 'reply to c2', $ids[2]);
        $at = (string)$repo->findById($ids[45])['created_at'];
        $s['pdo']->prepare('UPDATE comments SET created_at = ? WHERE id = ?')->execute([$at, $reply]); // an old reply
        $repo->create('project', $pid, (int)$s['admin']['id'], 'reply to c70', $ids[70]);
        $names = fn(int $a, int $b) => array_map(fn($i) => "c$i", range($a, $b));
        $cursor = fn(array $t) => [(string)$t['comments'][0]['created_at'], (int)$t['comments'][0]['id']];

        $first = $repo->page('project', $pid, true);
        // 29 roots + the reply of c70 make 30; the old thread stays above.
        assert_eq([...$names(46, 74), 'reply to c70'], _ll_bodies($first));
        assert_eq(47, $first['earlier']);
        $second = $repo->page('project', $pid, true, $cursor($first));
        assert_eq($names(16, 45), _ll_bodies($second));
        assert_eq(17, $second['earlier']);
        $third = $repo->page('project', $pid, true, $cursor($second));
        assert_eq([...$names(0, 15), 'reply to c2'], _ll_bodies($third));
        assert_eq(0, $third['earlier']);

        // Linked reply: from its thread up to the shown part.
        $range = $repo->page('project', $pid, true, $cursor($first), $reply);
        assert_eq([...$names(2, 45), 'reply to c2'], _ll_bodies($range));
        assert_eq(2, $range['earlier']);
        $none = $repo->page('project', $pid, true, $cursor($first), 999999);
        assert_eq([[], 47], [_ll_bodies($none), $none['earlier']]);

        $html = _web_call($s, $s['admin'], 'Project', 'show', ['id' => $pid], [], ['tab' => 'overview']);
        assert_true(str_contains($html, 'Show earlier comments (47)'));
        assert_true(str_contains($html, 'id="comment-' . $ids[74] . '"') && !str_contains($html, 'id="comment-' . $ids[45] . '"'));
        $res = json_decode(_web_call($s, $s['admin'], 'Comment', 'index', [], [], [
            'entity_type' => 'project', 'entity_id' => $pid,
            'before_at' => $cursor($first)[0], 'before' => $cursor($first)[1],
        ]), true);
        assert_eq([30, 17], [substr_count($res['html'], '<article'), $res['earlier']]);
    } finally { _de_cleanup($s); }
});

it('comments: a fresh reply to an old thread is in the first portion', function () {
    $s = _crm_setup();
    try {
        [$pid] = _web_project($s, $s['admin'], 'Talk');
        $repo = $s['services']['comments'];
        $ids = _ll_comments($s, 'project', $pid, 75);
        $repo->create('project', $pid, (int)$s['admin']['id'], 'fresh', $ids[20]);
        $first = $repo->page('project', $pid, true);
        assert_eq([20, 'c20', 'fresh'], [$first['earlier'], _ll_bodies($first)[0], _ll_bodies($first)[55]]);
        assert_eq(20, count($repo->page('project', $pid, true, [(string)$first['comments'][0]['created_at'], $ids[20]])['comments']));
    } finally { _de_cleanup($s); }
});

it('task page keeps files and links of comments that are not shown yet', function () {
    $s = _crm_setup();
    try {
        [$pid, $cols] = _web_project($s, $s['admin'], 'Talk');
        $uid = (int)$s['admin']['id'];
        $task = $s['services']['tasks']->create($pid, (int)$cols['todo']['id'], 'T', $uid);
        $old = $s['services']['comments']->create('task', $task, $uid, 'see https://example.com/old-spec.');
        $s['services']['attachments']->create(['entity_type' => 'comment', 'entity_id' => $old, 'filename' => 'uploads/a.txt',
            'original_name' => 'old-file.txt', 'mime' => 'text/plain', 'size' => 1, 'is_image' => false, 'uploaded_by' => $uid]);
        _ll_comments($s, 'task', $task, 35);
        $html = _web_call($s, $s['admin'], 'Task', 'show', ['id' => $task]);
        assert_true(!str_contains($html, 'id="comment-' . $old . '"'), 'old comment is not rendered');
        assert_true(str_contains($html, 'href="https://example.com/old-spec"'), 'link');
        assert_true(str_contains($html, 'old-file.txt'), 'file');
    } finally { _de_cleanup($s); }
});

it('earlier comments: no access and unknown entity are refused', function () {
    $s = _crm_setup();
    try {
        [$pid] = _web_project($s, $s['admin'], 'Closed');
        _ll_comments($s, 'project', $pid, 2);
        $call = fn(array $who, int $id) => json_decode(_web_call($s, $who, 'Comment', 'index', [], [], ['entity_type' => 'project', 'entity_id' => $id]), true);
        assert_eq(['error' => 'Forbidden'], $call($s['employee'], $pid));
        assert_eq(['error' => 'Project not found'], $call($s['admin'], 999999));
    } finally { _de_cleanup($s); }
});

it('wiki comments: flat pages with the same endpoint contract', function () {
    $s = _crm_setup();
    try {
        $s['pdo']->exec("INSERT INTO knowledge_pages (slug, title, body_md, author_id, created_at, updated_at)
                         VALUES ('doc', 'Doc', '', " . (int)$s['admin']['id'] . ", '2026-01-01', '2026-01-01')");
        $page = (int)$s['pdo']->lastInsertId();
        _ll_comments($s, 'knowledge_page', $page, 34);
        $html = _web_call($s, $s['admin'], 'Knowledge', 'show', ['slug' => 'doc']);
        assert_true(str_contains($html, 'Comments (34)') && str_contains($html, 'Show earlier comments (4)'));
        assert_eq(30, substr_count($html, 'class="knowledge-comment" id='));
        $first = $s['services']['comments']->page('knowledge_page', $page, false)['comments'][0];
        $res = json_decode(_web_call($s, $s['admin'], 'KnowledgeComment', 'commentList', ['slug' => 'doc'], [], ['before_at' => $first['created_at'], 'before' => $first['id']]), true);
        assert_eq([4, 0], [substr_count($res['html'], 'class="knowledge-comment" id='), $res['earlier']]);
    } finally { _de_cleanup($s); }
});

it('dashboard reminders: true counts and the next page', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P');
        $day = fn(int $o) => (new DateTimeImmutable(CrmFinance::today()))->modify("$o days")->format('Y-m-d');
        foreach ([-1 => 12, 0 => 2, 3 => 9] as $offset => $n) {
            for ($i = 0; $i < $n; $i++) $s['reminders']->create($s['admin'], $pid, (int)$s['admin']['id'], "r $offset $i", $day($offset));
        }
        $q = new CrmDashboardReminders($s['pdo']);
        $first = $q->forViewer($s['admin'], CrmFinance::today());
        assert_eq(['overdue' => 12, 'today' => 2, 'week' => 9], $first['counts']);
        assert_eq(10, $first['shown']);

        $res = json_decode(_web_call($s, $s['admin'], 'Dashboard', 'moreReminders', [], [], ['offset' => 10]), true);
        assert_eq(10, substr_count($res['html'], 'data-reminder-id='));
        assert_eq(3, $res['remaining']);
        $res = json_decode(_web_call($s, $s['admin'], 'Dashboard', 'moreReminders', [], [], ['offset' => 20]), true);
        assert_eq([3, 0], [substr_count($res['html'], 'data-reminder-id='), $res['remaining']]);
        $res = json_decode(_web_call($s, $s['employee'], 'Dashboard', 'moreReminders'), true);
        assert_eq(['error' => 'Forbidden'], $res);
    } finally { _de_cleanup($s); }
});

it('my tasks: show more reaches the rest without repeats', function () {
    $s = _crm_setup();
    try {
        [$pid, $cols] = _web_project($s, $s['admin'], 'Mine');
        $uid = (int)$s['admin']['id'];
        for ($i = 0; $i < 9; $i++) $s['services']['tasks']->create($pid, (int)$cols['todo']['id'], "m$i", $uid, null, $uid);
        $ids = fn(array $rows) => array_column($rows, 'id');
        $tasks = $s['services']['tasks'];
        $all = $ids($tasks->listForAssignee($uid, 100, true));
        assert_eq($all, [...$ids($tasks->listForAssignee($uid, 6, true)), ...$ids($tasks->listForAssignee($uid, 6, true, 6))]);
        $res = json_decode(_web_call($s, $s['admin'], 'Dashboard', 'moreTasks', [], [], ['offset' => 6]), true);
        assert_eq([3, 0], [substr_count($res['html'], 'card--link'), $res['remaining']]);
    } finally { _de_cleanup($s); }
});
