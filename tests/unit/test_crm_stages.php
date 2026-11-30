<?php
declare(strict_types=1);

// CRM C1: stages (CRUD, last-lead guard, delete with card move), project
// types, stage history + durations, card positions.

require_once __DIR__ . '/crm_helpers.php';

use App\Repository\CrmStageHistoryRepository;
use App\Service\CrmRuleViolation;

function _crm_expect_violation(string $reason, callable $fn): void
{
    try { $fn(); } catch (CrmRuleViolation $e) { assert_eq($reason, $e->reason); return; }
    throw new RuntimeException("expected CrmRuleViolation($reason)");
}

it('crm stages: create appends, update whitelists, reorder, unknown phase rejected', function () {
    $s = _crm_setup();
    try {
        $id = $s['stages']->create('Extra', 'active', '#123456');
        $row = $s['stages']->findById($id);
        assert_eq(12, (int)$row['position']);
        $s['stages']->update($id, ['name' => 'Renamed', 'color' => '#000000', 'position' => 99, 'phase' => 'won']);
        $row = $s['stages']->findById($id);
        assert_eq(['Renamed', '#000000', 12, 'won'], [$row['name'], $row['color'], (int)$row['position'], $row['phase']]);
        $ids = array_map('intval', array_column($s['stages']->listAll(), 'id'));
        $s['stages']->reorder(array_reverse($ids));
        assert_eq($id, (int)$s['stages']->listAll()[0]['id']);
        try { $s['stages']->create('Bad', 'nope'); throw new RuntimeException('no throw'); }
        catch (InvalidArgumentException $e) { assert_true(str_contains($e->getMessage(), 'nope')); }
    } finally { _de_cleanup($s); }
});

it('crm stages: the last lead stage can be neither deleted nor moved out of lead', function () {
    $s = _crm_setup();
    try {
        $leads = array_values(array_filter($s['stages']->listAll(), fn($r) => $r['phase'] === 'lead'));
        foreach (array_slice($leads, 1) as $st) $s['stages']->delete((int)$st['id']);
        $last = (int)$leads[0]['id'];
        _crm_expect_violation('last_lead_stage', fn() => $s['stages']->delete($last));
        _crm_expect_violation('last_lead_stage', fn() => $s['stages']->update($last, ['phase' => 'active']));
        $s['stages']->update($last, ['name' => 'Still lead']);
        assert_eq('Still lead', $s['stages']->defaultStage()['name']);
        _crm_expect_violation('invalid_stage', fn() => $s['stages']->delete(999999));
    } finally { _de_cleanup($s); }
});

it('crm stages: delete moves cards in order, appends after target cards, writes history; needs a target', function () {
    $s = _crm_setup();
    try {
        $active = _crm_stage($s, 'active');
        $doomed = $s['stages']->create('Doomed', 'active');
        $a = _crm_project($s, 'A', $doomed);
        $b = _crm_project($s, 'B', $doomed);
        $t = _crm_project($s, 'T', (int)$active['id']);
        $pc = $s['stages']->projectCounts();
        assert_eq([1, 2], [$pc[(int)$active['id']], $pc[$doomed]]);

        _crm_expect_violation('stage_not_empty', fn() => $s['stages']->delete($doomed));
        _crm_expect_violation('invalid_stage', fn() => $s['stages']->delete($doomed, $doomed));
        _crm_expect_violation('invalid_stage', fn() => $s['stages']->delete($doomed, 999999));
        assert_true($s['stages']->findById($doomed) !== null, 'refused delete keeps the stage');

        assert_eq(2, $s['stages']->delete($doomed, (int)$active['id'], (int)$s['admin']['id']));
        assert_eq(null, $s['stages']->findById($doomed));
        $order = array_map(fn($r) => (int)$r['project_id'],
            array_values(array_filter($s['crm']->listForViewer($s['admin']), fn($r) => (int)$r['stage_id'] === (int)$active['id'])));
        assert_eq([$t, $a, $b], $order, 'moved cards land after the target card, old order kept');
        $h = $s['history']->listForProject($a);
        assert_eq(2, count($h));
        assert_eq([$doomed, (int)$active['id'], $active['name'], 'active'],
            [(int)$h[1]['from_stage_id'], (int)$h[1]['to_stage_id'], $h[1]['to_stage_name'], $h[1]['to_phase']]);
        // Empty stages delete without a target.
        $empty = $s['stages']->create('Empty', 'won');
        assert_eq(0, $s['stages']->delete($empty));
    } finally { _de_cleanup($s); }
});

it('crm stages: FK keeps a stage with cards from being deleted behind the repository', function () {
    $s = _crm_setup();
    try {
        $lead = _crm_stage($s, 'lead');
        _crm_project($s, 'A', (int)$lead['id']);
        $threw = false;
        try { $s['pdo']->prepare('DELETE FROM crm_stages WHERE id = ?')->execute([(int)$lead['id']]); }
        catch (PDOException $e) { $threw = true; }
        assert_true($threw, 'raw delete of a used stage violates the FK');
    } finally { _de_cleanup($s); }
});

