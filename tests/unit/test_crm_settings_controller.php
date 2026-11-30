<?php
declare(strict_types=1);

// CRM C2: Settings → Pipeline tab JSON endpoints (CrmSettingsController):
// admin-only (D10), validation, rule violations → 409, delete with move_to,
// reorder, project types, and the tab render.

require_once __DIR__ . '/crm_helpers.php';

use App\Controller\CrmSettingsController;
use App\Http\Request;

/**
 * @return array{0:int,1:array<string,mixed>} HTTP status + decoded JSON. The CLI runner has
 * already sent output, so http_response_code() can't be read back; the status is derived
 * from the controller's error `code` (the documented code → status contract).
 */
function _cs_call(array $s, ?array $user, string $action, array $body = [], array $params = []): array
{
    $c = new CrmSettingsController(_de_view(), $user, $s['stages'], $s['types']);
    [, $out] = _de_with_body($body, fn() => $c->$action(new Request('POST', '/x', [], [], [], [], []), $params));
    $json = json_decode($out, true) ?? [];
    $status = !isset($json['error']) ? 200 : match ($json['code'] ?? '') {
        'forbidden' => 403, 'not_found' => 404, 'last_lead_stage', 'stage_not_empty' => 409, default => 422,
    };
    return [$status, $json];
}

it('manager and employee get 403 on every endpoint, nothing is written', function () {
    $s = _crm_setup();
    try {
        $before = count($s['stages']->listAll());
        $stage = _crm_stage($s, 'lead');
        $calls = [
            ['stageCreate', ['name' => 'X'], []], ['stageUpdate', ['name' => 'X'], ['id' => (string)$stage['id']]],
            ['stageReorder', ['ids' => []], []], ['stageDelete', [], ['id' => (string)$stage['id']]],
            ['typeCreate', ['name' => 'X'], []], ['typeRename', ['name' => 'X'], ['id' => '1']],
            ['typeReorder', ['ids' => []], []], ['typeDelete', [], ['id' => '1']],
        ];
        foreach ([$s['manager'], $s['employee']] as $u) {
            foreach ($calls as [$action, $body, $params]) {
                [$status, $json] = _cs_call($s, $u, $action, $body, $params);
                assert_eq(403, $status, $action);
                assert_eq('forbidden', $json['code'] ?? null, $action);
            }
        }
        assert_eq($before, count($s['stages']->listAll()));
        [$status] = _cs_call($s, null, 'stageCreate', ['name' => 'X']);
        assert_eq(403, $status, 'no user');
    } finally { _de_cleanup($s); }
});

it('stage create validates name, phase and colour; admin create returns the stage', function () {
    $s = _crm_setup();
    try {
        $a = $s['admin'];
        assert_eq(422, _cs_call($s, $a, 'stageCreate', ['name' => '  '])[0]);
        assert_eq('invalid_phase', _cs_call($s, $a, 'stageCreate', ['name' => 'X', 'phase' => 'nope'])[1]['code']);
        assert_eq('invalid_color', _cs_call($s, $a, 'stageCreate', ['name' => 'X', 'color' => 'red'])[1]['code']);
        [$st, $j] = _cs_call($s, $a, 'stageCreate', ['name' => ' Proposal ', 'phase' => 'active', 'color' => '#112233']);
        assert_eq(200, $st);
        assert_eq('Proposal', $j['stage']['name']);
        assert_eq('active', $j['stage']['phase']);
        assert_eq(0, $j['stage']['project_count']);
        assert_true($s['stages']->findById((int)$j['stage']['id']) !== null);
    } finally { _de_cleanup($s); }
});

it('stage update: rename, phase, colour; unknown id 404; empty name 422; last lead stage 409', function () {
    $s = _crm_setup();
    try {
        $a = $s['admin'];
        $lead = _crm_stage($s, 'lead');
        $p = ['id' => (string)$lead['id']];
        [$st, $j] = _cs_call($s, $a, 'stageUpdate', ['name' => 'Inbox', 'color' => '#abcdef'], $p);
        assert_eq(200, $st);
        assert_eq('Inbox', $j['stage']['name']);
        assert_eq('#abcdef', $j['stage']['color']);
        assert_eq(404, _cs_call($s, $a, 'stageUpdate', ['name' => 'X'], ['id' => '99999'])[0]);
        assert_eq(422, _cs_call($s, $a, 'stageUpdate', ['name' => ''], $p)[0]);
        assert_eq(422, _cs_call($s, $a, 'stageUpdate', [], $p)[0]);
        // only one lead stage exists in the seed → cannot switch its phase
        $leads = array_filter($s['stages']->listAll(), fn($r) => $r['phase'] === 'lead');
        if (count($leads) === 1) {
            [$st, $j] = _cs_call($s, $a, 'stageUpdate', ['phase' => 'won'], $p);
            assert_eq(409, $st);
            assert_eq('last_lead_stage', $j['code']);
        }
        [$st, $j] = _cs_call($s, $a, 'stageUpdate', ['phase' => 'on_hold'], ['id' => (string)_crm_stage($s, 'active')['id']]);
        assert_eq(200, $st);
        assert_eq('on_hold', $j['stage']['phase']);
    } finally { _de_cleanup($s); }
});

