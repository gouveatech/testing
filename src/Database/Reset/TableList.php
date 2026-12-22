<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database\Reset;

use GouveaTech\Testing\Exception\InvalidTestConfigurationException;
use GouveaTech\Testing\Exception\UnsafeDatabaseOperationException;
use InvalidArgumentException;

/** @internal An explicit, ordered, duplicate-free list of tables, quoted by DataLayer's identifier rules. */
final class TableList
{
    /** @var list<string> */
    public readonly array $tables;

    /** @param array<array-key, string> $tables */
    public function __construct(array $tables)
    {
        if ($tables === []) {
            throw new InvalidTestConfigurationException('A reset strategy needs an explicit, non-empty list of tables.');
        }
        foreach ($tables as $table) {
            /** @phpstan-ignore function.alreadyNarrowedType (callers without static analysis can pass anything) */
            if (!is_string($table) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)?\z/D', $table) !== 1) {
                throw new InvalidTestConfigurationException('A reset strategy received an invalid table name.');
            }
        }
        if (count(array_unique($tables)) !== count($tables)) {
            throw new InvalidTestConfigurationException('A reset strategy lists the same table twice.');
        }
        $this->tables = array_values($tables);
    }

    /** @return list<string> */
    public function quoted(ResetContext $context): array
    {
        $quoted = [];
        foreach ($this->tables as $table) {
            $separator = strpos($table, '.');
            if ($separator !== false) {
                $schema = substr($table, 0, $separator);
                $allowed = match ($context->driver) {
                    'mysql' => $schema === $context->target->database,
                    'sqlite' => strtolower($schema) === 'main',
                    default => true,
                };
                if (!$allowed) {
                    throw new UnsafeDatabaseOperationException('A reset strategy cannot address a table outside the authorized database.');
                }
            }
            try {
                $quoted[] = $context->quoteIdentifier($table);
            } catch (InvalidArgumentException $failure) {
                throw new InvalidTestConfigurationException('A reset strategy received an invalid table name.', 0, $failure);
            }
        }

        return $quoted;
    }
}
