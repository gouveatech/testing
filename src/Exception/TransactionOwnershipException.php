<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Exception;

use RuntimeException;

/** A transaction the toolkit did not start is open, so the toolkit refuses to take it over, reset or roll it back. */
final class TransactionOwnershipException extends RuntimeException implements TestingException
{
}
