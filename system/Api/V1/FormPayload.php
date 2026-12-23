<?php
declare(strict_types=1);
namespace App\Api\V1;

use App\Http\FrameEmbed;
use App\Service\FormDefinition;
use App\Service\FormWriter;

/**
 * Request body of POST/PATCH /forms: checks and the merge with the stored form.
 *
 * FormDefinition::normalise() quietly drops what the builder could never send.
 * An API client has no screen to notice that on, so here a broken field, step
 * or condition is an error with its path ("fields[2].show_if").
 */
final class FormPayload
{
    private const MAX_FIELDS  = 100;
    private const MAX_STEPS   = 20;
    private const MAX_OPTIONS = 100;
    /** Length caps of the plain string properties. */
    private const STRINGS = [
        'title' => 200, 'description' => 10000, 'locale' => 8, 'kind' => 8, 'success_message' => 2000,
        'task_title_template' => 500, 'promo_code' => 64, 'promo_label' => 200,
    ];

    /** @var array<string,string> path => code */
    private array $errors = [];

    /** @param array $data the whole form as it will be saved */
    private function __construct(public readonly array $data) {}

    /** @param array|null $stored forms row on PATCH: keys absent from $body keep its values */
    public static function from(array $body, ?array $stored = null): self
    {
        $keep = [];
        if ($stored !== null) {
            $keep = FormDefinition::decode($stored) + array_intersect_key($stored, array_flip([
                'title', 'description', 'locale', 'project_id', 'task_title_template', 'success_message',
            ]));
            $keep['auto_create_task'] = !empty($stored['auto_create_task']);
            $keep['footer'] = json_decode((string)($stored['footer_json'] ?? ''), true) ?: [];
            if (is_array($body['footer'] ?? null)) $body['footer'] += $keep['footer'];
        }
        $p = new self($body + $keep);
        $p->checkTexts($stored !== null, $body);
        // Untouched parts are not re-judged: a form saved long ago stays editable.
        if ($stored === null || array_intersect_key($body, ['kind' => 1, 'steps' => 1, 'fields' => 1])) {
            $p->checkDefinition(array_key_exists('steps', $body));
        }
        return $p;
    }

    /** @return array<string,string> */
    public function errors(): array { return $this->errors; }

    private function checkTexts(bool $isPatch, array $body): void
    {
        // null is not "keep" and not "clear" here; taken as either it would wipe data.
        foreach (['fields', 'footer', 'locale', 'embed_domains'] as $k) {
            if (array_key_exists($k, $body) && $body[$k] === null) $this->fail($k, 'invalid');
        }
        foreach (self::STRINGS as $k => $max) {
            $v = $body[$k] ?? null;
            if ($v === null) continue;
            if (!is_string($v)) $this->fail($k, 'invalid');
            elseif (mb_strlen($v) > $max) $this->fail($k, 'too_long');
        }
        if ((!$isPatch || array_key_exists('title', $body)) && self::blank($body['title'] ?? null)) $this->fail('title', 'required');
        if (isset($body['locale']) && !in_array($body['locale'], available_locales(), true)) $this->fail('locale', 'unknown');
        if (array_key_exists('kind', $body)
            && !in_array($body['kind'], [FormDefinition::KIND_FORM, FormDefinition::KIND_QUIZ], true)) $this->fail('kind', 'unknown');
        if (isset($body['project_id']) && (!is_int($body['project_id']) || $body['project_id'] < 1)) $this->fail('project_id', 'invalid');
        $this->checkBool($body, 'auto_create_task', '');
        if (($body['auto_create_task'] ?? false) === true && empty($this->data['project_id'])) $this->fail('auto_create_task', 'project_required');

        $this->checkEmbedDomains($body['embed_domains'] ?? []);

        $footer = $body['footer'] ?? [];
        if (!is_array($footer)) { $this->fail('footer', 'invalid'); return; }
        foreach (FormWriter::FOOTER_FLAGS as $k) $this->checkBool($footer, $k, 'footer.');
        foreach ([...FormWriter::FOOTER_TEXTS, 'note'] as $k) {
            if (!isset($footer[$k])) continue;
            if (!is_string($footer[$k])) $this->fail("footer.$k", 'invalid');
            elseif (mb_strlen($footer[$k]) > ($k === 'note' ? 10000 : 500)) $this->fail("footer.$k", 'too_long');
        }
    }

