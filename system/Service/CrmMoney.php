<?php
declare(strict_types=1);
namespace App\Service;

/**
 * Money text for the pipeline screens: "12 400 PLN" — thousands separator by
 * locale (comma for en, no-break space for pl/uk), ISO code after the number,
 * decimals only when the amount has cents. Mixed currencies are never summed
 * (D1): formatMap() renders one entry per currency.
 */
final class CrmMoney
{
    public static function format(int $minor, string $currency, string $locale = 'en'): string
    {
        $neg = $minor < 0;
        $abs = abs($minor);
        $major = intdiv($abs, 100);
        $cents = $abs % 100;
        $sep = $locale === 'en' ? ',' : "\u{00A0}";
        $num = number_format($major, 0, '', $sep);
        if ($cents !== 0) $num .= ($locale === 'en' ? '.' : ',') . sprintf('%02d', $cents);
        return ($neg ? '-' : '') . $num . "\u{00A0}" . $currency;
    }

    /**
     * @param array<string,int> $byCurrency currency => minor units
     * @return list<string> largest first, zero sums left out
     */
    public static function formatMap(array $byCurrency, string $locale = 'en'): array
    {
        $byCurrency = array_filter($byCurrency, fn($v) => (int)$v !== 0);
        arsort($byCurrency);
        $out = [];
        foreach ($byCurrency as $cur => $minor) $out[] = self::format((int)$minor, (string)$cur, $locale);
        return $out;
    }

    /** "1234.5" / "1 234,50" (major units, as typed in a form) → minor units; null when not a non-negative amount. */
    public static function parseMajor(mixed $v): ?int
    {
        if (is_int($v)) return $v >= 0 ? $v * 100 : null;
        if (!is_string($v) && !is_float($v)) return null;
        $s = preg_replace('/[\s\x{00A0}]/u', '', (string)$v);
        if ($s === '') return null;
        $s = str_replace(',', '.', $s);
        if (!preg_match('/^\d+(\.\d{1,2})?$/', $s)) return null;
        return (int)round((float)$s * 100);
    }
}
