<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;

#[Group('mysql')]
final class MysqlDatabaseTest extends ServerDatabaseTestCase
{
    protected function driver(): string
    {
        return 'mysql';
    }
}
