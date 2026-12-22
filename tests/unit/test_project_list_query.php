<?php
declare(strict_types=1);

// #93 ProjectListQuery: visibility, status tabs, search, filters, sorting,
// paging and task counts of the project list.

require_once __DIR__ . '/crm_helpers.php';

use App\Repository\ProjectListQuery;

/** _crm_setup() + ['q' => ProjectListQuery], without the project _de_setup() makes. */
function _pl_setup(): array
{
    $s = _crm_setup();
    $s['services']['projects']->delete($s['pid']);
    $s['q'] = new ProjectListQuery($s['pdo']);
    return $s;
}

/** @param array<string,mixed> $set raw column values */
function _pl_project(array $s, string $name, array $set = [], ?string $description = null): int
{
    $id = $s['services']['projects']->create($name, $description, (int)$s['admin']['id']);
    foreach ($set as $col => $v) $s['pdo']->prepare("UPDATE projects SET $col = ? WHERE id = ?")->execute([$v, $id]);
    return $id;
}

/** @return list<string> names on the page, in order */
function _pl_names(array $s, array $filters = [], ?array $viewer = null): array
{
    return array_column($s['q']->page($viewer ?? $s['admin'], $filters)['rows'], 'name');
}

function _pl_ago(int $days): string { return gmdate('Y-m-d\TH:i:s', time() - $days * 86400) . '.000000Z'; }

it('project list: only own projects for everyone but the admin, whatever the filters', function () {
    $s = _pl_setup();
    try {
        $mine = _pl_project($s, 'Mine');
        _pl_project($s, 'Foreign', [], 'secret');
        $s['services']['members']->add($mine, (int)$s['employee']['id']);
        $s['services']['members']->add($mine, (int)$s['manager']['id']);
        assert_eq(2, count(_pl_names($s)));
        foreach (['employee', 'manager'] as $who) {
            assert_eq(['Mine'], _pl_names($s, [], $s[$who]));
            assert_eq([], _pl_names($s, ['status' => 'all', 'q' => 'secret'], $s[$who]));
            assert_eq([1, 1], [$s['q']->page($s[$who], [])['total'], $s['q']->statusCounts($s[$who], [])['all']]);
        }
        assert_eq([], _pl_names($s, ['status' => 'all'], $s['manager2']));
    } finally { _de_cleanup($s); }
});

it('project list: status tabs with counters, "all", an unknown status falls back to active', function () {
    $s = _pl_setup();
    try {
        _pl_project($s, 'A'); _pl_project($s, 'B', ['status' => 'on_hold']); _pl_project($s, 'C', ['status' => 'archived']);
        _pl_project($s, 'Legacy', ['status' => 'whatever']); // the API used to store anything
        assert_eq([['A'], ['B'], 4, ['A']], [
            _pl_names($s), _pl_names($s, ['status' => 'on_hold']), count(_pl_names($s, ['status' => 'all'])),
            _pl_names($s, ['status' => "x' OR 1=1"]),
        ]);
        assert_eq(['active' => 1, 'planning' => 0, 'under_review' => 0, 'on_hold' => 1, 'archived' => 1, 'all' => 4],
            $s['q']->statusCounts($s['admin'], ['status' => 'archived']));
        assert_eq(1, $s['q']->statusCounts($s['admin'], ['q' => 'b'])['all'], 'counters follow the search');
    } finally { _de_cleanup($s); }
});

it('project list: search in name and description, Cyrillic case-insensitive, wildcards are plain text', function () {
    $s = _pl_setup();
    try {
        _pl_project($s, 'Магазин ОДЯГУ'); _pl_project($s, 'Other', [], '<p>Доставка ЇЖІ, R&amp;D</p>');
        _pl_project($s, '50% off_season!');
        $q = fn(string $t) => _pl_names($s, ['q' => $t]);
        assert_eq([['Магазин ОДЯГУ'], ['Other'], ['Other'], ['50% off_season!'], ['50% off_season!'], ['50% off_season!'], []],
            [$q('одягу'), $q('їжі'), $q('r&d'), $q('0%'), $q('f_s'), $q('N!'), $q('5_% ')]);
    } finally { _de_cleanup($s); }
});

it('project list: client (CRM users only), tag and "changed within" filters', function () {
    $s = _pl_setup(); $x = $s['services'];
    try {
        $client = $s['clients']->create(['name' => 'Acme'], (int)$s['admin']['id']);
        $a = _crm_project($s, 'ForAcme', null, ['client_id' => $client]);
        $b = _pl_project($s, 'Plain', ['last_activity_at' => _pl_ago(40)]);
        foreach ([$a, $b] as $pid) $x['members']->add($pid, (int)$s['employee']['id']);
        $tag = $x['tags']->create('project', 'web', '#112233');
        $x['tags']->attachToProject($b, $tag);

        assert_eq(['ForAcme'], _pl_names($s, ['client' => (string)$client]));
        assert_eq([$client, 'Acme'], array_values(array_intersect_key($s['q']->page($s['admin'], ['client' => $client])['rows'][0], ['client_id' => 1, 'client_name' => 1])));
        $emp = $s['q']->page($s['employee'], ['client' => $client]);
        assert_eq([2, 0], [$emp['total'], $emp['filters']['client']], 'the filter would tell an employee whose client it is');
        foreach ($emp['rows'] as $r) assert_true(!array_key_exists('client_id', $r) && !array_key_exists('client_name', $r));

        assert_eq(['Plain'], _pl_names($s, ['tag' => $tag]));
        assert_eq([['ForAcme'], ['ForAcme', 'Plain']], [_pl_names($s, ['days' => 30]), _pl_names($s, ['days' => 41])]);
        assert_eq([], _pl_names($s, ['tag' => $tag, 'days' => 30]));
    } finally { _de_cleanup($s); }
});

