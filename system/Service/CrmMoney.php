<?php
declare(strict_types=1);
namespace App\Service;

/**
 * Display of CRM money: minor units → "12 400 PLN" (code after the number,
 * thousands separator by locale: comma for en, no-break space for pl/uk,
 * decimals only when the amount has cents). No FX: amounts in different
 * currencies are never added, they are listed one per currency.
 */
final class CrmMoney
{
    public static function format(int $minor, string $currency, string $locale = 'en'): string
    {
        $neg = $minor < 0;
        $abs = abs($minor);
        $sep = $locale === 'en' ? ',' : "\u{00A0}";
        $dec = $locale === 'en' ? '.' : ',';
        $text = number_format(intdiv($abs, 100), 0, '', $sep);
        if ($abs % 100 !== 0) $text .= $dec . str_pad((string)($abs % 100), 2, '0', STR_PAD_LEFT);
        return ($neg ? '-' : '') . $text . "\u{00A0}" . $currency;
    }

    /**
     * One formatted amount per currency, largest first.
     *
     * @param array<string,int> $totals currency → minor units (CrmFinance::totalsByCurrency)
     * @return list<string>
     */
    public static function lines(array $totals, string $locale = 'en'): array
    {
        arsort($totals);
        $out = [];
        foreach ($totals as $cur => $minor) $out[] = self::format((int)$minor, (string)$cur, $locale);
        return $out;
    }

    /**
     * Same as lines() but zero sums are left out.
     *
     * @param array<string,int> $byCurrency currency => minor units
     * @return list<string>
     */
    public static function formatMap(array $byCurrency, string $locale = 'en'): array
    {
        return self::lines(array_filter($byCurrency, fn($v) => (int)$v !== 0), $locale);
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
