<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Unit\Session;

use GouveaTech\Authentication\Identity\AuthenticatedIdentity;
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Exception\SessionStateException;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\SessionManager;
use GouveaTech\Testing\Authentication\InMemoryAuthenticationRateLimiter;
use GouveaTech\Testing\Authentication\InMemoryUserProvider;
use GouveaTech\Testing\Authentication\RecordingIncidentReporter;
use GouveaTech\Testing\Authentication\SyntheticUser;
use GouveaTech\Testing\Authentication\TestAuthentication;
use GouveaTech\Testing\Clock\TestClock;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;
use GouveaTech\Testing\Exception\StateLeakException;
use GouveaTech\Testing\Http\TestClient;
use GouveaTech\Testing\Session\InMemorySessionStorage;
use GouveaTech\Testing\Session\InMemorySessionStore;
use GouveaTech\Testing\Session\SessionTestClock;
use GouveaTech\Testing\Session\TestSessions;
use GouveaTech\Testing\Tests\Support\EchoHandler;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SessionAndAuthenticationTest extends TestCase
{
    private static function user(string $id = 'u-1', string $login = 'ana@example.test'): SyntheticUser
    {
        return new SyntheticUser($id, $login, (string) password_hash('synthetic-pass', PASSWORD_BCRYPT, ['cost' => 4]));
    }

    public function testStoreBuffersChangesUntilClose(): void
    {
        $storage = new InMemorySessionStorage();
        $store = new InMemorySessionStore($storage);
        $store->start(new SessionConfiguration());
        $id = $store->id();
        self::assertSame(64, strlen($id));
        $store->set('a', 1);
        self::assertTrue($store->has('a'));
        self::assertFalse($storage->exists($id), 'Nothing is written before close().');
        self::assertTrue($storage->hasOpenSessions());
        $store->close();
        self::assertSame(['a' => 1], $storage->read($id));
        self::assertFalse($storage->hasOpenSessions());
        $store->close();
    }

    public function testStoreNeverAdoptsUnknownOrMalformedIds(): void
    {
        $storage = new InMemorySessionStorage();
        $store = new InMemorySessionStore($storage);
        $forged = str_repeat('a', 64);
        $store->start(new SessionConfiguration(), $forged);
        self::assertNotSame($forged, $store->id(), 'Session fixation: an unknown ID is never adopted.');
        $store->abort();
        $store->start(new SessionConfiguration(), '../etc/passwd');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $store->id());
        $store->abort();
        self::assertSame(0, $storage->count());
    }

    public function testAbortDiscardsChangesAndNeverRestoresARegeneratedId(): void
    {
        $storage = new InMemorySessionStorage();
        $store = new InMemorySessionStore($storage);
        $store->start(new SessionConfiguration());
        $store->set('v', 'kept');
        $old = $store->id();
        $store->close();

        $store->start(new SessionConfiguration(), $old);
        self::assertSame('kept', $store->get('v'));
        $store->set('v', 'discarded');
        $store->regenerate();
        $new = $store->id();
        self::assertNotSame($old, $new);
        $store->abort();
        self::assertFalse($storage->exists($old), 'The regenerated ID is invalid even after abort.');
        self::assertFalse($storage->exists($new));
        self::assertFalse($storage->hasOpenSessions());
        $store->abort();
    }

    public function testRegenerationRevokesTheOldIdBeforeReleasingItsLock(): void
    {
        $storage = new InMemorySessionStorage();
        $store = new InMemorySessionStore($storage);
        $store->start(new SessionConfiguration());
        $store->set('role', 'synthetic-admin');
        $old = $store->id();
        $store->close();

        $store->start(new SessionConfiguration(), $old);
        $store->regenerate();
        self::assertFalse($storage->exists($old), 'The old ID is revoked before another scope can open it.');

        $attacker = new InMemorySessionStore($storage);
        $attacker->start(new SessionConfiguration(), $old);
        self::assertNotSame($old, $attacker->id());
        self::assertFalse($attacker->has('role'), 'A stale ID cannot reopen the previous identity.');

        $attacker->abort();
        $store->abort();
        self::assertFalse($storage->hasOpenSessions());
    }

    public function testStorageCannotBeClearedWhileAStoreIsActive(): void
    {
        $storage = new InMemorySessionStorage();
        $store = new InMemorySessionStore($storage);
        $store->start(new SessionConfiguration());

        try {
            $storage->clear();
            self::fail('Clearing storage removed the active-session lock.');
        } catch (SessionStorageException) {
            self::assertTrue($storage->hasOpenSessions());
        }

        $store->close();
        self::assertFalse($storage->hasOpenSessions());
    }

    public function testRegenerateAndDestroyOnClose(): void
    {
        $storage = new InMemorySessionStorage();
        $store = new InMemorySessionStore($storage);
        $store->start(new SessionConfiguration());
        $store->set('x', 1);
        $store->close();
        $old = $storage->ids()[0];

        $store->start(new SessionConfiguration(), $old);
        $store->regenerate();
        $store->close();
        self::assertFalse($storage->exists($old));
        self::assertCount(1, $storage->ids());

        $store->start(new SessionConfiguration(), $storage->ids()[0]);
        $store->destroy();
        self::assertFalse($store->isActive());
        self::assertSame(0, $storage->count());
    }

    public function testStoreStateErrors(): void
    {
        $storage = new InMemorySessionStorage();
        $store = new InMemorySessionStore($storage);
        try {
            $store->get('x');
            self::fail('Inactive store accepted a read.');
        } catch (SessionStateException) {
        }
        $store->start(new SessionConfiguration());
        $id = $store->id();
        $store->set('k', 1);
        $store->close();

        $first = new InMemorySessionStore($storage);
        $first->start(new SessionConfiguration(), $id);
        try {
            $first->start(new SessionConfiguration(), $id);
            self::fail('Double start accepted.');
        } catch (SessionStateException) {
        }
        $second = new InMemorySessionStore($storage);
        try {
            $second->start(new SessionConfiguration(), $id);
            self::fail('Two scopes opened the same session at once.');
        } catch (SessionStorageException) {
        }
        $first->remove('k');
        $first->clear();
        $first->close();
        self::assertSame([], $storage->read($id));
        $storage->clear();
        self::assertSame(0, $storage->count());
    }

    public function testTestSessionsCreateSessionsThroughTheOfficialManager(): void
    {
        $sessions = new TestSessions(new SessionConfiguration(name: 'NotesSession', idleTimeoutSeconds: 60, absoluteLifetimeSeconds: 600));
        $id = $sessions->create(['cart' => [1, 2]]);
        self::assertTrue($sessions->exists($id));
        self::assertSame([1, 2], $sessions->read($id)['cart']);
        self::assertArrayHasKey('__gouveatech_session_metadata_v1', $sessions->read($id), 'The official metadata is written.');
        self::assertSame('NotesSession', $sessions->configuration()->name);
        $sessions->assertNoOpenSessions();

        $manager = new SessionManager(new InMemorySessionStore($sessions->storage()), $sessions->configuration(), new SessionTestClock($sessions->clock()));
        $manager->start($id);
        self::assertSame($id, $manager->id());
        self::assertSame([1, 2], $manager->get('cart'));
        $manager->close();

        $sessions->expireByInactivity();
        $manager = new SessionManager(new InMemorySessionStore($sessions->storage()), $sessions->configuration(), new SessionTestClock($sessions->clock()));
        $manager->start($id);
        self::assertNotSame($id, $manager->id(), 'An idle session is replaced.');
        self::assertNull($manager->get('cart'));
        $manager->close();
    }

    public function testLifetimeExpiry(): void
    {
        $sessions = new TestSessions(new SessionConfiguration(idleTimeoutSeconds: 60, absoluteLifetimeSeconds: 120));
        $id = $sessions->create(['k' => 'v']);
        $sessions->expireByLifetime();
        $manager = new SessionManager(new InMemorySessionStore($sessions->storage()), $sessions->configuration(), new SessionTestClock($sessions->clock()));
        $manager->start($id);
        self::assertNull($manager->get('k'));
        $manager->close();
    }

    public function testOpenSessionsAreReportedAsLeaks(): void
    {
        $sessions = new TestSessions();
        $store = new InMemorySessionStore($sessions->storage());
        $store->start($sessions->configuration());
        $this->expectException(StateLeakException::class);
        $sessions->assertNoOpenSessions();
    }

    public function testCookieHelpers(): void
    {
        $sessions = new TestSessions();
        $client = new TestClient(new EchoHandler());
        $id = $sessions->create();
        $with = $sessions->withSession($client, $id);
        self::assertSame($id, $sessions->currentId($with));
        self::assertNull($sessions->currentId($client), 'The original client is unchanged.');
        self::assertSame($id, $with->get('/')->json('cookies.GOUVEATECHSESSID'));

        $unknown = $sessions->currentId($sessions->withUnknownSession($client));
        self::assertNotNull($unknown);
        self::assertFalse($sessions->exists($unknown));
        self::assertNotNull($sessions->currentId($sessions->withMalformedSessionCookie($client)));
    }

    public function testActingAsCreatesARealSessionAndSimulateOnlyAnAttribute(): void
    {
        $user = self::user();
        $auth = new TestAuthentication(new TestSessions());
        $handler = new EchoHandler();
        $client = new TestClient($handler);

        $acting = $auth->actingAs($auth->simulate($client, $user), $user);
        $acting->get('/');
        $request = $handler->received[0];
        self::assertNull($request->getAttribute(AuthenticatedIdentity::REQUEST_ATTRIBUTE), 'actingAs never adds an unvalidated attribute.');
        $sessionId = $auth->sessions()->currentId($acting);
        self::assertNotNull($sessionId);
        $identity = $auth->identityInSession($sessionId);
        self::assertNotNull($identity);
        self::assertSame('u-1', $identity->identifier);
        self::assertTrue($identity->matches($user));

        $auth->simulate($client, $user)->get('/');
        $simulated = $handler->received[1]->getAttribute(AuthenticatedIdentity::REQUEST_ATTRIBUTE);
        self::assertInstanceOf(AuthenticatedIdentity::class, $simulated);
        self::assertSame([], $handler->received[1]->getCookieParams(), 'A simulation carries no session.');

        $auth->actingAsGuest($acting)->get('/');
        self::assertSame([], $handler->received[2]->getCookieParams());
        self::assertNull($handler->received[2]->getAttribute(AuthenticatedIdentity::REQUEST_ATTRIBUTE));
        self::assertNull($auth->identityInSession(str_repeat('0', 64)));
    }

    public function testUserProviderMirrorsTheContract(): void
    {
        $ana = self::user();
        $provider = new InMemoryUserProvider($ana);
        self::assertSame($ana, $provider->retrieveByCredentials('ana@example.test', 'default'));
        self::assertNull($provider->retrieveByCredentials('ana@example.test', 'other'));
        self::assertNull($provider->retrieveByCredentials('ANA@example.test', 'default'));

        $identity = AuthenticatedIdentity::fromUser($ana);
        self::assertSame($ana, $provider->retrieveByIdentity($identity));
        $provider->replace($ana->withVersion('2'));
        self::assertNull($provider->retrieveByIdentity($identity), 'A version change revokes existing identities.');

        $current = $provider->find('default', 'u-1');
        self::assertNotNull($current);
        self::assertFalse($provider->updatePasswordHash($current, 'h', '1'), 'Optimistic version check.');
        self::assertTrue($provider->updatePasswordHash($current, 'new-hash', '2'));
        self::assertSame('2', $provider->find('default', 'u-1')?->version);
        self::assertTrue($provider->replacePassword($current, 'newer-hash', '2'));
        self::assertNotSame('2', $provider->find('default', 'u-1')->version, 'replacePassword() rotates the version.');

        $provider->remove('default', 'u-1');
        self::assertNull($provider->find('default', 'u-1'));
        self::assertFalse($provider->replacePassword($current, 'x', '2'));
    }

    public function testUserProviderRefusesAmbiguousUsers(): void
    {
        $provider = new InMemoryUserProvider(self::user());
        foreach ([self::user(), self::user('u-2')] as $duplicate) {
            try {
                $provider->add($duplicate);
                self::fail('A duplicate user was accepted.');
            } catch (InvalidTestConfigurationException) {
            }
        }
        $provider->add(new SyntheticUser('u-2', 'ana@example.test', 'h', context: 'other'));
        $this->expectException(InvalidTestConfigurationException::class);
        $provider->replace(self::user('u-9', 'x@example.test'));
    }

    public function testSyntheticUserNeverPrintsItsHash(): void
    {
        $user = self::user();
        self::assertStringNotContainsString('$2y$', print_r($user, true));
        self::assertStringNotContainsString('$2y$', var_export($user->disabled()->authenticationEnabled(), true));
        self::assertFalse($user->disabled()->authenticationEnabled());
        self::assertSame('h2', $user->withPasswordHash('h2', '5')->authenticationPasswordHash());
        self::assertSame('5', $user->withPasswordHash('h2', '5')->authenticationVersion());
        self::assertSame(['user', 'u-1', 'default'], [$user->authenticationSubject(), $user->authenticationIdentifier(), $user->authenticationContext()]);
    }

    public function testRateLimiterAndIncidentReporter(): void
    {
        $limiter = new InMemoryAuthenticationRateLimiter(2);
        self::assertTrue($limiter->acquire('b'));
        self::assertTrue($limiter->acquire('b'));
        self::assertFalse($limiter->acquire('b'));
        self::assertSame(1, $limiter->bucketCount());
        $limiter->reset('b');
        self::assertTrue($limiter->acquire('b'));

        $reporter = new RecordingIncidentReporter();
        $reporter->report('login', new RuntimeException('synthetic failure'));
        self::assertCount(1, $reporter->incidents());

        $this->expectException(InvalidTestConfigurationException::class);
        new InMemoryAuthenticationRateLimiter(0);
    }

    public function testSessionClockAdapterFollowsTheTestClock(): void
    {
        $clock = new TestClock();
        $adapter = new SessionTestClock($clock);
        $before = $adapter->now();
        $clock->advance(30);
        self::assertSame(30, $adapter->now() - $before);
    }
}
