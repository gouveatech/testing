<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database\Reset;

use GouveaTech\DataLayer\Connection;

/**
 * DELETE FROM each listed table, in the given order (children before parents). Plain DML on every driver, so it
 * never commits implicitly; auto-increment counters are left as they are.
 */
final class DeleteRows implements ResetStrategy
{
    private TableList $tables;

    /** @param list<string> $tables */
    public function __construct(array $tables)
    {
        $this->tables = new TableList($tables);
    }

    public function name(): string
    {
        return 'delete rows';
    }

    public function reset(Connection $connection): void
    {
        foreach ($this->tables->quoted($connection) as $table) {
            $connection->executeStatement('DELETE FROM ' . $table);
        }
    }
}
