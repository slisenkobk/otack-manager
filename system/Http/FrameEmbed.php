<?php
declare(strict_types=1);
namespace App\Http;

/**
 * Which pages may be framed by the studio sites, and by whom.
 *
 * Public brief forms (/f/{hash}) and public polls (/p/{hash}) are opened in
 * an iframe modal on neoweblab.eu and the Otack Shop landings. Their GET (form / contact stage) and POST
 * (validation errors, vote stage, thank-you screen) both live on the same
 * path, so one path matcher covers the whole flow. Every other page keeps
 * `frame-ancestors 'none'`.
 *
 * Clickjacking on these pages is acceptable: they are anonymous, never use
 * the admin session to authorise anything and their only side effect is
 * creating a submission / vote.
 */
final class FrameEmbed
{
    /**
     * The ONE allowlist. Each entry allows https://<domain> and
     * https://<any-subdomain>.<domain>. Also handed to embed-bridge.js
     * (postMessage target validation) via a data attribute.
     */
    public const PARENT_DOMAINS = ['neoweblab.eu', 'shop.otack.com.ua', 'shop.otack.eu'];

    /** Strict on purpose: no `..`, no extra segments — only /f/<hash>, /p/<hash>. */
    private const EMBEDDABLE_RE = '#^/[fp]/[A-Za-z0-9_-]+$#';

    public static function isEmbeddablePath(string $path): bool
    {
        return preg_match(self::EMBEDDABLE_RE, $path) === 1;
    }

    /** Value of the CSP `frame-ancestors` directive for this request path. */
    public static function frameAncestors(string $path): string
    {
        if (!self::isEmbeddablePath($path)) return "'none'";
        $sources = ["'self'"];
        foreach (self::PARENT_DOMAINS as $d) {
            $sources[] = 'https://' . $d;
            $sources[] = 'https://*.' . $d;
        }
        return implode(' ', $sources);
    }

    /**
     * `<script>` for embed-bridge.js. With $event the page posts
     * {type: $event} to a validated parent origin; without it the page only
     * remembers the parent origin for the later thank-you screen.
     */
    public static function scriptTag(?string $event = null): string
    {
        $attrs = ' data-domains="' . e(implode(' ', self::PARENT_DOMAINS)) . '"';
        if ($event !== null) $attrs .= ' data-event="' . e($event) . '"';
        return '<script src="' . e(asset_url('/assets/js/embed-bridge.js')) . '"' . $attrs . '></script>';
    }
}
