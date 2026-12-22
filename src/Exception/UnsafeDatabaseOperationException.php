<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Exception;

use RuntimeException;

/** A destructive database operation was refused: the target is not an authorized, disposable test database. */
final class UnsafeDatabaseOperationException extends RuntimeException implements TestingException
{
}