it('project list: whitelisted sorting, pinned first, progress from one aggregate', function () {
    $s = _pl_setup(); $x = $s['services'];
    try {
        $a = _pl_project($s, 'яблоко', ['last_activity_at' => _pl_ago(1), 'created_at' => _pl_ago(5), 'status' => 'archived']);
        $b = _pl_project($s, 'Арбуз',  ['last_activity_at' => _pl_ago(3), 'created_at' => _pl_ago(9), 'status' => 'planning']);
        $c = _pl_project($s, 'вишня',  ['last_activity_at' => _pl_ago(2), 'created_at' => _pl_ago(7)]);
        $fill = function (int $pid, int $done, int $open) use ($s, $x) {
            $x['columns']->seedDefaults($pid);
            $cols = array_column($x['columns']->listForProject($pid), 'id', 'is_done');
            for ($i = 0; $i < $done + $open; $i++) $x['tasks']->create($pid, (int)$cols[$i < $done ? 1 : 0], "t$i", (int)$s['admin']['id']);
        };
        $fill($a, 0, 1); $fill($b, 2, 1);
        foreach ([$a => 1, $b => 3, $c => 2] as $id => $d) $s['pdo']->prepare('UPDATE projects SET last_activity_at = ? WHERE id = ?')->execute([_pl_ago($d), $id]);

        $by = fn(array $f) => array_map(fn($n) => ['яблоко' => 'a', 'Арбуз' => 'b', 'вишня' => 'c'][$n], _pl_names($s, $f + ['status' => 'all']));
        $byStr = fn(string $sort, string $dir = '') => implode('', $by(['sort' => $sort, 'dir' => $dir]));
        assert_eq(['acb', 'bca', 'bca', 'acb', 'cba', 'abc', 'cba', 'acb', 'bac', 'cab'], [
            $byStr('last_activity'), $byStr('last_activity', 'asc'), $byStr('name'), $byStr('name', 'desc'),
            $byStr('id'), $byStr('id', 'asc'), $byStr('status'), $byStr('created'), $byStr('progress'), $byStr('progress', 'asc'),
        ]);
        foreach (['p.name; DROP TABLE projects', 'updated_at', ''] as $bad)
            assert_eq('acb', implode('', $by(['sort' => $bad, 'dir' => 'asc'])), 'unknown sort = default, its dir too');
        assert_eq('acb', $byStr('last_activity', 'sideways'));

        $rows = array_column($s['q']->page($s['admin'], ['status' => 'all'])['rows'], null, 'id');
        assert_eq([[1, 0, 0], [3, 2, 66], [0, 0, null]],
            array_map(fn($id) => [$rows[$id]['tasks_total'], $rows[$id]['tasks_done'], $rows[$id]['progress']], [$a, $b, $c]));

        $x['projects']->setPinned($b, true);
        assert_eq(['bac', 'bca'], [$byStr('last_activity'), $byStr('name')]);
        assert_eq(true, $s['q']->page($s['admin'], ['status' => 'all'])['rows'][0]['pinned']);
    } finally { _de_cleanup($s); }
});

it('project list: pages of 25/50/100, total, a page past the end is clamped', function () {
    $s = _pl_setup();
    try {
        for ($i = 0; $i < 27; $i++) _pl_project($s, "P$i");
        $page = fn(array $f) => $s['q']->page($s['admin'], $f);
        $p = $page(['page' => '2', 'sort' => 'id', 'dir' => 'asc']);
        assert_eq([2, 27, 2, 2, 25], [count($p['rows']), $p['total'], $p['page'], $p['pages'], $p['per_page']]);
        assert_eq('P25', $p['rows'][0]['name']);
        assert_eq([2, 1], [$page(['page' => 99])['page'], $page(['page' => -3])['page']]);
        assert_eq([27, 25, 25], [count($page(['per_page' => 50])['rows']), $page(['per_page' => 1000])['per_page'], $page(['per_page' => ['x']])['per_page']]);
        assert_eq([[], 0, 1, 1], [($e = $page(['q' => 'zzz']))['rows'], $e['total'], $e['page'], $e['pages']]);
        assert_eq($p['filters'], ProjectListQuery::normalize($s['admin'], $p['filters']), 'normalize is idempotent');
    } finally { _de_cleanup($s); }
});
