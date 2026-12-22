<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Exception;

use RuntimeException;

/** A redirect pointed to a host the test client was not allowed to follow; nothing was requested. */
final class ExternalRedirectException extends RuntimeException implements TestingException
{
}
