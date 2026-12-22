<?php
declare(strict_types=1);

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path): string
{
    return rtrim(\App\App::env('APP_URL', ''), '/') . '/' . ltrim($path, '/');
}

/**
 * Build an absolute URL safe to send outside the app (Telegram, emails, etc.).
 * Prefers APP_URL; falls back to deriving from the current request so callers
 * never accidentally emit relative links that downstream parsers drop.
 */
function abs_url(string $path): string
{
    $base = rtrim((string)\App\App::env('APP_URL', ''), '/');
    if ($base === '' || !preg_match('#^https?://#i', $base)) {
        $scheme = ($_SERVER['HTTPS'] ?? '') === 'on'
            || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost';
        $base = $scheme . '://' . $host;
    }
    return $base . '/' . ltrim($path, '/');
}

/**
 * Absolute URL from APP_URL only, null when it is not configured. For messages
 * an anonymous request triggers: its Host header must not choose where they lead.
 */
function configured_url(string $path): ?string
{
    return preg_match('#^https?://#i', (string)\App\App::env('APP_URL', '')) ? abs_url($path) : null;
}

function csrf_field(string $token): string
{
    return '<input type="hidden" name="_csrf" value="' . e($token) . '">';
}

/**
 * HMAC secret for anti-bot time-traps, short-link IP hashing, and similar
 * server-only signing material. Reads `APP_SECRET`; falls back to
 * `LOGIN_HASH` for backward compatibility (which historically doubled as
 * both the /login URL gate AND the HMAC secret). New installs should set
 * `APP_SECRET` explicitly so the login-URL gate and the HMAC material can
 * rotate independently.
 */
function app_secret(): string
{
    $appSecret = (string)\App\App::env('APP_SECRET', '');
    if ($appSecret !== '') return $appSecret;
    return (string)\App\App::env('LOGIN_HASH', '');
}

function icon(string $name, string $extraClass = ''): string
{
    return '<i class="fa-solid fa-' . e($name) . ($extraClass ? ' ' . e($extraClass) : '') . '"></i>';
}

// Append a `?v=…` cache-buster to a static asset URL. Reads `asset_version`
// from settings (bumped via /admin/compass cache tab). Returns the path
// unchanged when no version is set yet.
//
// Memoised per request via the `asset_version` DI singleton — App::reset()
// at the top of every request refreshes the value, so admins still see the
// bump take effect on the next page-load while a single render does one
// SELECT instead of one per <script>/<link> tag emitted.
function asset_url(string $path): string
{
    try { $ver = \App\App::make('asset_version')->value; }
    catch (\Throwable $_) { $ver = ''; }
    if ($ver === '') return $path;
    return $path . (str_contains($path, '?') ? '&' : '?') . 'v=' . rawurlencode($ver);
}

/**
 * Import map: every module, also one that another module imports, is loaded
 * with the ?v= of this release. Without it an update could leave the browser
 * with a mix of old and new files, and one missing export stops the whole page.
 */
