<?php
declare(strict_types=1);
namespace App\Http;

/**
 * The one place that builds the Content-Security-Policy header.
 *
 * public/index.php sends the closed policy (`frame-ancestors 'none'`) before
 * routing; FrameEmbed::allow() sends it again for a public form or poll with
 * the sites that may frame it. header() replaces the first one, so a response
 * always carries exactly one policy and the two differ in frame-ancestors only.
 *
 * `style-src` is split per CSP3 (Wave 9.1e / S-6):
 *   - `style-src-elem 'self' 'nonce-X'`  — `<style>` elements: nonce-only.
 *     Rogue `<style>` injection (the highest-value style XSS vector,
 *     since attackers can ship arbitrary CSS incl. `@import`) is fully
 *     blocked. The `app_brand_style_tag()` helper carries the same
 *     nonce so the brand-color override still applies.
 *   - `style-src-attr 'unsafe-inline'`  — inline `style=""` attrs and
 *     JS DOM-style mutations (`el.style.X = …`, `setProperty(...)`).
 *     The Wave 9.1e CSS-5 sweep + dynamic-style bridge removed every
 *     non-nonced inline style at the SOURCE level, but legitimate
 *     JS-driven style writes (tag-picker dropdowns, member-avatar bg,
 *     task-page editor toggle, kanban filter `display:none`, comments
 *     tree pseudo-arms, color-swatch previews, etc.) still need to
 *     work. CSP3 distinguishes element vs attribute style — we keep
 *     the strict half (element) and accept the lax half (attribute).
 *
 * `form-action 'self'` / `base-uri 'self'` (second-layer hardening, agreed
 * 2026-08-27): neither falls back to `default-src`, so without them an
 * injected `<form action="https://evil">` could still post off-site and an
 * injected `<base href="https://evil">` could still re-point every
 * relative URL on the page even after the sanitiser blocks the tag itself.
 * They stay useful as a second line of defence if the sanitiser is ever
 * bypassed again.
 *
 * No X-Frame-Options is sent by the app.
 */
final class ContentSecurityPolicy
{
    public static function build(string $frameAncestors = "'none'"): string
    {
        $nonce = \csp_nonce();
        return "default-src 'self'; img-src 'self' data:; style-src-elem 'self' 'nonce-$nonce'; style-src-attr 'unsafe-inline'; script-src 'self' 'nonce-$nonce'; font-src 'self'; connect-src 'self'; frame-ancestors $frameAncestors; form-action 'self'; base-uri 'self'";
    }

    public static function send(string $frameAncestors = "'none'"): void
    {
        header('Content-Security-Policy: ' . self::build($frameAncestors));
    }
}
