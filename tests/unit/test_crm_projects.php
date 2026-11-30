<?php
declare(strict_types=1);

// CRM C1: project_crm (enroll/update/visibility/finance stripping), the
// "new client project" factory, clients + contacts, payments, reminders.

require_once __DIR__ . '/crm_helpers.php';

use App\Repository\CrmReminderRepository;

it('crm project: enroll once, defaults, field validation, contact must belong to the client', function () {
    $s = _crm_setup();
    try {
        $client = $s['clients']->create(['name' => 'Acme'], (int)$s['admin']['id']);
        $other  = $s['clients']->create(['name' => 'Other'], (int)$s['admin']['id']);
        $c1 = $s['contacts']->create($client, ['name' => 'Ann']);
        $c2 = $s['contacts']->create($other, ['name' => 'Bob']);
        $pid = _crm_project($s, 'Site', null, ['client_id' => $client, 'contact_id' => $c1, 'amount_minor' => 150000,
            'currency' => 'eur', 'deadline' => '2026-12-24', 'url_live' => 'https://acme.test']);
        assert_true($s['crm']->isClientProject($pid));
        assert_true(!$s['crm']->enroll($pid, [], null, $s['admin']), 'second enroll is a no-op');
        $row = $s['crm']->findForViewer($pid, $s['admin']);
        assert_eq(['Acme', 'Ann', 150000, 'EUR', '2026-12-24', 'Site', 'lead'],
            [$row['client_name'], $row['contact_name'], (int)$row['amount_minor'], $row['currency'], $row['deadline'], $row['project_name'], $row['phase']]);

        foreach ([['currency' => 'GBP'], ['amount_minor' => -1], ['amount_minor' => '1.5'], ['deadline' => '2026-02-30'],
                  ['url_brief' => 'javascript:alert(1)'], ['contact_id' => $c2]] as $bad) {
            try { $s['crm']->update($pid, $bad, $s['admin']); throw new RuntimeException('accepted ' . json_encode($bad)); }
            catch (InvalidArgumentException $e) { /* expected */ }
        }
        // Changing the client clears a contact of the old client.
        $changes = $s['crm']->update($pid, ['client_id' => $other], $s['admin']);
        assert_eq([[$client, $other], [$c1, null]], [$changes['client_id'], $changes['contact_id']]);
        assert_eq([], $s['crm']->update($pid, ['client_id' => (string)$other, 'deadline' => '2026-12-24'], $s['admin']), 'no-op update');
        $changes = $s['crm']->update($pid, ['deadline' => '', 'url_live' => ''], $s['admin']);
        assert_eq([['2026-12-24', null], ['https://acme.test', null]], [$changes['deadline'], $changes['url_live']]);
    } finally { _de_cleanup($s); }
});

it('crm project: D9 — manager sees only member projects, never money; employee sees nothing', function () {
    $s = _crm_setup();
    try {
        $mine  = _crm_project($s, 'Mine', null, ['amount_minor' => 5000, 'currency' => 'USD']);
        $other = _crm_project($s, 'Other', null, ['amount_minor' => 7000]);
        $s['services']['members']->add($mine, (int)$s['manager']['id'], 'member');
        $s['services']['members']->add($mine, (int)$s['employee']['id'], 'member');

        assert_eq(2, count($s['crm']->listForViewer($s['admin'])));
        $list = $s['crm']->listForViewer($s['manager']);
        assert_eq([$mine], array_map(fn($r) => (int)$r['project_id'], $list));
        assert_true(!array_key_exists('amount_minor', $list[0]) && !array_key_exists('currency', $list[0]), 'no money keys for manager');
        assert_eq(null, $s['crm']->findForViewer($other, $s['manager']));
        $row = $s['crm']->findForViewer($mine, $s['manager']);
        assert_true($row !== null && !array_key_exists('amount_minor', $row));
        assert_eq([], $s['crm']->listForViewer($s['employee']));
        assert_eq(null, $s['crm']->findForViewer($mine, $s['employee']));

        // Manager edits: money silently dropped, the rest applied.
        $changes = $s['crm']->update($mine, ['amount_minor' => 1, 'currency' => 'EUR', 'deadline' => '2027-01-10'], $s['manager']);
        assert_eq(['deadline'], array_keys($changes));
        $raw = $s['crm']->findRaw($mine);
        assert_eq([5000, 'USD'], [(int)$raw['amount_minor'], $raw['currency']]);

        // Archived projects leave the board unless asked for.
        $s['services']['projects']->update($other, ['status' => 'archived']);
        assert_eq(1, count($s['crm']->listForViewer($s['admin'])));
        assert_eq(2, count($s['crm']->listForViewer($s['admin'], true)));
    } finally { _de_cleanup($s); }
});

