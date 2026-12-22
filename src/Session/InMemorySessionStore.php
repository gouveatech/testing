<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Session;

use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\SessionStoreInterface;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\Exception\SessionStateException;
use GouveaTech\Session\Support\SessionIdValidator;

/**
 * An official SessionStoreInterface over InMemorySessionStorage, honouring the contract's rules: changes are
 * buffered until close(), abort() discards them and never restores a regenerated or destroyed ID, each ID is locked
 * between start() and close()/abort(), and an unknown requested ID gets a fresh one instead of being adopted.
 * Register it with `new SessionServiceProvider($config, fn () => new InMemorySessionStore($storage), $clock)`.
 */
final class InMemorySessionStore implements SessionStoreInterface
{
    private ?string $id = null;

    /** @var array<string, mixed> */
    private array $data = [];

    private bool $active = false;

    private bool $abortRequested = false;

    /** @var list<string> IDs to delete from storage when the session is committed */
    private array $obsoleteIds = [];

    public function __construct(private readonly InMemorySessionStorage $storage)
    {
    }

    public function start(SessionConfiguration $configuration, ?string $requestedSessionId = null): void
    {
        if ($this->active) {
            throw new SessionStateException('The test session store is already active.');
        }
        $id = $requestedSessionId !== null && SessionIdValidator::isValid($requestedSessionId) && $this->storage->exists($requestedSessionId)
            ? $requestedSessionId
            : $this->newId();
        if (!$this->storage->lock($id)) {
            throw new SessionStorageException('The test session is already open in another scope.');
        }
        $this->id = $id;
        $this->data = $this->storage->read($id);
        $this->active = true;
        $this->abortRequested = false;
        $this->obsoleteIds = [];
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function id(): string
    {
        if (!$this->active || $this->id === null) {
            throw new SessionStateException('The test session store is not active.');
        }

        return $this->id;
    }

    public function has(string $key): bool
    {
        $this->assertActive();

        return array_key_exists($key, $this->data);
    }

    public function get(string $key): mixed
    {
        $this->assertActive();

        return $this->data[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->assertActive();
        $this->data[$key] = $value;
    }

    public function remove(string $key): void
    {
        $this->assertActive();
        unset($this->data[$key]);
    }

    public function clear(): void
    {
        $this->assertActive();
        $this->data = [];
    }

    public function regenerate(): void
    {
        $this->assertActive();
        $old = (string) $this->id;
        $new = $this->newId();
        if (!$this->storage->lock($new)) {
            throw new SessionStorageException('A fresh test session ID collided with an open session.');
        }
        $this->storage->unlock($old);
        $this->obsoleteIds[] = $old;
        $this->id = $new;
    }

    public function destroy(): void
    {
        $this->assertActive();
        $this->obsoleteIds[] = (string) $this->id;
        $this->storage->unlock((string) $this->id);
        $this->data = [];
        $this->id = null;
        $this->active = false;
        $this->commitObsolete();
    }

    public function abort(): void
    {
        $this->abortRequested = true;
        if (!$this->active) {
            return;
        }
        // Discard changes; an ID replaced by regeneration is not restored, so delete it now.
        $this->storage->unlock((string) $this->id);
        $this->commitObsolete();
        $this->active = false;
        $this->data = [];
        $this->id = null;
    }

    public function close(): void
    {
        if (!$this->active) {
            return;
        }
        $id = (string) $this->id;
        if (!$this->abortRequested) {
            $this->storage->write($id, $this->data);
        }
        $this->storage->unlock($id);
        $this->commitObsolete();
        $this->active = false;
        $this->data = [];
        $this->id = null;
    }

    private function commitObsolete(): void
    {
        foreach ($this->obsoleteIds as $obsolete) {
            $this->storage->delete($obsolete);
        }
        $this->obsoleteIds = [];
    }

    private function assertActive(): void
    {
        if (!$this->active) {
            throw new SessionStateException('The test session store is not active.');
        }
    }

    private function newId(): string
    {
        do {
            $id = bin2hex(random_bytes(32));
        } while ($this->storage->exists($id));

        return $id;
    }
}
