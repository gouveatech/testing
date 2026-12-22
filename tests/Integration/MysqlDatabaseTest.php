<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Integration;

use GouveaTech\Testing\Database\DatabaseTarget;
use GouveaTech\Testing\Database\Reset\DropTables;
use PHPUnit\Framework\Attributes\Group;

#[Group('mysql')]
final class MysqlDatabaseTest extends ServerDatabaseTestCase
{
    protected function driver(): string
    {
        return 'mysql';
    }

    public function testResetRefusesWhenTheLiveConnectionSwitchedDatabases(): void
    {
        $connection = $this->db()->connection();
        $target = DatabaseTarget::fromConfig($this->config());
        self::assertNotNull($target->database);

        $connection->executeStatement('USE information_schema');
        try {
            $this->db()->reset(new DropTables([$this->table('does_not_exist')]));
            self::fail('A reset ran after the connection switched away from its authorized database.');
        } catch (\GouveaTech\Testing\Exception\UnsafeDatabaseOperationException) {
            self::assertSame('information_schema', $connection->scalar('SELECT DATABASE()'));
        } finally {
            $connection->executeStatement('USE ' . $connection->quoteIdentifier($target->database));
        }
    }

}
