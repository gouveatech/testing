<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Session;

use GouveaTech\Session\Contract\ClockInterface;
use GouveaTech\Testing\Clock\TestClock;

/** Exposes a TestClock through the Session package's clock contract, so idle and absolute expiry are testable. */
final class SessionTestClock implements ClockInterface
{
    public function __construct(private readonly TestClock $clock)
    {
    }

    public function now(): int
    {
        return $this->clock->timestamp();
    }
}