it('crm project: "new project" makes the creator owner, seeds columns, lands on the first lead stage', function () {
    $s = _crm_setup();
    try {
        $pid = $s['crm_projects']->createClientProject($s['manager'], 'Lead X', ['amount_minor' => 999, 'deadline' => '2027-02-01']);
        $m = $s['services']['members'];
        assert_true($m->isOwner($pid, (int)$s['manager']['id']), 'creator is owner (A11)');
        assert_eq(4, count($s['services']['columns']->listForProject($pid)));
        $raw = $s['crm']->findRaw($pid);
        assert_eq([(int)_crm_stage($s, 'lead')['id'], 0, (int)$s['manager']['id'], '2027-02-01'],
            [(int)$raw['stage_id'], (int)$raw['amount_minor'], (int)$raw['owner_id'], $raw['deadline']], 'manager money dropped');
        assert_eq(1, count($s['history']->listForProject($pid)));

        $won = _crm_stage($s, 'won');
        $pid2 = $s['crm_projects']->createClientProject($s['admin'], 'Won Y', ['amount_minor' => 999], (int)$won['id']);
        assert_eq([999, (int)$won['id']], [(int)$s['crm']->findRaw($pid2)['amount_minor'], (int)$s['crm']->findRaw($pid2)['stage_id']]);

        $before = (int)$s['pdo']->query('SELECT COUNT(*) FROM projects')->fetchColumn();
        try { $s['crm_projects']->createClientProject($s['admin'], 'Bad', ['currency' => 'XYZ']); throw new RuntimeException('no throw'); }
        catch (InvalidArgumentException $e) { /* expected */ }
        assert_eq($before, (int)$s['pdo']->query('SELECT COUNT(*) FROM projects')->fetchColumn(), 'no orphan project');
    } finally { _de_cleanup($s); }
});

it('crm clients: scope by role, search (Unicode, case-insensitive), contacts primary, delete cascade', function () {
    $s = _crm_setup();
    try {
        $acme = $s['clients']->create(['name' => 'Acme', 'kind' => 'weird', 'tax_id' => ' PL123 ', 'website' => ''], (int)$s['admin']['id']);
        $zolw = $s['clients']->create(['name' => 'Żółw Sp. z o.o.', 'kind' => 'company'], (int)$s['admin']['id']);
        $own  = $s['clients']->create(['name' => 'Mgr own', 'kind' => 'person'], (int)$s['manager']['id']);
        $row = $s['clients']->findById($acme);
        assert_eq(['company', 'PL123', null], [$row['kind'], $row['tax_id'], $row['website']]);

        $pid = _crm_project($s, 'P', null, ['client_id' => $zolw]);
        assert_eq(3, count($s['clients']->listForViewer($s['admin'])));
        assert_eq(['Mgr own'], array_column($s['clients']->listForViewer($s['manager']), 'name'), 'own client only');
        $s['services']['members']->add($pid, (int)$s['manager']['id'], 'member');
        assert_eq(['Mgr own', 'Żółw Sp. z o.o.'], array_column($s['clients']->listForViewer($s['manager']), 'name'));
        assert_eq(null, $s['clients']->findForViewer($acme, $s['manager']));
        assert_true($s['clients']->findForViewer($zolw, $s['manager']) !== null);
        assert_eq([], $s['clients']->listForViewer($s['employee']));
        assert_eq(['Żółw Sp. z o.o.'], array_column($s['clients']->listForViewer($s['admin'], 'ŻÓŁ'), 'name'));
        assert_eq(['Acme'], array_column($s['clients']->listForViewer($s['admin'], 'pl12'), 'name'), 'tax id search');

        $a = $s['contacts']->create($zolw, ['name' => 'Ann', 'email' => ' a@x ']);
        $b = $s['contacts']->create($zolw, ['name' => 'Bob', 'phone' => '']);
        assert_eq([$a, $b], array_map('intval', array_column($s['contacts']->listForClient($zolw), 'id')), 'first is primary');
        $s['contacts']->setPrimary($zolw, $b);
        $list = $s['contacts']->listForClient($zolw);
        assert_eq([[$b, 1], [$a, 0]], array_map(fn($r) => [(int)$r['id'], (int)$r['is_primary']], $list));
        $s['contacts']->update($a, ['role' => 'CEO']);
        assert_eq(['CEO', 'a@x'], [$s['contacts']->findById($a)['role'], $s['contacts']->findById($a)['email']]);

        $s['crm']->update($pid, ['contact_id' => $a], $s['admin']);
        $s['clients']->update($zolw, ['notes' => 'VIP']);
        assert_eq('VIP', $s['clients']->findById($zolw)['notes']);
        $s['clients']->delete($zolw);
        assert_eq([], $s['contacts']->listForClient($zolw), 'contacts cascade');
        $raw = $s['crm']->findRaw($pid);
        assert_eq([null, null], [$raw['client_id'], $raw['contact_id']], 'project keeps running without client');
    } finally { _de_cleanup($s); }
});

