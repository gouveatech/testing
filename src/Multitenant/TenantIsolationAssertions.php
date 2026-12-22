<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Multitenant;

use GouveaTech\Multitenant\Exception\TenantAccessDeniedException;
use GouveaTech\Multitenant\TenantColumn;
use GouveaTech\Multitenant\TenantId;
use PHPUnit\Framework\Assert;
use Throwable;

/** Assertions for tenant isolation: cross-tenant attempts are refused and returned data stays inside one tenant. */
final class TenantIsolationAssertions
{
    /**
     * `$attempt` must fail with TenantAccessDeniedException (or `$expected`). Returning normally is a failure:
     * the code under test let a cross-tenant access through.
     *
     * @param callable(): mixed $attempt
     * @param class-string<Throwable> $expected
     */
    public static function assertCrossTenantDenied(callable $attempt, string $expected = TenantAccessDeniedException::class): void
    {
        try {
            $attempt();
        } catch (Throwable $failure) {
            Assert::assertInstanceOf($expected, $failure, sprintf(
                'The cross-tenant attempt failed with %s instead of %s.',
                $failure::class,
                $expected,
            ));

            return;
        }

        Assert::fail('The cross-tenant attempt was allowed.');
    }

    /**
     * Every row carries `$tenant` in its tenant column. An empty result passes; pair it with a count assertion when
     * the data must exist.
     *
     * @param iterable<array<string, mixed>> $rows
     */
    public static function assertRowsBelongTo(iterable $rows, TenantId $tenant, TenantColumn|string $column = TenantColumn::TENANT_ID): void
    {
        $name = $column instanceof TenantColumn ? $column->value : $column;
        $index = 0;
        foreach ($rows as $row) {
            $index++;
            Assert::assertArrayHasKey($name, $row, sprintf('Row #%d has no "%s" column.', $index, $name));
            $value = $row[$name];
            Assert::assertTrue(is_int($value) || is_string($value), sprintf('Row #%d has a non-scalar tenant value.', $index));
            // A column holds no type information, so the canonical value is compared.
            Assert::assertSame($tenant->value(), (string) $value, sprintf('Row #%d belongs to another tenant.', $index));
        }
    }
}
