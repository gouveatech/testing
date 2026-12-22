<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Integration;

use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Testing\Database\DatabaseTarget;
use GouveaTech\Testing\Database\PersistenceTestConnections;
use GouveaTech\Testing\Database\Reset\DropTables;
use GouveaTech\Testing\Database\TestDatabase;
use GouveaTech\Testing\Exception\UnsafeDatabaseOperationException;
use GouveaTech\Testing\PHPUnit\TestCase;
use GouveaTech\Testing\Tests\Support\Guards;
use GouveaTech\Testing\Tests\Support\Throws;
use RuntimeException;

/** A real SQLite file through its whole life: authorize, use, fail, release and delete. */
final class SqliteFileLifecycleTest extends TestCase
{
    public function testTheFileIsRemovedAfterAFailureOnceEveryHandleIsReleased(): void
    {
        $path = Guards::tempSqlitePath();
        $config = ConnectionConfig::sqlite($path);
        $guard = Guards::allowing(DatabaseTarget::fromConfig($config)->identity());
        $failure = self::failWhileUsing($config, $guard);
        self::assertFileExists($path);

        // While the exception (and its trace) is alive, Windows keeps the file open: the removal must say so loudly
        // rather than leave a database behind silently. POSIX systems unlink open files.
        try {
            TestDatabase::removeSqliteFile($config, $guard);
            self::assertFileDoesNotExist($path);
        } catch (UnsafeDatabaseOperationException $refused) {
            self::assertSame('Windows', PHP_OS_FAMILY);
            self::assertStringContainsString('connection still open', $refused->getMessage());
        }

        unset($failure);
        TestDatabase::removeSqliteFile($config, $guard);
        self::assertFileDoesNotExist($path);
        self::assertFileDoesNotExist($path . '-journal');
    }

    public function testRegistryCloseReleasesTheFile(): void
    {
        $path = Guards::tempSqlitePath();
        $config = ConnectionConfig::sqlite($path);
        $guard = Guards::allowing(DatabaseTarget::fromConfig($config)->identity());
        $registry = PersistenceTestConnections::sharedRegistry(['default' => $config]);
        $database = TestDatabase::fromRegistry($registry, $config, $guard);
        $database->connection()->executeStatement('CREATE TABLE notes_lifecycle (id INTEGER)');
        $database->withinRollback(static fn () => null);
        $database->reset(new DropTables(['notes_lifecycle']));
        $registry->close();
        unset($database, $registry);

        TestDatabase::removeSqliteFile($config, $guard);
        self::assertFileDoesNotExist($path);
    }

    private static function failWhileUsing(ConnectionConfig $config, \GouveaTech\Testing\Database\DatabaseGuard $guard): RuntimeException
    {
        $database = TestDatabase::connect($config, $guard);
        $database->connection()->executeStatement('CREATE TABLE notes_lifecycle (id INTEGER)');
        try {
            $database->withinRollback(static function (\GouveaTech\DataLayer\Connection $connection): void {
                $connection->executeStatement('INSERT INTO notes_lifecycle (id) VALUES (1)');
                Throws::now(new RuntimeException('synthetic failure'));
            });
        } catch (RuntimeException $failure) {
            $database->assertEmpty('notes_lifecycle');

            return $failure;
        }
        self::fail('The failure was swallowed.');
    }
}
