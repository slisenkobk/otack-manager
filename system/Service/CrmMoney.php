<?php
declare(strict_types=1);
namespace App\Service;

/**
 * Display of CRM money: minor units → "12 400 PLN" (code after the number,
 * locale grouping, decimals only when the amount has them). No FX: amounts in
 * different currencies are never added, they are listed one per currency.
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
}
