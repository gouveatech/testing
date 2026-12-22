<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database;

use GouveaTech\DataLayer\Connection;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;

/**
 * Read-only record assertions. Table and column names go through DataLayer's identifier validation and every value
 * is a bound parameter, so criteria can never change the SQL. A null criterion means IS NULL. Failure messages
 * redact values of columns whose names suggest secrets.
 */
final class DatabaseAssertions
{
    private const SENSITIVE_COLUMN = '/pass|secret|token|hash|key|salt|otp|pin/i';

    public function __construct(private readonly Connection $connection)
    {
    }

    /** @param array<array-key, scalar|null> $criteria */
    public function count(string $table, array $criteria = []): int
    {
        $query = $this->connection->table(self::identifier($this->connection, $table));
        foreach ($criteria as $column => $value) {
            if (!is_string($column)) {
                throw new InvalidTestConfigurationException('Database criteria must be keyed by column name.');
            }
            self::identifier($this->connection, $column);
            if ($value === null) {
                $query->whereNull($column);
            } elseif (is_scalar($value)) {
                $query->where($column, '=', $value);
            } else {
                throw new InvalidTestConfigurationException('Database criteria values must be scalars or null.');
            }
        }

        return $query->count();
    }

    /** @param array<string, scalar|null> $criteria */
    public function assertHas(string $table, array $criteria): void
    {
        Assert::assertGreaterThan(0, $this->count($table, $criteria), sprintf(
            'Table "%s" has no row matching %s.',
            $table,
            self::describe($criteria),
        ));
    }

    /** @param array<string, scalar|null> $criteria */
    public function assertMissing(string $table, array $criteria): void
    {
        $count = $this->count($table, $criteria);
        Assert::assertSame(0, $count, sprintf(
            'Table "%s" has %d row(s) matching %s, expected none.',
            $table,
            $count,
            self::describe($criteria),
        ));
    }

    /** @param array<string, scalar|null> $criteria */
    public function assertCount(string $table, int $expected, array $criteria = []): void
    {
        $count = $this->count($table, $criteria);
        Assert::assertSame($expected, $count, sprintf(
            'Table "%s" has %d row(s)%s, expected %d.',
            $table,
            $count,
            $criteria === [] ? '' : ' matching ' . self::describe($criteria),
            $expected,
        ));
    }

    public function assertEmpty(string $table): void
    {
        $this->assertCount($table, 0);
    }

    private static function identifier(Connection $connection, string $name): string
    {
        try {
            $connection->quoteIdentifier($name);
        } catch (InvalidArgumentException $failure) {
            throw new InvalidTestConfigurationException('A database assertion received an invalid table or column name.', 0, $failure);
        }

        return $name;
    }

    /** @param array<array-key, mixed> $criteria */
    private static function describe(array $criteria): string
    {
        $parts = [];
        foreach ($criteria as $column => $value) {
            $shown = match (true) {
                preg_match(self::SENSITIVE_COLUMN, (string) $column) === 1 => '[redacted]',
                $value === null => 'NULL',
                is_bool($value) => $value ? 'true' : 'false',
                is_string($value) => self::describeString($value),
                is_scalar($value) => (string) $value,
                default => get_debug_type($value),
            };
            $parts[] = $column . ' = ' . $shown;
        }

        return '{' . implode(', ', $parts) . '}';
    }

    private static function describeString(string $value): string
    {
        $truncated = strlen($value) > 80 ? substr($value, 0, 80) . '...' : $value;
        $encoded = json_encode($truncated, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded : '"[unrepresentable]"';
    }
}
