<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database\Reset;

/**
 * Describe how an authorized TestDatabase may return a test database to a known state. A strategy only creates a
 * plan; it never executes a write itself. TestDatabase verifies the live connection before every planned statement.
 */
interface ResetStrategy
{
    /** A short name for messages, such as "delete rows". */
    public function name(): string;

    public function plan(ResetContext $context): ResetPlan;
}