it('crm payments: CRUD, setPaid, hasPaid, finance listing carries currency + phase', function () {
    $s = _crm_setup();
    try {
        $pid = _crm_project($s, 'Pay', (int)_crm_stage($s, 'active')['id'], ['currency' => 'EUR', 'amount_minor' => 1000]);
        $p1 = $s['payments']->create($s['admin'], $pid, ['label' => 'Prepayment', 'amount_minor' => 300, 'planned_date' => '2026-12-01']);
        $p2 = $s['payments']->create($s['admin'], $pid, ['label' => 'Final', 'amount_minor' => 700]);
        assert_eq([$p1, $p2], array_map('intval', array_column($s['payments']->listForProject($s['admin'], $pid), 'id')), 'undated last');
        assert_true(!$s['payments']->hasPaid($pid));
        $s['payments']->setPaid($s['admin'], $p1, '2026-11-30');
        assert_true($s['payments']->hasPaid($pid));
        $fin = $s['payments']->listAllForFinance($s['admin']);
        assert_eq(['EUR', 'active'], [$fin[0]['currency'], $fin[0]['phase']]);
        $s['payments']->setPaid($s['admin'], $p1, null);
        assert_true(!$s['payments']->hasPaid($pid));
        try { $s['payments']->update($s['admin'], $p2, ['paid_date' => '30.11.2026']); throw new RuntimeException('no throw'); }
        catch (InvalidArgumentException $e) { /* expected */ }
        $s['payments']->update($s['admin'], $p2, ['label' => 'Rest', 'amount_minor' => 650, 'note' => '']);
        $row = $s['payments']->findById($s['admin'], $p2);
        assert_eq(['Rest', 650, null], [$row['label'], (int)$row['amount_minor'], $row['note']]);
        $s['payments']->delete($s['admin'], $p2);
        assert_eq(1, count($s['payments']->listForProject($s['admin'], $pid)));
    } finally { _de_cleanup($s); }
});

it('crm reminders: next action = earliest open, done/reopen, user widget window, urgency', function () {
    $s = _crm_setup();
    try {
        $a = _crm_project($s, 'A');
        $b = _crm_project($s, 'B');
        $uid = (int)$s['manager']['id'];
        $s['services']['members']->add($a, $uid, 'member');
        $r1 = $s['reminders']->create($s['admin'], $a, $uid, 'Call', '2026-12-05');
        $r2 = $s['reminders']->create($s['admin'], $a, $uid, 'Mail', '2026-12-01');
        $r3 = $s['reminders']->create($s['admin'], $b, (int)$s['admin']['id'], 'Offer', '2026-11-20');
        $next = $s['reminders']->nextOpenForProjects([$a, $b, $b]);
        assert_eq([$r2, $r3], [(int)$next[$a]['id'], (int)$next[$b]['id']]);
        $s['reminders']->setDone($r2, true);
        assert_eq($r1, (int)$s['reminders']->nextOpenForProjects([$a])[$a]['id']);
        assert_eq([$r1, $r2], array_map('intval', array_column($s['reminders']->listForProject($a), 'id')), 'open first');
        assert_eq([$r1], array_map('intval', array_column($s['reminders']->listOpenForUser($uid, '2026-12-07'), 'id')));
        assert_eq([], $s['reminders']->listOpenForUser($uid, '2026-12-04'));
        $s['reminders']->setDone($r2, false);
        assert_eq('A', $s['reminders']->listOpenForUser($uid, '2026-12-04')[0]['project_name']);
        $s['reminders']->delete($r3);
        assert_eq([], $s['reminders']->nextOpenForProjects([$b]));
        assert_eq([], $s['reminders']->nextOpenForProjects([]));

        assert_eq(['level' => 'today', 'days' => 0], CrmReminderRepository::urgency('2026-11-30', '2026-11-30'));
        assert_eq(['level' => 'overdue', 'days' => 3], CrmReminderRepository::urgency('2026-11-27', '2026-11-30'));
        assert_eq(['level' => 'later', 'days' => 2], CrmReminderRepository::urgency('2026-12-02', '2026-11-30'));
    } finally { _de_cleanup($s); }
});
