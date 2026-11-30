<?php
declare(strict_types=1);

// CRM C6b: Dashboard "Reminders" widget read (CrmDashboardReminders) and rendering.

require_once __DIR__ . '/crm_helpers.php';

use App\Repository\CrmDashboardReminders;
use App\Service\CrmFinance;

function _cd_day(int $offset): string
{
    return (new DateTimeImmutable(CrmFinance::today()))->modify(($offset >= 0 ? '+' : '') . $offset . ' days')->format('Y-m-d');
}

/** Reminder for $who on $pid due in $offset days. */
function _cd_rem(array $s, int $pid, array $who, string $text, int $offset): int
{
    return $s['reminders']->create($s['admin'], $pid, (int)$who['id'], $text, _cd_day($offset));
}

function _cd_texts(array $res): array
{
    $out = [];
    foreach ($res['groups'] as $k => $rows) $out[$k] = array_column($rows, 'text');
    return $out;
}

it('grouping by date boundaries: yesterday overdue, today, +7 in week, +8 only counted as later', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P');
        _cd_rem($s, $pid, $s['admin'], 'yesterday', -1);
        _cd_rem($s, $pid, $s['admin'], 'today', 0);
        _cd_rem($s, $pid, $s['admin'], 'plus1', 1);
        _cd_rem($s, $pid, $s['admin'], 'plus7', 7);
        _cd_rem($s, $pid, $s['admin'], 'plus8', 8);
        $res = (new CrmDashboardReminders($s['pdo']))->forViewer($s['admin'], CrmFinance::today());
        assert_eq(['overdue' => ['yesterday'], 'today' => ['today'], 'week' => ['plus1', 'plus7']], _cd_texts($res));
        assert_eq([4, 1], [$res['shown'], $res['later']]);
        assert_eq('overdue', $res['groups']['overdue'][0]['urgency']);
        assert_eq(1, $res['groups']['overdue'][0]['days']);
    } finally { _de_cleanup($s); }
});

it('only my reminders and only open ones', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P');
        $s['services']['members']->add($pid, (int)$s['manager']['id'], 'member');
        _cd_rem($s, $pid, $s['admin'], 'mine', 0);
        _cd_rem($s, $pid, $s['manager'], 'theirs', 0);
        $doneId = _cd_rem($s, $pid, $s['admin'], 'finished', 0);
        $s['reminders']->setDone($doneId, true);
        $q = new CrmDashboardReminders($s['pdo']);
        assert_eq(['mine'], _cd_texts($q->forViewer($s['admin'], CrmFinance::today()))['today']);
        assert_eq(['theirs'], _cd_texts($q->forViewer($s['manager'], CrmFinance::today()))['today']);
    } finally { _de_cleanup($s); }
});

it('manager sees only accessible projects; archived projects are hidden', function () {
    $s = _crm_setup();
    try {
        $mine = _crm_project($s, 'Mine');
        $other = _crm_project($s, 'Other');
        $s['services']['members']->add($mine, (int)$s['manager']['id'], 'member');
        _cd_rem($s, $mine, $s['manager'], 'visible', 0);
        // reminder made while the manager was a member; membership removed later
        $s['services']['members']->add($other, (int)$s['manager']['id'], 'member');
        $hiddenId = _cd_rem($s, $other, $s['manager'], 'hidden', 0);
        $s['pdo']->prepare('DELETE FROM project_members WHERE project_id = ? AND user_id = ?')->execute([$other, (int)$s['manager']['id']]);
        $q = new CrmDashboardReminders($s['pdo']);
        assert_eq(['visible'], _cd_texts($q->forViewer($s['manager'], CrmFinance::today()))['today']);
        assert_true($hiddenId > 0);
        $s['pdo']->prepare("UPDATE projects SET status = 'archived' WHERE id = ?")->execute([$mine]);
        assert_eq(0, $q->forViewer($s['manager'], CrmFinance::today())['shown']);
    } finally { _de_cleanup($s); }
});

it('employee gets nothing', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P');
        $s['services']['members']->add($pid, (int)$s['employee']['id'], 'member');
        $s['pdo']->prepare('INSERT INTO crm_reminders (project_id, user_id, text, due_date, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$pid, (int)$s['employee']['id'], 'sneaky', _cd_day(0), '2026-01-01T00:00:00Z']);
        $res = (new CrmDashboardReminders($s['pdo']))->forViewer($s['employee'], CrmFinance::today());
        assert_eq([0, 0], [$res['shown'], $res['later']]);
    } finally { _de_cleanup($s); }
});

it('limit: 10 rows overall', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P');
        for ($i = 0; $i < 14; $i++) _cd_rem($s, $pid, $s['admin'], 'r' . $i, $i % 8);
        $res = (new CrmDashboardReminders($s['pdo']))->forViewer($s['admin'], CrmFinance::today());
        assert_eq(10, $res['shown']);
        assert_eq(10, count($res['groups']['overdue']) + count($res['groups']['today']) + count($res['groups']['week']));
    } finally { _de_cleanup($s); }
});

it('widget markup: rows with project link, no money; empty state; employee has none', function () {
    $s = _crm_setup();
    try {
        $client = $s['clients']->create(['name' => 'Acme Ltd'], (int)$s['admin']['id']);
        $pid = _crm_project($s, 'Site <b>', null, ['client_id' => $client, 'amount_minor' => 123456, 'currency' => 'PLN']);
        _cd_rem($s, $pid, $s['admin'], 'Call <i>them</i>', -2);
        $q = new CrmDashboardReminders($s['pdo']);
        $html = _de_view()->render('dashboard/crm-reminders', ['reminders' => $q->forViewer($s['admin'], CrmFinance::today())]);
        assert_true(str_contains($html, '/crm?project=' . $pid), 'deep link');
        assert_true(str_contains($html, 'Call &lt;i&gt;them&lt;/i&gt;'), 'text escaped');
        assert_true(str_contains($html, 'Site &lt;b&gt;'), 'project escaped');
        assert_true(str_contains($html, 'Acme Ltd'), 'client');
        assert_true(str_contains($html, 'crm-urgency--overdue'), 'urgency class');
        assert_true(!str_contains($html, '1234') && !str_contains($html, 'PLN'), 'no money');
        $empty = _de_view()->render('dashboard/crm-reminders', ['reminders' => $q->forViewer($s['manager'], CrmFinance::today())]);
        assert_true(!str_contains($empty, 'data-reminder-id'), 'empty has no rows');
        assert_true(str_contains($empty, 'href="/crm"'), 'empty links to pipeline');
    } finally { _de_cleanup($s); }
});
