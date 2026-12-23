<?php
declare(strict_types=1);
namespace App\Service;

/**
 * Checks a public submission against the form definition. Pure: no request, no
 * DB. The browser script repeats these rules, but this is where they count.
 *
 *  - a choice outside the field's options is dropped;
 *  - a field hidden by show_if is not checked and is stored empty;
 *  - an optional step left entirely blank is skipped with its required fields,
 *    a partly filled one is checked in full;
 *  - a required step without required fields needs at least one answer.
 */
final class FormSubmissionValidator
{
    public const ERR_REQUIRED       = 'required';
    public const ERR_CHOICE         = 'choice';
    public const ERR_CHOICES        = 'choices';
    public const ERR_EMAIL_REQUIRED = 'email_required';
    public const ERR_EMAIL_INVALID  = 'email_invalid';
    public const ERR_STEP           = 'step';

    /**
     * @param list<array> $fields
     * @param list<array> $steps  [] = one-page form
     * @return array{0: array<string, string|list<string>>, 1: array<string, string>}
     *         [answers for every field, error code by field key]
     */
    public static function validate(array $fields, array $steps, array $post): array
    {
        $data = [];
        foreach ($fields as $f) $data[$f['key']] = self::read($f, $post[$f['key']] ?? null);

        // A condition points to a field above, so by the time it is evaluated
        // the target's own answer is final.
        $visible = [];
        foreach ($fields as $f) {
            if (self::isVisible($f, $data)) $visible[] = $f;
            else $data[$f['key']] = $f['type'] === 'checkbox' ? [] : '';
        }

        if (!$steps) return [$data, self::checkFields($visible, $data)];

        $errors   = [];
        $required = array_column($steps, 'required', 'id');
        foreach (FormDefinition::fieldsByStep($visible, $steps) as $id => $group) {
            $blank = !array_filter($group, fn($f) => !self::isEmpty($data[$f['key']]));
            if ($blank && empty($required[$id])) continue;
            $found = self::checkFields($group, $data);
            if ($blank && !$found && $group) $found[$group[0]['key']] = self::ERR_STEP;
            $errors += $found;
        }
        return [$data, $errors];
    }

    /** Error code → text in the current locale. */
    public static function message(string $code): string
    {
        return match ($code) {
            self::ERR_CHOICE         => t('public_form.error.choice'),
            self::ERR_CHOICES        => t('public_form.error.choices'),
            self::ERR_EMAIL_REQUIRED => t('public_form.error.email_required'),
            self::ERR_EMAIL_INVALID  => t('public_form.error.email_invalid'),
            self::ERR_STEP           => t('public_form.error.step'),
            default                  => t('public_form.error.required'),
        };
    }

    /** Id of the first step that has an error; null when there is none (or no steps). */
    public static function firstBadStep(array $fields, array $steps, array $errors): ?string
    {
        foreach (FormDefinition::fieldsByStep($fields, $steps) as $id => $group) {
            foreach ($group as $f) if (isset($errors[$f['key']])) return (string)$id;
        }
        return null;
    }

    /**
     * Non-empty answers for the thank-you screen. Plain text — escape on output.
     *
     * @return list<array{label:string, value:string}>
     */
    public static function answers(array $fields, array $data): array
    {
        $out = [];
        foreach ($fields as $f) {
            $v = $data[$f['key']] ?? '';
            if (self::isEmpty($v)) continue;
            $out[] = ['label' => unlink_named((string)$f['label']), 'value' => is_array($v) ? implode(', ', $v) : $v];
        }
        return $out;
    }

    /** @return array<string, string> */
    private static function checkFields(array $fields, array $data): array
    {
        $errors = [];
        foreach ($fields as $f) {
            $v = $data[$f['key']];
            if (self::isEmpty($v)) {
                if (empty($f['required'])) continue;
                $errors[$f['key']] = match ($f['type']) {
                    'checkbox'        => self::ERR_CHOICES,
                    'radio', 'select' => self::ERR_CHOICE,
                    'email'           => self::ERR_EMAIL_REQUIRED,
                    default           => self::ERR_REQUIRED,
                };
            } elseif ($f['type'] === 'email' && !filter_var($v, FILTER_VALIDATE_EMAIL)) {
                $errors[$f['key']] = self::ERR_EMAIL_INVALID;
            }
        }
        return $errors;
    }

    /** Untrusted input → trimmed text, or for choices only what the form offers. */
    private static function read(array $f, mixed $raw): string|array
    {
        $options = (array)($f['options'] ?? []);
        if ($f['type'] === 'checkbox') {
            $picked = array_map(self::text(...), is_array($raw) ? $raw : []);
            return array_values(array_filter($options, fn($o) => in_array($o, $picked, true)));
        }
        $value = self::text($raw);
        if (in_array($f['type'], FormDefinition::OPTION_TYPES, true) && !in_array($value, $options, true)) return '';
        return $value;
    }

    /** Broken UTF-8 would make json_encode() fail and the whole submission vanish. */
    private static function text(mixed $raw): string
    {
        return is_string($raw) ? trim(mb_scrub($raw, 'UTF-8')) : '';
    }

    private static function isVisible(array $f, array $data): bool
    {
        $when = $f['show_if'] ?? null;
        if (!is_array($when) || !array_key_exists($when['field'] ?? '', $data)) return true;
        return in_array($when['option'] ?? '', (array)$data[$when['field']], true);
    }

    private static function isEmpty(string|array $v): bool
    {
        return $v === '' || $v === [];
    }
}
