<?php
declare(strict_types=1);

// `otack wiki | wiki-get | wiki-create | wiki-update | wiki-delete` — included by
// agent/bin/otack inside its command switch and ends the process itself; uses
// that file's $client, $cfg, $cmd, $argvRest and the closure $managerOnly.
//
// Manager scope only: a wiki page belongs to no project, so the bot's
// projects.json allow-list could not bound it.

$managerOnly($cmd);

$secrets = $cfg->secretValues();
foreach (array_slice($argvRest, 1) as $arg) { refuseSecrets((string)$arg, $secrets, 'an argument'); }

$failWith = function (string $request, array $r): never {
    $fields = is_array($r['json']['fields'] ?? null) ? ' ' . json_encode($r['json']['fields'], JSON_UNESCAPED_UNICODE) : '';
    $message = isset($r['json']['message']) ? ' ' . $r['json']['message'] : '';
    fail("$request returned " . $r['status'] . ($fields ?: $message));
};

if ($cmd === 'wiki') {
    $query = parseOpts(array_slice($argvRest, 1), ['q', 'category', 'tag']);
    out(['items' => $client->getAll('/wiki', $query + ['limit' => 100])]);
}

$create  = $cmd === 'wiki-create';
$usageWk = "usage: otack $cmd" . ($create ? ' --title <t> (body on stdin)' : ' <id|slug>');
$ref     = null;
if (!$create) {
    $ref = (string)($argvRest[1] ?? '');
    // The ref goes into the URL path: nothing but what a slug or an id can be.
    if (preg_match('/^[a-z0-9-]+$/D', $ref) !== 1) { fail($usageWk, 2); }
}

if ($cmd === 'wiki-get' || $cmd === 'wiki-delete') {
    if (count($argvRest) !== 2) { fail($usageWk, 2); }
    if ($cmd === 'wiki-get') {
        $r = $client->get("/wiki/$ref");
        if ($r['status'] !== 200) { $failWith("GET /wiki/$ref", $r); }
        out($r['json']);
    }
    $r = $client->delete("/wiki/$ref");
    if ($r['status'] !== 204) { $failWith("DELETE /wiki/$ref", $r); }
    out(['deleted' => $ref]);
}

$o = parseOpts(array_slice($argvRest, $create ? 1 : 2), $create ? ['title', 'category', 'tags'] : ['title', 'category', 'tags', 'base-version']);
if ($create && !isset($o['title'])) { fail($usageWk, 2); }
if (!$create && !isset($o['base-version'])) {
    fail('--base-version is required: the updated_at that wiki-get returned', 2);
}

$page = [];
if (isset($o['title'])) { $page['title'] = $o['title']; }
if (isset($o['category'])) { $page['category'] = ctype_digit($o['category']) ? (int)$o['category'] : $o['category']; }
if (isset($o['tags'])) { $page['tags'] = array_values(array_filter(array_map('trim', explode(',', $o['tags'])), fn($t) => $t !== '')); }
if (!$create) { $page['base_version'] = $o['base-version']; }

// The page text is optional: no pipe, or an empty one, leaves it alone.
$body = stream_isatty(STDIN) ? '' : (string)stream_get_contents(STDIN);
if ($body !== '') {
    if (!mb_check_encoding($body, 'UTF-8')) { fail('page body is not valid UTF-8 — refusing to send it'); }
    refuseSecrets($body, $secrets, 'the page body');
    $page['body_md'] = $body;
}

$r = $create ? $client->post('/wiki', $page) : $client->patch("/wiki/$ref", $page);
if ($r['status'] !== ($create ? 201 : 200)) { $failWith($create ? 'POST /wiki' : "PATCH /wiki/$ref", $r); }
out($r['json']);
