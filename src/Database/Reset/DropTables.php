<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database\Reset;

use GouveaTech\DataLayer\Connection;

/**
 * DROP TABLE IF EXISTS for each listed table, in the given order (children first). Never CASCADE. DDL commits
 * implicitly on MySQL; pair it with your migrations to rebuild the schema.
 */
final class DropTables implements ResetStrategy
{
    private TableList $tables;

    /** @param list<string> $tables */
    public function __construct(array $tables)
    {
        $this->tables = new TableList($tables);
    }

    public function name(): string
    {
        return 'drop tables';
    }

    public function reset(Connection $connection): void
    {
        foreach ($this->tables->quoted($connection) as $table) {
            $connection->executeStatement('DROP TABLE IF EXISTS ' . $table);
        }
    }
}
