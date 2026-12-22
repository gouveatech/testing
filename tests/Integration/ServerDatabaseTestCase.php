<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Integration;

use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\DataLayer\Exception\QueryException;
use GouveaTech\Testing\Database\DatabaseGuard;
use GouveaTech\Testing\Database\DatabaseTarget;
use GouveaTech\Testing\Database\PersistenceTestConnections;
use GouveaTech\Testing\Database\Reset\DeleteRows;
use GouveaTech\Testing\Database\Reset\DropTables;
use GouveaTech\Testing\Database\Reset\TruncateTables;
use GouveaTech\Testing\Database\TestDatabase;
use GouveaTech\Testing\Examples\SyntheticApp\Tests\ServerDatabase;
use GouveaTech\Testing\Exception\ImplicitCommitException;
use GouveaTech\Testing\Exception\TransactionOwnershipException;
use GouveaTech\Testing\Exception\UnsafeDatabaseOperationException;
use GouveaTech\Testing\PHPUnit\TestCase;
use RuntimeException;

/**
 * TestDatabase against a real, disposable server database authorized by the process environment (CI service
 * containers). Every table is created with a unique synthetic name and dropped after the test.
 */
abstract class ServerDatabaseTestCase extends TestCase
{
    abstract protected function driver(): string;

    private ?TestDatabase $database = null;

    private string $prefix = '';

    protected function setUp(): void
    {
        $config = $this->config();
        $this->database = $this->testDatabase($config);
        $this->prefix = 'gt_it_' . bin2hex(random_bytes(4)) . '_';
        $database = $this->database;
        $tables = [$this->table('child'), $this->table('parent'), $this->table('ddl'), $this->table('items')];
        $this->cleanup()->defer(static function () use ($database, $tables): void {
            $database->reset(new DropTables($tables));
        }, 'drop synthetic tables');

        $id = $this->driver() === 'pgsql' ? 'id SERIAL PRIMARY KEY' : 'id INT AUTO_INCREMENT PRIMARY KEY';
        $engine = $this->driver() === 'mysql' ? ' ENGINE=InnoDB' : '';
        $connection = $this->database->connection();
        $connection->executeStatement(sprintf('CREATE TABLE %s (%s, label VARCHAR(100) NOT NULL, api_token VARCHAR(100) NULL)%s', $this->table('items'), $id, $engine));
        $connection->executeStatement(sprintf('CREATE TABLE %s (%s, name VARCHAR(50) NOT NULL)%s', $this->table('parent'), $id, $engine));
        $connection->executeStatement(sprintf('CREATE TABLE %s (%s, parent_id INT NOT NULL, FOREIGN KEY (parent_id) REFERENCES %s (id))%s', $this->table('child'), $id, $this->table('parent'), $engine));
    }

    protected function config(): ConnectionConfig
    {
        return ServerDatabase::config($this->driver(), $this);
    }

    protected function db(): TestDatabase
    {
        self::assertNotNull($this->database);

        return $this->database;
    }

    protected function table(string $name): string
    {
        return $this->prefix . $name;
    }

    private function insert(string $label): void
    {
        $this->db()->connection()->executeStatement(sprintf('INSERT INTO %s (label) VALUES (?)', $this->table('items')), [$label]);
    }

    public function testTheServerConfirmsTheAuthorizedDatabase(): void
    {
        $target = DatabaseTarget::fromConfig($this->config());
        self::assertSame($this->driver(), $target->driver);
        self::assertStringContainsString('test', (string) $target->database);
        DatabaseGuard::fromProcessEnvironment()->verifyConnection($this->db()->connection(), $target, 'verify');
    }

    public function testUnauthorizedConfigurationsNeverConnect(): void
    {
        $config = $this->config();
        foreach ([
            new DatabaseGuard(['APP_ENV' => 'test']),
            new DatabaseGuard(['APP_ENV' => 'test', 'GT_TESTING_DESTRUCTIVE' => '1', 'GT_TESTING_DATABASES' => 'sqlite::memory:']),
            new DatabaseGuard(['APP_ENV' => 'production', 'GT_TESTING_DESTRUCTIVE' => '1', 'GT_TESTING_DATABASES' => DatabaseTarget::fromConfig($config)->identity()]),
        ] as $guard) {
            try {
                TestDatabase::connect($config, $guard);
                self::fail('An unauthorized guard connected.');
            } catch (UnsafeDatabaseOperationException $refused) {
                self::assertStringStartsWith('Refusing to connect for testing', $refused->getMessage());
                $password = $config->password();
                if ($password !== null && $password !== '') {
                    self::assertStringNotContainsString($password, $refused->getMessage());
                }
            }
        }
    }

    public function testRollbackDiscardsRowsAndAssertionsBindValues(): void
    {
        $items = $this->table('items');
        $this->db()->withinRollback(function () use ($items): void {
            $this->insert("O'Brien");
            $this->insert('second');
            $this->db()->assertCount($items, 2);
            $this->db()->assertHas($items, ['label' => "O'Brien", 'api_token' => null]);
            $this->db()->assertMissing($items, ['label' => "x' OR '1'='1"]);
        });
        $this->db()->assertEmpty($items);
    }

