<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Exception;

use Throwable;

/** Marker for every exception thrown by the GouveaTech testing toolkit. */
interface TestingException extends Throwable
{
}
