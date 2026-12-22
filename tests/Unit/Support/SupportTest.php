<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Unit\Support;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Testing\Clock\TestClock;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;
use GouveaTech\Testing\Support\JsonPath;
use GouveaTech\Testing\Support\SensitiveData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SupportTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> */
    public static function paths(): iterable
    {
        yield 'empty' => ['', []];
        yield 'simple' => ['a.b.0', ['a', 'b', '0']];
        yield 'escaped dot' => ['a\.b.c', ['a.b', 'c']];
        yield 'escaped backslash' => ['a\\\\.b', ['a\\', 'b']];
        yield 'unicode' => ['ação.ñ', ['ação', 'ñ']];
    }

    /** @param list<string> $expected */
    #[DataProvider('paths')]
    public function testJsonPathSegments(string $path, array $expected): void
    {
        self::assertSame($expected, JsonPath::segments($path));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidPaths(): iterable
    {
        yield 'leading dot' => ['.a'];
        yield 'double dot' => ['a..b'];
        yield 'trailing dot' => ['a.'];
        yield 'bad escape' => ['a\b'];
        yield 'dangling escape' => ['a\\'];
    }

    #[DataProvider('invalidPaths')]
    public function testJsonPathRejectsMalformedPaths(string $path): void
    {
        $this->expectException(InvalidTestConfigurationException::class);
        JsonPath::segments($path);
    }

    public function testJsonPathFind(): void
    {
        $document = ['a' => ['b' => [10, null]], 'x.y' => 1];
        self::assertSame([true, 10], JsonPath::find($document, 'a.b.0'));
        self::assertSame([true, null], JsonPath::find($document, 'a.b.1'), 'A present null is distinguished from a missing key.');
        self::assertSame([false, null], JsonPath::find($document, 'a.b.2'));
        self::assertSame([false, null], JsonPath::find($document, 'a.b.0.c'), 'Scalars have no children.');
        self::assertSame([true, 1], JsonPath::find($document, 'x\.y'));
        self::assertSame([true, $document], JsonPath::find($document, ''));
        self::assertSame([false, null], JsonPath::find('scalar', 'a'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function sensitiveSamples(): iterable
    {
        yield 'bcrypt' => [(string) password_hash('x', PASSWORD_BCRYPT, ['cost' => 4]), 'password_hash'];
        yield 'argon2id' => ['$argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHQ$RdescudvJCsgt3ub+b+dWRWJTmaaJObG', 'password_hash'];
        yield 'private key' => ["-----BEGIN RSA PRIVATE KEY-----\nMIIE", 'private_key'];
        yield 'stack trace' => ["Stack trace:\n#0 {main}", 'stack_trace'];
        yield 'frame' => ['#3 /srv/app/src/Controller.php(41): run()', 'stack_trace'];
        yield 'php error' => ['<b>Warning</b>:  Undefined variable $x in <b>/srv/a.php</b> on line <b>3</b>', 'php_error'];
        yield 'sql' => ['SQLSTATE[23000]: Integrity constraint violation', 'sql_error'];
        yield 'dsn user:pass' => ['mysql://root:synthetic@db.internal/app', 'credential_dsn'];
        yield 'dsn password key' => ['pgsql:host=db;dbname=app;password=synthetic', 'credential_dsn'];
        yield 'bearer' => ['Authorization: Bearer abcdefghijklmnopqrstuvwxyz012345', 'bearer_token'];
    }

    #[DataProvider('sensitiveSamples')]
    public function testDetectsAndRedactsSensitiveContent(string $sample, string $detector): void
    {
        self::assertContains($detector, SensitiveData::detect('prefix ' . $sample . ' suffix'));
        self::assertContains($detector, SensitiveData::detectorNames());
        $redacted = SensitiveData::redact('prefix ' . $sample . ' suffix');
        self::assertStringContainsString('[redacted:', $redacted);
        self::assertNotContains($detector, SensitiveData::detect($redacted), 'Redaction removes what was detected.');
    }

    /** @return iterable<string, array{string}> */
    public static function harmlessSamples(): iterable
    {
        yield 'prose' => ['The password must have twelve characters.'];
        yield 'dsn without credentials' => ['mysql://db.internal:3306/app'];
        yield 'short bearer' => ['Bearer abc'];
        yield 'hash-like word' => ['$2y$ is the bcrypt prefix'];
        yield 'warning word' => ['Warning: this note expires tomorrow.'];
    }

    #[DataProvider('harmlessSamples')]
    public function testDoesNotFlagHarmlessContent(string $sample): void
    {
        self::assertSame([], SensitiveData::detect($sample));
    }

    public function testEncodingsCoverEscapedForms(): void
    {
        $forms = SensitiveData::encodings('a/b ç"<');
        foreach (['a/b ç"<', 'a\/b ç\"<', 'a/b ç\"<', 'a%2Fb%20%C3%A7%22%3C', 'a%2Fb+%C3%A7%22%3C', 'a/b ç&quot;&lt;', base64_encode('a/b ç"<')] as $expected) {
            self::assertContains($expected, $forms);
        }
        self::assertSame($forms, array_values(array_unique($forms)));
        self::assertSame([], SensitiveData::encodings(''));
        self::assertSame('x [redacted:secret] y', SensitiveData::redact('x ' . base64_encode('k3y') . ' y', ['k3y']));
    }

    public function testExcerptIsRedactedAndBounded(): void
    {
        self::assertSame('short', SensitiveData::excerpt('short'));
        $excerpt = SensitiveData::excerpt('SQLSTATE[HY000] ' . str_repeat('a', 100), 30);
        self::assertStringStartsWith('[redacted:sql_error]', $excerpt);
        self::assertStringEndsWith('more bytes]', $excerpt);
    }

    public function testTestClockIsDeterministicAndOnlyMovesForwardExplicitly(): void
    {
        $clock = new TestClock();
        self::assertSame('2026-01-01T00:00:00+00:00', $clock->now()->format(DATE_ATOM));
        self::assertSame(1_767_225_600, $clock->timestamp());
        $clock->advance(90);
        $clock->advance(new DateInterval('PT1H'));
        self::assertSame('2026-01-01T01:01:30+00:00', $clock->now()->format(DATE_ATOM));
        $clock->set('2025-06-01T12:00:00-03:00');
        self::assertSame('2025-06-01T15:00:00+00:00', $clock->now()->format(DATE_ATOM), 'Instants are normalized to UTC.');
        $clock->set(new DateTimeImmutable('2030-01-01 00:00', new DateTimeZone('Asia/Tokyo')));
        self::assertSame('UTC', $clock->now()->getTimezone()->getName());
        $clock->advance(0);
        self::assertSame('2029-12-31T15:00:00+00:00', $clock->now()->format(DATE_ATOM));
    }

    /** @return iterable<string, array{\Closure(TestClock): void}> */
    public static function invalidClockOperations(): iterable
    {
        yield 'negative seconds' => [static fn (TestClock $c) => $c->advance(-1)];
        yield 'inverted interval' => [static function (TestClock $c): void {
            $interval = new DateInterval('PT1S');
            $interval->invert = 1;
            $c->advance($interval);
        }];
        yield 'garbage instant' => [static fn (TestClock $c) => $c->set('not a date')];
        yield 'empty instant' => [static fn (TestClock $c) => $c->set('')];
        yield 'real now' => [static fn (TestClock $c) => $c->set(' NOW ')];
    }

    /** @param \Closure(TestClock): void $operation */
    #[DataProvider('invalidClockOperations')]
    public function testTestClockRejectsInvalidOperations(\Closure $operation): void
    {
        $clock = new TestClock();
        try {
            $operation($clock);
            self::fail('Expected a refusal.');
        } catch (InvalidTestConfigurationException) {
            self::assertSame(1_767_225_600, $clock->timestamp(), 'A refused operation leaves the clock untouched.');
        }
    }
}
