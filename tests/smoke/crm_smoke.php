<?php
declare(strict_types=1);

// CRM end-to-end smoke over HTTP: migrate → `php -S` → admin and manager
// walk the pipeline (pages + JSON writes) → no 5xx, no error page, nothing
// new in data/errors.log. Runs on whatever DB_DSN/DB_USER/DB_PASSWORD the
// environment gives (CI: MySQL 8 service); without DB_DSN it uses a
// throw-away SQLite file.
//
//   php tests/smoke/crm_smoke.php            (SMOKE_PORT, default 8150)

if (PHP_SAPI !== 'cli') exit(1);

$root = dirname(__DIR__, 2);
require __DIR__ . '/crm_lib.php';

$port = (int)(getenv('SMOKE_PORT') ?: 8150);
$tmp = sys_get_temp_dir() . '/otack-crm-smoke-' . getmypid();
@mkdir($tmp, 0777, true);
$env = smoke_env($root, $port, $tmp);
$serverLog = $tmp . '/server.log';
$errLog = $root . '/data/errors.log';
clearstatcache();
$errOffset = is_file($errLog) ? (int)filesize($errLog) : 0;
$pid = 0;

$cleanup = function () use (&$pid, $env, $tmp): void {
    smoke_server_stop($pid);
    $pid = 0;
    if ($env['__SQLITE'] !== '') foreach (['', '-wal', '-shm'] as $s) @unlink($env['__SQLITE'] . $s);
    @unlink($tmp . '/config.json');
    // Keep the php -S log only when something failed.
    if (!$GLOBALS['smoke']['fail']) { @unlink($tmp . '/server.log'); @rmdir($tmp); }
};
register_shutdown_function($cleanup);
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGINT, SIGTERM] as $sig) pcntl_signal($sig, function (int $s) use ($cleanup) { $cleanup(); exit(128 + $s); });
}

$dsnShown = preg_replace('/password=[^;]*/i', 'password=***', $env['DB_DSN']);
echo "CRM smoke — $dsnShown, port $port\n";

// ── 1. migrations ────────────────────────────────────────────────────────
[$code, $out] = smoke_run([PHP_BINARY, $root . '/bin/migrate.php'], $env, $root);
echo '  migrate: ' . trim(strtok($out, "\n") ?: '') . "\n";
if ($code !== 0) { echo $out; smoke_gh_error('migrate failed: ' . $out); exit(1); }

