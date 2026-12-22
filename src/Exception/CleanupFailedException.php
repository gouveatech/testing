<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Exception;

use RuntimeException;
use Throwable;

/**
 * One or more cleanup callbacks failed. Every callback still ran; the failures are kept in order, and the
 * failure of the test itself (when there was one) is the previous exception, so neither hides the other.
 */
final class CleanupFailedException extends RuntimeException implements TestingException
{
    /** @param non-empty-list<Throwable> $failures */
    public function __construct(private readonly array $failures, ?Throwable $testFailure = null)
    {
        $lines = [];
        foreach ($failures as $index => $failure) {
            $lines[] = sprintf('#%d %s: %s', $index + 1, $failure::class, $failure->getMessage());
        }

        parent::__construct(
            sprintf("%d cleanup step(s) failed:\n%s", count($failures), implode("\n", $lines)),
            0,
            $testFailure ?? $failures[0],
        );
    }

    /** @return non-empty-list<Throwable> */
    public function failures(): array
    {
        return $this->failures;
    }
}
