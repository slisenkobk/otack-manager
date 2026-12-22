<?php
declare(strict_types=1);
namespace App\Service;

use App\Repository\SettingsRepository;

/** The company's own contact lines shown next to a public form. */
final class FormContactBlock
{
    /** kind => [footer flag, footer override, global setting, label] */
    private const LINES = [
        'company' => ['show_company', 'company_name', 'contact_company_name', 'Company'],
        'email'   => ['show_email',   'email',        'contact_email',        'Email'],
        'phone'   => ['show_phone',   'phone',        'contact_phone',        'Phone'],
        'address' => ['show_address', 'address',      'contact_address',      'Address'],
        'note'    => ['show_note',    'note',         'contact_default_text', 'Note'],
    ];

    /**
     * Per-form overrides win over the global Settings values; blank lines are
     * left out. `note` is server-sanitised HTML, the rest is plain text.
     *
     * @return list<array{label:string, value:string, kind:string}>
     */
    public static function resolve(array $form, SettingsRepository $settings): array
    {
        $footer  = json_decode((string)($form['footer_json'] ?? ''), true);
        $footer  = is_array($footer) ? $footer : [];
        $globals = $settings->getMany(array_column(self::LINES, 2), []);

        $rows = [];
        foreach (self::LINES as $kind => [$flag, $override, $setting, $label]) {
            if (empty($footer[$flag])) continue;
            $value = trim((string)($footer[$override] ?? ''));
            if ($value === '') $value = trim((string)($globals[$setting] ?? ''));
            if ($value !== '') $rows[] = ['label' => $label, 'value' => $value, 'kind' => $kind];
        }
        return $rows;
    }
}
