<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database\Reset;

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

    public function plan(ResetContext $context): ResetPlan
    {
        $statements = [];
        foreach ($this->tables->quoted($context) as $table) {
            $statements[] = new ResetStatement('DROP TABLE IF EXISTS ' . $table);
        }

        return new ResetPlan($statements);
    }
}
