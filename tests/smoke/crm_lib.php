<?php
declare(strict_types=1);

// Helpers for tests/smoke/crm_smoke.php: environment, `php -S` lifecycle,
// a cookie-keeping HTTP client on PHP streams (no curl needed) and the
// check/summary bookkeeping. No app code is loaded before smoke_env()
// has exported the DB settings — bootstrap's .env loader must not win.

/** @var array{pass:int, fail:list<string>, steps:int} */
$GLOBALS['smoke'] = ['pass' => 0, 'fail' => [], 'steps' => 0];

/**
 * The env every child (migrate, php -S) runs with. DB_DSN from the caller
 * (CI: the mysql service) wins; without it a throw-away SQLite file is used.
 * Values are exported with putenv() too, so this process opens the same DB.
 *
 * @return array<string,string>
 */
function smoke_env(string $root, int $port, string $tmpDir): array
{
    $dsn = (string)getenv('DB_DSN');
    $sqlite = null;
    if ($dsn === '') {
        $sqlite = $tmpDir . '/crm-smoke.sqlite';
        foreach (['', '-wal', '-shm'] as $sfx) @unlink($sqlite . $sfx);
        $dsn = 'sqlite:' . $sqlite;
    }
    $env = [
        'DB_DSN'      => $dsn,
        'DB_USER'     => (string)getenv('DB_USER'),
        'DB_PASSWORD' => (string)getenv('DB_PASSWORD'),
        'DB_PATH'     => '',
        'APP_URL'     => 'http://127.0.0.1:' . $port,
        'APP_DEBUG'   => 'false',
        // An admin is seeded by this script; the wizard gate stays off and
        // no default admin comes from a developer's .env.
        'INSTALL_GATE_ENABLED'             => 'false',
        'SEED_DEFAULT_ADMIN_EMAIL'         => '',
        'SEED_DEFAULT_ADMIN_PASSWORD_HASH' => '',
        'LOGIN_HASH'        => '',
        'CONFIG_STORE_PATH' => $tmpDir . '/config.json',
        'UPLOAD_DIR'        => 'public/uploads-test',
        // CRM writes fire domain events → Telegram; never post from a smoke.
        'TG_BOT_TOKEN'   => '',
        'TG_CHAT_ID'     => '',
        'UPDATE_ENABLED' => 'false',
    ];
    foreach ($env as $k => $v) { putenv("$k=$v"); $_ENV[$k] = $v; }
    $env['PATH'] = (string)getenv('PATH');
    $env['__SQLITE'] = (string)$sqlite;
    return $env;
}

/** Run a CLI command with $env; returns [exitCode, combined output]. */
function smoke_run(array $cmd, array $env, string $cwd): array
{
    $env = array_diff_key($env, ['__SQLITE' => 1]);
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd, $env);
    if (!is_resource($p)) return [1, 'proc_open failed'];
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($p), (string)$out];
}

/**
 * Start `php -S` (errors to the log file only, so warnings and deprecations
 * reach data/errors.log via public/index.php's ini_set). Returns the PID.
 */
function smoke_server_start(string $root, int $port, array $env, string $log): int
{
    $env = array_diff_key($env, ['__SQLITE' => 1]);
    $cmd = '/usr/bin/env -i ' . implode(' ', array_map(
            fn($k, $v) => escapeshellarg("$k=$v"), array_keys($env), $env))
        . ' ' . escapeshellarg(PHP_BINARY)
        . ' -d max_execution_time=0 -d display_errors=0 -d log_errors=1 -d error_reporting=-1'
        . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg($root . '/public')
        . ' ' . escapeshellarg($root . '/public/index.php')
        . ' > ' . escapeshellarg($log) . ' 2>&1 & echo $!';
    $pid = (int)trim((string)shell_exec($cmd));
    for ($i = 0; $i < 100; $i++) {
        $s = @fsockopen('127.0.0.1', $port, $_e, $_m, 0.1);
        if ($s) { fclose($s); return $pid; }
        usleep(100_000);
    }
    throw new RuntimeException("php -S did not come up on port $port (see $log)");
}

function smoke_server_stop(int $pid): void
{
    if ($pid <= 0) return;
    if (function_exists('posix_kill')) @posix_kill($pid, 15);
    else @shell_exec('kill ' . $pid . ' 2>/dev/null');
}

/** Cookie-keeping client for one user. */
final class SmokeClient
{
    /** @var array<string,string> */
    private array $cookies = [];
    public string $csrf = '';

    public function __construct(private string $base, public string $who) {}

