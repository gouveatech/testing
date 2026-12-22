<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Validation;

use GouveaTech\Validator\ValidationResult;
use PHPUnit\Framework\Assert;

/** Assertions over the official GouveaTech Validator result. */
final class ValidationAssertions
{
    public static function assertPasses(ValidationResult $result): void
    {
        Assert::assertTrue($result->passes(), 'Validation failed for: ' . implode(', ', array_keys($result->messages())) . '.');
    }

    /**
     * The validation failed for every given field; `field => rule` also requires that rule code.
     *
     * @param array<array-key, string> $fields
     */
    public static function assertFails(ValidationResult $result, array $fields = []): void
    {
        Assert::assertTrue($result->fails(), 'Validation passed but was expected to fail.');
        foreach ($fields as $key => $value) {
            $field = is_int($key) ? $value : $key;
            Assert::assertTrue($result->has($field), sprintf('No violation was reported for "%s".', $field));
            if (!is_int($key)) {
                $rules = array_map(static fn ($violation): string => $violation->rule(), $result->errorsFor($field));
                Assert::assertContains($value, $rules, sprintf('Field "%s" did not fail the rule "%s".', $field, $value));
            }
        }
    }

    /** Only the listed fields failed. */
    /** @param list<string> $fields */
    public static function assertOnlyFieldsFail(ValidationResult $result, array $fields): void
    {
        $actual = array_keys($result->messages());
        sort($actual);
        sort($fields);
        Assert::assertSame($fields, $actual, 'A different set of fields failed validation.');
    }
}
