<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Unit\Database;

use GouveaTech\DataLayer\Connection;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Testing\Database\DatabaseGuard;
use GouveaTech\Testing\Database\DatabaseTarget;
use GouveaTech\Testing\Exception\UnsafeDatabaseOperationException;
use GouveaTech\Testing\Tests\Support\Guards;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Adversarial tests: every case is a configuration a hurried developer or a copied .env could produce, and the
 * guard must refuse it before any connection is opened.
 */
final class DatabaseGuardTest extends TestCase
{
    private const DSN = 'mysql:host=127.0.0.1;dbname=app_test';
    private const IDENTITY = 'mysql://127.0.0.1:3306/app_test';

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private static function env(array $overrides = []): array
    {
        return array_replace([
            'APP_ENV' => 'test',
            'GT_TESTING_DESTRUCTIVE' => '1',
            'GT_TESTING_DATABASES' => self::IDENTITY,
        ], $overrides);
    }

    private static function refusal(DatabaseGuard $guard, string $dsn = self::DSN, ?string $username = null): ?string
    {
        try {
            $guard->authorize(DatabaseTarget::fromDsn($dsn, $username), 'reset the database');
        } catch (UnsafeDatabaseOperationException $refused) {
            return $refused->getMessage();
        }

        return null;
    }

    public function testAuthorizesOnlyWhenEveryRuleHolds(): void
    {
        $guard = new DatabaseGuard(self::env());
        self::assertNull(self::refusal($guard));
        self::assertTrue($guard->isAuthorized(DatabaseTarget::fromDsn(self::DSN)));
    }

    /** @return iterable<string, array{array<string, string>, string, 2?: string, 3?: string|null}> */
    public static function refusedConfigurations(): iterable
    {
        yield 'nothing configured' => [[], 'APP_ENV is not "test"'];
        yield 'APP_ENV=test alone' => [['APP_ENV' => 'test'], 'GT_TESTING_DESTRUCTIVE'];
        yield 'APP_ENV production' => [self::env(['APP_ENV' => 'production']), 'APP_ENV'];
        yield 'APP_ENV Test' => [self::env(['APP_ENV' => 'Test']), 'APP_ENV'];
        yield 'APP_ENV padded' => [self::env(['APP_ENV' => ' test']), 'APP_ENV'];
        yield 'destructive true' => [self::env(['GT_TESTING_DESTRUCTIVE' => 'true']), 'GT_TESTING_DESTRUCTIVE'];
        yield 'destructive yes' => [self::env(['GT_TESTING_DESTRUCTIVE' => 'yes']), 'GT_TESTING_DESTRUCTIVE'];
        yield 'empty allowlist' => [self::env(['GT_TESTING_DATABASES' => ' ']), 'GT_TESTING_DATABASES is empty'];
        yield 'missing allowlist' => [array_diff_key(self::env(), ['GT_TESTING_DATABASES' => 1]), 'empty'];
        yield 'wildcard allowlist' => [self::env(['GT_TESTING_DATABASES' => '*']), 'malformed'];
        yield 'malformed denylist' => [self::env(['GT_TESTING_FORBIDDEN_DATABASES' => 'prod']), 'malformed'];
        yield 'allowed and forbidden' => [self::env(['GT_TESTING_FORBIDDEN_DATABASES' => self::IDENTITY]), 'both allowed and forbidden'];
        yield 'other database' => [self::env(), 'not listed', 'mysql:host=127.0.0.1;dbname=other_test'];
        yield 'other port' => [self::env(), 'not listed', 'mysql:host=127.0.0.1;port=3307;dbname=app_test'];
        yield 'other host spelling' => [self::env(), 'not listed', 'mysql:host=localhost;dbname=app_test'];
        yield 'other driver' => [self::env(), 'not listed', 'pgsql:host=127.0.0.1;dbname=app_test'];
        yield 'no test segment' => [self::env(['GT_TESTING_DATABASES' => 'mysql://127.0.0.1/app']), 'segment', 'mysql:host=127.0.0.1;dbname=app'];
        yield 'test inside word' => [self::env(['GT_TESTING_DATABASES' => 'mysql://127.0.0.1/latest']), 'segment', 'mysql:host=127.0.0.1;dbname=latest'];
        yield 'contest' => [self::env(['GT_TESTING_DATABASES' => 'mysql://127.0.0.1/contest_db']), 'segment', 'mysql:host=127.0.0.1;dbname=contest_db'];
        yield 'production db' => [self::env(['GT_TESTING_DATABASES' => 'mysql://127.0.0.1/prod_test']), 'production marker', 'mysql:host=127.0.0.1;dbname=prod_test'];
        yield 'live db' => [self::env(['GT_TESTING_DATABASES' => 'mysql://127.0.0.1/test_live']), 'production marker', 'mysql:host=127.0.0.1;dbname=test_live'];
        yield 'production host' => [self::env(['GT_TESTING_DATABASES' => 'mysql://db-prod.internal/app_test', 'GT_TESTING_REMOTE_HOSTS' => 'db-prod.internal']), 'production marker', 'mysql:host=db-prod.internal;dbname=app_test'];
        yield 'production user' => [self::env(), 'production marker', self::DSN, 'app_prd'];
        yield 'production sqlite file' => [self::env(['GT_TESTING_DATABASES' => 'sqlite://' . __DIR__ . '/production_test.sqlite']), 'production marker', 'sqlite:' . __DIR__ . '/production_test.sqlite'];
        yield 'forbidden by name elsewhere' => [self::env(['GT_TESTING_FORBIDDEN_DATABASES' => 'mysql://10.0.0.9/app_test']), 'FORBIDDEN'];
        yield 'remote host not listed' => [self::env(['GT_TESTING_DATABASES' => 'mysql://10.0.0.5/app_test']), 'GT_TESTING_REMOTE_HOSTS', 'mysql:host=10.0.0.5;dbname=app_test'];
        yield 'remote listed other host' => [self::env(['GT_TESTING_DATABASES' => 'mysql://10.0.0.5/app_test', 'GT_TESTING_REMOTE_HOSTS' => '10.0.0.6']), 'GT_TESTING_REMOTE_HOSTS', 'mysql:host=10.0.0.5;dbname=app_test'];
        yield 'memory not listed' => [self::env(), 'not listed', 'sqlite::memory:'];
    }

