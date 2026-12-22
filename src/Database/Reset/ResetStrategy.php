<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database\Reset;

use GouveaTech\DataLayer\Connection;

/**
 * An explicit way to return a test database to a known state. Strategies run only through TestDatabase::reset(),
 * which authorizes the target first and refuses while any transaction is open on the connection.
 */
interface ResetStrategy
{
    /** A short name for messages, such as "delete rows". */
    public function name(): string;

    public function reset(Connection $connection): void;
}
