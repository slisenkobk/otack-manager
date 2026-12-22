<?php
declare(strict_types=1);
namespace App\Controller\Concerns;

/** Reads the options of the locked 'choice' field out of a poll definition. */
trait ReadsPollChoices {
    /** @return array<string,string> option_key => option_label */
    private function choiceLabels(array $fields): array
    {
        foreach ($fields as $f) {
            if (($f['key'] ?? '') !== 'choice') continue;
            $out = [];
            foreach ((array)($f['options'] ?? []) as $opt) {
                if (is_array($opt) && isset($opt['key'])) {
                    $out[(string)$opt['key']] = (string)($opt['label'] ?? $opt['key']);
                }
            }
            return $out;
        }
        return [];
    }

    /** @return array<int,array{key:string,label:string}> options in definition order */
    private function choiceOptions(array $fields): array
    {
        foreach ($fields as $f) {
            if (($f['key'] ?? '') !== 'choice') continue;
            $out = [];
            foreach ((array)($f['options'] ?? []) as $opt) {
                if (is_array($opt) && isset($opt['key'])) {
                    $out[] = ['key' => (string)$opt['key'], 'label' => (string)($opt['label'] ?? $opt['key'])];
                }
            }
            return $out;
        }
        return [];
    }
}