    /** @param array<string, string> $environment */
    #[DataProvider('refusedConfigurations')]
    public function testRefusesUnsafeConfigurations(array $environment, string $reason, string $dsn = self::DSN, ?string $username = null): void
    {
        $refusal = self::refusal(new DatabaseGuard($environment), $dsn, $username);
        self::assertNotNull($refusal, 'The guard authorized an unsafe configuration.');
        self::assertStringContainsString($reason, $refusal);
        self::assertStringStartsWith('Refusing to reset the database on ', $refusal);
    }

    public function testRemoteHostsCanBeAuthorizedExplicitly(): void
    {
        $guard = new DatabaseGuard(self::env(['GT_TESTING_DATABASES' => 'pgsql://ci-db:5432/app_test', 'GT_TESTING_REMOTE_HOSTS' => 'other, CI-DB']));
        self::assertNull(self::refusal($guard, 'pgsql:host=ci-db;dbname=app_test'));
    }

    public function testListsAcceptSeveralEntriesAndMemory(): void
    {
        $guard = new DatabaseGuard(self::env(['GT_TESTING_DATABASES' => "sqlite::memory:\n" . self::IDENTITY . ', pgsql://localhost/app_test']));
        self::assertNull(self::refusal($guard, 'sqlite::memory:'));
        self::assertNull(self::refusal($guard));
        self::assertNull(self::refusal($guard, 'pgsql:host=localhost;dbname=app_test'));
    }

    public function testUnrelatedVariablesAreIgnored(): void
    {
        $guard = new DatabaseGuard(self::env(['DB_DATABASE' => 'prod', 'GT_TESTING_EXTRA' => 'x']));
        self::assertNull(self::refusal($guard));
    }

    public function testAmbiguityRefusesEverything(): void
    {
        $guard = new DatabaseGuard(self::env(), ['APP_ENV has different values']);
        self::assertStringContainsString('ambiguous', (string) self::refusal($guard));
    }

