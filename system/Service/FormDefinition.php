<?php
declare(strict_types=1);
namespace App\Service;

/**
 * What a form or quiz consists of: fields, steps, show conditions, promo code.
 *
 * normalise() turns a builder payload into the stored shape, decode() reads it
 * back. Fields stay one flat list in display order (submissions, the API and
 * task templates rely on it); a staged form adds `step` to each field.
 *
 *   step:  {id, title, required, contact, note}
 *   field: {key, type, label, required, options[], step?, show_if?: {field, option}}
 */
final class FormDefinition
{
    public const KIND_FORM = 'form';
    public const KIND_QUIZ = 'quiz';

    public const FIELD_TYPES  = ['text', 'textarea', 'email', 'phone', 'number', 'select', 'radio', 'checkbox'];
    public const OPTION_TYPES = ['select', 'radio', 'checkbox'];

    /** Input names the public page uses itself; a field may not take them. */
    public const RESERVED_KEYS = ['ts', 'ts_sig', FormSpamGuard::HONEYPOT_FIELD];

    /** Fields every quiz collects on its last step. Key => fixed type. */
    public const CONTACT_FIELDS = ['name' => 'text', 'email' => 'email', 'phone' => 'phone'];

    private const STEP_ID_RE = '/^[a-z][a-z0-9_]{0,31}$/i';

    /**
     * @param array  $payload decoded builder JSON: kind, steps (null = one page), fields, promo_code, promo_label
     * @param string $locale  form language — default titles and labels are written in it
     * @return array{kind:string, steps:?array, fields:array, promo_code:?string, promo_label:?string}
     */
    public static function normalise(array $payload, string $locale): array
    {
        $isQuiz = ($payload['kind'] ?? null) === self::KIND_QUIZ;
        $staged = $isQuiz || is_array($payload['steps'] ?? null);

        $fields = self::cleanFields($payload['fields'] ?? null);
        $steps  = $staged ? self::cleanSteps($payload['steps'] ?? null, $isQuiz) : [];
        if ($staged) {
            [$fields, $steps] = self::placeFields($fields, $steps);
        } else {
            // On a one-page form a leftover `step` means nothing; conditions span the whole form.
            foreach ($fields as $i => $_) unset($fields[$i]['step']);
        }

        $fields = self::assignKeys($fields, $isQuiz ? self::contactStepId($steps) : null);
        if ($isQuiz) $fields = self::completeContacts($fields, $steps);
        if ($staged) [$fields, $steps] = self::orderBySteps($fields, $steps);
        $fields = self::resolveConditions($fields);
        [$fields, $steps] = self::fillDefaultTexts($fields, $steps, $locale);

        $code  = self::line($payload['promo_code'] ?? '', 64);
        $label = self::line($payload['promo_label'] ?? '', 200);
        return [
            'kind'        => $isQuiz ? self::KIND_QUIZ : self::KIND_FORM,
            'steps'       => $staged ? $steps : null,
            'fields'      => $fields,
            'promo_code'  => $code !== '' ? $code : null,
            'promo_label' => $label !== '' ? $label : null,
        ];
    }

    /**
     * Stored row → the same shape, tolerant to rows saved before quizzes.
     *
     * @return array{kind:string, steps:?array, fields:array, promo_code:?string, promo_label:?string}
     */
    public static function decode(array $form): array
    {
        $fields = json_decode((string)($form['fields_json'] ?? ''), true);
        $steps  = json_decode((string)($form['steps_json'] ?? ''), true);
        $text   = fn(string $k): ?string => ($form[$k] ?? null) === null || $form[$k] === '' ? null : (string)$form[$k];
        return [
            'kind'        => ($form['kind'] ?? null) === self::KIND_QUIZ ? self::KIND_QUIZ : self::KIND_FORM,
            'steps'       => is_array($steps) ? $steps : null,
            'fields'      => is_array($fields) ? $fields : [],
            'promo_code'  => $text('promo_code'),
            'promo_label' => $text('promo_label'),
        ];
    }

    /**
     * Fields split by step, in step order. A field without a known step belongs
     * to the first one, so nothing can slip past the per-step checks.
     *
     * @return array<string, list<array>> step id => fields
     */
    public static function fieldsByStep(array $fields, array $steps): array
    {
        $out = [];
        foreach ($steps as $s) $out[$s['id']] = [];
        $first = array_key_first($out);
        if ($first === null) return [];
        foreach ($fields as $f) {
            $id = $f['step'] ?? '';
            $out[isset($out[$id]) ? $id : $first][] = $f;
        }
        return $out;
    }