    public function testRollbackHappensWhenTheTestFails(): void
    {
        try {
            $this->db()->withinRollback(function (): never {
                $this->insert('discarded');
                throw new RuntimeException('synthetic failure');
            });
        } catch (RuntimeException) {
        }
        $this->db()->assertEmpty($this->table('items'));
        self::assertFalse($this->db()->connection()->inTransaction());
    }

    public function testAConsumerTransactionIsNeverTakenOver(): void
    {
        $connection = $this->db()->connection();
        $connection->beginTransaction();
        try {
            $this->insert('consumer row');
            try {
                $this->db()->withinRollback(static fn () => null);
                self::fail('The consumer transaction was taken over.');
            } catch (TransactionOwnershipException) {
                self::assertTrue($connection->inTransaction());
            }
        } finally {
            $connection->rollBack();
        }
        $this->db()->assertEmpty($this->table('items'));
    }

    public function testDdlInsideTheTestTransaction(): void
    {
        $ddl = $this->table('ddl');
        $create = sprintf('CREATE TABLE %s (id INT)', $ddl);
        $exists = fn (): bool => self::int($this->db()->connection()->scalar(
            $this->driver() === 'mysql'
                ? 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
                : 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?',
            [$ddl],
        )) === 1;

        if ($this->driver() === 'mysql') {
            // MySQL commits implicitly on DDL: the toolkit must say so instead of pretending it rolled back.
            try {
                $this->db()->withinRollback(function (Connection $connection) use ($create): void {
                    $this->insert('committed by the DDL');
                    $connection->executeStatement($create);
                });
                self::fail('The implicit commit went unnoticed.');
            } catch (ImplicitCommitException) {
            }
            self::assertTrue($exists(), 'The DDL persisted.');
            $this->db()->assertCount($this->table('items'), 1);
            $this->db()->reset(new DeleteRows([$this->table('items')]), new DropTables([$ddl]));
            self::assertFalse($exists());

            return;
        }

        // PostgreSQL has transactional DDL: the table disappears with the rollback.
        $this->db()->withinRollback(function (Connection $connection) use ($create, $exists): void {
            $connection->executeStatement($create);
            self::assertTrue($exists());
        });
        self::assertFalse($exists());
    }

    public function testTruncateHandlesForeignKeysExplicitly(): void
    {
        $connection = $this->db()->connection();
        $connection->executeStatement(sprintf('INSERT INTO %s (name) VALUES (?)', $this->table('parent')), ['synthetic parent']);
        $parentId = self::int($connection->scalar(sprintf('SELECT id FROM %s', $this->table('parent'))));
        $connection->executeStatement(sprintf('INSERT INTO %s (parent_id) VALUES (?)', $this->table('child')), [$parentId]);

        if ($this->driver() === 'mysql') {
            try {
                $this->db()->reset(new TruncateTables([$this->table('child'), $this->table('parent')]));
                self::fail('MySQL truncated a referenced table with foreign key checks on.');
            } catch (QueryException $failure) {
                self::assertStringContainsString('foreign key constraint', strtolower($failure->getPrevious()?->getMessage() ?? $failure->getMessage()));
            }
            self::assertSame(1, self::int($connection->scalar('SELECT @@FOREIGN_KEY_CHECKS')));
            $this->db()->reset(new TruncateTables([$this->table('child'), $this->table('parent')], disableForeignKeyChecks: true));
            self::assertSame(1, self::int($connection->scalar('SELECT @@FOREIGN_KEY_CHECKS')), 'Foreign key checks are restored.');
        } else {
            $this->db()->reset(new TruncateTables([$this->table('child'), $this->table('parent')]));
        }
        $this->db()->assertEmpty($this->table('child'));
        $this->db()->assertEmpty($this->table('parent'));

        $connection->executeStatement(sprintf('INSERT INTO %s (name) VALUES (?)', $this->table('parent')), ['again']);
        self::assertSame(1, self::int($connection->scalar(sprintf('SELECT id FROM %s', $this->table('parent')))), 'Identity restarted.');
    }

    public function testPersistenceSavepointsOnTheServer(): void
    {
        $config = $this->config();
        $registry = PersistenceTestConnections::sharedRegistry(['default' => $config]);
        $this->cleanup()->defer(static fn () => $registry->close(), 'close registry');
        $database = TestDatabase::fromRegistry($registry, $config, DatabaseGuard::fromProcessEnvironment());
        $items = $this->table('items');
        $transactions = $database->transactions();
        self::assertNotNull($transactions);
        $committed = [];

        $database->withinRollback(function () use ($transactions, $database, $items, &$committed): void {
            $transactions->transaction(static function (Connection $c) use ($items, $transactions, &$committed): void {
                $c->executeStatement(sprintf('INSERT INTO %s (label) VALUES (?)', $items), ['kept until rollback']);
                $transactions->afterCommit(static function () use (&$committed): void { $committed[] = 'yes'; });
            });
            try {
                $transactions->transaction(static function (Connection $c) use ($items): never {
                    $c->executeStatement(sprintf('INSERT INTO %s (label) VALUES (?)', $items), ['savepoint']);
                    throw new RuntimeException('inner');
                });
            } catch (RuntimeException) {
            }
            $database->assertCount($items, 1);
        });
        $database->assertEmpty($items);
        self::assertSame([], $committed);
    }

    private static function int(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        self::fail('Expected an integer from the database, got ' . get_debug_type($value) . '.');
    }
}
