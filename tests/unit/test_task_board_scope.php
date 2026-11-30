<?php
declare(strict_types=1);

// GET /api/projects/{id}/columns/{cid}/tasks checks membership on {id}, so
// {cid} must belong to that project: a foreign column id returns 404.

require_once __DIR__ . '/domain_events_helpers.php';

function _tbs_list(array $s, int $projectId, int $columnId): array
{
    [, $out] = _de_with_body([], fn() =>
        _de_web_board($s)->listForColumn(_de_req('GET', '/api/x'), ['id' => $projectId, 'cid' => $columnId]));
    return (array)json_decode($out, true);
}

it('listForColumn returns the tasks of a column in the checked project', function () {
    $s = _de_setup();
    try {
        $out = _tbs_list($s, $s['pid'], (int)$s['todo']['id']);
        assert_true(!isset($out['error']), 'own column must not error');
        assert_true(str_contains(json_encode($out), 'Ship it'), 'own task listed');
    } finally { _de_cleanup($s); }
});

it('listForColumn refuses a column from another project', function () {
    $s = _de_setup();
    try {
        $x = $s['services'];
        $otherPid = $x['projects']->create('Other', null, (int)$s['admin']['id']);
        $x['columns']->seedDefaults($otherPid);
        $foreign = $x['columns']->listForProject($otherPid)[0];
        $x['tasks']->create($otherPid, (int)$foreign['id'], 'Secret task', (int)$s['admin']['id']);
        $out = _tbs_list($s, $s['pid'], (int)$foreign['id']);
        assert_eq('Not found', $out['error'] ?? null);
        assert_true(!str_contains(json_encode($out), 'Secret task'), 'foreign task must not leak');
    } finally { _de_cleanup($s); }
});
