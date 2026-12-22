<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Database;

use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Testing\Exception\UnsafeDatabaseOperationException;

/**
 * The database a connection configuration points to, parsed from its PDO DSN without connecting. Anything that
 * could make the target ambiguous (a repeated key, an unknown key, several hosts, no database name, a SQLite URI
 * filename or the anonymous temporary database) is refused, because the guard can only protect what it can name.
 * Credentials are kept out of every string this class produces.
 */
final class DatabaseTarget
{
    private const MYSQL_KEYS = ['host', 'port', 'dbname', 'unix_socket', 'charset'];
    private const PGSQL_KEYS = ['host', 'port', 'dbname', 'user', 'password', 'sslmode', 'options', 'application_name', 'connect_timeout', 'sslrootcert', 'sslcert', 'sslkey'];

    private function __construct(
        public readonly string $driver,
        public readonly ?string $host,
        public readonly ?int $port,
        public readonly ?string $database,
        public readonly ?string $socket,
        public readonly ?string $path,
        public readonly bool $memory,
        #[\SensitiveParameter] private readonly ?string $username,
    ) {
    }

    public static function fromConfig(ConnectionConfig $config): self
    {
        return self::fromDsn($config->dsn(), $config->username());
    }

    public static function fromDsn(#[\SensitiveParameter] string $dsn, #[\SensitiveParameter] ?string $username = null): self
    {
        $colon = strpos($dsn, ':');
        if ($colon === false || $colon === 0) {
            throw new UnsafeDatabaseOperationException('The DSN has no driver prefix.');
        }
        $driver = strtolower(substr($dsn, 0, $colon));
        $rest = substr($dsn, $colon + 1);

        return match ($driver) {
            'sqlite' => self::sqlite($rest, $username),
            'mysql', 'pgsql' => self::server($driver, $rest, $username),
            default => throw new UnsafeDatabaseOperationException('Only MySQL, PostgreSQL and SQLite targets can be authorized.'),
        };
    }

    /** A credential-free name, comparable with the entries of GT_TESTING_DATABASES. */
    public function identity(): string
    {
        if ($this->driver === 'sqlite') {
            return $this->memory ? 'sqlite::memory:' : 'sqlite://' . $this->path;
        }
        $host = (string) $this->host;
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }
        $location = $this->socket !== null ? 'unix(' . $this->socket . ')' : $host . ':' . $this->port;

        return sprintf('%s://%s/%s', $this->driver, $location, $this->database);
    }

    public function isLoopback(): bool
    {
        if ($this->driver === 'sqlite' || $this->socket !== null) {
            return true;
        }

        return in_array(strtolower((string) $this->host), ['127.0.0.1', '::1', '[::1]', 'localhost'], true);
    }

    /** @internal for the guard's production-marker check; never printed */
    public function username(): ?string
    {
        return $this->username;
    }

    /** Normalize an allowlist or denylist entry the same way identity() is built. */
    public static function normalizeIdentity(string $entry): string
    {
        $entry = trim($entry);
        if ($entry === 'sqlite::memory:') {
            return $entry;
        }
        if (str_starts_with($entry, 'sqlite://')) {
            return 'sqlite://' . self::normalizePath(substr($entry, 9));
        }
        if (preg_match('#\A(mysql|pgsql)://(unix\([^)]+\)|\[[0-9A-Fa-f:]+\]|[A-Za-z0-9._-]+)(?::([0-9]{1,5}))?/([A-Za-z_][A-Za-z0-9_]*)\z#D', $entry, $match) !== 1) {
            throw new UnsafeDatabaseOperationException('A database allowlist or denylist entry is malformed.');
        }
        $location = $match[2];
        if (!str_starts_with($location, 'unix(')) {
            $port = $match[3] !== '' ? (string) (int) $match[3] : ($match[1] === 'mysql' ? '3306' : '5432');
            $location = strtolower($location) . ':' . $port;
        }

        return sprintf('%s://%s/%s', $match[1], $location, $match[4]);
    }

    private static function sqlite(string $path, ?string $username): self
    {
        if ($path === ':memory:') {
            return new self('sqlite', null, null, null, null, null, true, $username);
        }
        if ($path === '' || str_starts_with(strtolower($path), 'file:') || str_contains($path, '?') || str_contains($path, "\0")) {
            throw new UnsafeDatabaseOperationException('Anonymous, URI or parameterized SQLite targets are ambiguous; use a plain file path or :memory:.');
        }

        return new self('sqlite', null, null, null, null, self::normalizePath($path), false, $username);
    }

