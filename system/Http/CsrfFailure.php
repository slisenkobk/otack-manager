<?php
declare(strict_types=1);
namespace App\Http;

use App\App;

/**
 * The 419 answer to a POST whose CSRF token didn't verify — in practice, the
 * session that issued it has expired. Scripts get JSON with a translated text
 * (ui-fetch.js shows it as a toast), a plain form submit gets a page.
 */
final class CsrfFailure
{
    public static function respond(Request $req): void
    {
        if (self::wantsJson($req)) {
            Response::json(['error' => t('errors.csrf_mismatch'), 'code' => 'csrf_mismatch'], 419);
            return;
        }
        Response::html(App::make('view')->render('errors/419', [
            'title'     => t('errors.419.title'),
            'backUrl'   => self::backUrl($req),
            'csrfToken' => App::make('csrf')->token(),
        ], 'layouts/auth'), 419);
    }

    /** Our scripts always send the token as a header, a plain form never does. */
    private static function wantsJson(Request $req): bool
    {
        return $req->isAjax()
            || $req->header('x-csrf-token') !== null
            || stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false;
    }

    /** The page the form was on: a path on this host only, "/" otherwise. */
    private static function backUrl(Request $req): string
    {
        $parts = parse_url((string)$req->header('referer'));
        $host  = ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $path  = $parts['path'] ?? '';
        if ($host === '' || strcasecmp($host, (string)$req->header('host')) !== 0) return '/';
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) return '/';
        return $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }
}
