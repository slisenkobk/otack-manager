<?php
declare(strict_types=1);

// Theme preference resolution for the authenticated layout.
// Order: user's saved profile choice -> `theme` cookie -> 'auto'.
// Guest layouts (auth/install) read the cookie only.

function theme_valid(?string $v): bool
{
    return in_array($v, ['light', 'dark', 'auto'], true);
}

/** Saved profile preference of the logged-in user, or null (guest / not set). */
function user_theme_pref(): ?string
{
    try {
        $store = \App\App::make('session')->store ?? [];
        $userId = $store['user_id'] ?? null;
        if ($userId) {
            $u = \App\App::make('users')->findById((int)$userId);
            $v = $u['theme'] ?? null;
            if (is_string($v) && theme_valid($v)) return $v;
        }
    } catch (\Throwable $_) {}
    return null;
}

/** Effective preference: user profile -> cookie -> 'auto'. */
function theme_resolve(): string
{
    $pref = user_theme_pref();
    if ($pref !== null) return $pref;
    $cookie = $_COOKIE['theme'] ?? 'auto';
    return theme_valid(is_string($cookie) ? $cookie : null) ? $cookie : 'auto';
}