    /**
     * @param array{json?:mixed, form?:array<string,string>} $opts
     * @return array{status:int, body:string, json:mixed, location:string, type:string}
     */
    public function req(string $method, string $path, array $opts = []): array
    {
        $headers = ['Accept: ' . (isset($opts['json']) || str_contains($path, '/api/') ? 'application/json' : 'text/html')];
        if ($this->cookies) {
            $headers[] = 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        }
        if ($method === 'POST' && $this->csrf !== '') $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        $content = '';
        if (array_key_exists('json', $opts)) {
            $headers[] = 'Content-Type: application/json';
            $content = (string)json_encode($opts['json']);
        } elseif (isset($opts['form'])) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            $content = http_build_query($opts['form']);
        }
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => $headers, 'content' => $content,
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30,
        ]]);
        $GLOBALS['smoke']['steps']++;
        $stream = @fopen($this->base . $path, 'r', false, $ctx);
        if (!$stream) return ['status' => 0, 'body' => '', 'json' => null, 'location' => '', 'type' => ''];
        $body = (string)stream_get_contents($stream);
        $meta = stream_get_meta_data($stream);
        fclose($stream);
        $status = 0; $location = ''; $type = '';
        foreach ($meta['wrapper_data'] ?? [] as $h) {
            if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) $status = (int)$m[1];
            elseif (stripos($h, 'Location:') === 0) $location = trim(substr($h, 9));
            elseif (stripos($h, 'Content-Type:') === 0) $type = trim(substr($h, 13));
            elseif (stripos($h, 'Set-Cookie:') === 0) {
                [$pair] = explode(';', trim(substr($h, 11)), 2);
                [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
                if ($v === '' || $v === 'deleted') unset($this->cookies[$k]); else $this->cookies[$k] = $v;
            }
        }
        if ($status >= 500) smoke_fail("$this->who $method $path → $status: " . smoke_snip($body));
        $json = str_contains($type, 'json') ? json_decode($body, true) : null;
        return ['status' => $status, 'body' => $body, 'json' => $json, 'location' => $location, 'type' => $type];
    }

    /** Pick the CSRF token up from a page's <meta name="csrf-token">. */
    public function readCsrf(string $html): void
    {
        if (preg_match('#<meta name="csrf-token" content="([^"]+)"#', $html, $m)) $this->csrf = $m[1];
    }
}

function smoke_snip(string $body): string
{
    $t = trim(preg_replace('/\s+/', ' ', strip_tags($body)) ?? '');
    return mb_substr($t, 0, 200);
}

function smoke_fail(string $msg): void
{
    $GLOBALS['smoke']['fail'][] = $msg;
    echo "  x $msg\n";
    smoke_gh_error($msg);
}

/** In GitHub Actions also emit an annotation: those are readable without signing in, step logs are not. */
function smoke_gh_error(string $msg): void
{
    if (getenv('GITHUB_ACTIONS') !== 'true') return;
    echo '::error::' . str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], mb_substr($msg, 0, 3000)) . "\n";
}

function smoke_ok(bool $cond, string $label, string $detail = ''): bool
{
    if ($cond) { $GLOBALS['smoke']['pass']++; return true; }
    smoke_fail($label . ($detail !== '' ? " — $detail" : ''));
    return false;
}

/** Markers of a PHP error or the app's error page inside a 200 response. */
function smoke_error_marker(string $body): ?string
{
    foreach (['metric-display">500', 'Fatal error', 'Stack trace:', 'Uncaught ', '<b>Warning</b>',
              '<b>Notice</b>', '<b>Deprecated</b>', 'Warning: ', 'Deprecated: '] as $m) {
        if (str_contains($body, $m)) return $m;
    }
    return null;
}

/** An HTML page: status, a real app layout (csrf meta), no error markers. */
function smoke_page(SmokeClient $c, string $path, int $want = 200): array
{
    $r = $c->req('GET', $path);
    $label = "$c->who GET $path";
    if (!smoke_ok($r['status'] === $want, $label, "status {$r['status']}, want $want")) return $r;
    if ($want === 200) {
        smoke_ok(str_contains($r['body'], 'name="csrf-token"'), $label, 'not an app page: ' . smoke_snip($r['body']));
        $bad = smoke_error_marker($r['body']);
        smoke_ok($bad === null, $label, "error marker '$bad'");
        $c->readCsrf($r['body']);
    }
    return $r;
}

/** A JSON call: status and (for 2xx) `ok: true`. Returns the decoded body. */
function smoke_json(SmokeClient $c, string $method, string $path, mixed $body = null, int $want = 200): array
{
    $r = $c->req($method, $path, $method === 'POST' ? ['json' => $body ?? new stdClass()] : []);
    $label = "$c->who $method $path";
    $ok = smoke_ok($r['status'] === $want, $label, "status {$r['status']}, want $want: " . smoke_snip($r['body']));
    if ($ok && $want < 300) smoke_ok(is_array($r['json']) && ($r['json']['ok'] ?? false) === true, $label, 'no {ok:true}: ' . smoke_snip($r['body']));
    return is_array($r['json']) ? $r['json'] : [];
}
