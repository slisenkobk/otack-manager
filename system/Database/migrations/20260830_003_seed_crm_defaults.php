<?php
declare(strict_types=1);

// Seed the default pipeline stages and project types (#88, D7) from
// system/Database/seeds/crm_defaults.php. Idempotent: each table is seeded
// only while it is empty, so operator edits are never overwritten.
//
// Language = the installation's language: settings.default_locale, else the
// first admin's own locale, else English (a fresh install runs migrations
// before the setup wizard, so it gets English names; admins rename stages in
// Settings later). Raw PDO keeps the migration self-contained and portable.
return function (\PDO $pdo): void {
    $defaults = require __DIR__ . '/../seeds/crm_defaults.php';
    $locales  = $defaults['locales'];

    $st = $pdo->prepare('SELECT value FROM settings WHERE `key` = ?');
    $st->execute(['default_locale']);
    $locale = (string)($st->fetchColumn() ?: '');
    if (!in_array($locale, $locales, true)) {
        $locale = (string)($pdo->query(
            "SELECT locale FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1"
        )->fetchColumn() ?: '');
    }
    if (!in_array($locale, $locales, true)) $locale = 'en';
    // Name columns follow the phase/color pair in each stage row.
    $nameIdx = array_search($locale, $locales, true);

    $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');

    if ((int)$pdo->query('SELECT COUNT(*) FROM crm_stages')->fetchColumn() === 0) {
        $ins = $pdo->prepare(
            'INSERT INTO crm_stages (name, color, position, phase, created_at) VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($defaults['stages'] as $pos => $s) {
            $ins->execute([$s[2 + $nameIdx], $s[1], $pos, $s[0], $now]);
        }
    }

    if ((int)$pdo->query('SELECT COUNT(*) FROM crm_project_types')->fetchColumn() === 0) {
        $ins = $pdo->prepare('INSERT INTO crm_project_types (name, position) VALUES (?, ?)');
        foreach ($defaults['types'] as $pos => $tp) {
            $ins->execute([$tp[$nameIdx], $pos]);
        }
    }
};