    private function checkEmbedDomains(mixed $domains): void
    {
        if (!is_array($domains) || !array_is_list($domains)) { $this->fail('embed_domains', 'invalid'); return; }
        $error = FrameEmbed::parse($domains)[1];
        if ($error) $this->fail('embed_domains' . ($error['at'] === null ? '' : "[{$error['at']}]"), $error['code']);
    }

    /** @param bool $ownSteps the steps came with the request, not from the stored form */
    private function checkDefinition(bool $ownSteps): void
    {
        $isQuiz = ($this->data['kind'] ?? null) === FormDefinition::KIND_QUIZ;
        $steps  = $this->data['steps'] ?? null;
        if ($steps !== null && (!is_array($steps) || !array_is_list($steps))) { $this->fail('steps', 'invalid'); return; }
        $contact = $this->checkSteps($steps ?? [], $isQuiz, $ownSteps);

        $fields = $this->data['fields'] ?? null;
        if ($fields !== null && (!is_array($fields) || !array_is_list($fields))) { $this->fail('fields', 'invalid'); return; }
        // A quiz gets its contact fields by itself; a form without fields has nothing to send.
        if (!$fields) { if (!$isQuiz) $this->fail('fields', 'required'); return; }
        if (count($fields) > self::MAX_FIELDS) { $this->fail('fields', 'too_many'); return; }

        $stepIds = $isQuiz || $steps !== null ? array_column(array_filter($steps ?? [], 'is_array'), 'id') : null;
        $seen = $choices = [];
        foreach ($fields as $i => $f) {
            $at = "fields[$i]";
            if (!is_array($f)) { $this->fail($at, 'invalid'); continue; }
            $step = $stepIds === null ? null : ($f['step'] ?? null);
            if ($stepIds !== null && !in_array($step, $stepIds, true)) {
                $this->fail("$at.step", $step === null ? 'required' : 'unknown');
            }
            $key = $this->checkKey($at, $f, $isQuiz, $contact !== null && $step === $contact, $seen);
            $isContact = $contact !== null && $step === $contact && isset(FormDefinition::CONTACT_FIELDS[$key]);
            $this->checkField($at, $f, $isContact ? FormDefinition::CONTACT_FIELDS[$key] : null);

            $when = $f['show_if'] ?? null;
            if ($isContact) {
                if ($when !== null) $this->fail("$at.show_if", 'not_allowed');
            } elseif ($when !== null) {
                $target = is_array($when) && is_string($when['field'] ?? null) ? ($choices[$when['field']] ?? null) : null;
                if ($target === null || $target['step'] !== $step) $this->fail("$at.show_if", 'unknown_field');
                elseif (!in_array($when['option'] ?? null, $target['options'], true)) $this->fail("$at.show_if", 'unknown_option');
            } elseif ($key !== '' && is_array($f['options'] ?? null) && in_array($f['type'] ?? null, FormDefinition::OPTION_TYPES, true)) {
                $choices[$key] = ['step' => $step, 'options' => $f['options']];
            }
        }
    }

