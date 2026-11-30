<?php
declare(strict_types=1);

// CRM C1 review fixes: role-gated activity feed, canonical `phase` key into
// CrmFinance, archived money kept, field validation by viewer, reminder and
// payment guards, name rules, delete wording, rollback of a failed create.

require_once __DIR__ . '/crm_helpers.php';

use App\Repository\{ActivityLogRepository, CrmPaymentRepository, ProjectCrmRepository, SettingsRepository};
use App\Service\{CrmFinance, CrmRuleViolation, Updater};

function _crg_violation(string $reason, callable $fn): void
{
    try { $fn(); } catch (CrmRuleViolation $e) { assert_eq($reason, $e->reason); return; }
    throw new RuntimeException("expected CrmRuleViolation($reason)");
}
function _crg_invalid(callable $fn, string $label = ''): void
{
    try { $fn(); } catch (InvalidArgumentException $e) { return; }
    throw new RuntimeException('expected InvalidArgumentException ' . $label);
}
/** Dashboard "more activity" JSON as $user sees it. */
function _crg_feed(array $s, array $user): array
{
    $store = [];
    $c = new \App\Controller\DashboardController(_de_view(), $user, $s['services']['projects'], $s['services']['tasks'],
        new ActivityLogRepository($s['pdo']), new Updater(new SettingsRepository($s['pdo'])), new \App\Http\Csrf($store));
    [, $out] = _de_with_body([], fn() => $c->moreActivity(new \App\Http\Request('GET', '/x', ['offset' => '0'], [], [], [], []), []));
    return array_column(json_decode($out, true)['items'], 'event');
}

it('HIGH-1 feed: employee sees no pipeline rows, manager no money rows, admin all (repo + DashboardController)', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P');
        foreach (['manager', 'employee'] as $k) $s['services']['members']->add($pid, (int)$s[$k]['id'], 'member');
        $move = $s['crm']->moveToStage($pid, (int)_crm_stage($s, 'active')['id'], null, (int)$s['admin']['id']);
        $s['de']->projectStageChanged($s['admin'], $pid, 'P', $move['from'], $move['to']);
        $remId = $s['reminders']->create($s['admin'], $pid, (int)$s['manager']['id'], 'Secret call', '2026-12-01');
        $s['crm_events']->reminder($s['admin'], 'added', $s['reminders']->findById($remId));
        $s['crm_events']->fieldsChanged($s['admin'], $pid, ['amount_minor' => [0, 5]]);
        (new ActivityLogRepository($s['pdo']))->log(['event' => 'task.created', 'actor_id' => (int)$s['admin']['id'], 'project_id' => $pid]);

        $log = new ActivityLogRepository($s['pdo']);
        $emp = array_column($log->recentForUser((int)$s['employee']['id'], false, 50), 'event');
        assert_eq(['task.created'], $emp, 'default (no CRM) hides crm.* and project.stage_changed');
        assert_eq(1, $log->countForUser((int)$s['employee']['id'], false));
        $mgr = array_column($log->recentForUser((int)$s['manager']['id'], false, 50, 0, true), 'event');
        sort($mgr);
        assert_eq(['crm.reminder_added', 'project.stage_changed', 'task.created'], $mgr);
        assert_eq(3, $log->countForUser((int)$s['manager']['id'], false, true));

        assert_eq(['task.created'], _crg_feed($s, $s['employee']));
        $viaMgr = _crg_feed($s, $s['manager']);
        assert_true(in_array('crm.reminder_added', $viaMgr, true) && !in_array('crm.finance.amount_changed', $viaMgr, true));
        assert_true(in_array('crm.finance.amount_changed', _crg_feed($s, $s['admin']), true));
    } finally { _de_cleanup($s); }
});

