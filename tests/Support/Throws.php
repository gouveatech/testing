<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Support;

use Throwable;

/**
 * Throws from inside a callback without making the callback statically "never returning", so tests can keep an
 * explicit self::fail() after the call that must throw.
 */
final class Throws
{
    public static function now(Throwable $failure): void
    {
        throw $failure;
    }
}
