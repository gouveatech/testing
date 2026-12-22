<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Session;

use GouveaTech\Session\Exception\SessionStorageException;

/**
 * The backing memory of test sessions: one instance per test, shared by every request of that test, so a session
 * cookie survives from one in-process request to the next exactly as it would with a real store. Nothing is
 * static, written to disk or sent anywhere.
 */
final class InMemorySessionStorage
{
    /** @var array<string, array<string, mixed>> */
    private array $sessions = [];

    /** @var array<string, true> */
    private array $locked = [];

    public function exists(string $id): bool
    {
        return array_key_exists($id, $this->sessions);
    }

    /** @return array<string, mixed> */
    public function read(string $id): array
    {
        return $this->sessions[$id] ?? [];
    }

    /** @param array<string, mixed> $data */
    public function write(string $id, array $data): void
    {
        $this->sessions[$id] = $data;
    }

    public function delete(string $id): void
    {
        unset($this->sessions[$id]);
    }

    /** Session IDs currently stored, for assertions such as "the old ID was destroyed". */
    /** @return list<string> */
    public function ids(): array
    {
        return array_keys($this->sessions);
    }

    public function count(): int
    {
        return count($this->sessions);
    }

    public function clear(): void
    {
        if ($this->locked !== []) {
            throw new SessionStorageException('Test session storage cannot be cleared while a session is open.');
        }
        $this->sessions = [];
    }

    /** @internal */
    public function lock(string $id): bool
    {
        if (isset($this->locked[$id])) {
            return false;
        }
        $this->locked[$id] = true;

        return true;
    }

    /** @internal */
    public function unlock(string $id): void
    {
        unset($this->locked[$id]);
    }

    /** Whether a request left a session open (a store that was never closed or aborted). */
    public function hasOpenSessions(): bool
    {
        return $this->locked !== [];
    }
}