    // ─── fields ─────────────────────────────────────────────────────────────

    /** Drops broken entries. `_key`, `_n`, `_when` are working data for the next passes. */
    private static function cleanFields(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? array_values($raw) : [] as $i => $f) {
            if (!is_array($f)) continue;
            $type  = self::text($f['type'] ?? '');
            $label = self::text($f['label'] ?? '');
            if ($label === '' || !in_array($type, self::FIELD_TYPES, true)) continue;

            $options = [];
            if (in_array($type, self::OPTION_TYPES, true)) {
                foreach ((array)($f['options'] ?? []) as $opt) {
                    $opt = self::text($opt);
                    if ($opt !== '' && !in_array($opt, $options, true)) $options[] = $opt;
                }
            }
            $when = is_array($f['show_if'] ?? null) ? $f['show_if'] : null;
            $out[] = [
                'key'      => '',
                'type'     => $type,
                'label'    => $label,
                'required' => !empty($f['required']),
                'options'  => $options,
                'step'     => self::text($f['step'] ?? ''),
                '_key'     => self::text($f['key'] ?? ''),
                '_n'       => $i + 1,
                '_when'    => $when ? ['field' => self::text($when['field'] ?? ''), 'option' => self::text($when['option'] ?? '')] : null,
            ];
        }
        return $out;
    }

    /**
     * Final keys. First every field that can keep its own key gets it, then the
     * rest take a suffix — so a duplicate never pushes a neighbour off the key
     * its stored answers live under. On a quiz name/email/phone belong to the
     * contact step; anywhere else they are renamed.
     */
    private static function assignKeys(array $fields, ?string $contactStep): array
    {
        $taken = array_fill_keys(self::RESERVED_KEYS, true);
        if ($contactStep !== null) $taken += array_fill_keys(array_keys(self::CONTACT_FIELDS), true);

        $contacts = [];
        $pending  = [];
        foreach ($fields as $i => $f) {
            $base = (string)preg_replace('/[^a-z0-9_]+/', '_', strtolower($f['_key']));
            if ($contactStep !== null && ($f['step'] ?? null) === $contactStep
                && isset(self::CONTACT_FIELDS[$base]) && !isset($contacts[$base])) {
                $contacts[$base] = true;
                $fields[$i]['key']      = $base;
                $fields[$i]['type']     = self::CONTACT_FIELDS[$base];
                $fields[$i]['required'] = $base === 'email' || $f['required'];
                $fields[$i]['options']  = [];
                $fields[$i]['_when']    = null;
            } elseif ($base !== '' && !isset($taken[$base])) {
                $taken[$base] = true;
                $fields[$i]['key'] = $base;
            } else {
                $pending[$i] = $base !== '' ? $base : 'field_' . $f['_n'];
            }
        }
        foreach ($pending as $i => $base) {
            $key = $base;
            for ($n = 2; isset($taken[$key]); $n++) $key = $base . '_' . $n;
            $taken[$key] = true;
            $fields[$i]['key'] = $key;
        }
        return $fields;
    }

    /** Adds the contact fields the payload lacks. Labels come later, in the form's language. */
    private static function completeContacts(array $fields, array $steps): array
    {
        $step = self::contactStepId($steps);
        $have = array_column($fields, 'key');
        foreach (self::CONTACT_FIELDS as $key => $type) {
            if (in_array($key, $have, true)) continue;
            $fields[] = [
                'key' => $key, 'type' => $type, 'label' => '', 'required' => $key === 'email',
                'options' => [], 'step' => $step, '_key' => $key, '_n' => 0, '_when' => null,
            ];
        }
        return $fields;
    }

    /**
     * show_if survives only when it points to an unconditional choice field
     * above, on the same step, and to one of its options. The reference comes
     * with the key the builder knew, so it is matched by that and rewritten.
     */
    private static function resolveConditions(array $fields): array
    {
        $above = [];
        $out   = [];
        foreach ($fields as $f) {
            $when = $f['_when'];
            $old  = $f['_key'];
            unset($f['_key'], $f['_n'], $f['_when']);
            if ($when !== null) {
                foreach ($above as [$key, $target]) {
                    if ($key !== $when['field'] || ($target['step'] ?? null) !== ($f['step'] ?? null)) continue;
                    if (isset($target['show_if']) || !in_array($when['option'], $target['options'], true)) continue;
                    $f['show_if'] = ['field' => $target['key'], 'option' => $when['option']];
                    break;
                }
            }
            $out[] = $f;
            if ($old !== '' && in_array($f['type'], self::OPTION_TYPES, true)) $above[] = [$old, $f];
        }
        return $out;
    }

    // ─── steps ──────────────────────────────────────────────────────────────

    /** Valid, uniquely identified steps; on a quiz exactly one contact step, always last. */
    private static function cleanSteps(mixed $raw, bool $isQuiz): array
    {
        $raw = array_values(array_filter(is_array($raw) ? $raw : [], 'is_array'));
        $ids = [];
        foreach ($raw as $s) $ids[self::text($s['id'] ?? '')] = false;

        $out = [];
        $contact = null;
        foreach ($raw as $s) {
            $id = self::text($s['id'] ?? '');
            if (preg_match(self::STEP_ID_RE, $id) !== 1 || $ids[$id]) $id = self::freeStepId($ids);
            $ids[$id] = true;
            $step = self::step($id, self::line($s['title'] ?? '', 200), !empty($s['required']),
                mb_substr(self::text($s['note'] ?? ''), 0, 1000));
            if ($isQuiz && $contact === null && !empty($s['contact'])) {
                $contact = $step;
                continue;
            }
            $out[] = $step;
        }
        if ($isQuiz) {
            $contact ??= self::step(self::freeStepId($ids));
            $out[] = array_merge($contact, ['required' => true, 'contact' => true]);
        }
        return $out;
    }

    /**
     * Fields that point nowhere go to the first ordinary step. If there is none
     * (a one-page form switched to steps) it is created, and required — an
     * optional one would silently stop enforcing its required fields.
     */
    private static function placeFields(array $fields, array $steps): array
    {
        $ids   = array_fill_keys(array_column($steps, 'id'), true);
        $first = current(array_filter($steps, fn($s) => !$s['contact'])) ?: null;
        foreach ($fields as $i => $f) {
            if (isset($ids[$f['step']])) continue;
            if ($first === null) {
                $first = self::step(self::freeStepId($ids), '', true);
                array_unshift($steps, $first);
            }
            $fields[$i]['step'] = $first['id'];
        }
        return [$fields, $steps];
    }

    /** Sorts fields by step (order inside a step is kept) and drops steps left empty. */
    private static function orderBySteps(array $fields, array $steps): array
    {
        $byStep = self::fieldsByStep($fields, $steps);
        $steps  = array_values(array_filter($steps, fn($s) => $byStep[$s['id']] !== []));
        return [array_merge(...array_values($byStep)), $steps];
    }

    private static function step(string $id, string $title = '', bool $required = false, string $note = ''): array
    {
        return ['id' => $id, 'title' => $title, 'required' => $required, 'contact' => false, 'note' => $note];
    }

    private static function contactStepId(array $steps): ?string
    {
        foreach ($steps as $s) if ($s['contact']) return $s['id'];
        return null;
    }

    private static function freeStepId(array $ids): string
    {
        for ($n = 1; isset($ids['s' . $n]); $n++);
        return 's' . $n;
    }

    // ─── texts ──────────────────────────────────────────────────────────────

    /** Blank step titles and contact labels get defaults in the form's language, not the editor's. */
    private static function fillDefaultTexts(array $fields, array $steps, string $locale): array
    {
        $before = user_locale();
        $use = function (string $code): void {
            $GLOBALS['__i18n_locale_resolved__'] = $code;
            unset($GLOBALS['__i18n_catalog__'], $GLOBALS['__i18n_locale__']);
        };
        $use($locale);
        try {
            foreach ($steps as $i => $s) {
                if ($s['title'] !== '') continue;
                $steps[$i]['title'] = $s['contact']
                    ? t('js.form_builder.contact_title')
                    : t('js.form_builder.step_num', ['n' => (string)($i + 1)]);
            }
            foreach ($fields as $i => $f) {
                if ($f['label'] !== '') continue;
                $fields[$i]['label'] = match ($f['key']) {
                    'name'  => t('js.form_builder.contact_name'),
                    'email' => t('js.form_builder.contact_email'),
                    default => t('js.form_builder.contact_phone'),
                };
            }
        } finally {
            $use($before);
        }
        return [$fields, $steps];
    }

    private static function text(mixed $v): string
    {
        return is_scalar($v) ? trim((string)$v) : '';
    }

    /** Single-line text cut to a column width. */
    private static function line(mixed $v, int $max): string
    {
        return trim(mb_substr((string)preg_replace('/\s+/u', ' ', self::text($v)), 0, $max));
    }
}
