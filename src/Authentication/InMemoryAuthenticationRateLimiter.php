<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Authentication;

use GouveaTech\Authentication\Contract\AuthenticationRateLimiterInterface;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;

/**
 * The official rate-limiter contract in memory, with a fixed number of attempts per bucket and no time window, so
 * lockout behaviour is deterministic. Buckets are the keyed pseudonyms the Authentication package computes.
 */
final class InMemoryAuthenticationRateLimiter implements AuthenticationRateLimiterInterface
{
    /** @var array<string, int> */
    private array $attempts = [];

    public function __construct(private readonly int $maxAttempts = 1000)
    {
        if ($maxAttempts < 1) {
            throw new InvalidTestConfigurationException('The rate limiter needs at least one attempt per bucket.');
        }
    }

    public function acquire(#[\SensitiveParameter] string $bucket): bool
    {
        $this->attempts[$bucket] = ($this->attempts[$bucket] ?? 0) + 1;

        return $this->attempts[$bucket] <= $this->maxAttempts;
    }

    public function reset(#[\SensitiveParameter] string $bucket): void
    {
        unset($this->attempts[$bucket]);
    }

    public function bucketCount(): int
    {
        return count($this->attempts);
    }
}