function js_import_map(): string
{
    $map = [];
    foreach (glob(APP_ROOT . '/public/assets/js/*.js') ?: [] as $file) {
        $path = '/assets/js/' . basename($file);
        $map[$path] = asset_url($path);
    }
    return '<script type="importmap" nonce="' . e(csp_nonce()) . '">'
        . json_encode(['imports' => $map], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
}

// Format a byte count as human-readable. Used in admin diagnostic views.
function human_bytes(int $bytes): string
{
    if ($bytes < 1024) return $bytes . ' B';
    $units = ['KB', 'MB', 'GB', 'TB'];
    $v = $bytes / 1024;
    $i = 0;
    while ($v >= 1024 && $i < count($units) - 1) { $v /= 1024; $i++; }
    return number_format($v, $v >= 100 ? 0 : 1) . ' ' . $units[$i];
}

/**
 * Resolve the configured timezone. No cross-request static cache — long-lived
 * workers (PHP-FPM, the dev server) would otherwise serve stale values after an
 * admin changes the setting until the worker recycles. One settings lookup per
 * call is fine; the values are read from a small key-value table.
 *
 * Falls back to UTC if the settings table hasn't been initialised yet
 * (early bootstrap, before migrations).
 */
/**
 * Canonical "now" stamp for DB storage — always UTC, ISO-8601 with
 * microseconds, trailing literal Z. The whole codebase has converged on
 * this format for stored timestamps (created_at / installed_at / …), so
 * downstream parsers can rely on Z meaning UTC.
 *
 * NEVER format `(new \DateTimeImmutable())->format('...\Z')` directly —
 * the no-arg constructor uses the SERVER timezone, but the literal `\Z`
 * still labels the value as UTC, silently introducing a UTC-offset bug
 * that the display layer (setTimezone(app_timezone())) then doubles.
 */
function iso_now_utc(): string
{
    return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
}

function app_timezone(): \DateTimeZone
{
    try {
        $name = \App\App::make('settings')->get('timezone', 'Europe/Kyiv');
        if ($name === '') $name = 'Europe/Kyiv';
        return new \DateTimeZone($name);
    } catch (\Throwable $e) {
        return new \DateTimeZone('UTC');
    }
}

function fmt_date(?string $iso): string
{
    if (!$iso) return '';
    try {
        $d = new \DateTimeImmutable($iso);
        return $d->setTimezone(app_timezone())->format('d.m.Y');
    } catch (\Throwable $e) {
        return '';
    }
}

function fmt_datetime(?string $iso): string
{
    if (!$iso) return '';
    try {
        $d = (new \DateTimeImmutable($iso))->setTimezone(app_timezone());
    } catch (\Throwable $e) {
        return '';
    }
    $today = (new \DateTimeImmutable('now', app_timezone()))->format('Y-m-d');
    return $d->format('Y-m-d') === $today
        ? $d->format('H:i')
        : $d->format('d.m.Y H:i');
}

/**
 * Like fmt_datetime() but always returns `d.m.Y H:i` — never collapses
 * to bare time on same-day events. Use in audit / history tables where
 * "21:08" alone is ambiguous (was it today? yesterday? last month?).
 */
function fmt_datetime_full(?string $iso): string
{
    if (!$iso) return '';
    try {
        return (new \DateTimeImmutable($iso))
            ->setTimezone(app_timezone())
            ->format('d.m.Y H:i');
    } catch (\Throwable $e) {
        return '';
    }
}

/** Deterministic OKLCH-ish hue per user id → stable colored avatar background. */
function user_color(int $id): string
{
    if ($id <= 0) return '#9a9a9a';
    $hue = ($id * 47) % 360;
    return 'hsl(' . $hue . ', 55%, 30%)';
}

/**
 * Render a user avatar — image if uploaded, else letter on coloured background.
 * $size: 'xs' | 'sm' | 'md' | 'lg'.
 */
function user_avatar_html(int $userId, string $name, ?string $avatar = null, string $size = 'md', array $opts = []): string
{
    $cls = 'user-avatar user-avatar--' . $size;
    if (!empty($opts['extra_class'])) $cls .= ' ' . $opts['extra_class'];
    $title = $opts['title'] ?? $name;
    $titleAttr = $title !== '' ? ' title="' . e($title) . '"' : '';
    $styleAttr = '';
    $inner = e(mb_substr($name !== '' ? $name : '?', 0, 1));

    if ($avatar !== null && $avatar !== '') {
        $cls .= ' user-avatar--img';
        $inner = '<img src="/' . e(ltrim($avatar, '/')) . '" alt="' . e($name) . '" loading="lazy">';
    } else {
        $styleAttr = ' style="background:' . user_color($userId) . '"';
    }
    return '<span class="' . $cls . '"' . $styleAttr . $titleAttr . '>' . $inner . '</span>';
}

function attach_kind(array $a): string
{
    if ((int)($a['is_image'] ?? 0) === 1) return 'image';
    $mime = (string)($a['mime'] ?? '');
    $name = strtolower((string)($a['original_name'] ?? ''));
    if (preg_match('/(zip|rar|7z|tar|gz|bz2)$/', $name)) return 'archive';
    if (in_array($mime, ['application/zip', 'application/x-7z-compressed', 'application/x-rar-compressed', 'application/x-tar', 'application/gzip'], true)) return 'archive';
    if ($mime === 'application/pdf' || str_starts_with($mime, 'text/')) return 'viewable';
    if ($mime === 'application/json' || $mime === 'application/xml') return 'viewable';
    return 'download';
}

function attach_icon(string $kind, string $mime): string
{
    if ($kind === 'archive') return 'fa-solid fa-file-zipper';
    if ($mime === 'application/pdf') return 'fa-solid fa-file-pdf';
    if (str_starts_with($mime, 'text/')) return 'fa-solid fa-file-lines';
    return 'fa-solid fa-file';
}

/**
 * White-label app name from settings ('app_name'); falls back to "Otack Manager"
 * if unset. Cached per-request — the settings read is cheap (single K/V lookup)
 * but we still avoid hitting it once per partial render.
 */
function app_name(): string
{
    static $cached = null;
    if ($cached !== null) return $cached;
    try {
        $val = trim((string)\App\App::make('settings')->get('app_name', ''));
    } catch (\Throwable $e) {
        $val = '';
    }
    return $cached = ($val !== '' ? $val : 'Otack Manager');
}

/**
 * Split the app name into [first_word, rest] so the sidebar brand can color
 * the first word in --accent and the rest in --text. Single-word names get
 * an empty second element — caller should hide it.
 *
 * @return array{0:string, 1:string}
 */
function app_name_parts(): array
{
    $name = app_name();
    $sp = mb_strpos($name, ' ');
    if ($sp === false) return [$name, ''];
    return [mb_substr($name, 0, $sp), trim(mb_substr($name, $sp + 1))];
}

/**
 * Brand color override from settings ('app_color'). Empty → use default
 * --brand from the design system (the warm Otack orange). Returned with
 * the leading '#'; never falls through to malformed values because the
 * controller validates input as #RRGGBB before persisting.
 */
function app_color(): ?string
{
    static $cached = false;
    if ($cached !== false) return $cached;
    try {
        $val = trim((string)\App\App::make('settings')->get('app_color', ''));
    } catch (\Throwable $e) {
        $val = '';
    }
    return $cached = ($val !== '' ? $val : null);
}

/**
 * Build the brand-aware favicon as a base64 data URI so a custom app_color
 * shows in the browser tab without an extra HTTP roundtrip. Uses the SVG
 * logo as a template; the path/rects carry `currentColor`, which we swap
 * to the chosen brand. Falls back to the static /favicon.svg when no
 * override is set.
 */
/**
 * Build the brand-aware favicon as a base64 data URI. Always returns a data
 * URI so the browser treats each color choice as a distinct resource and
 * actually refreshes the tab icon — falling back to the static `/favicon.svg`
 * would just serve `currentColor`, which renders as black in standalone SVG
 * and ignores brand changes. When no override is set we still bake in the
 * default brand orange so the static SVG's `currentColor` stops mattering.
 */
function app_favicon_href(): string
{
    $color = app_color() ?? '#c2410c';
    $svgPath = APP_ROOT . '/public/favicon.svg';
    if (!is_file($svgPath)) return '/favicon.svg';
    $svg = (string)file_get_contents($svgPath);
    $svg = str_replace('currentColor', $color, $svg);
    return 'data:image/svg+xml;base64,' . base64_encode($svg);
}

/**
 * Per-request CSP nonce. Lazy-generated on first call; cached for the rest
 * of the request. Used by inline `<style>` tags that survive the
 * Wave-C inline-style sweep so we can eventually drop `'unsafe-inline'`
 * from the `style-src` directive without breaking the brand palette.
 *
 * Until the sweep is complete the nonce is additive: the CSP keeps
 * `'unsafe-inline'` AND lists the nonce, so already-nonced tags are
 * forwards-compatible.
 */
function csp_nonce(): string
{
    static $nonce = null;
    if ($nonce === null) $nonce = base64_encode(random_bytes(16));
    return $nonce;
}

/**
 * Emit a `style="…"` attribute WITH the per-request CSP nonce so it
 * survives the post-S-6 `style-src 'self' 'nonce-X'` directive.
 * Use sparingly — most cases should be a class. Reserved for genuinely
 * dynamic styles (user-picked colors, progress widths, etc.).
 *
 * The CSS body is HTML-attribute-escaped so the attribute stays
 * well-formed, but no CSS-level validation is performed — callers must
 * validate user-controlled fragments themselves (e.g. hex-color regex)
 * to prevent CSS injection.
 */
function inline_style(string $css): string
{
    $css = str_replace(["\n", "\r"], ' ', $css);
    return 'style="' . e($css) . '" nonce="' . e(csp_nonce()) . '"';
}

/**
 * Inline <style> that re-bases the brand palette (and its dark-theme pair)
 * onto the user-chosen color from settings. Empty when no override is set
 * — letting the design-system defaults from tokens.css apply unchanged.
 * Renders nothing-safe HTML so it can sit directly in <head>.
 */
function app_brand_style_tag(): string
{
    $c = app_color();
    if ($c === null) return '';
    return '<style nonce="' . e(csp_nonce()) . '">' .
        ':root{' .
            '--brand:' . $c . ';' .
            '--brand-2:color-mix(in srgb,' . $c . ' 78%,#000 22%);' .
            '--brand-3:color-mix(in srgb,' . $c . ' 18%,#ffffff 82%);' .
            '--brand-4:color-mix(in srgb,' . $c . ' 30%,#ffffff 70%);' .
            '--brand-pop:color-mix(in srgb,' . $c . ' 88%,#ffffff 12%);' .
            '--focus-ring-alpha:color-mix(in srgb,' . $c . ' 25%,transparent);' .
        '}' .
        ':root[data-theme="dark"]{' .
            '--brand:' . $c . ';' .
            '--brand-2:color-mix(in srgb,' . $c . ' 70%,#ffffff 30%);' .
            '--brand-3:color-mix(in srgb,' . $c . ' 22%,#1A1612 78%);' .
            '--brand-4:color-mix(in srgb,' . $c . ' 32%,#1A1612 68%);' .
            '--brand-pop:color-mix(in srgb,' . $c . ' 85%,#ffffff 15%);' .
        '}' .
        '</style>';
}

/**
 * Render a flash message as <meta> tags. A boot script reads these on page
 * load and pipes them through UI.toast, so we get the same animated toast
 * everywhere (matches the JS-fired toasts on tag rename, file upload, etc.)
 * without each view re-implementing the inline-banner pattern.
 *
 * Pass empty $message to render nothing — safe to call unconditionally.
 */
function flash_meta(string $message, string $type = 'success'): string
{
    if ($message === '') return '';
    $type = in_array($type, ['success', 'error', 'info'], true) ? $type : 'info';
    return '<meta name="flash-message" content="' . e($message) . '">'
         . '<meta name="flash-type" content="' . $type . '">';
}

function fmt_size(int $bytes): string
{
    if ($bytes < 1024) return $bytes . ' B';
    if ($bytes < 1048576) return round($bytes / 1024, 1) . ' KB';
    if ($bytes < 1073741824) return round($bytes / 1048576, 1) . ' MB';
    return round($bytes / 1073741824, 1) . ' GB';
}
