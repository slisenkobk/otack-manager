<?php
declare(strict_types=1);

// #94 "On hold": status_changed_at, the six-month auto-archive and its
// once-a-day trigger, the statuses the API accepts.

require_once __DIR__ . '/crm_helpers.php';

use App\Repository\{ActivityLogRepository, SettingsRepository};
use App\Service\ProjectAutoArchive;

const PA_NOW = '2026-12-22T12:00:00Z';

/** _crm_setup() + ['auto' => ProjectAutoArchive] */
function _pa_setup(): array
{
    $s = _crm_setup();
    $s['settings'] = new SettingsRepository($s['pdo']);
    $s['auto'] = new ProjectAutoArchive($s['pdo'], $s['services']['projects'], $s['settings'], new ActivityLogRepository($s['pdo']));
    return $s;
}

/** Put a project on hold as if since $since. */
function _pa_hold(array $s, int $pid, string $since): void
{
    $s['services']['projects']->update($pid, ['status' => 'on_hold']);
    $s['pdo']->prepare('UPDATE projects SET status_changed_at = ? WHERE id = ?')->execute([$since, $pid]);
}

function _pa_status(array $s, int $pid): string { return $s['services']['projects']->findById($pid)['status']; }

function _pa_at(string $at): DateTimeImmutable { return new DateTimeImmutable($at); }

it('auto-archive: six months to the second, only projects on hold, history row, a restart after a return', function () {
    $s = _pa_setup(); $p = $s['services']['projects'];
    try {
        [$due, $early, $active] = array_map(fn($n) => $p->create($n, null, $s['bobId']), ['Due', 'Early', 'Active']);
        _pa_hold($s, $due,   '2026-06-22T12:00:00.000000Z');
        _pa_hold($s, $early, '2026-06-22T12:00:00.000001Z');
        $s['pdo']->prepare("UPDATE projects SET status_changed_at = '2020-01-01T00:00:00.000000Z' WHERE id = ?")->execute([$active]);
        $activityBefore = $p->findById($due)['last_activity_at'];

        assert_eq(1, $s['auto']->run(_pa_at(PA_NOW)));
        assert_eq(['archived', 'on_hold', 'active'], array_map(fn($id) => _pa_status($s, $id), [$due, $early, $active]));
        assert_eq($activityBefore, $p->findById($due)['last_activity_at'], 'nobody worked on it');
        $rows = _de_activity($s, ProjectAutoArchive::EVENT);
        assert_eq([1, $s['bobId'], $due], [count($rows), (int)$rows[0]['actor_id'], (int)$rows[0]['project_id']], 'filed under the creator (NOT NULL FK)');
        assert_eq(['system' => true, 'on_hold_since' => '2026-06-22T12:00:00.000000Z', 'months' => 6], json_decode($rows[0]['meta'], true));

        // Back from the archive and paused again: counted from the new pause.
        $p->update($due, ['status' => 'active']);
        $p->update($due, ['status' => 'on_hold']);
        assert_eq(0, $s['auto']->run(_pa_at(PA_NOW)));
        assert_eq('on_hold', _pa_status($s, $due));
    } finally { _de_cleanup($s); }
});

it('auto-archive: month ends do not shorten the period', function () {
    $cut = fn(string $now) => substr(ProjectAutoArchive::cutoff(_pa_at($now)), 0, 10);
    assert_eq(['2026-02-28', '2026-06-30', '2026-06-22', '2028-02-29'],
        [$cut('2026-08-31T10:00:00Z'), $cut('2026-12-31T10:00:00Z'), $cut(PA_NOW), $cut('2028-08-30T10:00:00Z')]);
    assert_eq('2026-06-22T21:30:00.000000Z', ProjectAutoArchive::cutoff(_pa_at('2026-12-23T00:30:00+03:00')), 'counted in UTC');
});

it('auto-archive: status_changed_at moves on a real change only, in the web and in the API', function () {
    $s = _pa_setup(); $p = $s['services']['projects'];
    try {
        $old = '2026-01-01T00:00:00.000000Z';
        _pa_hold($s, $s['pid'], $old);
        $at  = fn() => $p->findById($s['pid'])['status_changed_at'];
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        $web = fn(array $b) => _de_with_body($b, fn() => _de_web_project($s)->update(_de_req('PATCH', '/x'), ['id' => $s['pid']]));
        $api = fn(array $b) => _de_with_body($b, fn() => _de_api($s, 'ProjectsHandler')->update(_de_req('PATCH', '/x'), ['id' => $s['pid']]))[0];

        $api(['status' => 'on_hold', 'name' => 'Same status']);
        $p->setPinned($s['pid'], true);
        assert_eq($old, $at(), 'saving the same status or pinning does not restart the count');

        $api(['status' => 'active']);
        assert_true($at() > $old, 'API change');
        _pa_hold($s, $s['pid'], $old);
        $s['pdo']->prepare("UPDATE projects SET status = 'archived' WHERE id = ?")->execute([$s['pid']]);
        $web(['status' => 'on_hold']);
        assert_eq('on_hold', _pa_status($s, $s['pid']), 'the web accepts on_hold');
        assert_true($at() > $old, 'web change');
    } finally { unset($_SERVER['CONTENT_TYPE']); _de_cleanup($s); }
});

