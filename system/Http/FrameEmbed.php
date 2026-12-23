<?php
declare(strict_types=1);
namespace App\Http;

/**
 * Which sites may show a public form (/f/{hash}) or poll (/p/{hash}) in an
 * iframe. Every form and poll has its own list in `embed_domains`: a JSON array
 * of bare hosts, edited in its builder. An empty list means no other site; the
 * direct link works either way.
 *
 *   example.com             — https on the domain and all its subdomains
 *   localhost, 127.0.0.1    — http and https on any port, for tests
 *
 * The list goes into a response header, so only hosts that pass isHost() get
 * there: parse() checks what people type, domains() checks the stored row again.
 *
 * Clickjacking on these pages is acceptable: they are anonymous, never use
 * the admin session to authorise anything and their only side effect is
 * creating a submission / vote.
 */
final class FrameEmbed
{
    public const MAX_DOMAINS = 20;

    private const LOCAL_HOSTS = ['localhost', '127.0.0.1'];

    /** Two labels or more; the last one starts with a letter, which rules out IP addresses. No subdomains of localhost. */
    private const HOST_RE = '/\A(?=.{1,253}\z)(?!.*\.localhost\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/';

    /**
     * Typed list → clean hosts, or the first entry that is not one.
     *
     * @param mixed $raw text of the builder field or an array of strings (API)
     * @return array{0: list<string>, 1: ?array{code:string, at:?int, entry:string}}
     *         codes: invalid | no_idn | too_many
     */
    public static function parse(mixed $raw): array
    {
        $entries = is_string($raw) ? (preg_split('/[\s,;]+/u', $raw) ?: [$raw]) : $raw;
        if (!is_array($entries)) return [[], ['code' => 'invalid', 'at' => null, 'entry' => '']];

        $hosts = [];
        foreach (array_values($entries) as $i => $entry) {
            if ($entry === '') continue;
            $host = is_string($entry) ? self::normalise($entry) : null;
            if ($host === null) {
                $entry = is_string($entry) ? $entry : '';
                $code  = self::isIdn($entry) && !function_exists('idn_to_ascii') ? 'no_idn' : 'invalid';
                return [[], ['code' => $code, 'at' => $i, 'entry' => $entry]];
            }
            $hosts[$host] = true;
        }
        if (count($hosts) > self::MAX_DOMAINS) return [[], ['code' => 'too_many', 'at' => null, 'entry' => '']];
        return [array_keys($hosts), null];
    }

    /** Text of a parse() error for the builder. */
    public static function message(array $error): string
    {
        $args = ['domain' => mb_strimwidth($error['entry'], 0, 80, '…'), 'max' => self::MAX_DOMAINS];
        return match ($error['code']) {
            'too_many' => t('embed.error.too_many', $args),
            'no_idn'   => t('embed.error.no_idn', $args),
            default    => t('embed.error.invalid', $args),
        };
    }

    /**
     * Hosts of a stored form or poll row; anything that is not a host is dropped.
     *
     * @return list<string>
     */
    public static function domains(array $row): array
    {
        $list = json_decode((string)($row['embed_domains'] ?? ''), true);
        return array_values(array_filter(is_array($list) ? $list : [], fn($h) => is_string($h) && self::isHost($h)));
    }

    /** Value of the CSP `frame-ancestors` directive of this form's or poll's page. */
    public static function frameAncestors(array $row): string
    {
        $sources = ["'self'"];
        foreach (self::domains($row) as $host) {
            array_push($sources, ...(in_array($host, self::LOCAL_HOSTS, true)
                ? ["http://$host:*", "https://$host:*"]
                : ["https://$host", "https://*.$host"]));
        }
        return implode(' ', $sources);
    }

    /** Opens the current response for the sites of this form or poll. */
    public static function allow(array $row): void
    {
        ContentSecurityPolicy::send(self::frameAncestors($row));
    }

    /**
     * `<script>` for embed-bridge.js. With $event the page posts
     * {type: $event} to a validated parent origin; without it the page only
     * remembers the parent origin for the later thank-you screen.
     */
    public static function scriptTag(array $row, ?string $event = null): string
    {
        $attrs = ' data-domains="' . e(implode(' ', self::domains($row))) . '"';
        if ($event !== null) $attrs .= ' data-event="' . e($event) . '"';
        return '<script src="' . e(asset_url('/assets/js/embed-bridge.js')) . '"' . $attrs . '></script>';
    }

    /** One typed entry (a domain or a pasted URL) → bare host, null if it is not one. */
    private static function normalise(string $entry): ?string
    {
        $host = (string)preg_replace('~\A(?:https?:)?//~i', '', trim($entry));
        $host = substr($host, 0, strcspn($host, '/?#'));
        $host = (string)preg_replace('/:\d{1,5}\z/', '', $host);
        if (self::isIdn($host)) $host = function_exists('idn_to_ascii') ? (string)idn_to_ascii($host) : '';
        $host = strtolower($host);
        if (str_ends_with($host, '.')) $host = substr($host, 0, -1);
        if (in_array($host, self::LOCAL_HOSTS, true)) return $host;

        // Subdomains are covered by the bare domain. `www.com` is a domain itself.
        if (str_starts_with($host, '*.')) $host = substr($host, 2);
        $host = (string)preg_replace('/\A(?:www\.)+(?=[^.]+\.)/', '', $host);
        return preg_match(self::HOST_RE, $host) === 1 ? $host : null;
    }

    private static function isHost(string $host): bool
    {
        return in_array($host, self::LOCAL_HOSTS, true) || preg_match(self::HOST_RE, $host) === 1;
    }

    private static function isIdn(string $s): bool
    {
        return preg_match('/[^\x00-\x7f]/', $s) === 1;
    }
}
