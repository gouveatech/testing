<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Exception;

use RuntimeException;

/** The test client followed more redirects than its configured limit. */
final class TooManyRedirectsException extends RuntimeException implements TestingException
{
}