    /** @return string|null id of the contact step the client named (quiz only) */
    private function checkSteps(array $steps, bool $isQuiz, bool $ownSteps): ?string
    {
        if (count($steps) > self::MAX_STEPS) $this->fail('steps', 'too_many');
        $contact = null;
        $seen = [];
        foreach ($steps as $i => $s) {
            $at = "steps[$i]";
            if (!is_array($s)) { $this->fail($at, 'invalid'); continue; }
            $id = $s['id'] ?? null;
            if (!is_string($id) || preg_match('/^[a-z][a-z0-9_]{0,31}$/iD', $id) !== 1) $this->fail("$at.id", 'invalid');
            elseif (isset($seen[$id])) $this->fail("$at.id", 'duplicate');
            else $seen[$id] = true;
            $this->checkText($s, 'title', $at, 200);
            $this->checkText($s, 'note', $at, 1000);
            $this->checkBool($s, 'required', "$at.");
            $this->checkBool($s, 'contact', "$at.");
            if (empty($s['contact'])) continue;
            if (!$isQuiz) {
                // PATCH {"kind":"form"} on a quiz: its contact step becomes an ordinary one.
                if ($ownSteps) $this->fail("$at.contact", 'quiz_only');
            } elseif ($contact !== null) $this->fail("$at.contact", 'duplicate');
            elseif (is_string($id)) $contact = $id;
        }
        return $contact;
    }

    /** @param string|null $fixedType type of name / email / phone on the contact step */
    private function checkField(string $at, array $f, ?string $fixedType): void
    {
        $this->checkText($f, 'label', $at, 500);
        $this->checkBool($f, 'required', "$at.");
        if (self::blank($f['label'] ?? null)) $this->fail("$at.label", 'required');
        $type = $f['type'] ?? null;
        if (!in_array($type, FormDefinition::FIELD_TYPES, true)) { $this->fail("$at.type", 'unknown'); return; }
        if ($fixedType !== null) {
            if ($type !== $fixedType) $this->fail("$at.type", 'fixed');
            return;
        }
        if (!in_array($type, FormDefinition::OPTION_TYPES, true)) return;

        $options = $f['options'] ?? null;
        if (!is_array($options) || $options === []) { $this->fail("$at.options", 'required'); return; }
        if (count($options) > self::MAX_OPTIONS) { $this->fail("$at.options", 'too_many'); return; }
        $seen = [];
        foreach ($options as $o) {
            // An answer is matched to the option by its text, so the text must survive as sent.
            if (!is_string($o) || trim($o) === '' || trim($o) !== $o || preg_match('/[\r\n]/', $o)) { $this->fail("$at.options", 'invalid'); return; }
            if (mb_strlen($o) > 500) { $this->fail("$at.options", 'too_long'); return; }
            if (in_array($o, $seen, true)) { $this->fail("$at.options", 'duplicate'); return; }
            $seen[] = $o;
        }
    }

    /** A key may be left out; one that would be renamed on saving is an error. */
    private function checkKey(string $at, array $f, bool $isQuiz, bool $onContactStep, array &$seen): string
    {
        $key = $f['key'] ?? null;
        if ($key === null) return '';
        if (!is_string($key) || preg_match('/^[a-z0-9_]{1,64}$/D', $key) !== 1) { $this->fail("$at.key", 'invalid'); return ''; }
        if (isset($seen[$key])) $this->fail("$at.key", 'duplicate');
        elseif (in_array($key, FormDefinition::RESERVED_KEYS, true)
            || ($isQuiz && !$onContactStep && isset(FormDefinition::CONTACT_FIELDS[$key]))) $this->fail("$at.key", 'reserved');
        $seen[$key] = true;
        return $key;
    }

    private function checkText(array $row, string $k, string $at, int $max): void
    {
        if (!isset($row[$k])) return;
        if (!is_string($row[$k])) $this->fail("$at.$k", 'invalid');
        elseif (mb_strlen($row[$k]) > $max) $this->fail("$at.$k", 'too_long');
    }

    private function checkBool(array $row, string $k, string $prefix): void
    {
        if (isset($row[$k]) && !is_bool($row[$k])) $this->fail($prefix . $k, 'invalid');
    }

    private static function blank(mixed $v): bool { return !is_string($v) || trim($v) === ''; }

    private function fail(string $path, string $code): void { $this->errors[$path] ??= $code; }
}