it('stage reorder accepts exactly the existing ids, rejects stale lists', function () {
    $s = _crm_setup();
    try {
        $a = $s['admin'];
        $ids = array_map('intval', array_column($s['stages']->listAll(), 'id'));
        $rev = array_reverse($ids);
        assert_eq(200, _cs_call($s, $a, 'stageReorder', ['ids' => $rev])[0]);
        assert_eq($rev, array_map('intval', array_column($s['stages']->listAll(), 'id')));
        assert_eq(422, _cs_call($s, $a, 'stageReorder', ['ids' => array_slice($ids, 1)])[0]);
        assert_eq(422, _cs_call($s, $a, 'stageReorder', ['ids' => array_merge($ids, [99999])])[0]);
        assert_eq(422, _cs_call($s, $a, 'stageReorder', [])[0]);
        assert_eq($rev, array_map('intval', array_column($s['stages']->listAll(), 'id')), 'unchanged after refusals');
    } finally { _de_cleanup($s); }
});

it('stage delete: empty ok; with projects needs move_to; move_to moves them; bad target 422; last lead 409', function () {
    $s = _crm_setup();
    try {
        $a = $s['admin'];
        $lead = _crm_stage($s, 'lead');
        $active = _crm_stage($s, 'active');
        $pid = _crm_project($s, 'P', (int)$active['id']);

        [$st, $j] = _cs_call($s, $a, 'stageDelete', [], ['id' => (string)$active['id']]);
        assert_eq(409, $st);
        assert_eq('stage_not_empty', $j['code']);
        assert_eq(422, _cs_call($s, $a, 'stageDelete', ['move_to' => $active['id']], ['id' => (string)$active['id']])[0], 'target = itself');
        assert_eq(422, _cs_call($s, $a, 'stageDelete', ['move_to' => 99999], ['id' => (string)$active['id']])[0]);
        assert_true($s['stages']->findById((int)$active['id']) !== null, 'nothing deleted yet');

        [$st, $j] = _cs_call($s, $a, 'stageDelete', ['move_to' => $lead['id']], ['id' => (string)$active['id']]);
        assert_eq(200, $st);
        assert_eq(1, $j['moved']);
        assert_eq(null, $s['stages']->findById((int)$active['id']));
        assert_eq((int)$lead['id'], (int)$s['crm']->findRaw($pid)['stage_id']);

        $new = _cs_call($s, $a, 'stageCreate', ['name' => 'Empty'])[1]['stage'];
        assert_eq(200, _cs_call($s, $a, 'stageDelete', [], ['id' => (string)$new['id']])[0]);
        assert_eq(404, _cs_call($s, $a, 'stageDelete', [], ['id' => (string)$new['id']])[0]);

        $leads = array_filter($s['stages']->listAll(), fn($r) => $r['phase'] === 'lead');
        if (count($leads) === 1) {
            [$st, $j] = _cs_call($s, $a, 'stageDelete', ['move_to' => _crm_stage($s, 'won')['id']], ['id' => (string)$lead['id']]);
            assert_eq(409, $st);
            assert_eq('last_lead_stage', $j['code']);
        }
    } finally { _de_cleanup($s); }
});

it('project types: create, rename, reorder, delete; validation and 404', function () {
    $s = _crm_setup();
    try {
        $a = $s['admin'];
        assert_eq(422, _cs_call($s, $a, 'typeCreate', ['name' => ' '])[0]);
        $t1 = _cs_call($s, $a, 'typeCreate', ['name' => 'Alpha'])[1]['type'];
        $t2 = _cs_call($s, $a, 'typeCreate', ['name' => 'Beta'])[1]['type'];
        assert_eq('Alpha', $t1['name']);
        [$st, $j] = _cs_call($s, $a, 'typeRename', ['name' => 'Gamma'], ['id' => (string)$t1['id']]);
        assert_eq(200, $st);
        assert_eq('Gamma', $j['type']['name']);
        assert_eq(422, _cs_call($s, $a, 'typeRename', ['name' => ''], ['id' => (string)$t1['id']])[0]);
        assert_eq(404, _cs_call($s, $a, 'typeRename', ['name' => 'X'], ['id' => '99999'])[0]);

        $all = array_map('intval', array_column($s['types']->listAll(), 'id'));
        $rev = array_reverse($all);
        assert_eq(200, _cs_call($s, $a, 'typeReorder', ['ids' => $rev])[0]);
        assert_eq($rev, array_map('intval', array_column($s['types']->listAll(), 'id')));
        assert_eq(422, _cs_call($s, $a, 'typeReorder', ['ids' => [(int)$t1['id']]])[0]);

        assert_eq(200, _cs_call($s, $a, 'typeDelete', [], ['id' => (string)$t2['id']])[0]);
        assert_eq(404, _cs_call($s, $a, 'typeDelete', [], ['id' => (string)$t2['id']])[0]);
    } finally { _de_cleanup($s); }
});

it('tab render lists stages with counts, phase options and both add forms', function () {
    $s = _crm_setup();
    try {
        $active = _crm_stage($s, 'active');
        _crm_project($s, 'P', (int)$active['id']);
        $c = new CrmSettingsController(_de_view(), $s['admin'], $s['stages'], $s['types']);
        $html = $c->renderTab();
        assert_true(str_contains($html, 'data-crm-settings'));
        assert_true(str_contains($html, 'data-id="' . $active['id'] . '"'));
        assert_true(str_contains($html, 'value="on_hold"'));
        assert_eq(2, substr_count($html, 'data-add'), 'stages + types add forms');
        assert_true(str_contains($html, 'data-tpl="stages"') && str_contains($html, 'data-tpl="types"'));
    } finally { _de_cleanup($s); }
});
