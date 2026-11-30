<?php
declare(strict_types=1);

// Shared harness for test_crm_board*.php: controller with a testable abort, call helper.

require_once __DIR__ . '/crm_helpers.php';

use App\Controller\CrmBoardController;
use App\Http\Request;
use App\Repository\CrmProjectQuery;

final class _CbAborted extends \RuntimeException {}
final class _CbController extends CrmBoardController
{
    protected function crmAbort(): void { throw new _CbAborted(); }
}

function _cb_ctl(array $s, ?array $user): _CbController
{
    $x = $s['services'];
    return new _CbController(_de_view(), $user, $s['crm'], $x['members'], new CrmProjectQuery($s['pdo']), $s['stages'],
        $s['types'], $s['clients'], $x['projects'], $x['users'], $s['crm_projects'], $s['de'], $s['crm_events']);
}

/** @return array{0:int,1:array<string,mixed>} status (derived from the error code) + decoded JSON */
function _cb_call(array $s, ?array $user, string $action, array $body = [], array $params = [], array $query = []): array
{
    $c = _cb_ctl($s, $user);
    $req = new Request('POST', '/x', $query, [], [], [], []);
    [, $out] = _de_with_body($body, function () use ($c, $action, $req, $params) {
        try { $c->$action($req, $params); } catch (_CbAborted $e) { /* answer already printed */ }
    });
    $json = json_decode($out, true) ?? [];
    $status = !isset($json['error']) ? 200 : match ($json['code'] ?? '') {
        'forbidden' => 403, 'not_found' => 404, 'last_lead_stage', 'stage_not_empty', 'crm_paid_payments' => 409, default => 422,
    };
    return [$status, $json, $out];
}

function _cb_member(array $s, int $pid, array $user): void
{
    $s['services']['members']->add($pid, (int)$user['id'], 'member');
}
