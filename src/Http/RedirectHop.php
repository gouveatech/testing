<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Http;

/** One redirect the test client followed. */
final class RedirectHop
{
    public function __construct(
        public readonly string $method,
        public readonly string $uri,
        public readonly int $status,
        public readonly string $location,
    ) {
    }
}
