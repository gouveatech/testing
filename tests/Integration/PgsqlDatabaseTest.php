<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;

#[Group('pgsql')]
final class PgsqlDatabaseTest extends ServerDatabaseTestCase
{
    protected function driver(): string
    {
        return 'pgsql';
    }
}
