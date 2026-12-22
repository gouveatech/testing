<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Session;

use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Provider\SessionServiceProvider;
use GouveaTech\Session\SessionManager;
use GouveaTech\Testing\Clock\TestClock;
use GouveaTech\Testing\Exception\StateLeakException;
use GouveaTech\Testing\Http\TestClient;

/**
 * Test sessions for one test: an in-memory storage, a controllable clock and the official SessionServiceProvider
 * wired to both. Sessions are created through the official SessionManager, so their metadata (creation and
 * activity times) is genuine and the application validates them exactly as in production.
 */
final class TestSessions
{
    private readonly InMemorySessionStorage $storage;

    private readonly TestClock $clock;

    public function __construct(
        private readonly SessionConfiguration $configuration = new SessionConfiguration(),
        ?TestClock $clock = null,
    ) {
        $this->storage = new InMemorySessionStorage();
        $this->clock = $clock ?? new TestClock();
    }

    public function storage(): InMemorySessionStorage
    {
        return $this->storage;
    }

    public function configuration(): SessionConfiguration
    {
        return $this->configuration;
    }

    public function clock(): TestClock
    {
        return $this->clock;
    }

    /** The official provider, backed by this test's storage and clock. */
    public function provider(): SessionServiceProvider
    {
        $storage = $this->storage;

        return new SessionServiceProvider(
            $this->configuration,
            static fn (): InMemorySessionStore => new InMemorySessionStore($storage),
            new SessionTestClock($this->clock),
        );
    }

    /**
     * Create a committed session holding `$values` and return its ID.
     *
     * @param array<string, mixed> $values
     */
    public function create(array $values = []): string
    {
        $manager = new SessionManager(new InMemorySessionStore($this->storage), $this->configuration, new SessionTestClock($this->clock));
        $manager->start();
        foreach ($values as $key => $value) {
            $manager->set($key, $value);
        }
        $id = $manager->id();
        $manager->close();

        return $id;
    }

    /** @return array<string, mixed> the raw stored values (including the Session package's metadata) */
    public function read(string $id): array
    {
        return $this->storage->read($id);
    }

    public function exists(string $id): bool
    {
        return $this->storage->exists($id);
    }

    /** The client with this session's cookie, as the browser would send it. */
    public function withSession(TestClient $client, string $id): TestClient
    {
        return $client->withCookie($this->configuration->name, $id, $this->configuration->cookiePath, $this->configuration->secure);
    }

    /** A well-formed session ID that no store knows (a forged or already destroyed session). */
    public function withUnknownSession(TestClient $client): TestClient
    {
        return $this->withSession($client, bin2hex(random_bytes(32)));
    }

    /** A cookie value the Session package must reject as malformed. */
    public function withMalformedSessionCookie(TestClient $client): TestClient
    {
        return $client->withCookie($this->configuration->name, '../%00invalid session', $this->configuration->cookiePath, $this->configuration->secure);
    }

    /** The session ID the client currently holds, or null. */
    public function currentId(TestClient $client): ?string
    {
        return $client->cookies()->get($this->configuration->name)?->value;
    }

    /** Move the clock past the idle timeout, so the next request finds the session expired. */
    public function expireByInactivity(): void
    {
        $this->clock->advance($this->configuration->idleTimeoutSeconds + 1);
    }

    /** Move the clock past the absolute lifetime. */
    public function expireByLifetime(): void
    {
        $this->clock->advance($this->configuration->absoluteLifetimeSeconds + 1);
    }

    public function assertNoOpenSessions(): void
    {
        if ($this->storage->hasOpenSessions()) {
            throw new StateLeakException('A test session was left open (never closed or aborted).');
        }
    }
}
