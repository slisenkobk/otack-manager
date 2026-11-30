<?php
declare(strict_types=1);

// CRM C1: RolePolicy CRM rules (D2/D9/D10), project.stage_changed (event,
// activity, Telegram text), CrmEvents + hiding crm.finance.* from
// non-admins, and the D8 delete guard on the web and API paths.

require_once __DIR__ . '/crm_helpers.php';

use App\Events\TelegramListeners;
use App\Repository\{ActivityLogRepository, NotificationLogRepository};
use App\Service\{EventBus, NotificationLogger, RolePolicy, TelegramNotifier};

it('roles: canUseCrm admin+manager, finance and settings admin-only, project access by membership', function () {
    $s = _crm_setup();
    try {
        $admin = $s['admin']; $mgr = $s['manager']; $emp = $s['employee'];
        assert_eq([true, true, false], [RolePolicy::canUseCrm($admin), RolePolicy::canUseCrm($mgr), RolePolicy::canUseCrm($emp)]);
        assert_eq([true, false, false], [RolePolicy::canSeeCrmFinance($admin), RolePolicy::canSeeCrmFinance($mgr), RolePolicy::canSeeCrmFinance($emp)]);
        assert_eq([true, false, false], [RolePolicy::canManageCrmSettings($admin), RolePolicy::canManageCrmSettings($mgr), RolePolicy::canManageCrmSettings($emp)]);
        $pid = _crm_project($s, 'P');
        $m = $s['services']['members'];
        assert_true(RolePolicy::canAccessCrmProject($admin, $pid, $m));
        assert_true(!RolePolicy::canAccessCrmProject($mgr, $pid, $m), 'manager not a member');
        $m->add($pid, (int)$mgr['id'], 'member');
        $m->add($pid, (int)$emp['id'], 'member');
        assert_true(RolePolicy::canAccessCrmProject($mgr, $pid, $m));
        assert_true(!RolePolicy::canAccessCrmProject($emp, $pid, $m), 'employee never, even as member');
        assert_true(!RolePolicy::canAccessCrmProject([], $pid, $m));
    } finally { _de_cleanup($s); }
});

it('events: projectStageChanged fires project.stage_changed and logs activity without money', function () {
    $s = _crm_setup();
    try {
        $lead = _crm_stage($s, 'lead');
        $active = _crm_stage($s, 'active');
        $pid = _crm_project($s, 'Shop', null, ['amount_minor' => 123456]);
        $move = $s['crm']->moveToStage($pid, (int)$active['id'], null, (int)$s['admin']['id']);
        $s['de']->projectStageChanged($s['admin'], $pid, 'Shop', $move['from'], $move['to']);
        $fired = _de_fired($s, 'project.stage_changed');
        assert_eq(1, count($fired));
        assert_eq([$pid, 'Shop', $lead['name'], $active['name'], 'active', 'Owner'],
            [$fired[0]['project_id'], $fired[0]['name'], $fired[0]['from_stage'], $fired[0]['to_stage'], $fired[0]['to_phase'], $fired[0]['actor_name']]);
        assert_true(str_ends_with($fired[0]['url'], '/crm?project=' . $pid));
        $act = _de_activity($s, 'project.stage_changed');
        assert_eq($lead['name'] . ' → ' . $active['name'], $act[0]['summary']);
        assert_eq($pid, (int)$act[0]['project_id']);
        $meta = json_decode($act[0]['meta'], true);
        assert_eq([(int)$lead['id'], (int)$active['id'], 'active'], [$meta['from_stage_id'], $meta['to_stage_id'], $meta['to_phase']]);
        assert_true(!str_contains(json_encode($fired[0]) . $act[0]['meta'], '123456'), 'no amount anywhere');
    } finally { _de_cleanup($s); }
});

it('telegram: project.stage_changed message is escaped and links the card', function () {
    $s = _crm_setup();
    try {
        $bus = new EventBus();
        $logger = new NotificationLogger(new TelegramNotifier('', ''), new NotificationLogRepository($s['pdo']));
        (new TelegramListeners($logger))->register($bus);
        $bus->fire('project.stage_changed', ['project_id' => 3, 'name' => 'A & <B>', 'from_stage' => 'Lead', 'to_stage' => 'Offer <sent>',
            'to_phase' => 'lead', 'actor_name' => 'Ann', 'url' => 'https://x.test/crm?project=3']);
        $q = new ReflectionProperty($logger, 'queue');
        $q->setAccessible(true);
        $items = $q->getValue($logger);
        assert_eq('[CRM] <b>Ann</b> moved "A &amp; &lt;B&gt;" → Offer &lt;sent&gt;', $items[0]['text']);
        assert_eq('https://x.test/crm?project=3', $items[0]['url']);
        $q->setValue($logger, []);
    } finally { _de_cleanup($s); }
});

