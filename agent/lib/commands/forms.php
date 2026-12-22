<?php
declare(strict_types=1);

// `otack forms | form <id> | form-create | form-update <id>` — included by
// agent/bin/otack inside its command switch and ends the process itself; uses
// that file's $client, $cfg, $cmd, $argvRest and the closure $managerOnly.
//
// Manager scope only: a form belongs to a person, not to a project, so the
// bot's projects.json allow-list could not bound it.

$managerOnly($cmd);

if ($cmd === 'forms') {
    if (count($argvRest) !== 1) { fail('usage: otack forms', 2); }
    $r = $client->get('/forms');
    if ($r['status'] !== 200) { fail('GET /forms returned ' . $r['status']); }
    out($r['json']);
}

$create  = $cmd === 'form-create';
$usageFm = "usage: otack $cmd" . ($create ? '' : ' <form-id>') . ($cmd === 'form' ? '' : '  (JSON on stdin)');
if (count($argvRest) !== ($create ? 1 : 2)) { fail($usageFm, 2); }
$id = $create ? null : positiveIntArg($argvRest[1], $usageFm);

if ($cmd === 'form') {
    $r = $client->get("/forms/$id");
    if ($r['status'] !== 200) { fail("GET /forms/$id returned " . $r['status']); }
    out($r['json']);
}

$raw  = (string)stream_get_contents(STDIN);
$form = json_decode($raw, true);
if (!is_array($form) || $form === [] || array_is_list($form)) { fail('stdin must be a JSON object describing the form'); }
// Checked decoded, so an escaped token (\u006ftk_…) is seen as well.
refuseSecrets($raw . "\n" . json_encode($form, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $cfg->secretValues(), 'the form');

$r = $create ? $client->post('/forms', $form) : $client->patch("/forms/$id", $form);
if ($r['status'] !== ($create ? 201 : 200)) {
    $fields = is_array($r['json']['fields'] ?? null) ? ' ' . json_encode($r['json']['fields'], JSON_UNESCAPED_UNICODE) : '';
    fail(($create ? 'POST /forms' : "PATCH /forms/$id") . ' returned ' . $r['status'] . $fields);
}
out($r['json']);
