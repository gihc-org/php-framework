<?php
declare(strict_types=1);

namespace Modolus;

/**
 * Thin SQLite wrapper. No static state — each instance owns its connection.
 * Created inside pipeline stage functions; destroyed when the stage returns.
 *
 * AUTO-INIT:
 *   If the database file does not yet exist, the constructor creates it and
 *   executes the provided $schema SQL. This ensures the schema is applied
 *   exactly once, on first use, with no external migration tooling required.
 *
 *   The $schema string may contain multiple statements separated by semicolons.
 *   Use INSERT OR IGNORE for seed data so re-running against an existing DB is safe.
 */
final class DbConnection
{
    private \SQLite3 $db;

    public function __construct(string $dbPath, string $schema = '')
    {
        $dir = dirname($dbPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $isNew     = !file_exists($dbPath);
        $this->db  = new \SQLite3($dbPath);
        $this->db->enableExceptions(true);
        $this->db->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON;');

        if ($isNew && $schema !== '') {
            $this->db->exec($schema);
        }
    }

    /**
     * Execute a SELECT and return all rows as associative arrays.
     * @param mixed[] $params Positional bindings (? placeholders).
     * @return array[]
     */
    public function query(string $sql, array $params = []): array
    {
        $stmt = $this->db->prepare($sql);
        foreach ($params as $i => $val) {
            $stmt->bindValue($i + 1, $val);
        }

        $result = $stmt->execute();
        $rows   = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }
        $result->finalize();
        return $rows;
    }

    /**
     * Execute an INSERT / UPDATE / DELETE.
     * Returns number of rows affected.
     */
    public function execute(string $sql, array $params = []): int
    {
        $stmt = $this->db->prepare($sql);
        foreach ($params as $i => $val) {
            $stmt->bindValue($i + 1, $val);
        }
        $stmt->execute();
        return $this->db->changes();
    }

    public function lastInsertId(): int
    {
        return (int) $this->db->lastInsertRowID();
    }

    public function close(): void
    {
        $this->db->close();
    }
}
