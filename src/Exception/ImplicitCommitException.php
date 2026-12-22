<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Exception;

use RuntimeException;

/** The test transaction ended before the toolkit could roll it back (DDL on MySQL, or code outside the manager), so its changes may persist. */
final class ImplicitCommitException extends RuntimeException implements TestingException
{
}
