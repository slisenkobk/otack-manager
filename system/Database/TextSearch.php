<?php
declare(strict_types=1);
namespace App\Database;

/**
 * Case-insensitive substring search that works for Cyrillic and Polish
 * diacritics on both drivers. SQLite's built-in LOWER() folds only ASCII, so
 * there we use the mb_lower() UDF registered in SqliteDriver::postConnect;
 * MySQL's LOWER() is Unicode-aware on utf8mb4 columns.
 */
final class TextSearch
{
    /**
     * `(lower(a) LIKE ? OR lower(b) LIKE ?)` — bind needle() once per column.
     *
     * @param list<string> $columns trusted column names or SQL expressions
     */
    public static function anyLike(\PDO $pdo, array $columns): string
    {
        $lower = Connection::driverFor($pdo)?->name() === 'sqlite' ? 'mb_lower' : 'LOWER';
        return '(' . implode(' OR ', array_map(fn(string $c) => "$lower($c) LIKE ?", $columns)) . ')';
    }

    public static function needle(string $query): string
    {
        return '%' . mb_strtolower($query, 'UTF-8') . '%';
    }
}