it('crm events: field changes split into crm.updated / crm.finance.*; finance rows hidden from non-admins', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'P', null, ['amount_minor' => 100]);
        $s['services']['members']->add($pid, (int)$s['manager']['id'], 'member');
        $ev = $s['crm_events'];
        $ev->projectEnrolled($s['admin'], $pid, _crm_stage($s, 'lead'));
        $changes = $s['crm']->update($pid, ['amount_minor' => 900, 'deadline' => '2027-01-01'], $s['admin']);
        $ev->fieldsChanged($s['admin'], $pid, $changes);
        $payId = $s['payments']->create($s['admin'], $pid, ['label' => 'Prepay', 'amount_minor' => 300]);
        $ev->payment($s['admin'], 'added', $s['payments']->findById($s['admin'], $payId));
        $remId = $s['reminders']->create($s['admin'], $pid, (int)$s['manager']['id'], 'Call back', '2026-12-01');
        $ev->reminder($s['admin'], 'added', $s['reminders']->findById($remId));

        assert_eq('deadline', _de_activity($s, 'crm.updated')[0]['summary']);
        $amount = _de_activity($s, 'crm.finance.amount_changed')[0];
        assert_eq(['amount_minor' => [100, 900]], json_decode($amount['meta'], true)['changes']);
        assert_eq('', $amount['summary'], 'no amounts in summaries');
        $pay = _de_activity($s, 'crm.finance.payment_added')[0];
        assert_eq([300, 'Prepay'], [json_decode($pay['meta'], true)['amount_minor'], $pay['summary']]);
        assert_eq('Call back', _de_activity($s, 'crm.reminder_added')[0]['summary']);
        assert_eq(1, count(_de_activity($s, 'crm.project_added')));

        $log = new ActivityLogRepository($s['pdo']);
        $mgrEvents = array_column($log->recentForUser((int)$s['manager']['id'], false, 50, 0, true), 'event');
        assert_true(in_array('crm.updated', $mgrEvents, true) && in_array('crm.reminder_added', $mgrEvents, true));
        assert_eq([], array_values(array_filter($mgrEvents, fn($e) => str_starts_with($e, 'crm.finance.'))), 'D9');
        $adminEvents = array_column($log->recentForUser((int)$s['admin']['id'], true, 50), 'event');
        assert_eq(2, count(array_filter($adminEvents, fn($e) => str_starts_with($e, 'crm.finance.'))));
        assert_eq(count($mgrEvents), $log->countForUser((int)$s['manager']['id'], false, true));
        try { $ev->payment($s['admin'], 'bogus', $s['payments']->findById($s['admin'], $payId)); throw new RuntimeException('no throw'); }
        catch (InvalidArgumentException $e) { /* expected */ }
    } finally { _de_cleanup($s); }
});

it('D8: lifecycle refuses to delete a client project with received payments; unpaid plans do not block', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'Paid');
        $pay = $s['payments']->create($s['admin'], $pid, ['label' => 'Prepay', 'amount_minor' => 300]);
        $s['payments']->setPaid($s['admin'], $pay, '2026-11-30');
        try { $s['services']['entity_lifecycle']->deleteProject($pid); throw new RuntimeException('no throw'); }
        catch (\App\Service\CrmRuleViolation $e) { assert_eq('crm_paid_payments', $e->reason); }
        assert_true($s['services']['projects']->findById($pid) !== null, 'nothing deleted');

        $s['payments']->setPaid($s['admin'], $pay, null);
        $s['services']['entity_lifecycle']->deleteProject($pid);
        assert_eq(null, $s['services']['projects']->findById($pid));
        assert_eq(0, (int)$s['pdo']->query('SELECT COUNT(*) FROM crm_payments')->fetchColumn(), 'cascade');
        assert_eq(0, (int)$s['pdo']->query('SELECT COUNT(*) FROM project_crm')->fetchColumn());
    } finally { _de_cleanup($s); }
});

it('D8: web delete answers 409 with a translated message, API 409 crm_paid_payments, no project.deleted event', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'Paid');
        $pay = $s['payments']->create($s['admin'], $pid, ['label' => 'Prepay', 'amount_minor' => 300]);
        $s['payments']->setPaid($s['admin'], $pay, '2026-11-30');

        [, $out] = _de_with_body([], fn() => _de_web_project($s)->delete(_de_req('POST', "/projects/$pid/delete"), ['id' => $pid]));
        $json = json_decode($out, true);
        assert_eq('crm_paid_payments', $json['code']);
        assert_eq(t('crm.error.delete_paid_payments'), $json['error']);

        [$res] = _de_with_body([], fn() => _de_api($s, 'ProjectsHandler')->destroy(_de_req('DELETE', "/api/v1/projects/$pid"), ['id' => $pid]));
        assert_eq(409, $res['status']);
        assert_eq('crm_paid_payments', json_decode($res['body'], true)['error']);
        assert_eq([], _de_fired($s, 'project.deleted'));
        assert_true($s['services']['projects']->findById($pid) !== null);

        // A plain project still deletes through the web path.
        [, $out] = _de_with_body([], fn() => _de_web_project($s)->delete(_de_req('POST', "/projects/{$s['pid']}/delete"), ['id' => $s['pid']]));
        assert_eq(['ok' => true], json_decode($out, true));
    } finally { _de_cleanup($s); }
});