require $root . '/system/bootstrap.php';
$pdo = \App\Database\Connection::openFromEnv();
$now = fn(string $mod = 'now') => (new DateTimeImmutable($mod, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
$day = fn(string $mod) => (new DateTimeImmutable($mod))->format('Y-m-d');

// ── 2. users (seeded the way the api suite does: straight rows) ──────────
$tag = bin2hex(random_bytes(3));
$pass = 'smoke-pass-' . $tag;
$mkUser = function (string $role, string $name) use ($pdo, $pass, $tag, $now): array {
    $email = "smoke-$role-$tag@example.test";
    $pdo->prepare('INSERT INTO users (email, password_hash, name, role, status, created_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$email, password_hash($pass, PASSWORD_BCRYPT), $name, $role, 'approved', $now()]);
    return ['id' => (int)$pdo->lastInsertId(), 'email' => $email];
};
$adminU = $mkUser('admin', 'Smoke Admin');
$managerU = $mkUser('manager', 'Smoke Manager');

$stages = $pdo->query('SELECT id, phase FROM crm_stages ORDER BY position, id')->fetchAll(PDO::FETCH_ASSOC);
$byPhase = [];
foreach ($stages as $s) $byPhase[$s['phase']][] = (int)$s['id'];
$types = array_map('intval', $pdo->query('SELECT id FROM crm_project_types ORDER BY position, id')->fetchAll(PDO::FETCH_COLUMN));
if (count($byPhase['lead'] ?? []) < 2 || count($byPhase['active'] ?? []) < 2 || empty($byPhase['won']) || empty($byPhase['lost']) || !$types) {
    smoke_fail('default CRM stages/types missing after migrate');
    exit(1);
}
[$lead1, $lead2] = $byPhase['lead'];
[$act1, $act2] = $byPhase['active'];
$won = $byPhase['won'][0];
$lost = $byPhase['lost'][0];
$hold = $byPhase['on_hold'][0] ?? $lost;

// ── 3. server + login ────────────────────────────────────────────────────
$pid = smoke_server_start($root, $port, $env, $serverLog);
echo "  php -S pid $pid\n";
$base = 'http://127.0.0.1:' . $port;

$login = function (string $who, string $email) use ($base, $pass): SmokeClient {
    $c = new SmokeClient($base, $who);
    $r = $c->req('GET', '/login');
    smoke_ok($r['status'] === 200, "$who GET /login", "status {$r['status']}");
    $c->readCsrf($r['body']);
    $r = $c->req('POST', '/login', ['form' => ['email' => $email, 'password' => $pass, '_csrf' => $c->csrf]]);
    smoke_ok(in_array($r['status'], [302, 303], true) && parse_url($r['location'], PHP_URL_PATH) === '/', "$who POST /login", "status {$r['status']} → {$r['location']}");
    smoke_page($c, '/');
    return $c;
};

echo "admin\n";
$a = $login('admin', $adminU['email']);

// ── 4. clients ───────────────────────────────────────────────────────────
$c1 = (int)(smoke_json($a, 'POST', '/crm/api/clients', ['name' => 'Smoke Client Alpha', 'website' => 'https://alpha.example'])['id'] ?? 0);
$c2 = (int)(smoke_json($a, 'POST', '/crm/api/clients', ['name' => 'Smoke Client Beta'])['id'] ?? 0);
smoke_json($a, 'POST', "/crm/api/clients/$c1", ['website' => 'https://alpha2.example']);
$contact = (int)(smoke_json($a, 'POST', "/crm/api/clients/$c1/contacts", ['name' => 'Anna Smoke', 'email' => 'anna@example.test'])['contact']['id'] ?? 0);
smoke_json($a, 'POST', '/crm/api/clients', ['name' => ''], 422);

// ── 5. projects across stages (amounts in two currencies) ────────────────
$amounts = [];
$mk = function (string $name, int $client, int $stage, string $amount, string $cur) use ($a, $types, &$amounts): int {
    $amounts[] = [$amount, $cur];
    $j = smoke_json($a, 'POST', '/crm/api/board/projects', [
        'name' => $name, 'client_id' => $client, 'type_id' => $types[0], 'stage_id' => $stage, 'amount' => $amount, 'currency' => $cur,
    ]);
    return (int)($j['project_id'] ?? 0);
};
$p1 = $mk('Smoke Landing', $c1, $lead1, '12345.67', 'PLN');
$p2 = $mk('Smoke Shop', $c1, $lead1, '8000', 'EUR');
$p3 = $mk('Smoke Portal', $c2, $lead2, '4300.50', 'PLN');
$p4 = $mk('Smoke Lost Deal', $c2, $lead1, '999', 'USD');
$p5 = $mk('Smoke Parked', $c2, $act1, '2500', 'PLN');
$p6 = $mk('Smoke Fresh Lead', $c1, $lead2, '1750', 'EUR');
smoke_json($a, 'POST', '/crm/api/board/projects', ['name' => ''], 422);

// ── 6. stage moves → stage history ───────────────────────────────────────
foreach ([[$p1, $lead2], [$p1, $act1], [$p1, $act2], [$p2, $lead2], [$p2, $act1], [$p2, $won],
          [$p3, $act1], [$p4, $lead2], [$p4, $lost], [$p5, $hold]] as [$pid_, $to]) {
    smoke_json($a, 'POST', "/crm/api/projects/$pid_/move", ['stage_id' => $to]);
}
smoke_json($a, 'POST', "/crm/api/projects/$p6/move", ['stage_id' => $act1, 'prev_id' => $p3]);
smoke_json($a, 'POST', "/crm/api/projects/$p6/move", ['stage_id' => $lead2, 'position' => 1]);
smoke_json($a, 'POST', "/crm/api/projects/$p1/move", ['stage_id' => 999999], 422);

// Spread the history over the past weeks so time-per-stage has durations
// (the newest step stays near "now").
$hist = $pdo->query('SELECT id, project_id FROM crm_stage_history ORDER BY project_id, id DESC')->fetchAll(PDO::FETCH_ASSOC);
$upd = $pdo->prepare('UPDATE crm_stage_history SET created_at = ? WHERE id = ?');
$seen = [];
foreach ($hist as $h) {
    $n = $seen[$h['project_id']] = ($seen[$h['project_id']] ?? -1) + 1;
    $upd->execute([$now('-' . ($n * 9 + 1) . ' days'), (int)$h['id']]);
}
smoke_ok(count($hist) >= 12, 'stage history rows', count($hist) . ' rows');

// ── 7. panel + field edits ───────────────────────────────────────────────
$panel = smoke_json($a, 'GET', "/crm/api/projects/$p1/panel");
smoke_ok(str_contains((string)($panel['html'] ?? ''), 'Smoke Landing') || ($panel['html'] ?? '') !== '', 'admin panel html');
foreach ([['deadline', $day('+10 days')], ['url_brief', 'https://brief.example/1'], ['owner_id', $adminU['id']],
          ['type_id', $types[1] ?? $types[0]], ['contact_id', $contact], ['amount', '13000.5'], ['currency', 'PLN']] as [$f, $v]) {
    smoke_json($a, 'POST', "/crm/api/projects/$p1/field", ['field' => $f, 'value' => $v]);
}
smoke_json($a, 'POST', "/crm/api/projects/$p3/field", ['field' => 'client_id', 'value' => $c1]);
smoke_json($a, 'POST', "/crm/api/projects/$p3/field", ['field' => 'deadline', 'value' => $day('-3 days')]);
smoke_json($a, 'POST', "/crm/api/projects/$p1/field", ['field' => 'deadline', 'value' => 'not-a-date'], 422);
smoke_json($a, 'POST', "/crm/api/projects/$p1/field", ['field' => 'nope', 'value' => 1], 422);
$amounts[] = ['13000.5', 'PLN'];

// ── 8. payments in different months ──────────────────────────────────────
$payIds = function (int $project) use ($pdo): array {
    $st = $pdo->prepare('SELECT id FROM crm_payments WHERE project_id = ? ORDER BY id');
    $st->execute([$project]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
};
foreach ([[$p1, 'Prepayment', '4000', $day('first day of -2 months')], [$p1, 'Stage 2', '5000', $day('first day of last month')],
          [$p1, 'Final', '4000.5', $day('+20 days')], [$p2, 'Full', '8000', $day('-5 days')],
          [$p3, 'Advance', '1000', $day('-15 days')], [$p5, 'Deposit', '500', $day('+40 days')]] as [$pp, $lbl, $amt, $date]) {
    smoke_json($a, 'POST', "/crm/api/projects/$pp/payments", ['label' => $lbl, 'amount' => $amt, 'planned_date' => $date]);
}
smoke_json($a, 'POST', "/crm/api/projects/$p1/payments", ['label' => 'Bad', 'amount' => '-5'], 422);
[$pay1, $pay2, $pay3] = $payIds($p1);
smoke_json($a, 'POST', "/crm/api/payments/$pay1/paid", ['paid_date' => $day('first day of -2 months')]);
smoke_json($a, 'POST', "/crm/api/payments/$pay2/paid", ['paid_date' => $day('first day of last month')]);
smoke_json($a, 'POST', '/crm/api/payments/' . $payIds($p2)[0] . '/paid', [], 422);
smoke_json($a, 'POST', '/crm/api/payments/' . $payIds($p2)[0] . '/paid', ['paid_date' => $day('+2 days')], 422);
smoke_json($a, 'POST', '/crm/api/payments/' . $payIds($p2)[0] . '/paid', ['paid_date' => $day('today')]);
smoke_json($a, 'POST', "/crm/api/payments/$pay1/delete", null, 409);
smoke_json($a, 'POST', "/crm/api/payments/$pay2/paid", ['paid_date' => null]);
smoke_json($a, 'POST', "/crm/api/payments/$pay2/paid", ['paid_date' => $day('-35 days')]);
smoke_json($a, 'POST', "/crm/api/payments/$pay3/delete");
smoke_json($a, 'POST', "/crm/api/projects/$p1/payments", ['label' => 'Final', 'amount' => '4000.5', 'planned_date' => $day('+20 days')]);

// ── 9. reminders ─────────────────────────────────────────────────────────
smoke_json($a, 'POST', "/crm/api/projects/$p1/reminders", ['text' => 'Call the client', 'due_date' => $day('today')]);
smoke_json($a, 'POST', "/crm/api/projects/$p3/reminders", ['text' => 'Send invoice', 'due_date' => $day('-1 day')]);
smoke_json($a, 'POST', "/crm/api/projects/$p1/reminders", ['text' => 'x', 'due_date' => 'tomorrow'], 422);
$rem = array_map('intval', $pdo->query('SELECT id FROM crm_reminders WHERE project_id = ' . $p1 . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
smoke_json($a, 'POST', "/crm/api/reminders/{$rem[0]}/done", ['done' => true]);
smoke_json($a, 'POST', "/crm/api/reminders/{$rem[0]}/done", ['done' => false]);
smoke_json($a, 'POST', "/crm/api/reminders/{$rem[0]}/done", ['done' => true]);

// ── 10. settings: stages and types ───────────────────────────────────────
$ns = (int)(smoke_json($a, 'POST', '/api/admin/crm/stages', ['name' => 'Smoke QA', 'phase' => 'active', 'color' => '#336699'])['stage']['id'] ?? 0);
smoke_json($a, 'POST', "/api/admin/crm/stages/$ns", ['name' => 'Smoke QA renamed', 'color' => '#225588']);
$ids = array_map('intval', $pdo->query('SELECT id FROM crm_stages ORDER BY position, id')->fetchAll(PDO::FETCH_COLUMN));
$ids = array_values(array_diff($ids, [$ns]));
array_splice($ids, 1, 0, [$ns]);
smoke_json($a, 'POST', '/api/admin/crm/stages/reorder', ['ids' => $ids]);
smoke_json($a, 'POST', '/api/admin/crm/stages/reorder', ['ids' => [1]], 422);
smoke_json($a, 'POST', "/crm/api/projects/$p6/move", ['stage_id' => $ns]);
smoke_json($a, 'POST', "/api/admin/crm/stages/$ns/delete", ['move_to' => $lead2]);
$nt = (int)(smoke_json($a, 'POST', '/api/admin/crm/types', ['name' => 'Smoke Type'])['type']['id'] ?? 0);
smoke_json($a, 'POST', "/api/admin/crm/types/$nt", ['name' => 'Smoke Type 2']);
smoke_json($a, 'POST', '/api/admin/crm/types/reorder', ['ids' => array_merge([$nt], $types)]);

// ── 11. admin pages ──────────────────────────────────────────────────────
$board = smoke_page($a, '/crm');
smoke_ok(str_contains($board['body'], 'data-crm-finance') && str_contains($board['body'], 'class="crm-fin__val"'), 'admin finance strip has values');
smoke_page($a, "/crm?project=$p1");
$list = smoke_page($a, '/crm?view=list');
smoke_ok(str_contains($list['body'], 'Smoke Landing'), 'admin list shows projects');
$aid = $adminU['id'];
foreach (['q=Smoke', 'q=Landing&sort=amount&dir=desc', "owner=$aid&type={$types[0]}", "stage=$act1&sort=stage",
          'pay=paid&sort=client', 'pay=partial', 'pay=expected', 'deadline=overdue', 'deadline=month&sort=created&dir=desc',
          'deadline=none&sort=owner', 'owner=none', 'sort=project&page=2', 'sort=type'] as $qs) {
    smoke_page($a, "/crm?view=list&$qs");
}
foreach (['month', 'quarter', 'year', 'all'] as $period) {
    $an = smoke_page($a, "/crm?view=analytics&period=$period");
    if (in_array($period, ['year', 'all'], true)) {
        smoke_ok(!str_contains($an['body'], 'crm-an__empty'), "analytics $period: every card has rows");
        smoke_ok(str_contains($an['body'], 'class="crm-an__month"'), "analytics $period: revenue by month");
    }
}
smoke_page($a, '/crm/clients');
smoke_page($a, '/crm/clients?q=Alpha');
smoke_page($a, "/crm/clients/$c1", 302); // the card is a drawer over the list
smoke_page($a, "/crm/clients?client=$c1");
foreach ([$c1, $c2] as $cid) {
    $card = smoke_json($a, 'GET', "/crm/api/clients/$cid/panel");
    smoke_ok(str_contains((string)($card['html'] ?? ''), 'data-crm-client'), "client $cid: the card opens");
}
smoke_page($a, '/admin/settings?tab=crm');
smoke_json($a, 'GET', "/crm/api/stages/$lead2/cards?offset=0");
smoke_json($a, 'GET', '/crm/api/board/candidates?q=a');

// ── 12. manager: no money anywhere (D9), no analytics ────────────────────
$moneyIn = function (string $html) use ($amounts): ?string {
    if (preg_match('/\d\x{00A0}(PLN|EUR|USD)\b/u', $html, $mm)) return $mm[0];
    foreach ($amounts as [$amt]) {
        $int = (int)$amt;
        foreach ([number_format($int, 0, '', ','), number_format($int, 0, '', "\u{00A0}")] as $s) {
            if ($int >= 1000 && str_contains($html, $s)) return $s;
        }
    }
    return null;
};
$ap = smoke_json($a, 'GET', "/crm/api/projects/$p1/panel");
smoke_ok($moneyIn((string)json_encode($ap, JSON_UNESCAPED_UNICODE)) !== null, 'control: admin panel does show money');
smoke_ok($moneyIn($list['body']) !== null, 'control: admin list does show money');

echo "manager\n";
(new \App\Repository\ProjectMemberRepository($pdo))->add($p1, $managerU['id']);
$m = $login('manager', $managerU['email']);
$mb = smoke_page($m, '/crm');
smoke_ok(str_contains($mb['body'], 'Smoke Landing'), 'manager board shows the member project');
smoke_ok(!str_contains($mb['body'], 'data-crm-finance'), 'manager board: no finance strip');
smoke_ok(($x = $moneyIn($mb['body'])) === null, 'manager board: no money', (string)($x ?? ''));
$ml = smoke_page($m, '/crm?view=list&sort=amount&pay=paid');
smoke_ok(($x = $moneyIn($ml['body'])) === null, 'manager list: no money', (string)($x ?? ''));
$mp = smoke_json($m, 'GET', "/crm/api/projects/$p1/panel");
smoke_ok(($x = $moneyIn((string)json_encode($mp, JSON_UNESCAPED_UNICODE))) === null, 'manager panel: no money', (string)($x ?? ''));
smoke_ok(!preg_match('/amount|crm_payments|data-pay/i', (string)($mp['html'] ?? '')), 'manager panel: no payment block');
smoke_page($m, '/crm?view=analytics', 403);
smoke_page($m, '/crm?view=analytics&period=all', 403);
smoke_json($m, 'GET', "/crm/api/projects/$p2/panel", null, 403);
smoke_json($m, 'POST', "/crm/api/projects/$p1/payments", ['label' => 'x', 'amount' => '1'], 403);
smoke_json($m, 'POST', "/crm/api/projects/$p1/field", ['field' => 'amount', 'value' => '1'], 403);
smoke_json($m, 'POST', "/crm/api/payments/$pay1/paid", ['paid_date' => null], 403);
smoke_json($m, 'POST', '/api/admin/crm/stages', ['name' => 'x', 'phase' => 'lead'], 403);
smoke_json($m, 'POST', "/crm/api/projects/$p1/field", ['field' => 'deadline', 'value' => $day('+12 days')]);
smoke_json($m, 'POST', "/crm/api/projects/$p1/reminders", ['text' => 'Manager follow-up', 'due_date' => $day('+2 days')]);
smoke_json($m, 'POST', "/crm/api/projects/$p1/move", ['stage_id' => $act1]);
$mj = smoke_json($m, 'POST', '/crm/api/board/projects', ['name' => 'Smoke Manager Deal', 'stage_id' => $lead1, 'amount' => '777777', 'currency' => 'EUR']);
smoke_ok(($x = $moneyIn((string)json_encode($mj, JSON_UNESCAPED_UNICODE))) === null, 'manager new project: no money', (string)($x ?? ''));
$mpid = (int)($mj['project_id'] ?? 0);
$st = $pdo->prepare('SELECT amount_minor FROM project_crm WHERE project_id = ?');
$st->execute([$mpid]);
smoke_ok((int)$st->fetchColumn() === 0, 'manager cannot set an amount on create');
smoke_page($m, '/crm/clients');
$mc = smoke_json($m, 'GET', "/crm/api/clients/$c1/panel");
smoke_ok(($x = $moneyIn((string)json_encode($mc, JSON_UNESCAPED_UNICODE))) === null, 'manager client card: no money', (string)($x ?? ''));

// ── 13. logs ─────────────────────────────────────────────────────────────
smoke_server_stop($pid);
$pid = 0;
usleep(300_000);
clearstatcache();
$newErr = is_file($errLog) && filesize($errLog) > $errOffset ? (string)file_get_contents($errLog, false, null, $errOffset) : '';
smoke_ok(trim($newErr) === '', 'data/errors.log has no new entries', mb_substr(trim($newErr), 0, 2000));
$srv = is_file($serverLog) ? (string)file_get_contents($serverLog) : '';
preg_match_all('/^.*PHP (Fatal|Parse|Warning|Notice|Deprecated).*$/m', $srv, $phpErr);
smoke_ok(!$phpErr[0], 'php -S log has no PHP errors', implode("\n", array_slice($phpErr[0], 0, 10)));

$s = $GLOBALS['smoke'];
echo "\n{$s['steps']} requests, {$s['pass']} checks passed, " . count($s['fail']) . " failed\n";
foreach ($s['fail'] as $f) echo "  FAIL $f\n";
if ($s['fail']) {
    $tail = implode("\n", array_slice(explode("\n", trim($srv)), -30));
    echo "\nphp -S log tail ($serverLog):\n$tail\n";
    smoke_gh_error("php -S log tail:\n$tail");
    exit(1);
}
exit(0);