it('HIGH-2/MED-3 finance: real repo rows into CrmFinance; parked phases out; archived money kept', function () {
    $s = _crm_setup();
    try {
        $active = _crm_project($s, 'A', (int)_crm_stage($s, 'active')['id'], ['amount_minor' => 1000, 'currency' => 'PLN']);
        _crm_project($s, 'L', (int)_crm_stage($s, 'lead')['id'], ['amount_minor' => 70, 'currency' => 'EUR']);
        _crm_project($s, 'H', (int)_crm_stage($s, 'on_hold')['id'], ['amount_minor' => 300, 'currency' => 'PLN']);
        _crm_project($s, 'X', (int)_crm_stage($s, 'lost')['id'], ['amount_minor' => 99999, 'currency' => 'PLN']);
        $arch = _crm_project($s, 'Arch', (int)_crm_stage($s, 'won')['id'], ['amount_minor' => 500, 'currency' => 'USD']);
        $today = CrmFinance::today();
        $pay = $s['payments']->create($s['admin'], $arch, ['label' => 'Final', 'amount_minor' => 500]);
        $s['payments']->setPaid($s['admin'], $pay, $today);
        $s['services']['projects']->update($arch, ['status' => 'archived']);

        $board = $s['crm']->listForViewer($s['admin']);
        assert_true(array_key_exists('phase', $board[0]) && !array_key_exists('stage_phase', $board[0]), 'canonical key');
        assert_eq(['EUR' => 70, 'PLN' => 1000], CrmFinance::totalsByCurrency($board));
        $payments = $s['payments']->listAllForFinance($s['admin']);
        $r = CrmFinance::summary($board, $payments, $today);
        assert_eq(['PLN' => 1000], $r['active']);
        assert_eq(['EUR' => 70], $r['potential']);
        assert_eq(['count' => 1, 'sums' => ['PLN' => 300]], $r['on_hold']);
        assert_eq(['USD' => 500], $r['received_this_month'], 'archived project is not on the board, its money still counts');

        $fin = $s['crm']->listForFinance($s['admin']);
        assert_eq(5, count($fin), 'archived included');
        $r2 = CrmFinance::summary($fin, $payments, $today);
        assert_eq($r['active'], $r2['active'], 'archived rows stay out of pipeline tiles');
        assert_eq(['USD' => 500], $r2['received_this_month']);
        _crg_violation('forbidden', fn() => $s['crm']->listForFinance($s['manager']));
        assert_true($active > 0);
    } finally { _de_cleanup($s); }
});

it('MED-4/LOW-13 fields: client by viewer scope, ids must exist, owner admin or member, garbage rejected', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P');
        $s['services']['members']->add($pid, (int)$s['manager']['id'], 'member');
        $foreign = $s['clients']->create(['name' => 'Not yours'], (int)$s['admin']['id']);
        $own = $s['clients']->create(['name' => 'Mine'], (int)$s['manager']['id']);
        _crg_invalid(fn() => $s['crm']->update($pid, ['client_id' => $foreign], $s['manager']), 'foreign client');
        assert_eq(['client_id'], array_keys($s['crm']->update($pid, ['client_id' => $own], $s['manager'])));
        assert_eq('Not yours', $s['clients']->findById($foreign)['name']);
        $s['crm']->update($pid, ['client_id' => $foreign], $s['admin']);

        foreach ([['client_id' => 999999], ['type_id' => 999999], ['owner_id' => 999999], ['client_id' => 'abc'],
                  ['type_id' => '1.5'], ['owner_id' => -3], ['contact_id' => true],
                  ['owner_id' => (int)$s['manager2']['id']], ['owner_id' => (int)$s['employee']['id']]] as $bad) {
            _crg_invalid(fn() => $s['crm']->update($pid, $bad, $s['admin']), json_encode($bad));
        }
        $s['services']['members']->add($pid, (int)$s['employee']['id'], 'member');
        assert_eq(['owner_id'], array_keys($s['crm']->update($pid, ['owner_id' => (string)$s['employee']['id']], $s['admin'])), 'member may own');
        $s['crm']->update($pid, ['owner_id' => (int)$s['admin']['id']], $s['admin']);
        assert_eq([[(int)$s['admin']['id'], null]], array_values($s['crm']->update($pid, ['owner_id' => ''], $s['admin'])), "'' clears");

        // enroll validates the same way (and drops money for non-finance actors).
        $p2 = $s['services']['projects']->create('P2', null, (int)$s['manager']['id']);
        $s['services']['members']->add($p2, (int)$s['manager']['id'], 'owner');
        $hidden = $s['clients']->create(['name' => 'Hidden'], (int)$s['admin']['id']);
        _crg_invalid(fn() => $s['crm']->enroll($p2, ['client_id' => $hidden], null, $s['manager']), 'enroll foreign client');
        assert_true(!$s['crm']->isClientProject($p2), 'nothing written');
        assert_true($s['crm']->enroll($p2, ['client_id' => $own, 'amount_minor' => 77], null, $s['manager']));
        assert_eq(0, (int)$s['crm']->findRaw($p2)['amount_minor']);
    } finally { _de_cleanup($s); }
});

