<?php
declare(strict_types=1);

// Dashboard feed: who sees rows without a project, form previews and API rows.

require_once __DIR__ . '/web_app_helpers.php';

use App\Service\RolePolicy;

/** Summaries $user gets; also checks that the counter agrees with the list. */
function _feed(array $s, array $user): array
{
    $log = new \App\Repository\ActivityLogRepository($s['pdo']);
    $flags = [RolePolicy::canUseCrm($user), RolePolicy::canViewFormsData($user)];
    $rows = $log->recentForUser((int)$user['id'], RolePolicy::isAdmin($user), 100, 0, ...$flags);
    assert_eq(count($rows), $log->countForUser((int)$user['id'], RolePolicy::isAdmin($user), ...$flags), 'counter');
    $out = array_column($rows, 'summary');
    sort($out);
    return $out;
}

it('rows without a project are private; form previews go to the form owner with Forms Data access', function () {
    $s = _crm_setup();
    try {
        $log = new \App\Repository\ActivityLogRepository($s['pdo']);
        [$mine] = _web_project($s, $s['manager'], 'Mine');
        [$other] = _web_project($s, $s['manager2'], 'Other');
        $s['services']['members']->add($mine, (int)$s['employee']['id'], 'member');
        $id = fn(string $k) => (int)$s[$k]['id'];

        $log->log('task.created', $id('manager'), $mine, null, 'in mine');
        $log->log('task.created', $id('manager2'), $other, null, 'in other');
        $log->log('project.deleted', $id('manager2'), null, null, 'deleted project');
        $log->log('link.created', $id('employee'), null, null, 'employee link');
        $log->log('form.submitted', $id('manager'), null, null, 'answers to manager');
        $log->log('form.submitted', $id('employee'), null, null, 'answers to employee');
        $log->log('api.tasks.index', $id('manager'), $mine, null, 'api in project');
        $log->log('api.ping', $id('admin'), null, null, 'api no project');

        assert_eq(['answers to manager', 'in mine'], _feed($s, $s['manager']));
        assert_eq(['deleted project', 'in other'], _feed($s, $s['manager2']));
        // Employees have no Forms Data section, even for a form of their own.
        assert_eq(['employee link', 'in mine'], _feed($s, $s['employee']));
        assert_eq(['answers to employee', 'answers to manager', 'deleted project', 'employee link', 'in mine', 'in other'], _feed($s, $s['admin']));
        assert_eq(8, (int)$s['pdo']->query('SELECT COUNT(*) FROM activity_log')->fetchColumn(), 'the audit trail is intact');
    } finally { _de_cleanup($s); }
});
