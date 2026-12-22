<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database;

use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Persistence\Connection\ConnectionFactory;
use GouveaTech\Persistence\Connection\ConnectionRegistry;

/**
 * Test connections for applications that use gouveatech/persistence.
 *
 * PersistenceServiceProvider registers ConnectionRegistry as a SCOPED service: every HTTP request scope opens its
 * own connection, so a transaction opened by the test cannot see the request's writes or roll them back (and an
 * SQLite :memory: database is empty in every request). sharedRegistry() builds one registry that the test installs
 * with TestApplicationBuilder::override(ConnectionRegistry::class, $registry): all scopes then share one connection
 * and one TransactionManager, the application's transactions become savepoints of the test transaction, and
 * TestDatabase::fromRegistry() can roll everything back.
 *
 * This is a test-only topology: production keeps one connection per scope.
 */
final class PersistenceTestConnections
{
    /** @param array<string, ConnectionConfig> $connections */
    public static function sharedRegistry(array $connections, string $defaultConnection = 'default'): ConnectionRegistry
    {
        return new ConnectionRegistry(new ConnectionFactory($connections, $defaultConnection));
    }
}
