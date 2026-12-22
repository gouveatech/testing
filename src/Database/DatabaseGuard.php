<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database;

use GouveaTech\DataLayer\Connection;
use GouveaTech\Testing\Exception\UnsafeDatabaseOperationException;
use Throwable;

/**
 * Decides whether a database may receive test writes and resets. Everything is refused by default; a target is
 * authorized only when ALL of these hold:
 *
 *  1. APP_ENV is exactly `test` (necessary, never sufficient on its own);
 *  2. GT_TESTING_DESTRUCTIVE is exactly `1` (a separate, explicit opt-in);
 *  3. the target's identity is listed in GT_TESTING_DATABASES (exact match, see DatabaseTarget::identity());
 *  4. the database name (or SQLite file name) has a `test`, `tests` or `testing` segment, or it is :memory:;
 *  5. no production marker (`prod`, `production`, `live`, `prd`) appears in the host, database or user names;
 *  6. the target is not listed, nor named, in GT_TESTING_FORBIDDEN_DATABASES;
 *  7. a non-loopback host is also listed in GT_TESTING_REMOTE_HOSTS;
 *  8. the guard's own configuration is unambiguous (each variable has one value across getenv, $_ENV and
 *     $_SERVER, and every list entry parses).
 *
 * After connecting, verifyConnection() asks the server which database it is really using, so a DSN that names
 * one database but lands on another is refused too.
 */
final class DatabaseGuard
{
    public const KEYS = [
        'APP_ENV',
        'GT_TESTING_DESTRUCTIVE',
        'GT_TESTING_DATABASES',
        'GT_TESTING_FORBIDDEN_DATABASES',
        'GT_TESTING_REMOTE_HOSTS',
    ];

    private const PRODUCTION_MARKERS = ['prod', 'production', 'live', 'prd'];
    private const TEST_MARKERS = ['test', 'tests', 'testing'];

    /** @var array<string, string> */
    private array $environment;

    /** @var list<string> */
    private array $ambiguities;

