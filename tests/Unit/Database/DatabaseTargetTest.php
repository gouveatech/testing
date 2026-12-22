<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Unit\Database;

use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Testing\Database\DatabaseTarget;
use GouveaTech\Testing\Exception\UnsafeDatabaseOperationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseTargetTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function identities(): iterable
    {
        yield 'mysql defaults' => ['mysql:host=127.0.0.1;dbname=app_test', 'mysql://127.0.0.1:3306/app_test'];
        yield 'mysql port and charset' => ['mysql:host=DB.Example;port=3307;dbname=app_test;charset=utf8mb4', 'mysql://db.example:3307/app_test'];
        yield 'mysql no host' => ['mysql:dbname=app_test', 'mysql://localhost:3306/app_test'];
        yield 'mysql socket' => ['mysql:unix_socket=/run/mysqld.sock;dbname=app_test', 'mysql://unix(/run/mysqld.sock)/app_test'];
        yield 'mysql ipv6' => ['mysql:host=::1;dbname=app_test', 'mysql://[::1]:3306/app_test'];
        yield 'mysql trailing semicolon' => ['mysql:host=localhost;dbname=app_test;', 'mysql://localhost:3306/app_test'];
        yield 'pgsql' => ['pgsql:host=localhost;port=5433;dbname=app_test;sslmode=disable', 'pgsql://localhost:5433/app_test'];
        yield 'pgsql default port' => ['pgsql:host=127.0.0.1;dbname=app_test', 'pgsql://127.0.0.1:5432/app_test'];
        yield 'pgsql quoted options' => ["pgsql:host=127.0.0.1;dbname=app_test;options='--client_encoding=UTF8'", 'pgsql://127.0.0.1:5432/app_test'];
        yield 'driver case' => ['MySQL:host=127.0.0.1;dbname=app_test', 'mysql://127.0.0.1:3306/app_test'];
        yield 'memory' => ['sqlite::memory:', 'sqlite::memory:'];
    }

    #[DataProvider('identities')]
    public function testIdentity(string $dsn, string $identity): void
    {
        self::assertSame($identity, DatabaseTarget::fromDsn($dsn)->identity());
        self::assertSame($identity, DatabaseTarget::normalizeIdentity($identity), 'identity() output is a valid allowlist entry.');
    }

    public function testOfficialConfigurationsParse(): void
    {
        self::assertSame('pgsql://127.0.0.1:5432/app_test', DatabaseTarget::fromConfig(ConnectionConfig::pgsql('127.0.0.1', 'app_test', 'u', 'p', sslMode: 'disable'))->identity());
        self::assertSame('mysql://127.0.0.1:3306/app_test', DatabaseTarget::fromConfig(ConnectionConfig::mysql('127.0.0.1', 'app_test', 'u', 'p'))->identity());
    }

    public function testSqliteFilesAreNormalizedToAbsolutePaths(): void
    {
        $directory = __DIR__;
        $target = DatabaseTarget::fromDsn('sqlite:' . $directory . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'Database' . DIRECTORY_SEPARATOR . 'x_test.sqlite');
        $expected = str_replace('\\', '/', (string) realpath($directory)) . '/x_test.sqlite';
        if (PHP_OS_FAMILY === 'Windows') {
            $expected = strtolower($expected);
        }
        self::assertSame('sqlite://' . $expected, $target->identity(), 'Relative segments cannot disguise the file.');
        self::assertTrue($target->isLoopback());
        self::assertFalse($target->memory);
    }

    public function testLoopbackDetection(): void
    {
        self::assertTrue(DatabaseTarget::fromDsn('mysql:host=localhost;dbname=a_test')->isLoopback());
        self::assertTrue(DatabaseTarget::fromDsn('pgsql:host=::1;dbname=a_test')->isLoopback());
        self::assertTrue(DatabaseTarget::fromDsn('mysql:unix_socket=/tmp/s;dbname=a_test')->isLoopback());
        self::assertFalse(DatabaseTarget::fromDsn('mysql:host=10.0.0.5;dbname=a_test')->isLoopback());
        self::assertFalse(DatabaseTarget::fromDsn('pgsql:host=127.0.0.1.example.com;dbname=a_test')->isLoopback());
    }

    public function testUsernameComesFromConfigurationOrPgsqlDsn(): void
    {
        self::assertSame('reader', DatabaseTarget::fromDsn('pgsql:host=h;dbname=a_test;user=reader')->username());
        self::assertSame('cfg', DatabaseTarget::fromDsn('mysql:host=h;dbname=a_test', 'cfg')->username());
        $target = DatabaseTarget::fromDsn('pgsql:host=h;dbname=a_test;password=synthetic', 'u');
        self::assertStringNotContainsString('synthetic', $target->identity());
        self::assertStringNotContainsString('synthetic', print_r($target, true), 'The password is never stored.');
    }

    /** @return iterable<string, array{string, 1?: string|null}> */
    public static function ambiguous(): iterable
    {
        yield 'no driver' => ['host=a;dbname=b'];
        yield 'empty driver' => [':memory:'];
        yield 'unsupported driver' => ['sqlsrv:Server=a;Database=b_test'];
        yield 'repeated key' => ['mysql:host=127.0.0.1;dbname=a_test;dbname=prod'];
        yield 'repeated key case' => ['mysql:host=127.0.0.1;dbname=a_test;DBNAME=prod'];
        yield 'unknown key' => ['mysql:host=127.0.0.1;dbname=a_test;user=root'];
        yield 'pgsql service' => ['pgsql:host=h;dbname=a_test;service=prod'];
        yield 'pgsql hostaddr' => ['pgsql:host=h;dbname=a_test;hostaddr=10.0.0.1'];
        yield 'missing value' => ['mysql:host=127.0.0.1;dbname'];
        yield 'missing dbname' => ['mysql:host=127.0.0.1'];
        yield 'dbname connection string' => ['pgsql:host=h;dbname=postgres://prod/app'];
        yield 'dbname spaces' => ['mysql:host=h;dbname=a test'];
        yield 'several hosts' => ['pgsql:host=a,b;dbname=a_test'];
        yield 'host with space' => ['mysql:host=a b;dbname=a_test'];
        yield 'empty host' => ['mysql:host=;dbname=a_test'];
        yield 'host and socket' => ['mysql:host=h;unix_socket=/s;dbname=a_test'];
        yield 'pgsql without host' => ['pgsql:dbname=a_test'];
        yield 'pgsql socket host' => ['pgsql:host=/var/run/postgresql;dbname=a_test'];
        yield 'bad port' => ['mysql:host=h;port=99999;dbname=a_test'];
        yield 'port zero' => ['mysql:host=h;port=0;dbname=a_test'];
        yield 'port text' => ['mysql:host=h;port=33o6;dbname=a_test'];
        yield 'double semicolon' => ['mysql:host=h;;dbname=a_test'];
        yield 'leading empty' => ['mysql:;host=h;dbname=a_test'];
        yield 'middle empty' => ['mysql:host=h; ;dbname=a_test'];
        yield 'nul byte' => ["mysql:host=h;dbname=a_test\0x"];
        yield 'pgsql libpq resplit host' => ['pgsql:host=127.0.0.1;dbname=a_test;options=-c host=prod.internal'];
        yield 'pgsql libpq resplit dbname' => ['pgsql:host=127.0.0.1;dbname=a_test;application_name=x dbname=prod'];
        yield 'pgsql quote escape' => ["pgsql:host=127.0.0.1;dbname=a_test;options='a\\' host=prod'"];
        yield 'pgsql half quote' => ["pgsql:host=127.0.0.1;dbname=a_test;options='a"];
        yield 'pgsql user mismatch' => ['pgsql:host=h;dbname=a_test;user=postgres', 'app'];
        yield 'sqlite empty' => ['sqlite:'];
        yield 'sqlite uri' => ['sqlite:file:/tmp/a_test.sqlite?mode=rwc'];
        yield 'sqlite query' => ['sqlite:/tmp/a_test.sqlite?x'];
        yield 'sqlite missing directory' => ['sqlite:/definitely/missing/dir/a_test.sqlite'];
    }

    #[DataProvider('ambiguous')]
    public function testAmbiguousTargetsAreRefused(string $dsn, ?string $username = null): void
    {
        $this->expectException(UnsafeDatabaseOperationException::class);
        DatabaseTarget::fromDsn($dsn, $username);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedEntries(): iterable
    {
        yield 'no scheme' => ['127.0.0.1/app_test'];
        yield 'credentials' => ['mysql://root:pw@127.0.0.1/app_test'];
        yield 'query' => ['mysql://127.0.0.1/app_test?x=1'];
        yield 'bad db' => ['mysql://127.0.0.1/app-test'];
        yield 'other driver' => ['sqlsrv://h/app_test'];
        yield 'empty' => [''];
    }

    #[DataProvider('malformedEntries')]
    public function testMalformedListEntriesAreRefused(string $entry): void
    {
        $this->expectException(UnsafeDatabaseOperationException::class);
        DatabaseTarget::normalizeIdentity($entry);
    }

    public function testListEntriesAreNormalized(): void
    {
        self::assertSame('mysql://db.local:3306/app_test', DatabaseTarget::normalizeIdentity(' mysql://DB.local/app_test '));
        self::assertSame('pgsql://[::1]:5432/app_test', DatabaseTarget::normalizeIdentity('pgsql://[::1]/app_test'));
        self::assertSame('pgsql://h:6000/app_test', DatabaseTarget::normalizeIdentity('pgsql://h:06000/app_test'));
        self::assertSame('mysql://unix(/s.sock)/app_test', DatabaseTarget::normalizeIdentity('mysql://unix(/s.sock)/app_test'));
    }
}