    public function testRefusalsNeverPrintCredentials(): void
    {
        $refusal = (string) self::refusal(new DatabaseGuard([]), 'pgsql:host=127.0.0.1;dbname=app_test;password=synthetic-secret', 'synthetic-user');
        self::assertStringNotContainsString('synthetic-secret', $refusal);
        self::assertStringNotContainsString('synthetic-user', $refusal);
    }

    public function testProcessEnvironmentIsReadAndContradictionsAreAmbiguous(): void
    {
        $saved = [];
        foreach (DatabaseGuard::KEYS as $key) {
            $saved[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
        }
        try {
            foreach (self::env() as $key => $value) {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
            putenv('GT_TESTING_FORBIDDEN_DATABASES');
            putenv('GT_TESTING_REMOTE_HOSTS');
            unset($_ENV['GT_TESTING_FORBIDDEN_DATABASES'], $_SERVER['GT_TESTING_FORBIDDEN_DATABASES'], $_ENV['GT_TESTING_REMOTE_HOSTS'], $_SERVER['GT_TESTING_REMOTE_HOSTS']);
            self::assertNull(self::refusal(DatabaseGuard::fromProcessEnvironment()));

            $_SERVER['APP_ENV'] = 'production';
            self::assertStringContainsString('ambiguous', (string) self::refusal(DatabaseGuard::fromProcessEnvironment()));

            $_SERVER['APP_ENV'] = 'test';
            $_ENV['GT_TESTING_DESTRUCTIVE'] = ['1'];
            self::assertStringContainsString('ambiguous', (string) self::refusal(DatabaseGuard::fromProcessEnvironment()));
        } finally {
            foreach ($saved as $key => [$getenv, $env, $server]) {
                putenv($getenv === false ? $key : $key . '=' . $getenv);
                if ($env === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $env;
                }
                if ($server === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $server;
                }
            }
        }
    }

    public function testVerifyConnectionComparesWithTheServer(): void
    {
        $path = Guards::tempSqlitePath();
        $other = Guards::tempSqlitePath();
        $connection = Connection::connect(ConnectionConfig::sqlite($path));
        try {
            $guard = Guards::allowing(DatabaseTarget::fromDsn('sqlite:' . $path)->identity(), DatabaseTarget::fromDsn('sqlite:' . $other)->identity(), 'sqlite::memory:');
            $guard->verifyConnection($connection, DatabaseTarget::fromDsn('sqlite:' . $path), 'verify');

            try {
                $guard->verifyConnection($connection, DatabaseTarget::fromDsn('sqlite:' . $other), 'verify');
                self::fail('A connection to another file was accepted.');
            } catch (UnsafeDatabaseOperationException $refused) {
                self::assertStringContainsString('different database', $refused->getMessage());
            }

            try {
                $guard->verifyConnection($connection, DatabaseTarget::fromDsn('sqlite::memory:'), 'verify');
                self::fail('A file connection was accepted as :memory:.');
            } catch (UnsafeDatabaseOperationException $refused) {
                self::assertStringContainsString('different database', $refused->getMessage());
            }

            try {
                $guard->verifyConnection($connection, DatabaseTarget::fromDsn(self::DSN), 'verify');
                self::fail('A driver mismatch was accepted.');
            } catch (UnsafeDatabaseOperationException $refused) {
                self::assertStringContainsString('not listed', $refused->getMessage());
            }

            $memory = Connection::connect(ConnectionConfig::sqlite());
            Guards::allowing('sqlite::memory:', self::IDENTITY)->verifyConnection($memory, DatabaseTarget::fromDsn('sqlite::memory:'), 'verify');
            try {
                Guards::allowing('sqlite::memory:', self::IDENTITY)->verifyConnection($memory, DatabaseTarget::fromDsn(self::DSN), 'verify');
                self::fail('A driver mismatch was accepted.');
            } catch (UnsafeDatabaseOperationException $refused) {
                self::assertStringContainsString('driver differs', $refused->getMessage());
            }
            unset($memory);
        } finally {
            unset($connection);
            gc_collect_cycles();
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