it('auto-archive: page requests run it once a day; a failure never reaches the page', function () {
    $s = _pa_setup(); $p = $s['services']['projects'];
    try {
        assert_eq(0, $s['auto']->runIfStale(_pa_at(PA_NOW)));
        _pa_hold($s, $s['pid'], '2026-01-01T00:00:00.000000Z');
        assert_eq(0, $s['auto']->runIfStale(_pa_at(PA_NOW)->modify('+23 hours')), 'already done today');
        assert_eq(1, $s['auto']->runIfStale(_pa_at(PA_NOW)->modify('+24 hours')));

        // One project fails: the next one is still archived, the page gets 0, cron gets the error.
        [$bad, $good] = [$p->create('Bad', null, $s['bobId']), $p->create('Good', null, $s['bobId'])];
        foreach ([$bad, $good] as $id) _pa_hold($s, $id, '2026-01-01T00:00:00.000000Z');
        $s['pdo']->exec("CREATE TRIGGER boom BEFORE INSERT ON activity_log WHEN NEW.project_id = $bad BEGIN SELECT RAISE(ABORT, 'boom'); END");
        $log = ini_set('error_log', '/dev/null');
        assert_eq(0, $s['auto']->runIfStale(_pa_at(PA_NOW)->modify('+3 days')));
        assert_eq(['on_hold', 'archived'], [_pa_status($s, $bad), _pa_status($s, $good)], 'no archive without its history row');
        assert_true(!$s['pdo']->inTransaction());
        $threw = false;
        try { $s['auto']->run(_pa_at(PA_NOW)); } catch (PDOException) { $threw = true; }
        assert_true($threw, 'the CLI runner sees the failure');
        $s['pdo']->exec('DROP TABLE settings');
        assert_eq(0, $s['auto']->runIfStale(_pa_at(PA_NOW)));
        ini_set('error_log', (string)$log);
    } finally { _de_cleanup($s); }
});

it('auto-archive: a client project keeps its stage, amount, payments and history', function () {
    $s = _pa_setup();
    try {
        $stage = (int)_crm_stage($s, 'active')['id'];
        $pid = _crm_project($s, 'Client site', $stage, ['amount_minor' => 5000, 'currency' => 'EUR']);
        $crm = $s['crm']->findRaw($pid);
        $history = (int)$s['pdo']->query('SELECT COUNT(*) FROM crm_stage_history')->fetchColumn();
        _pa_hold($s, $pid, '2026-01-01T00:00:00.000000Z');
        assert_eq(1, $s['auto']->run(_pa_at(PA_NOW)));
        assert_eq('archived', _pa_status($s, $pid));
        assert_eq($crm, $s['crm']->findRaw($pid));
        assert_eq($history, (int)$s['pdo']->query('SELECT COUNT(*) FROM crm_stage_history')->fetchColumn());
        assert_true(is_array($s['crm']->findForViewer($pid, $s['admin'])), 'still opens');
    } finally { _de_cleanup($s); }
});

it('API status: known codes only, 422 for the rest', function () {
    $s = _pa_setup();
    try {
        $patch = fn(array $b) => _de_with_body($b, fn() => _de_api($s, 'ProjectsHandler')->update(_de_req('PATCH', '/x'), ['id' => $s['pid']]))[0];
        foreach (project_status_codes() as $code) assert_eq(200, $patch(['status' => $code])['status'], $code);
        foreach (['paused', '', 'ACTIVE', 1, ['active']] as $bad) {
            $r = $patch(['status' => $bad, 'name' => 'Nope']);
            assert_eq([422, 'invalid'], [$r['status'], json_decode($r['body'], true)['fields']['status']], json_encode($bad));
        }
        assert_eq(200, $patch(['status' => null])['status'], 'null = absent');
        $p = $s['services']['projects']->findById($s['pid']);
        assert_eq(['archived', 'Board'], [$p['status'], $p['name']]);
    } finally { _de_cleanup($s); }
});

it('dashboard feed shows an automatic archive as the system, not as the creator', function () {
    $m = new ReflectionMethod(\App\Controller\DashboardController::class, 'formatActivity');
    $c = (new ReflectionClass(\App\Controller\DashboardController::class))->newInstanceWithoutConstructor();
    $row = ['id' => 1, 'event' => ProjectAutoArchive::EVENT, 'actor_id' => 1, 'actor_name' => 'Bob', 'project_id' => 1,
        'project_name' => 'P', 'task_id' => null, 'comment_id' => null, 'summary' => '', 'meta' => null, 'created_at' => iso_now_utc()];
    assert_eq(t('activity.actor.system'), $m->invoke($c, $row)['actor_name']);
    assert_eq('Bob', $m->invoke($c, ['event' => 'task.created'] + $row)['actor_name']);
});
