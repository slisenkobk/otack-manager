<?php
declare(strict_types=1);

// Shared harness for test_crm_panel*.php: CrmProjectController with a testable abort + call helper.

require_once __DIR__ . '/crm_helpers.php';

use App\Controller\CrmProjectController;
use App\Http\Request;
use App\Repository\{CrmPanelQuery, CrmProjectQuery};
use App\Service\CrmPanelRenderer;

final class _CpAborted extends \RuntimeException {}
final class _CpController extends CrmProjectController
{
    protected function crmAbort(): void { throw new _CpAborted(); }
}

function _cp_ctl(array $s, ?array $user): _CpController
{
    $x = $s['services'];
    $pdo = $s['pdo'];
    $renderer = new CrmPanelRenderer(_de_view(), $s['crm'], new CrmPanelQuery($pdo), $s['stages'], $s['types'], $s['clients'],
        $s['contacts'], $s['payments'], $s['reminders'], $s['history'], $x['attachments']);
    return new _CpController(_de_view(), $user, $s['crm'], $x['members'], new CrmProjectQuery($pdo), $renderer,
        $s['contacts'], $s['payments'], $s['reminders'], $s['crm_events']);
}

/** @return array{0:int,1:array<string,mixed>,2:string} status + decoded JSON + raw output */
function _cp_call(array $s, ?array $user, string $action, array $body = [], array $params = []): array
{
    $c = _cp_ctl($s, $user);
    $req = new Request('POST', '/x', [], [], [], [], []);
    [, $out] = _de_with_body($body, function () use ($c, $action, $req, $params) {
        try { $c->$action($req, $params); } catch (_CpAborted $e) { /* answer already printed */ }
    });
    $json = json_decode($out, true) ?? [];
    $status = !isset($json['error']) ? 200 : match ($json['code'] ?? '') {
        'forbidden' => 403, 'not_found' => 404, 'last_lead_stage', 'stage_not_empty', 'crm_paid_payments', 'crm_payment_paid' => 409, default => 422,
    };
    return [$status, $json, $out];
}

function _cp_member(array $s, int $pid, array $user): void
{
    $s['services']['members']->add($pid, (int)$user['id'], 'member');
}

/** Project with task columns and two tasks (one open, one done). */
function _cp_tasks(array $s, int $pid): void
{
    $x = $s['services'];
    $x['columns']->seedDefaults($pid);
    $cols = $x['columns']->listForProject($pid);
    $open = null; $done = null;
    foreach ($cols as $c) {
        if ((int)$c['is_done'] === 1) $done ??= $c;
        elseif ((int)$c['is_backlog'] === 0) $open ??= $c;
    }
    $x['tasks']->create($pid, (int)$done['id'], 'Closed task', (int)$s['admin']['id']);
    $x['tasks']->create($pid, (int)$open['id'], 'Open task', (int)$s['admin']['id']);
}

/** @return list<string> event names in activity_log for a project, oldest first */
function _cp_events(array $s, int $pid): array
{
    $st = $s['pdo']->prepare('SELECT event FROM activity_log WHERE project_id = ? ORDER BY id ASC');
    $st->execute([$pid]);
    return array_column($st->fetchAll(\PDO::FETCH_ASSOC), 'event');
}
