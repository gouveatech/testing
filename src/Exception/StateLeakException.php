<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Exception;

use RuntimeException;

/** State that belongs to one test (scopes, tenant contexts, transactions) was still active when the test ended. */
final class StateLeakException extends RuntimeException implements TestingException
{
}
