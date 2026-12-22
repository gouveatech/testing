<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database\Reset;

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

    public function plan(ResetContext $context): ResetPlan
    {
        $quoted = $this->tables->quoted($context);
        switch ($context->driver) {
            case 'pgsql':
                return new ResetPlan([new ResetStatement('TRUNCATE TABLE ' . implode(', ', $quoted) . ' RESTART IDENTITY')]);
            case 'mysql':
                $statements = [];
                foreach ($quoted as $table) {
                    $statements[] = new ResetStatement('TRUNCATE TABLE ' . $table);
                }
                return new ResetPlan(
                    $statements,
                    $this->disableForeignKeyChecks ? [new ResetStatement('SET FOREIGN_KEY_CHECKS = 0')] : [],
                    $this->disableForeignKeyChecks ? [new ResetStatement('SET FOREIGN_KEY_CHECKS = 1')] : [],
                );
            default:
                $statements = [];
                foreach ($this->tables->tables as $index => $table) {
                    $statements[] = new ResetStatement('DELETE FROM ' . $quoted[$index]);
                    if ($context->hasSqliteSequence) {
                        $separator = strrpos($table, '.');
                        $name = $separator === false ? $table : substr($table, $separator + 1);
                        $statements[] = new ResetStatement('DELETE FROM sqlite_sequence WHERE name = ?', [$name]);
                    }
                }
                return new ResetPlan($statements);
        }
    }
}