it('MED-5 reminders: author and recipient need CRM access to the project; Dashboard list re-checks it', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P');
        $plain = $s['services']['projects']->create('Plain', null, (int)$s['admin']['id']);
        $mgr = (int)$s['manager']['id'];
        $m = $s['services']['members'];
        $m->add($pid, (int)$s['employee']['id'], 'member');
        _crg_violation('forbidden', fn() => $s['reminders']->create($s['manager'], $pid, $mgr, 'x', '2026-12-01'));
        _crg_invalid(fn() => $s['reminders']->create($s['admin'], $pid, $mgr, 'x', '2026-12-01'), 'non-member recipient');
        $m->add($pid, $mgr, 'member');
        _crg_violation('forbidden', fn() => $s['reminders']->create($s['employee'], $pid, $mgr, 'x', '2026-12-01'));
        _crg_invalid(fn() => $s['reminders']->create($s['manager'], $pid, (int)$s['employee']['id'], 'x', '2026-12-01'), 'employee recipient');
        _crg_invalid(fn() => $s['reminders']->create($s['manager'], $pid, $mgr, '  ', '2026-12-01'), 'empty text');
        _crg_violation('forbidden', fn() => $s['reminders']->create($s['admin'], $plain, (int)$s['admin']['id'], 'x', '2026-12-01'));

        $s['reminders']->create($s['manager'], $pid, $mgr, 'Call', '2026-12-01');
        $s['reminders']->create($s['manager'], $pid, (int)$s['admin']['id'], 'For admin', '2026-12-01');
        assert_eq(1, count($s['reminders']->listOpenForUser($mgr, '2026-12-31')));
        $m->remove($pid, $mgr);
        assert_eq([], $s['reminders']->listOpenForUser($mgr, '2026-12-31'), 'removed from the project');
        $m->add($pid, $mgr, 'member');
        $s['pdo']->prepare("UPDATE users SET role = 'employee' WHERE id = ?")->execute([$mgr]);
        assert_eq([], $s['reminders']->listOpenForUser($mgr, '2026-12-31'), 'demoted to employee');
        assert_eq(1, count($s['reminders']->listOpenForUser((int)$s['admin']['id'], '2026-12-31')));
    } finally { _de_cleanup($s); }
});

it('LOW-6 payments refuse non-admins on every money method; raw finder is explicit', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P');
        $id = $s['payments']->create($s['admin'], $pid, ['label' => 'A', 'amount_minor' => 1]);
        $p = $s['payments'];
        foreach ([fn($u) => $p->listForProject($u, $pid), fn($u) => $p->listAllForFinance($u), fn($u) => $p->findById($u, $id),
                  fn($u) => $p->create($u, $pid, ['label' => 'B']), fn($u) => $p->update($u, $id, ['label' => 'C']),
                  fn($u) => $p->setPaid($u, $id, '2026-11-30'), fn($u) => $p->delete($u, $id)] as $call) {
            _crg_violation('forbidden', fn() => $call($s['manager']));
            _crg_violation('forbidden', fn() => $call([]));
        }
        assert_eq('A', $p->findById($s['admin'], $id)['label'], 'untouched');
        assert_true(!method_exists(ProjectCrmRepository::class, 'find') && method_exists(ProjectCrmRepository::class, 'findRaw'));
    } finally { _de_cleanup($s); }
});

it('LOW-7 delete refusal: neutral text for a non-finance owner, payments wording for admin', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'Paid');
        $s['services']['members']->add($pid, (int)$s['manager']['id'], 'owner');
        $pay = $s['payments']->create($s['admin'], $pid, ['label' => 'A', 'amount_minor' => 1]);
        $s['payments']->setPaid($s['admin'], $pay, '2026-11-30');
        $x = $s['services'];
        $web = new \App\Controller\ProjectController(_de_view(), $s['manager'],
            $x['projects'], $x['members'], $x['columns'], $x['tasks'], $x['tags'], $x['users'],
            $x['comments'], $x['attachments'], $x['entity_lifecycle'], $s['de'], $s['pdo'], $x['task_participants']);
        [, $out] = _de_with_body([], fn() => $web->delete(_de_req('POST', "/projects/$pid/delete"), ['id' => $pid]));
        $json = json_decode($out, true);
        assert_eq([t('crm.error.delete_refused'), 'crm_paid_payments'], [$json['error'], $json['code']]);
        assert_true(!str_contains($json['error'], 'pay'), 'no finance hint');
        [, $out] = _de_with_body([], fn() => _de_web_project($s)->delete(_de_req('POST', "/projects/$pid/delete"), ['id' => $pid]));
        assert_eq(t('crm.error.delete_paid_payments'), json_decode($out, true)['error']);
    } finally { _de_cleanup($s); }
});

