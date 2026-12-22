<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database;

use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use GouveaTech\Persistence\Factory\Factory;
use GouveaTech\Persistence\Seeding\SeederInterface;
use GouveaTech\Persistence\Seeding\SeederRunner;
use GouveaTech\Persistence\Transaction\TransactionManager;
use GouveaTech\Testing\Database\Internal\RollbackSignal;
use GouveaTech\Testing\Database\Internal\TestRun;
use GouveaTech\Testing\Database\Reset\ResetContext;
use GouveaTech\Testing\Database\Reset\ResetPlan;
use GouveaTech\Testing\Database\Reset\ResetStrategy;
use GouveaTech\Testing\Database\Reset\ResetStatement;
use GouveaTech\Testing\Exception\ImplicitCommitException;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;
use GouveaTech\Testing\Exception\TransactionOwnershipException;
use GouveaTech\Testing\Exception\UnsafeDatabaseOperationException;
use Throwable;

/**
 * An authorized handle to a disposable test database. Database operations performed through the handle revalidate
 * the guard and live database identity; reset statements are checked individually. The raw Connection accessor is
 * available for integration work, but SQL executed directly through it is the consumer's responsibility. The handle
 * never takes over a transaction it did not open.
 */
final class TestDatabase
{
    private function __construct(
        private readonly Connection $connection,
        private readonly DatabaseTarget $target,
        private readonly DatabaseGuard $guard,
        private ?TransactionManager $transactions,
    ) {
    }

    /** Authorize the configuration, then connect and confirm with the server which database it uses. */
    public static function connect(ConnectionConfig $config, DatabaseGuard $guard): self
    {
        $target = DatabaseTarget::fromConfig($config);
        $guard->authorize($target, 'connect for testing');
        $database = new self(Connection::connect($config), $target, $guard, null);
        $database->verify('connect for testing');

        return $database;
    }

    /** Wrap a connection the test already has (DataLayer only). */
    public static function fromConnection(Connection $connection, ConnectionConfig $config, DatabaseGuard $guard): self
    {
        $database = new self($connection, DatabaseTarget::fromConfig($config), $guard, null);
        $database->verify('use for testing');

        return $database;
    }

