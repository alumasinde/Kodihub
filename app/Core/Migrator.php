<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use RuntimeException;

/**
 * Runs numbered migrations from database/migrations/. Each file is named
 * NNNN_snake_name.php and returns `new class implements Migration`. Applied
 * files are recorded in schema_migrations with a batch number so
 * `migrate:rollback` can undo the last batch in reverse order.
 *
 * Uses the migrator DB user (DDL rights), never the app user.
 */
final class Migrator
{
    public function __construct(
        private readonly PDO $db,
        private readonly string $migrationsPath,
    ) {
    }

    public function ensureTable(): void
    {
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                migration VARCHAR(160) NOT NULL PRIMARY KEY,
                batch     INT UNSIGNED NOT NULL,
                ran_at    DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    /** @return list<string> Migration names that have not run yet, in order. */
    public function pending(): array
    {
        $applied = $this->applied();

        return array_values(array_filter(
            $this->files(),
            static fn (string $name): bool => !isset($applied[$name]),
        ));
    }

    /**
     * Runs all pending migrations as one batch.
     *
     * @return list<string> names that ran
     */
    public function migrate(): array
    {
        $this->ensureTable();
        $batch = $this->nextBatch();
        $ran = [];

        foreach ($this->pending() as $name) {
            $this->instance($name)->up($this->db);
            $this->db->prepare('INSERT INTO schema_migrations (migration, batch, ran_at) VALUES (?, ?, UTC_TIMESTAMP())')
                ->execute([$name, $batch]);
            $ran[] = $name;
        }

        return $ran;
    }

    /**
     * Rolls back the last $steps batches, newest first.
     *
     * @return list<string> names reverted
     */
    public function rollback(int $steps = 1): array
    {
        $this->ensureTable();
        $reverted = [];

        $batches = $this->query(
            'SELECT DISTINCT batch FROM schema_migrations ORDER BY batch DESC LIMIT ' . max(1, $steps)
        )->fetchAll(PDO::FETCH_COLUMN);

        foreach ($batches as $batch) {
            $stmt = $this->db->prepare('SELECT migration FROM schema_migrations WHERE batch = ? ORDER BY migration DESC');
            $stmt->execute([$batch]);

            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
                $this->instance($name)->down($this->db);
                $this->db->prepare('DELETE FROM schema_migrations WHERE migration = ?')->execute([$name]);
                $reverted[] = $name;
            }
        }

        return $reverted;
    }

    /** @return list<array{name: string, batch: int|null, ran_at: string|null}> */
    public function status(): array
    {
        $this->ensureTable();
        $applied = $this->applied();
        $rows = [];

        foreach ($this->files() as $name) {
            $rows[] = [
                'name' => $name,
                'batch' => isset($applied[$name]) ? (int) $applied[$name]['batch'] : null,
                'ran_at' => $applied[$name]['ran_at'] ?? null,
            ];
        }

        return $rows;
    }

    /** @return array<string, array{batch: string, ran_at: string}> name => row */
    private function applied(): array
    {
        $this->ensureTable();
        $rows = $this->query('SELECT migration, batch, ran_at FROM schema_migrations')->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $out[$row['migration']] = ['batch' => (string) $row['batch'], 'ran_at' => (string) $row['ran_at']];
        }

        return $out;
    }

    private function nextBatch(): int
    {
        return (int) $this->query('SELECT COALESCE(MAX(batch), 0) + 1 FROM schema_migrations')->fetchColumn();
    }

    /** @return list<string> Migration names (without .php), sorted. */
    private function files(): array
    {
        $files = glob($this->migrationsPath . '/*.php') ?: [];
        $names = array_map(static fn (string $f): string => basename($f, '.php'), $files);
        sort($names);

        return $names;
    }

    /** PDO::query() can return false despite ERRMODE_EXCEPTION in the type stubs. */
    private function query(string $sql): \PDOStatement
    {
        $stmt = $this->db->query($sql);
        if ($stmt === false) {
            throw new RuntimeException('Query failed: ' . $sql);
        }

        return $stmt;
    }

    private function instance(string $name): Migration
    {
        $file = $this->migrationsPath . '/' . $name . '.php';
        if (!is_file($file)) {
            throw new RuntimeException("Migration file missing: {$file}");
        }

        $migration = require $file;
        if (!$migration instanceof Migration) {
            throw new RuntimeException("{$name} must return a " . Migration::class);
        }

        return $migration;
    }
}
