<?php
declare(strict_types=1);

// Board strips: server markup of empty columns on /crm and the project kanban,
// full column totals, and the "append to the end" move used on a sorted board.

require_once __DIR__ . '/crm_board_helpers.php';
require_once __DIR__ . '/domain_events_helpers.php';

function _bs_columns(string $html, string $class): array
{
    preg_match_all('/class="(' . $class . '(?: [^"]*)?)"/', $html, $m);
    return $m[1];
}

it('crm board: empty stages render as strips, filled ones do not, totals are complete', function () {
    $s = _crm_setup();
    try {
        for ($i = 0; $i < 31; $i++) _crm_project($s, 'P' . $i);
        $html = _cb_ctl($s, $s['admin'])->content();
        $cols = _bs_columns($html, 'crm-col');
        assert_true(count($cols) > 2, 'columns found');
        assert_eq(count($cols) - 1, count(array_filter($cols, fn($c) => str_contains($c, 'is-strip'))));
        assert_true(str_contains($html, 'data-total="31"'), 'full total, not the page of 30');
        assert_eq(count($cols), substr_count($html, 'data-strip aria-expanded="false"'));
        assert_eq(count($cols), substr_count($html, 'data-fold aria-expanded="true" hidden'));
    } finally { _de_cleanup($s); }
});

it('crm board: when every stage is empty none collapses', function () {
    $s = _crm_setup();
    try {
        $html = _cb_ctl($s, $s['admin'])->content();
        assert_true(str_contains($html, 'data-strip-col'));
        assert_true(!str_contains($html, 'is-strip'));
    } finally { _de_cleanup($s); }
});

function _bs_board_page(array $s): string
{
    \App\App::singleton('auth', fn() => new class($s['admin']) {
        public function __construct(private array $user) {}
        public function currentUser(): array { return $this->user; }
    });
    \App\App::singleton('members', fn() => $s['services']['members']);
    return _de_view()->render('projects/show', [
        'project' => $s['services']['projects']->findById((int)$s['pid']),
        'columns' => $s['services']['columns']->listForProject((int)$s['pid']),
        'tab' => 'board', 'tasksByCol' => $s['services']['tasks']->listForProject((int)$s['pid']),
        'columnCounts' => $s['services']['tasks']->countByColumn((int)$s['pid']),
        'taskTags' => [], 'taskMeta' => [], 'allTaskTagsInProject' => [],
        'currentUserId' => (int)$s['admin']['id'], 'csrfToken' => 'x',
    ]);
}

it('kanban: empty columns are strips, the counter is the full total, all empty → none', function () {
    $s = _de_setup();
    try {
        for ($i = 0; $i < 29; $i++) $s['services']['tasks']->create((int)$s['pid'], (int)$s['todo']['id'], 'T' . $i, (int)$s['admin']['id']);
        $html = _bs_board_page($s);
        $cols = _bs_columns($html, 'kanban-col');
        assert_true(count($cols) > 1, 'columns found');
        assert_eq(count($cols) - 1, count(array_filter($cols, fn($c) => str_contains($c, 'is-strip'))));
        assert_true(str_contains($html, 'data-total="30"'), 'data-total');
        assert_true(str_contains($html, 'kanban-col-count">30<'), 'header counter');

        $s['pdo']->exec('DELETE FROM tasks');
        assert_true(!str_contains(_bs_board_page($s), 'is-strip'), 'all empty');
    } finally { _de_cleanup($s); }
});

it('kanban move with "end" appends after the last task of the target column', function () {
    $s = _de_setup();
    try {
        $tasks = $s['services']['tasks'];
        $cols = $s['services']['columns']->listForProject((int)$s['pid']);
        $target = (int)end($cols)['id'];
        $a = $tasks->create((int)$s['pid'], $target, 'A', (int)$s['admin']['id']);
        $b = $tasks->create((int)$s['pid'], $target, 'B', (int)$s['admin']['id']);
        [, $out] = _de_with_body(['column_id' => $target, 'end' => true], fn() =>
            _de_web_board($s)->move(_de_req('POST', '/api/x'), ['id' => (string)$s['taskId']]));
        $moved = $tasks->findById((int)$s['taskId']);
        assert_true((float)$moved['position'] > (float)$tasks->findById($b)['position'], 'after B');
        assert_eq((float)$moved['position'], (float)json_decode($out, true)['position']);
        assert_eq([$a, $b, (int)$s['taskId']], array_map('intval', array_column($tasks->listForColumnPaged($target, 10, 0), 'id')));
    } finally { _de_cleanup($s); }
});
