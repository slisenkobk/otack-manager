<?php
declare(strict_types=1);
namespace App\Service;

/**
 * Anti-bot layer of the public form: a hidden input people leave blank and a
 * signed render time. The signature keeps a bot from forging "ts"; the window
 * bounds how long a rendered page stays usable.
 */
final class FormSpamGuard
{
    /**
     * Must not look like a field an author could name: with the former
     * `email_address` every submission of a form that asked for "Email address"
     * was silently dropped as spam. Also reserved in FormDefinition.
     */
    public const HONEYPOT_FIELD = 'pf_topic';

    /** Reject submissions that arrive sooner than this. */
    public const MIN_FILL_SECONDS = 2;
    /** Older pages are not saved either, but the visitor gets the form back. */
    public const MAX_FILL_SECONDS = 3600;

    public const OK      = 'ok';
    public const BOT     = 'bot';
    public const EXPIRED = 'expired';

    /** @return string one of OK / BOT / EXPIRED */
    public static function check(array $post, string $formHash): string
    {
        if (($post[self::HONEYPOT_FIELD] ?? '') !== '') return self::BOT;

        $ts  = $post['ts'] ?? '';
        $sig = $post['ts_sig'] ?? '';
        if (!is_string($ts) || !is_string($sig) || !ctype_digit($ts)) return self::BOT;
        if (!hash_equals(self::sign((int)$ts, $formHash), $sig)) return self::BOT;

        $age = time() - (int)$ts;
        if ($age < self::MIN_FILL_SECONDS) return self::BOT;
        return $age > self::MAX_FILL_SECONDS ? self::EXPIRED : self::OK;
    }

    /**
     * Signed timestamp pair the form embeds as hidden fields. `$returning`: the
     * form goes back to someone who already passed the check, so the minimum
     * fill time is skipped — pressing "Send" at once must not look like a bot.
     *
     * @return array{ts:int, sig:string}
     */
    public static function tokens(string $formHash, bool $returning = false): array
    {
        $ts = time() - ($returning ? self::MIN_FILL_SECONDS : 0);
        return ['ts' => $ts, 'sig' => self::sign($ts, $formHash)];
    }

    private static function sign(int $ts, string $formHash): string
    {
        // Prefer APP_SECRET (dedicated HMAC key); app_secret() falls back to
        // LOGIN_HASH for legacy installs. The fixed string only serves test
        // environments that set neither; the time trap is defence-in-depth,
        // not the primary gate.
        $secret = app_secret();
        return hash_hmac('sha256', $ts . '|' . $formHash, $secret !== '' ? $secret : 'otack-form-time-trap-fallback');
    }
}
