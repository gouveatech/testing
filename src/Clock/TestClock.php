<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Clock;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;

/**
 * A clock that only moves when the test moves it. It starts at a fixed, synthetic instant (2026-01-01T00:00:00Z
 * by default), so time-dependent behaviour is reproducible. Adapters expose it to official contracts, for example
 * GouveaTech\Testing\Session\SessionTestClock for the Session package.
 */
final class TestClock
{
    private DateTimeImmutable $now;

    public function __construct(DateTimeImmutable|string $start = '2026-01-01T00:00:00+00:00')
    {
        $this->now = self::normalize($start);
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    /** Unix time in whole seconds. */
    public function timestamp(): int
    {
        return $this->now->getTimestamp();
    }

    public function set(DateTimeImmutable|string $instant): void
    {
        $this->now = self::normalize($instant);
    }

    /** Move forward by seconds or by an interval. Moving backwards requires set(), so it is always explicit. */
    public function advance(int|DateInterval $by): void
    {
        if (is_int($by)) {
            if ($by < 0) {
                throw new InvalidTestConfigurationException('TestClock::advance() only moves forward; use set() to go back.');
            }
            $this->now = $this->now->modify(sprintf('+%d seconds', $by));

            return;
        }
        if ($by->invert === 1) {
            throw new InvalidTestConfigurationException('TestClock::advance() only moves forward; use set() to go back.');
        }
        $this->now = $this->now->add($by);
    }

    private static function normalize(DateTimeImmutable|string $instant): DateTimeImmutable
    {
        if ($instant instanceof DateTimeImmutable) {
            return $instant->setTimezone(new DateTimeZone('UTC'));
        }

        if (trim($instant) === '' || strtolower(trim($instant)) === 'now') {
            // Both would read the real clock, which is exactly what a test clock exists to avoid.
            throw new InvalidTestConfigurationException('The test clock needs an explicit instant, not the current time.');
        }

        try {
            return (new DateTimeImmutable($instant))->setTimezone(new DateTimeZone('UTC'));
        } catch (\Exception $failure) {
            throw new InvalidTestConfigurationException('The test clock instant is invalid.', 0, $failure);
        }
    }
}