it('crm types: create/rename/reorder/delete; delete leaves projects untyped', function () {
    $s = _crm_setup();
    try {
        $id = $s['types']->create('Audit');
        assert_eq(6, (int)$s['types']->findById($id)['position']);
        $s['types']->rename($id, 'SEO audit');
        $pid = _crm_project($s, 'Typed', null, ['type_id' => $id]);
        assert_eq('SEO audit', $s['crm']->findForViewer($pid, $s['admin'])['type_name']);
        $ids = array_map('intval', array_column($s['types']->listAll(), 'id'));
        $s['types']->reorder(array_reverse($ids));
        assert_eq($id, (int)$s['types']->listAll()[0]['id']);
        $s['types']->delete($id);
        assert_eq(null, $s['crm']->findRaw($pid)['type_id']);
    } finally { _de_cleanup($s); }
});

it('crm history: entry row on enroll, a row per real stage change, none for a same-stage reorder', function () {
    $s = _crm_setup();
    try {
        $lead = _crm_stage($s, 'lead');
        $active = _crm_stage($s, 'active');
        $pid = _crm_project($s, 'H');
        $h = $s['history']->listForProject($pid);
        assert_eq(1, count($h));
        assert_eq([null, (int)$lead['id'], 'lead', 'Owner'], [$h[0]['from_stage_id'], (int)$h[0]['to_stage_id'], $h[0]['to_phase'], $h[0]['actor_name']]);

        $r = $s['crm']->moveToStage($pid, (int)$lead['id'], 5.5, (int)$s['admin']['id']);
        assert_eq(false, $r['changed']);
        assert_eq(5.5, (float)$s['crm']->findRaw($pid)['stage_position']);
        assert_eq(1, count($s['history']->listForProject($pid)), 'reorder writes no history');

        $r = $s['crm']->moveToStage($pid, (int)$active['id'], null, (int)$s['admin']['id']);
        assert_eq([true, (int)$lead['id'], (int)$active['id']], [$r['changed'], (int)$r['from']['id'], (int)$r['to']['id']]);
        assert_eq(2, count($s['history']->listForProject($pid)));
        assert_eq(null, $s['crm']->moveToStage($pid, 999999, null, null), 'unknown stage');
        assert_eq(null, $s['crm']->moveToStage(999999, (int)$active['id'], null, null), 'not a client project');

        // Snapshot survives a rename of the stage.
        $s['stages']->update((int)$active['id'], ['name' => 'Renamed']);
        assert_eq($active['name'], $s['history']->listForProject($pid)[1]['to_stage_name']);
    } finally { _de_cleanup($s); }
});

it('crm history: durations computed in PHP, the open stage measured to now', function () {
    $rows = [
        ['to_stage_id' => 1, 'to_stage_name' => 'A', 'to_phase' => 'lead',   'created_at' => '2026-11-01T10:00:00.000000Z'],
        ['to_stage_id' => 2, 'to_stage_name' => 'B', 'to_phase' => 'active', 'created_at' => '2026-11-03T10:00:00.000000Z'],
    ];
    $d = CrmStageHistoryRepository::durations($rows, '2026-11-03T22:00:00.000000Z');
    assert_eq(2 * 86400, $d[0]['seconds']);
    assert_eq(false, $d[0]['open']);
    assert_eq([12 * 3600, true, 'active'], [$d[1]['seconds'], $d[1]['open'], $d[1]['phase']]);
    assert_eq([], CrmStageHistoryRepository::durations([], '2026-11-03T22:00:00Z'));
});

it('crm positions: new cards append with fractional steps, moves into a stage append at its end', function () {
    $s = _crm_setup();
    try {
        $lead = _crm_stage($s, 'lead');
        $active = _crm_stage($s, 'active');
        $a = _crm_project($s, 'A');
        $b = _crm_project($s, 'B');
        assert_eq(1024.0, (float)$s['crm']->findRaw($a)['stage_position']);
        assert_eq(2048.0, (float)$s['crm']->findRaw($b)['stage_position']);
        $c = _crm_project($s, 'C', (int)$active['id']);
        $s['crm']->moveToStage($a, (int)$active['id'], null, null);
        assert_eq(2048.0, (float)$s['crm']->findRaw($a)['stage_position'], 'after C (1024)');
        // Drop B between C and A using the shared position maths.
        $pos = \App\Repository\TaskRepository::computePosition(1024.0, 2048.0);
        $s['crm']->moveToStage($b, (int)$active['id'], $pos, null);
        $order = array_map(fn($r) => (int)$r['project_id'],
            array_values(array_filter($s['crm']->listForViewer($s['admin']), fn($r) => (int)$r['stage_id'] === (int)$active['id'])));
        assert_eq([$c, $b, $a], $order);
        assert_eq((int)$lead['id'], (int)$s['stages']->defaultStage()['id']);
    } finally { _de_cleanup($s); }
});
