<?php
declare(strict_types=1);

namespace App\View;

/**
 * "Cards / List" choice of the admin list pages (forms, submissions, polls, links).
 * ?view= wins and is remembered in a cookie of that page; cards are the default.
 */
final class ListMode
{
    public const MODES = ['cards', 'list'];

    /** @return array{0:string, 1:bool} mode and whether to remember it */
    public static function choose(string $page, array $query, array $cookies): array
    {
        if (in_array($query['view'] ?? null, self::MODES, true)) return [$query['view'], true];
        $saved = $cookies[self::cookie($page)] ?? null;
        return [in_array($saved, self::MODES, true) ? $saved : self::MODES[0], false];
    }

    /** Chooses the mode for a request and stores an explicit choice. */
    public static function forRequest(string $page, array $query, array $cookies): string
    {
        [$mode, $remember] = self::choose($page, $query, $cookies);
        if ($remember && !headers_sent()) {
            setcookie(self::cookie($page), $mode, [
                'expires' => time() + 31536000, 'path' => '/' . $page, 'samesite' => 'Lax', 'httponly' => true,
            ]);
        }
        return $mode;
    }

    /** Link to $path with the non-empty $params. */
    public static function url(string $path, array $params): string
    {
        $qs = http_build_query(array_filter($params, fn($v) => $v !== null && $v !== ''));
        return $path . ($qs !== '' ? '?' . $qs : '');
    }

    private static function cookie(string $page): string
    {
        return 'view_' . str_replace('-', '_', $page);
    }
}