    /**
     * @param array<string, string> $environment only the keys in self::KEYS are read
     * @param list<string> $ambiguities configuration problems found while reading the environment
     */
    public function __construct(array $environment, array $ambiguities = [])
    {
        $selected = [];
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $environment)) {
                $selected[$key] = $environment[$key];
            }
        }
        $this->environment = $selected;
        $this->ambiguities = $ambiguities;
    }

    /**
     * Read the guard variables from the process. A variable whose value differs between getenv(), $_ENV and
     * $_SERVER makes the configuration ambiguous, and the guard then refuses every target.
     */
    public static function fromProcessEnvironment(): self
    {
        $environment = [];
        $ambiguities = [];
        foreach (self::KEYS as $key) {
            $values = [];
            $fromGetenv = getenv($key);
            if (is_string($fromGetenv)) {
                $values[] = $fromGetenv;
            }
            foreach ([$_ENV, $_SERVER] as $source) {
                if (array_key_exists($key, $source)) {
                    $values[] = is_scalar($source[$key]) ? (string) $source[$key] : "\0invalid";
                }
            }
            $distinct = array_values(array_unique($values));
            if (count($distinct) > 1) {
                $ambiguities[] = sprintf('%s has different values in getenv(), $_ENV and $_SERVER', $key);
                continue;
            }
            if ($distinct !== []) {
                $environment[$key] = $distinct[0];
            }
        }

        return new self($environment, $ambiguities);
    }

    /** Throws UnsafeDatabaseOperationException naming the first rule the target breaks. */
    public function authorize(DatabaseTarget $target, string $operation): void
    {
        $reason = $this->refusal($target);
        if ($reason !== null) {
            throw new UnsafeDatabaseOperationException(sprintf(
                'Refusing to %s on %s: %s.',
                $operation,
                self::describe($target),
                $reason,
            ));
        }
    }

    public function isAuthorized(DatabaseTarget $target): bool
    {
        return $this->refusal($target) === null;
    }

    /** Confirm with the server that the open connection really uses the authorized target. */
    public function verifyConnection(Connection $connection, DatabaseTarget $target, string $operation): void
    {
        $this->authorize($target, $operation);
        if ($connection->driver() !== $target->driver) {
            throw new UnsafeDatabaseOperationException(sprintf('Refusing to %s: the connection driver differs from the authorized target.', $operation));
        }

        try {
            $actual = match ($target->driver) {
                'mysql' => $connection->scalar('SELECT DATABASE()'),
                'pgsql' => $connection->scalar('SELECT current_database()'),
                default => self::sqliteMainFile($connection),
            };
        } catch (Throwable $failure) {
            throw new UnsafeDatabaseOperationException(sprintf('Refusing to %s: the connected database could not be identified.', $operation), 0, $failure);
        }

        $expected = $target->driver === 'sqlite' ? ($target->memory ? '' : (string) $target->path) : (string) $target->database;
        $matches = $target->driver === 'sqlite' && !$target->memory && is_string($actual) && $actual !== ''
            ? self::samePath($actual, $expected)
            : $actual === $expected;
        if (!$matches) {
            throw new UnsafeDatabaseOperationException(sprintf(
                'Refusing to %s: the server reports a different database than the authorized target %s.',
                $operation,
                self::describe($target),
            ));
        }
    }

    private function refusal(DatabaseTarget $target): ?string
    {
        if ($this->ambiguities !== []) {
            return 'the guard configuration is ambiguous (' . implode('; ', $this->ambiguities) . ')';
        }
        if (($this->environment['APP_ENV'] ?? null) !== 'test') {
            return 'APP_ENV is not "test"';
        }
        if (($this->environment['GT_TESTING_DESTRUCTIVE'] ?? null) !== '1') {
            return 'GT_TESTING_DESTRUCTIVE is not "1"';
        }

        try {
            $allowed = self::identities($this->environment['GT_TESTING_DATABASES'] ?? '');
            $forbidden = self::identities($this->environment['GT_TESTING_FORBIDDEN_DATABASES'] ?? '');
        } catch (UnsafeDatabaseOperationException) {
            return 'an entry of GT_TESTING_DATABASES or GT_TESTING_FORBIDDEN_DATABASES is malformed';
        }
        if ($allowed === []) {
            return 'GT_TESTING_DATABASES is empty';
        }
        if (array_intersect($allowed, $forbidden) !== []) {
            return 'the same database is both allowed and forbidden';
        }

        foreach ([$target->host, $target->database, $target->username(), $target->path === null ? null : basename($target->path)] as $name) {
            if ($name !== null && self::hasSegment($name, self::PRODUCTION_MARKERS)) {
                return 'a production marker appears in the host, database, user or file name';
            }
        }

        $identity = $target->identity();
        foreach ($forbidden as $entry) {
            if ($entry === $identity || ($target->database !== null && str_ends_with($entry, '/' . $target->database))) {
                return 'the database is listed in GT_TESTING_FORBIDDEN_DATABASES';
            }
        }

        if (!$target->memory) {
            $name = $target->driver === 'sqlite'
                ? pathinfo((string) $target->path, PATHINFO_FILENAME)
                : (string) $target->database;
            if (!self::hasSegment($name, self::TEST_MARKERS)) {
                return 'the database name has no "test", "tests" or "testing" segment';
            }
        }

        if (!in_array($identity, $allowed, true)) {
            return 'it is not listed in GT_TESTING_DATABASES';
        }

        if (!$target->isLoopback()) {
            $remote = array_filter(array_map(
                static fn (string $host): string => strtolower(trim($host)),
                preg_split('/[\s,]+/', $this->environment['GT_TESTING_REMOTE_HOSTS'] ?? '') ?: [],
            ));
            if (!in_array((string) $target->host, $remote, true)) {
                return 'a non-loopback host must also be listed in GT_TESTING_REMOTE_HOSTS';
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function identities(string $list): array
    {
        $entries = [];
        foreach (preg_split('/[\s,]+/', trim($list)) ?: [] as $entry) {
            if ($entry !== '') {
                $entries[] = DatabaseTarget::normalizeIdentity($entry);
            }
        }

        return $entries;
    }

    /** @param list<string> $markers */
    private static function hasSegment(string $name, array $markers): bool
    {
        foreach (preg_split('/[^a-z0-9]+/', strtolower($name)) ?: [] as $segment) {
            if (in_array($segment, $markers, true)) {
                return true;
            }
        }

        return false;
    }

    private static function sqliteMainFile(Connection $connection): string
    {
        foreach ($connection->select('PRAGMA database_list') as $row) {
            if (($row['name'] ?? null) === 'main') {
                return is_string($row['file'] ?? null) ? $row['file'] : '';
            }
        }

        return '';
    }

    private static function samePath(string $actual, string $expected): bool
    {
        $real = realpath($actual);
        $normalized = str_replace('\\', '/', $real === false ? $actual : $real);
        if (PHP_OS_FAMILY === 'Windows') {
            $normalized = strtolower($normalized);
        }

        return $normalized === $expected;
    }

    private static function describe(DatabaseTarget $target): string
    {
        return $target->identity();
    }
}
