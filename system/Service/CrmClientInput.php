<?php
declare(strict_types=1);
namespace App\Service;

use App\Repository\CrmClientRepository;

/**
 * Validation of client and contact fields from the UI (lengths follow the
 * crm_clients / crm_contacts columns). Only keys present in the input are
 * returned, trimmed; problems throw CrmFieldError with a `crm.error.*` code.
 */
final class CrmClientInput
{
    private const CLIENT_MAX = ['name' => 200, 'tax_id' => 64, 'website' => 255, 'address' => 2000, 'notes' => 10000];
    private const CONTACT_MAX = ['name' => 200, 'role' => 120, 'phone' => 64, 'email' => 190];

    /** @return array<string,string> */
    public static function client(array $in, bool $requireName): array
    {
        $out = [];
        foreach (self::CLIENT_MAX as $k => $max) {
            if (!array_key_exists($k, $in)) continue;
            $out[$k] = self::text($k, $in[$k], $max);
        }
        if (array_key_exists('kind', $in)) {
            if (!in_array($in['kind'], CrmClientRepository::KINDS, true)) throw new CrmFieldError('kind', 'invalid');
            $out['kind'] = (string)$in['kind'];
        }
        if (($out['website'] ?? '') !== '' && !preg_match('#^https?://\S+$#i', $out['website'])) {
            throw new CrmFieldError('website', 'invalid_url');
        }
        self::needName($out, $requireName);
        return $out;
    }

    /** @return array<string,string> */
    public static function contact(array $in, bool $requireName): array
    {
        $out = [];
        foreach (self::CONTACT_MAX as $k => $max) {
            if (!array_key_exists($k, $in)) continue;
            $out[$k] = self::text($k, $in[$k], $max);
        }
        if (($out['email'] ?? '') !== '' && filter_var($out['email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new CrmFieldError('email', 'invalid');
        }
        self::needName($out, $requireName);
        return $out;
    }

    private static function needName(array $out, bool $require): void
    {
        if (($require || array_key_exists('name', $out)) && ($out['name'] ?? '') === '') {
            throw new CrmFieldError('name', 'name_required');
        }
    }

    private static function text(string $field, mixed $v, int $max): string
    {
        if ($v !== null && !is_scalar($v)) throw new CrmFieldError($field, 'invalid');
        $s = trim((string)$v);
        if (mb_strlen($s, 'UTF-8') > $max) throw new CrmFieldError($field, 'invalid');
        return $s;
    }
}
