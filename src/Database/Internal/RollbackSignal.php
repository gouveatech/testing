<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database\Internal;

use RuntimeException;

/**
 * @internal Thrown at the end of a test transaction so the official transaction API rolls it back. It is caught by
 * the instance that threw it and never reaches test code.
 */
final class RollbackSignal extends RuntimeException
{
}
