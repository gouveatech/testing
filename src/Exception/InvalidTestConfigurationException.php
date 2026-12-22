<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Exception;

use LogicException;

/** The toolkit was configured in a way it cannot honour safely (unknown override target, malformed value, missing integration). */
final class InvalidTestConfigurationException extends LogicException implements TestingException
{
}