    /**
     * Use the connection and the transaction manager of a Persistence registry, typically the one shared with the
     * application under test through PersistenceTestConnections::sharedRegistry(). Requires gouveatech/persistence.
     */
    public static function fromRegistry(ConnectionRegistry $registry, ConnectionConfig $config, DatabaseGuard $guard, ?string $name = null): self
    {
        $target = DatabaseTarget::fromConfig($config);
        $guard->authorize($target, 'use for testing');
        $database = new self($registry->connection($name), $target, $guard, $registry->transactions($name));
        $database->verify('use for testing');

        return $database;
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    public function target(): DatabaseTarget
    {
        return $this->target;
    }

    /**
     * The transaction manager used for test transactions: the registry's one, or (when gouveatech/persistence is
     * installed) one created for this connection. Null for DataLayer-only installations.
     */
    public function transactions(): ?TransactionManager
    {
        if ($this->transactions === null && class_exists(TransactionManager::class)) {
            $this->transactions = new TransactionManager($this->connection);
        }

        return $this->transactions;
    }

    public function assertions(): DatabaseAssertions
    {
        $this->verify('read database assertions');

        return new DatabaseAssertions($this->connection);
    }

    /** @param array<string, scalar|null> $criteria */
    public function assertHas(string $table, array $criteria): void
    {
        $this->assertions()->assertHas($table, $criteria);
    }

    /** @param array<string, scalar|null> $criteria */
    public function assertMissing(string $table, array $criteria): void
    {
        $this->assertions()->assertMissing($table, $criteria);
    }

    /** @param array<string, scalar|null> $criteria */
    public function assertCount(string $table, int $expected, array $criteria = []): void
    {
        $this->assertions()->assertCount($table, $expected, $criteria);
    }

    public function assertEmpty(string $table): void
    {
        $this->assertions()->assertEmpty($table);
    }

    /**
     * Run `$test` inside a transaction that is always rolled back. With a Persistence transaction manager the
     * application's own transactions inside become savepoints; without one, code under test must not start a
     * transaction on this connection. The result of `$test` is returned and its exception propagates after the
     * rollback.
     *
     * Throws TransactionOwnershipException when a transaction is already open (it belongs to someone else) and
     * ImplicitCommitException when the transaction ended before the rollback (for example DDL on MySQL): then the
     * changes may persist and an explicit reset strategy is required.
     *
     * @template TResult
     * @param callable(Connection): TResult $test
     * @return TResult
     */
    public function withinRollback(callable $test): mixed
    {
        $this->verify('run a test transaction');
        $transactions = $this->transactions();
        if ($this->connection->inTransaction() || ($transactions?->inTransaction() ?? false)) {
            throw new TransactionOwnershipException('A transaction is already open on this connection; the toolkit will not take it over.');
        }

        $signal = new RollbackSignal('test rollback');
        $run = new TestRun($test);
        $operation = function (Connection $connection) use ($run, $signal): never {
            try {
                $run->execute($connection);
            } catch (Throwable $failure) {
                if (!$this->connection->inTransaction()) {
                    throw new ImplicitCommitException(
                        'The test failed after its transaction had already ended (DDL on MySQL or a commit outside the manager); its changes may persist. Reset the database explicitly.',
                        0,
                        $failure,
                    );
                }
                throw $failure;
            }

            throw $signal;
        };

        try {
            if ($transactions !== null) {
                $transactions->transaction($operation);
            } else {
                $this->connection->transaction($operation);
            }
        } catch (RollbackSignal $caught) {
            if ($caught !== $signal) {
                throw $caught;
            }
        }

        if ($run->transactionEndedEarly()) {
            throw new ImplicitCommitException(
                'The test transaction ended before the rollback (DDL on MySQL or a commit outside the manager); its changes may persist. Reset the database explicitly.',
            );
        }
        // A failed rollback surfaces as an exception from transaction(), so reaching this point means it happened.
        return $run->result();
    }

    /** Apply reset strategies in order, after authorizing the target. Refuses while any transaction is open. */
    public function reset(ResetStrategy ...$strategies): void
    {
        if ($strategies === []) {
            throw new InvalidTestConfigurationException('reset() needs at least one explicit strategy.');
        }
        $this->verify('reset the database');
        if ($this->connection->inTransaction() || ($this->transactions()?->inTransaction() ?? false)) {
            throw new TransactionOwnershipException('Refusing to reset while a transaction is open on this connection.');
        }
        // Build every read-only plan before the first write. A malformed or cross-database later strategy cannot
        // leave earlier tables partially reset.
        /** @var list<array{name: string, plan: ResetPlan}> $plans */
        $plans = [];
        $driver = $this->connection->driver();
        $context = new ResetContext(
            $this->target,
            $driver,
            $driver === 'sqlite' && $this->connection->fetchOne("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_sequence'") !== null,
            [$this->connection, 'quoteIdentifier'],
        );
        foreach ($strategies as $strategy) {
            $this->verify('plan ' . $strategy->name());
            $plans[] = ['name' => $strategy->name(), 'plan' => $strategy->plan($context)];
        }
        foreach ($plans as $planned) {
            $name = $planned['name'];
            $plan = $planned['plan'];
            try {
                foreach ($plan->before as $statement) {
                    $this->executeResetStatement($statement, $name);
                }
                foreach ($plan->statements as $statement) {
                    $this->executeResetStatement($statement, $name);
                }
            } finally {
                foreach ($plan->after as $statement) {
                    $this->executeResetStatement($statement, $name . ' cleanup');
                }
            }
        }
    }

    /**
     * Insert rows with a Persistence factory into the authorized database.
     *
     * @param array<mixed> $overrides
     * @return list<array<string, scalar|null>>
     */
    public function create(Factory $factory, array $overrides = [], ?string $keyColumn = 'id'): array
    {
        $this->verify('insert factory rows');

        return $factory->create($this->connection, $overrides, $keyColumn);
    }

    /**
     * Run Persistence seeders in one transaction (a savepoint inside withinRollback()).
     *
     * @param SeederInterface|class-string<SeederInterface> ...$seeders
     * @return list<string>
     */
    public function seed(SeederInterface|string ...$seeders): array
    {
        $this->verify('run seeders');
        $transactions = $this->transactions();
        if ($transactions === null) {
            throw new InvalidTestConfigurationException('seed() requires gouveatech/persistence.');
        }
        $runner = new SeederRunner($transactions);

        return $runner->run(...$seeders);
    }

    /**
     * Delete an authorized SQLite database file and its journal files, so the next connection starts empty.
     * Close every connection to it first. :memory: targets are refused (they vanish with their connection).
     */
    public static function removeSqliteFile(ConnectionConfig $config, DatabaseGuard $guard): void
    {
        $target = DatabaseTarget::fromConfig($config);
        if ($target->driver !== 'sqlite' || $target->memory || $target->path === null) {
            throw new UnsafeDatabaseOperationException('Only an SQLite database file can be removed.');
        }
        $guard->authorize($target, 'remove the SQLite file');
        $path = substr($config->dsn(), strlen('sqlite:'));
        // Unreachable connections may still hold the file open (Windows refuses to delete an open file).
        gc_collect_cycles();
        foreach (['', '-journal', '-wal', '-shm'] as $suffix) {
            $file = $path . $suffix;
            if (!is_file($file)) {
                continue;
            }
            $reason = null;
            set_error_handler(static function (int $level, string $message) use (&$reason): bool {
                $reason = $message;

                return true;
            });
            try {
                $removed = unlink($file);
            } finally {
                restore_error_handler();
            }
            if (!$removed) {
                $detail = is_string($reason) && preg_match('/\):\s*(.+)\z/s', $reason, $match) === 1 ? ' (' . trim($match[1]) . ')' : '';
                throw new UnsafeDatabaseOperationException('The SQLite file could not be removed; is a connection still open?' . $detail);
            }
        }
    }

    private function verify(string $operation): void
    {
        $this->guard->verifyConnection($this->connection, $this->target, $operation);
    }

    private function executeResetStatement(ResetStatement $statement, string $operation): void
    {
        $this->verify($operation);
        $this->connection->executeStatement($statement->sql, $statement->parameters);
    }
}
