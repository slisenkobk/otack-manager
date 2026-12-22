<?php
declare(strict_types=1);
namespace App\Database\Schema;

use App\Database\Driver\DriverInterface;

/**
 * Driver-aware façade passed to every migration. Migrations call into
 * this object instead of executing raw SQL against the PDO directly —
 * the driver decides what DDL to emit.
 *
 * Migrations that genuinely need raw access (seeding rows, complex
 * data migrations) reach for `$schema->pdo()`. Schema-shaping work
 * goes through createTable / alterTable / createIndex.
 */
final class Schema
{
    public function __construct(
        private \PDO $pdo,
        private DriverInterface $driver,
    ) {}

    public function pdo(): \PDO { return $this->pdo; }
    public function driver(): DriverInterface { return $this->driver; }
    public function driverName(): string { return $this->driver->name(); }

    /**
     * Build a brand-new table. The callback receives a Blueprint;
     * compile + execute happens once the callback returns.
     */
    public function createTable(string $name, callable $build): void
    {
        $bp = new Blueprint($name);
        $build($bp);
        $this->runStatements($this->driver->compileCreateTable($bp));
    }

    /** Convenience for the common pattern. */
    public function createTableIfNotExists(string $name, callable $build): void
    {
        $bp = new Blueprint($name);
        $bp->ifNotExists();
        $build($bp);
        $this->runStatements($this->driver->compileCreateTable($bp));
    }

    /**
     * Apply changes to an existing table. The callback can use the same
     * Blueprint surface as createTable, but only the column additions
     * and indexes are emitted as ALTER / CREATE INDEX statements.
     */
    public function alterTable(string $name, callable $build): void
    {
        $bp = new Blueprint($name);
        $build($bp);
        $this->runStatements($this->driver->compileAlterTable($bp));
    }

    /**
     * Whether a column is already there. Lets an ALTER migration be re-run
     * safely: MySQL DDL is not transactional, so a migration that died halfway
     * finds part of its columns in place on the next run.
     */
    public function hasColumn(string $table, string $column): bool
    {
        $stmt = $this->pdo->prepare($this->driver->name() === 'mysql'
            ? 'SELECT 1 FROM information_schema.columns
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
            : 'SELECT 1 FROM pragma_table_info(?) WHERE name = ?');
        $stmt->execute([$table, $column]);
        return $stmt->fetchColumn() !== false;
    }

    /** Drop a table if it exists. Used very rarely (per data-preservation rule). */
    public function dropTableIfExists(string $name): void
    {
        $this->pdo->exec('DROP TABLE IF EXISTS ' . $name);
    }

    /**
     * Escape hatch for genuinely complex migrations that don't fit the
     * DSL (e.g. complex data backfills). Should be used sparingly — the
     * lint test in step 5 greps for usages to keep them visible.
     */
    public function execute(string $sql): void
    {
        $this->pdo->exec($sql);
    }

    /** @param string[] $stmts */
    private function runStatements(array $stmts): void
    {
        foreach ($stmts as $sql) {
            if (trim($sql) === '') continue;
            try {
                $this->pdo->exec($sql);
            } catch (\PDOException $e) {
                // MySQL has no CREATE INDEX IF NOT EXISTS and its DDL is not
                // transactional: a re-run of a half-applied migration finds
                // the table (IF NOT EXISTS) but dies on its first index with
                // 1061 "Duplicate key name". Skip only that case.
                if ((int)($e->errorInfo[1] ?? 0) === 1061
                    && preg_match('/^\s*CREATE\s+(UNIQUE\s+)?INDEX\b/i', $sql) === 1) {
                    continue;
                }
                throw $e;
            }
        }
    }
}
