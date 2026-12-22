<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database\Reset;

use Closure;
use GouveaTech\Testing\Database\DatabaseTarget;
use InvalidArgumentException;

/** Read-only facts strategies need to plan SQL without receiving a writable Connection. */
final class ResetContext
{
    /** @var Closure(string): string */
    private readonly Closure $identifierQuoter;

    /** @param callable(string): string $identifierQuoter */
    public function __construct(
        public readonly DatabaseTarget $target,
        public readonly string $driver,
        public readonly bool $hasSqliteSequence,
        callable $identifierQuoter,
    ) {
        if ($driver !== $target->driver) {
            throw new InvalidArgumentException('The reset context driver must match the authorized target.');
        }
        $this->identifierQuoter = Closure::fromCallable($identifierQuoter);
    }

    public function quoteIdentifier(string $identifier): string
    {
        return ($this->identifierQuoter)($identifier);
    }
}
