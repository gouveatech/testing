<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database\Reset;

/** A single SQL statement that TestDatabase executes only after revalidating its authorized target. */
final class ResetStatement
{
    /** @param array<int|string, mixed> $parameters */
    public function __construct(
        public readonly string $sql,
        public readonly array $parameters = [],
    ) {
    }
}
