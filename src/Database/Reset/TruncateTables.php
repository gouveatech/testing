<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database\Reset;

use GouveaTech\DataLayer\Connection;

/**
 * Empty the listed tables and restart their identity counters. PostgreSQL: one TRUNCATE ... RESTART IDENTITY for
 * all of them (never CASCADE, which would empty unlisted tables). MySQL: TRUNCATE TABLE each, which is DDL and
 * commits implicitly; MySQL refuses to truncate a table referenced by a foreign key unless
 * `$disableForeignKeyChecks` is true, and then the checks are re-enabled for the session in every exit path.
 * SQLite: DELETE FROM and the table's sqlite_sequence entry.
 */
final class TruncateTables implements ResetStrategy
{
    private TableList $tables;

    /** @param list<string> $tables */
    public function __construct(array $tables, private readonly bool $disableForeignKeyChecks = false)
    {
        $this->tables = new TableList($tables);
    }

    public function name(): string
    {
        return 'truncate tables';
    }

    public function reset(Connection $connection): void
    {
        $quoted = $this->tables->quoted($connection);
        switch ($connection->driver()) {
            case 'pgsql':
                $connection->executeStatement('TRUNCATE TABLE ' . implode(', ', $quoted) . ' RESTART IDENTITY');
                break;
            case 'mysql':
                if ($this->disableForeignKeyChecks) {
                    $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
                }
                try {
                    foreach ($quoted as $table) {
                        $connection->executeStatement('TRUNCATE TABLE ' . $table);
                    }
                } finally {
                    if ($this->disableForeignKeyChecks) {
                        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
                    }
                }
                break;
            default:
                $hasSequence = $connection->fetchOne("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_sequence'") !== null;
                foreach ($this->tables->tables as $index => $table) {
                    $connection->executeStatement('DELETE FROM ' . $quoted[$index]);
                    if ($hasSequence) {
                        $connection->executeStatement('DELETE FROM sqlite_sequence WHERE name = ?', [$table]);
                    }
                }
        }
    }
}
