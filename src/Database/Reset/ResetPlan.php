<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database\Reset;

/** Planned reset statements; before/after bracket statements such as MySQL session settings safely. */
final class ResetPlan
{
    /**
     * @param list<ResetStatement> $before
     * @param list<ResetStatement> $statements
     * @param list<ResetStatement> $after
     */
    public function __construct(
        public readonly array $statements,
        public readonly array $before = [],
        public readonly array $after = [],
    ) {
    }
}
