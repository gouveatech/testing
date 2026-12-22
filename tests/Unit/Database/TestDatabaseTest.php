<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Unit\Database;

use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Persistence\Factory\Factory;
use GouveaTech\Persistence\Factory\FakeData;
use GouveaTech\Persistence\Seeding\SeedContext;
use GouveaTech\Persistence\Seeding\SeederInterface;
use GouveaTech\Persistence\Transaction\TransactionManager;
use GouveaTech\Testing\Database\DatabaseAssertions;
use GouveaTech\Testing\Database\DatabaseGuard;
use GouveaTech\Testing\Database\DatabaseTarget;
use GouveaTech\Testing\Database\PersistenceTestConnections;
use GouveaTech\Testing\Database\Reset\DeleteRows;
use GouveaTech\Testing\Database\Reset\DropTables;
use GouveaTech\Testing\Database\Reset\ResetContext;
use GouveaTech\Testing\Database\Reset\TruncateTables;
use GouveaTech\Testing\Database\TestDatabase;
use GouveaTech\Testing\Exception\ImplicitCommitException;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;
use GouveaTech\Testing\Exception\TransactionOwnershipException;
use GouveaTech\Testing\Exception\UnsafeDatabaseOperationException;
use GouveaTech\Testing\Tests\Support\Guards;
use GouveaTech\Testing\Tests\Support\Throws;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TestDatabaseTest extends TestCase
{
    private ?TestDatabase $database = null;

    protected function setUp(): void
    {
        $this->database = TestDatabase::connect(ConnectionConfig::sqlite(), Guards::allowing('sqlite::memory:'));
        $this->db()->connection()->executeStatement('CREATE TABLE people (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT, api_token TEXT)');
        $this->db()->connection()->executeStatement('CREATE TABLE audit_log (id INTEGER)');
    }

    protected function tearDown(): void
    {
        $this->database = null;
    }

    private function db(): TestDatabase
    {
        self::assertNotNull($this->database);

        return $this->database;
    }

    private function insert(string $name, ?string $email = null, ?string $token = null): void
    {
        $this->db()->connection()->executeStatement('INSERT INTO people (name, email, api_token) VALUES (?, ?, ?)', [$name, $email, $token]);
    }

    public function testConnectRefusesUnauthorizedTargetsBeforeConnecting(): void
    {
        $path = Guards::tempSqlitePath('gt_testing_never_created_');
        try {
            TestDatabase::connect(ConnectionConfig::sqlite($path), new DatabaseGuard(['APP_ENV' => 'test']));
            self::fail('An unauthorized target was accepted.');
        } catch (UnsafeDatabaseOperationException) {
            self::assertFileDoesNotExist($path, 'The refusal happened before PDO created the file.');
        }
    }

    public function testFromConnectionVerifiesTheRealDatabase(): void
    {
        $path = Guards::tempSqlitePath();
        $connection = Connection::connect(ConnectionConfig::sqlite($path));
        $message = null;
        try {
            // The configuration claims :memory: (authorized) but the connection is to a file.
            TestDatabase::fromConnection($connection, ConnectionConfig::sqlite(), Guards::allowing('sqlite::memory:'));
        } catch (UnsafeDatabaseOperationException $refused) {
            $message = $refused->getMessage();
            unset($refused); // its trace holds the connection, which keeps the file locked on Windows
        }
        unset($connection);
        gc_collect_cycles();
        self::assertTrue(unlink($path));
        self::assertNotNull($message, 'A connection to another database was accepted.');
        self::assertStringContainsString('different database', $message);
    }

    public function testRecordAssertions(): void
    {
        $this->insert('Ana Sintética', 'ana@example.test');
        $this->insert('Bruno Fictício');
        $db = $this->db();

        $db->assertHas('people', ['name' => 'Ana Sintética', 'email' => 'ana@example.test']);
        $db->assertHas('people', ['email' => null]);
        $db->assertMissing('people', ['name' => 'Carla']);
        $db->assertCount('people', 2);
        $db->assertCount('people', 1, ['email' => null]);
        $db->assertEmpty('audit_log');
        self::assertSame(2, $db->assertions()->count('people'));

        $this->expectException(AssertionFailedError::class);
        $db->assertHas('people', ['name' => 'Carla']);
    }

    public function testFailureMessagesRedactSecretColumns(): void
    {
        $this->insert('Ana', null, 'tok-synthetic-123');
        try {
            $this->db()->assertMissing('people', ['api_token' => 'tok-synthetic-123', 'name' => 'Ana']);
            self::fail('Expected a failure.');
        } catch (AssertionFailedError $failure) {
            self::assertStringNotContainsString('tok-synthetic-123', $failure->getMessage());
            self::assertStringContainsString('api_token = [redacted]', $failure->getMessage());
            self::assertStringContainsString('name = "Ana"', $failure->getMessage());
        }
    }

    /** @return iterable<string, array{string, array<array-key, mixed>}> */
    public static function injectionAttempts(): iterable
    {
        yield 'table with statement' => ['people; DROP TABLE people', []];
        yield 'table with comment' => ['people --', []];
        yield 'table quoted' => ['"people"', []];
        yield 'table with space' => ['weird name', []];
        yield 'column with expression' => ['people', ['name = name OR 1' => 1]];
        yield 'column with quote' => ['people', ['name"' => 'x']];
        yield 'positional criteria' => ['people', ['x']];
        yield 'array value' => ['people', ['name' => ['a']]];
    }

    /** @param array<array-key, mixed> $criteria */
    #[DataProvider('injectionAttempts')]
    public function testAssertionsCannotBeTurnedIntoSql(string $table, array $criteria): void
    {
        $this->insert('Ana');
        try {
            /** @phpstan-ignore argument.type */
            (new DatabaseAssertions($this->db()->connection()))->count($table, $criteria);
            self::fail('The malicious criteria were accepted.');
        } catch (InvalidTestConfigurationException) {
            $this->db()->assertCount('people', 1);
        }
    }

    public function testValuesAreAlwaysBound(): void
    {
        $this->insert("O'Brien");
        $this->db()->assertHas('people', ['name' => "O'Brien"]);
        $this->db()->assertMissing('people', ['name' => "x' OR '1'='1"]);
        $this->db()->assertCount('people', 1);
    }

    public function testWithinRollbackDiscardsEverythingAndReturnsTheResult(): void
    {
        $result = $this->db()->withinRollback(function (Connection $connection): string {
            $connection->executeStatement("INSERT INTO people (name) VALUES ('temporary')");
            $this->db()->assertCount('people', 1);

            return 'done';
        });
        self::assertSame('done', $result);
        $this->db()->assertEmpty('people');
        self::assertFalse($this->db()->connection()->inTransaction());
    }

    public function testWithinRollbackRollsBackWhenTheTestFails(): void
    {
        try {
            $this->db()->withinRollback(static function (Connection $connection): void {
                $connection->executeStatement("INSERT INTO people (name) VALUES ('temporary')");
                Throws::now(new RuntimeException('test failed'));
            });
            self::fail('The failure was swallowed.');
        } catch (RuntimeException $failure) {
            self::assertSame('test failed', $failure->getMessage());
        }
        $this->db()->assertEmpty('people');
        self::assertFalse($this->db()->connection()->inTransaction());
    }

    public function testWithinRollbackNeverTakesOverAConsumerTransaction(): void
    {
        $connection = $this->db()->connection();
        $connection->beginTransaction();
        $connection->executeStatement("INSERT INTO people (name) VALUES ('owned by the consumer')");
        try {
            $this->db()->withinRollback(static fn () => null);
            self::fail('The consumer transaction was taken over.');
        } catch (TransactionOwnershipException) {
            self::assertTrue($connection->inTransaction(), 'The consumer transaction is left untouched.');
        }
        try {
            $this->db()->reset(new DeleteRows(['people']));
            self::fail('A reset ran inside a consumer transaction.');
        } catch (TransactionOwnershipException) {
            $this->db()->assertCount('people', 1);
        }
        $connection->commit();
        $this->db()->assertCount('people', 1);
    }

    public function testACommitInsideTheTestIsReportedAsImplicitCommit(): void
    {
        try {
            $this->db()->withinRollback(static function (Connection $connection): void {
                $connection->executeStatement("INSERT INTO people (name) VALUES ('escaped')");
                $connection->commit();
            });
            self::fail('The early commit went unnoticed.');
        } catch (ImplicitCommitException $failure) {
            self::assertStringContainsString('Reset the database explicitly', $failure->getMessage());
        }
        $this->db()->assertCount('people', 1);
    }

    public function testACommitFollowedByAFailureKeepsBothFacts(): void
    {
        try {
            $this->db()->withinRollback(static function (Connection $connection): void {
                $connection->commit();
                Throws::now(new RuntimeException('then the test failed'));
            });
            self::fail('Expected an implicit commit report.');
        } catch (ImplicitCommitException $failure) {
            self::assertInstanceOf(RuntimeException::class, $failure->getPrevious());
            self::assertSame('then the test failed', $failure->getPrevious()->getMessage());
        }
    }

    public function testPersistenceTransactionsBecomeSavepointsAndAfterCommitCallbacksNeverRun(): void
    {
        $registry = PersistenceTestConnections::sharedRegistry(['default' => ConnectionConfig::sqlite()]);
        $db = TestDatabase::fromRegistry($registry, ConnectionConfig::sqlite(), Guards::allowing('sqlite::memory:'));
        self::assertInstanceOf(TransactionManager::class, $db->transactions());
        $db->connection()->executeStatement('CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT)');
        $transactions = $db->transactions();
        $events = [];

        $db->withinRollback(function () use ($transactions, $db, &$events): void {
            $transactions->transaction(function (Connection $connection) use ($transactions, &$events): void {
                $connection->executeStatement("INSERT INTO items (label) VALUES ('kept until rollback')");
                $transactions->afterCommit(static function () use (&$events): void { $events[] = 'committed'; });
            });
            try {
                $transactions->transaction(static function (Connection $connection): never {
                    $connection->executeStatement("INSERT INTO items (label) VALUES ('savepoint rolled back')");
                    throw new RuntimeException('inner failure');
                });
            } catch (RuntimeException) {
            }
            $db->assertCount('items', 1);
        });

        $db->assertEmpty('items');
        self::assertSame([], $events, 'After-commit work of a rolled back test never runs.');
        self::assertFalse($transactions->inTransaction());

        $transactions->transaction(static fn (Connection $c) => $c->executeStatement('INSERT INTO items (label) VALUES (?)', ['real commit']));
        $db->assertCount('items', 1);
        $registry->close();
    }

    public function testPersistenceOwnedTransactionIsNotTakenOver(): void
    {
        $registry = PersistenceTestConnections::sharedRegistry(['default' => ConnectionConfig::sqlite()]);
        $db = TestDatabase::fromRegistry($registry, ConnectionConfig::sqlite(), Guards::allowing('sqlite::memory:'));
        $db->transactions()?->transaction(function () use ($db): void {
            $this->expectException(TransactionOwnershipException::class);
            $db->withinRollback(static fn () => null);
        });
    }

    public function testResetStrategies(): void
    {
        $this->insert('a');
        $this->insert('b');
        $connection = $this->db()->connection();

        $this->db()->reset(new DeleteRows(['people']));
        $this->db()->assertEmpty('people');
        $this->insert('c');
        self::assertSame(3, self::int($connection->scalar("SELECT id FROM people WHERE name = 'c'")), 'DeleteRows keeps the sequence.');

        $this->db()->reset(new TruncateTables(['people']));
        $this->db()->assertEmpty('people');
        $this->insert('d');
        self::assertSame(1, self::int($connection->scalar("SELECT id FROM people WHERE name = 'd'")), 'TruncateTables restarts the sequence.');

        $this->db()->reset(new DropTables(['people', 'missing_table']));
        self::assertNull($connection->fetchOne("SELECT name FROM sqlite_master WHERE name = 'people'"));
    }

    public function testResetPlanDoesNotWriteUntilTheAuthorizedDatabaseExecutesIt(): void
    {
        $this->insert('kept until authorized execution');
        $strategy = new DeleteRows(['people']);

        self::assertFalse((new \ReflectionClass($strategy))->hasMethod('reset'), 'Strategies expose plans, not an unguarded write method.');
        $connection = $this->db()->connection();
        $context = new ResetContext(
            $this->db()->target(),
            'sqlite',
            $connection->fetchOne("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_sequence'") !== null,
            [$connection, 'quoteIdentifier'],
        );
        $plan = $strategy->plan($context);
        self::assertNotEmpty($plan->statements);
        $this->db()->assertCount('people', 1);

        $this->db()->reset($strategy);
        $this->db()->assertEmpty('people');
    }

    public function testResetCannotTargetAnAttachedSqliteDatabase(): void
    {
        $connection = $this->db()->connection();
        $connection->executeStatement("ATTACH DATABASE ':memory:' AS outside");
        $connection->executeStatement('CREATE TABLE outside.protected (id INTEGER)');
        $connection->executeStatement('INSERT INTO outside.protected (id) VALUES (1)');

        try {
            $this->db()->reset(new DropTables(['outside.protected']));
            self::fail('A reset removed a table from an attached, unauthorized SQLite database.');
        } catch (UnsafeDatabaseOperationException) {
            self::assertSame(1, self::int($connection->scalar('SELECT COUNT(*) FROM outside.protected')));
        }
    }

    public function testMysqlResetPlanRejectsAQualifiedDifferentDatabase(): void
    {
        $target = DatabaseTarget::fromConfig(ConnectionConfig::mysql('127.0.0.1', 'app_test'));
        $context = new ResetContext(
            $target,
            'mysql',
            false,
            static fn (string $identifier): string => '`' . str_replace('.', '`.`', $identifier) . '`',
        );

        $this->expectException(UnsafeDatabaseOperationException::class);
        (new DropTables(['other_test.protected']))->plan($context);
    }

    public function testDatabaseAssertionMessagesEscapeTerminalControlsAndInvalidUtf8(): void
    {
        $value = "line one\r\n\x1b[31mforged\xB1\x31";
        try {
            $this->db()->assertHas('people', ['name' => $value]);
            self::fail('A missing synthetic row unexpectedly matched.');
        } catch (AssertionFailedError $failure) {
            self::assertStringNotContainsString("\r", $failure->getMessage());
            self::assertStringNotContainsString("line one\r\n", $failure->getMessage());
            self::assertStringNotContainsString("\x1b", $failure->getMessage());
            self::assertStringContainsString('line one\\r\\n\\u001b[31mforged\\ufffd1', $failure->getMessage());
        }
    }

    /** @return iterable<string, array{list<mixed>}> */
    public static function invalidTableLists(): iterable
    {
        yield 'empty' => [[]];
        yield 'duplicate' => [['people', 'people']];
        yield 'injection' => [['people; DROP TABLE x']];
        yield 'not a string' => [[1]];
        yield 'empty name' => [['']];
    }

    /** @param list<mixed> $tables */
    #[DataProvider('invalidTableLists')]
    public function testResetStrategiesValidateTables(array $tables): void
    {
        $this->insert('a');
        try {
            /** @phpstan-ignore argument.type */
            $this->db()->reset(new DeleteRows($tables));
            self::fail('Invalid table list accepted.');
        } catch (InvalidTestConfigurationException) {
            $this->db()->assertCount('people', 1);
        }
    }

    public function testResetNeedsAStrategyAndAuthorization(): void
    {
        $this->expectException(InvalidTestConfigurationException::class);
        $this->db()->reset();
    }

    public function testEveryWriteIsReauthorized(): void
    {
        // A guard that becomes unsafe mid-run (here: its allowlist no longer names the target) blocks later writes.
        $path = Guards::tempSqlitePath();
        $config = ConnectionConfig::sqlite($path);
        $identity = DatabaseTarget::fromConfig($config)->identity();
        $environment = ['APP_ENV' => 'test', 'GT_TESTING_DESTRUCTIVE' => '1', 'GT_TESTING_DATABASES' => $identity];
        $db = TestDatabase::connect($config, new DatabaseGuard($environment));
        $db->connection()->executeStatement('CREATE TABLE t (id INTEGER)');
        $db->reset(new DeleteRows(['t']));
        unset($db);
        gc_collect_cycles();

        try {
            TestDatabase::removeSqliteFile($config, new DatabaseGuard(['APP_ENV' => 'test', 'GT_TESTING_DESTRUCTIVE' => '1', 'GT_TESTING_DATABASES' => 'sqlite::memory:']));
            self::fail('An unlisted file was removed.');
        } catch (UnsafeDatabaseOperationException) {
            self::assertFileExists($path);
        }

        file_put_contents($path . '-journal', 'synthetic');
        TestDatabase::removeSqliteFile($config, new DatabaseGuard($environment));
        self::assertFileDoesNotExist($path);
        self::assertFileDoesNotExist($path . '-journal');
    }

    public function testRemoveSqliteFileRefusesMemoryAndServers(): void
    {
        try {
            TestDatabase::removeSqliteFile(ConnectionConfig::sqlite(), Guards::allowing('sqlite::memory:'));
            self::fail('Memory accepted.');
        } catch (UnsafeDatabaseOperationException) {
        }
        $this->expectException(UnsafeDatabaseOperationException::class);
        TestDatabase::removeSqliteFile(ConnectionConfig::mysql('127.0.0.1', 'app_test'), Guards::allowing('mysql://127.0.0.1/app_test'));
    }

    public function testFactoriesAndSeedersWriteThroughTheHandle(): void
    {
        $rows = $this->db()->create(PeopleFactory::new()->count(3));
        self::assertCount(3, $rows);
        $this->db()->assertCount('people', 3);
        self::assertSame(['people:seeded'], array_map(static fn (string $class): string => $class === PeopleSeeder::class ? 'people:seeded' : $class, $this->db()->seed(new PeopleSeeder())));
        $this->db()->assertHas('people', ['name' => 'Seeded Sintético']);

        $this->db()->withinRollback(function (): void {
            $this->db()->create(PeopleFactory::new());
            $this->db()->seed(new PeopleSeeder());
            $this->db()->assertCount('people', 6);
        });
        $this->db()->assertCount('people', 4);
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

final class PeopleFactory extends Factory
{
    public function table(): string
    {
        return 'people';
    }

    protected function definition(FakeData $fake, int $sequence): array
    {
        return ['name' => $fake->name(), 'email' => $fake->email()];
    }
}

final class PeopleSeeder implements SeederInterface
{
    public function run(SeedContext $context): void
    {
        $context->connection()->executeStatement('INSERT INTO people (name) VALUES (?)', ['Seeded Sintético']);
    }
}