    private static function server(string $driver, string $rest, ?string $username): self
    {
        if (str_contains($rest, ';;') || str_contains($rest, "\0")) {
            // PDO's own parser may read ";;" differently from a plain split, so the target would be ambiguous.
            throw new UnsafeDatabaseOperationException('The DSN contains an empty parameter or a NUL byte.');
        }
        $values = [];
        $pairs = explode(';', $rest);
        if (count($pairs) > 1 && trim($pairs[count($pairs) - 1]) === '') {
            array_pop($pairs); // one trailing ";" is harmless
        }
        foreach ($pairs as $pair) {
            if (trim($pair) === '') {
                throw new UnsafeDatabaseOperationException('The DSN contains an empty parameter.');
            }
            $equals = strpos($pair, '=');
            if ($equals === false) {
                throw new UnsafeDatabaseOperationException('The DSN contains a parameter without a value.');
            }
            $key = strtolower(trim(substr($pair, 0, $equals)));
            if (array_key_exists($key, $values)) {
                throw new UnsafeDatabaseOperationException(sprintf('The DSN repeats the "%s" parameter.', $key));
            }
            $allowed = $driver === 'mysql' ? self::MYSQL_KEYS : self::PGSQL_KEYS;
            if (!in_array($key, $allowed, true)) {
                throw new UnsafeDatabaseOperationException(sprintf('The DSN parameter "%s" is not recognized.', $key));
            }
            $value = trim(substr($pair, $equals + 1));
            $unquoted = preg_match('/\A\'([^\s\'"\\\\]*)\'\z/D', $value, $quoted) === 1 ? $quoted[1] : $value;
            if ($driver === 'pgsql' && preg_match('/[\s\'"\\\\]/', $unquoted) === 1) {
                // pdo_pgsql turns ";" into spaces and hands the string to libpq, which would read a value such as
                // "-c host=other" as a second host (libpq keeps the last one). Refuse anything libpq could re-split.
                throw new UnsafeDatabaseOperationException(sprintf('The DSN parameter "%s" contains whitespace, quotes or backslashes.', $key));
            }
            $values[$key] = $value;
        }

        $database = $values['dbname'] ?? '';
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/D', $database) !== 1) {
            throw new UnsafeDatabaseOperationException('The DSN must name the database with a plain identifier.');
        }
        if ($driver === 'pgsql' && isset($values['user']) && $username !== null && $values['user'] !== $username) {
            throw new UnsafeDatabaseOperationException('The DSN user differs from the configured user.');
        }

        $socket = $values['unix_socket'] ?? null;
        $host = $values['host'] ?? null;
        if ($socket !== null && $host !== null) {
            throw new UnsafeDatabaseOperationException('The DSN names both a host and a socket.');
        }
        if ($host !== null && ($host === '' || str_contains($host, ',') || preg_match('/\A[A-Za-z0-9._:\[\]-]+\z/D', $host) !== 1)) {
            throw new UnsafeDatabaseOperationException('The DSN host is empty, lists several hosts or has unsupported characters.');
        }
        if ($socket === null && $host === null) {
            if ($driver === 'pgsql') {
                throw new UnsafeDatabaseOperationException('A PostgreSQL DSN without host is ambiguous (libpq defaults); name the host.');
            }
            $host = 'localhost';
        }
        $port = $driver === 'mysql' ? 3306 : 5432;
        if (isset($values['port'])) {
            if (preg_match('/\A[0-9]{1,5}\z/D', $values['port']) !== 1 || (int) $values['port'] < 1 || (int) $values['port'] > 65535) {
                throw new UnsafeDatabaseOperationException('The DSN port is invalid.');
            }
            $port = (int) $values['port'];
        }

        return new self(
            $driver,
            $host === null ? null : strtolower($host),
            $socket === null ? $port : null,
            $database,
            $socket,
            null,
            false,
            $username ?? ($values['user'] ?? null),
        );
    }

    private static function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $directory = dirname($path);
        $real = realpath($directory === '' ? '.' : $directory);
        if ($real === false) {
            throw new UnsafeDatabaseOperationException('The SQLite file directory does not exist.');
        }
        $normalized = rtrim(str_replace('\\', '/', $real), '/') . '/' . basename($path);

        return PHP_OS_FAMILY === 'Windows' ? strtolower($normalized) : $normalized;
    }
}