it('LOW-8 openapi documents the 409 crm_paid_payments on DELETE /projects/{id}', function () {
    $yaml = (string)file_get_contents(APP_ROOT . '/docs/openapi.yaml');
    $start = strpos($yaml, "  /projects/{id}:\n");
    $block = substr($yaml, $start, strpos($yaml, "  /projects/{id}/pin:") - $start);
    $del = substr($block, strpos($block, '    delete:'));
    assert_true(str_contains($del, "'409': { \$ref: '#/components/responses/Conflict' }") && str_contains($del, 'crm_paid_payments'));
    assert_true(str_contains((string)file_get_contents(APP_ROOT . '/docs/API.md'), '`409 crm_paid_payments`'));
});

it('LOW-9/10 stage phase must be a real phase; stage and type names trimmed, required, capped at 120', function () {
    $s = _crm_setup();
    try {
        $id = $s['stages']->create('  Extra  ', 'active');
        assert_eq('Extra', $s['stages']->findById($id)['name']);
        foreach ([['phase' => null], ['phase' => ''], ['phase' => 'LEAD'], ['name' => '   ']] as $bad) {
            _crg_invalid(fn() => $s['stages']->update($id, $bad), json_encode($bad));
        }
        assert_eq('active', $s['stages']->findById($id)['phase']);
        _crg_invalid(fn() => $s['stages']->create(''), 'empty stage');
        $s['stages']->update($id, ['name' => str_repeat('ж', 130)]);
        assert_eq(120, mb_strlen($s['stages']->findById($id)['name']));

        _crg_invalid(fn() => $s['types']->create(" \t"), 'empty type');
        $t = $s['types']->create(' Audit ');
        assert_eq('Audit', $s['types']->findById($t)['name']);
        _crg_invalid(fn() => $s['types']->rename($t, ''), 'empty rename');
        $s['types']->rename($t, str_repeat('é', 200));
        assert_eq(120, mb_strlen($s['types']->findById($t)['name']));
    } finally { _de_cleanup($s); }
});

it('LOW-11 client project_count for a manager counts only their projects', function () {
    $s = _crm_setup();
    try {
        $c = $s['clients']->create(['name' => 'Shared'], (int)$s['admin']['id']);
        $a = _crm_project($s, 'A', null, ['client_id' => $c]);
        _crm_project($s, 'B', null, ['client_id' => $c]);
        $s['services']['members']->add($a, (int)$s['manager']['id'], 'member');
        assert_eq(2, (int)$s['clients']->listForViewer($s['admin'])[0]['project_count']);
        $mgr = $s['clients']->listForViewer($s['manager'], 'sha');
        assert_eq([1, 'Shared'], [(int)$mgr[0]['project_count'], $mgr[0]['name']]);
    } finally { _de_cleanup($s); }
});

it('LOW-12 a failed "new project" leaves no project, members, columns or crm row', function () {
    $s = _crm_setup();
    try {
        $count = fn(string $t) => (int)$s['pdo']->query("SELECT COUNT(*) FROM $t")->fetchColumn();
        $before = [$count('projects'), $count('project_members'), $count('task_columns'), $count('project_crm')];
        foreach ([[[], 999999], [['type_id' => 999999], null], [['owner_id' => (int)$s['manager2']['id']], null]] as [$fields, $stage]) {
            try { $s['crm_projects']->createClientProject($s['admin'], 'Bad', $fields, $stage); throw new RuntimeException('no throw'); }
            catch (CrmRuleViolation | InvalidArgumentException $e) { /* expected */ }
        }
        assert_eq($before, [$count('projects'), $count('project_members'), $count('task_columns'), $count('project_crm')]);
    } finally { _de_cleanup($s); }
});
