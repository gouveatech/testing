<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Examples\SyntheticApp\Tests;

use GouveaTech\Authentication\Credential\SecurityPasswordCredentialVerifier;
use GouveaTech\Authentication\Identity\AuthenticatedIdentity;
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Events\EventDispatcher;
use GouveaTech\Events\ListenerRegistry;
use GouveaTech\Persistence\Connection\ConnectionRegistry;
use GouveaTech\Security\Password\PasswordHasher;
use GouveaTech\Security\Token\TokenGenerator;
use GouveaTech\Testing\Application\TestApplication;
use GouveaTech\Testing\Application\TestApplicationBuilder;
use GouveaTech\Testing\Authentication\InMemoryAuthenticationRateLimiter;
use GouveaTech\Testing\Authentication\InMemoryUserProvider;
use GouveaTech\Testing\Authentication\RecordingIncidentReporter;
use GouveaTech\Testing\Authentication\SyntheticUser;
use GouveaTech\Testing\Authentication\TestAuthentication;
use GouveaTech\Testing\Authorization\AuthorizationAssertions;
use GouveaTech\Testing\Authorization\InMemoryAuthorizationData;
use GouveaTech\Testing\Database\DatabaseGuard;
use GouveaTech\Testing\Database\PersistenceTestConnections;
use GouveaTech\Testing\Database\Reset\DropTables;
use GouveaTech\Testing\Database\TestDatabase;
use GouveaTech\Testing\Events\RecordingEventDispatcher;
use GouveaTech\Testing\Examples\SyntheticApp\NoteCreated;
use GouveaTech\Testing\Examples\SyntheticApp\NotesApplication;
use GouveaTech\Testing\Examples\SyntheticApp\NotesConfiguration;
use GouveaTech\Testing\Examples\SyntheticApp\NotesController;
use GouveaTech\Testing\Examples\SyntheticApp\NotesSchema;
use GouveaTech\Testing\Http\TestClient;
use GouveaTech\Testing\Multitenant\SyntheticTenants;
use GouveaTech\Testing\Multitenant\TenantIsolationAssertions;
use GouveaTech\Testing\PHPUnit\TestCase;
use GouveaTech\Testing\Session\TestSessions;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Homologation of the toolkit against a synthetic application built only from published GouveaTech packages:
 * HTTP kernel, sessions, authentication, authorization (strict multitenant), validation, persistence and events.
 * The same scenarios run on SQLite, MySQL 8.4 and PostgreSQL 17. All people, tenants and secrets are fictitious.
 */
abstract class NotesHomologationTestCase extends TestCase
{
    protected const PASSWORD = 'synthetic-Passw0rd-2026!';

    private ?TestDatabase $database = null;

    private ?TestApplication $app = null;

    private ?TestClient $http = null;

    private ?TestSessions $sessions = null;

    private ?RecordingEventDispatcher $events = null;

    private ?SyntheticTenants $tenants = null;

    private ?InMemoryUserProvider $users = null;

    abstract protected function databaseConfig(): ConnectionConfig;

    abstract protected function guard(): DatabaseGuard;

    /** Remove driver-specific leftovers after the application released its connections. */
    protected function releaseDatabase(ConnectionConfig $config): void
    {
    }

    protected function setUp(): void
    {
        $config = $this->databaseConfig();
        $guard = $this->guard();
        $registry = PersistenceTestConnections::sharedRegistry(['default' => $config]);
        // Registered first, so it runs last, also when setUp() fails half-way. Closing the registry drops its
        // connection even if an exception trace still references the registry, so the database can be released.
        $this->cleanup()->defer(function () use ($config, $registry): void {
            $registry->close();
            $this->database = null;
            $this->app = null;
            $this->http = null;
            gc_collect_cycles();
            $this->releaseDatabase($config);
        }, 'release database');

        $this->database = TestDatabase::fromRegistry($registry, $config, $guard);
        $this->database->reset(new DropTables(NotesSchema::TABLES));
        NotesSchema::create($this->database->connection());

        $this->tenants = new SyntheticTenants(['acme', 'globex', 'initech'], inactive: ['initech']);
        $this->sessions = $this->testSessions();
        $hash = (new SecurityPasswordCredentialVerifier(new PasswordHasher(), new TokenGenerator()))->hash(self::PASSWORD);
        $this->users = new InMemoryUserProvider(
            new SyntheticUser('u-ana', 'ana@example.test', $hash),
            new SyntheticUser('u-bruno', 'bruno@example.test', $hash),
            new SyntheticUser('u-carla', 'carla@example.test', $hash),
            (new SyntheticUser('u-davi', 'davi@example.test', $hash))->disabled(),
        );

        $acme = $this->tenants->reference('acme');
        $globex = $this->tenants->reference('globex');
        $initech = $this->tenants->reference('initech');
        $p = static fn (string $id): \GouveaTech\Authorization\Identity\AuthorizationPrincipal => AuthorizationAssertions::principal(new AuthenticatedIdentity('user', $id, 'default', '1'));
        $authorization = (new InMemoryAuthorizationData())
            ->grantToRole('editor', 'notes.read', $acme)->grantToRole('editor', 'notes.write', $acme)
            ->grantToRole('viewer', 'notes.read', $acme)
            ->grantToRole('editor', 'notes.read', $globex)->grantToRole('editor', 'notes.write', $globex)
            ->grantToRole('editor', 'notes.read', $initech)->grantToRole('editor', 'notes.write', $initech)
            ->addMembership($p('u-ana'), $acme)->assignRole($p('u-ana'), 'editor', $acme)
            ->addMembership($p('u-ana'), $initech)->assignRole($p('u-ana'), 'editor', $initech)
            ->addMembership($p('u-bruno'), $acme)->assignRole($p('u-bruno'), 'viewer', $acme)
            ->addMembership($p('u-carla'), $globex)->assignRole($p('u-carla'), 'editor', $globex);

        $configuration = new NotesConfiguration(
            ['default' => $config],
            $this->sessions->provider(),
            $this->sessions->configuration(),
            $this->users,
            new InMemoryAuthenticationRateLimiter(),
            new RecordingIncidentReporter(),
            $authorization,
            $this->tenants->registry(),
            str_repeat('synthetic-rate-limit-key-', 2),
        );
        $this->events = new RecordingEventDispatcher(new EventDispatcher(new ListenerRegistry()));

        $builder = TestApplicationBuilder::create();
        foreach (NotesApplication::providers($configuration) as $provider) {
            $builder = $builder->withProvider($provider);
        }
        $this->app = $this->bootApplication($builder
            ->override(ConnectionRegistry::class, $registry)
            ->override(EventDispatcherInterface::class, $this->events));
        $this->http = $this->app->client(clock: $this->clock());
    }

    public function testAGuestIsChallengedAndNeverReachesTheNotes(): void
    {
        $this->http()->getJson('/t/' . $this->tenantId('acme') . '/notes')
            ->assertUnauthorized()
            ->assertHeaderContains('WWW-Authenticate', 'Session')
            ->assertHeader('Cache-Control', 'no-store');
        $this->http()->get('/me')->assertUnauthorized();
    }

    public function testEndToEndLoginKeepsTheSessionAndLogoutEndsIt(): void
    {
        $client = $this->http();
        $client->postJson('/session', ['login' => 'ana@example.test', 'password' => self::PASSWORD])
            ->assertNoContent()
            ->assertCookie($this->sessions()->configuration()->name)
            ->assertCookieAttributes($this->sessions()->configuration()->name, secure: true, httpOnly: true, sameSite: 'Lax');

        $sessionId = $this->sessions()->currentId($client);
        self::assertNotNull($sessionId);
        self::assertSame('u-ana', (new TestAuthentication($this->sessions()))->identityInSession($sessionId)?->identifier);

        $client->getJson('/me')->assertOk()->assertJsonPath('data.identifier', 'u-ana');
        $client->deleteJson('/session')->assertNoContent()->assertCookieExpired($this->sessions()->configuration()->name);
        self::assertFalse($this->sessions()->exists($sessionId), 'Logout must destroy the stored session.');
        $client->getJson('/me')->assertUnauthorized();
    }

    public function testWrongPasswordAndDisabledUserAreRejectedWithoutLeakingCredentials(): void
    {
        $client = $this->http();
        $client->postJson('/session', ['login' => 'ana@example.test', 'password' => 'not-the-password'])
            ->assertValidationErrors(['login' => 'do not match'])
            ->assertValidationErrorRule('login', 'credentials')
            ->assertDoesNotExpose(['not-the-password', self::PASSWORD])
            ->assertNoSensitiveData();
        $client->postJson('/session', ['login' => 'davi@example.test', 'password' => self::PASSWORD])->assertUnprocessable();
        $client->postJson('/session', [])->assertValidationErrors(['login', 'password']);
        $client->getJson('/me')->assertUnauthorized();
    }

    public function testSessionBackedIdentityRunsTheRealMiddlewareChain(): void
    {
        $auth = new TestAuthentication($this->sessions());
        $client = $auth->actingAs($this->http(), $this->user('u-ana'));
        $client->getJson('/me')->assertOk()->assertJsonPath('data.identifier', 'u-ana');
        $auth->actingAsGuest($client)->getJson('/me')->assertUnauthorized();

        // A credential change elsewhere advances the version: the real middleware revokes the session.
        $this->users()->replace($this->user('u-ana')->withVersion('2'));
        $client->getJson('/me')->assertUnauthorized();
    }

    public function testASimulatedIdentityIsNeverAcceptedByTheAuthenticationMiddleware(): void
    {
        $auth = new TestAuthentication($this->sessions());
        $simulated = $auth->simulate($this->http(), $this->user('u-ana'));
        $simulated->getJson('/me')->assertUnauthorized();

        // At handler level (no middleware) the simulation is what the controller sees.
        $app = $this->app();
        $handler = new class ($app) implements RequestHandlerInterface {
            public function __construct(private readonly TestApplication $app)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->app->run(function () use ($request): ResponseInterface {
                    $controller = $this->app->container()->get(NotesController::class);
                    \PHPUnit\Framework\Assert::assertInstanceOf(NotesController::class, $controller);

                    return $controller->me($request, []);
                });
            }
        };
        $auth->simulate($this->app()->client($handler, clock: $this->clock()), $this->user('u-ana'))
            ->getJson('/me')->assertOk()->assertJsonPath('data.identifier', 'u-ana');
    }

    public function testExpiredUnknownAndMalformedSessionsAreUnauthenticated(): void
    {
        $sessions = $this->sessions();
        $auth = new TestAuthentication($sessions);
        $client = $auth->actingAs($this->http(), $this->user('u-ana'));
        $client->getJson('/me')->assertOk();
        $sessions->expireByInactivity();
        $client->getJson('/me')->assertUnauthorized();

        $sessions->withUnknownSession($this->http())->getJson('/me')->assertUnauthorized();
        $sessions->withMalformedSessionCookie($this->http())->getJson('/me')->assertUnauthorized();
    }

    public function testValidationErrorsAreReportedPerField(): void
    {
        $client = (new TestAuthentication($this->sessions()))->actingAs($this->http(), $this->user('u-ana'));
        $url = '/t/' . $this->tenantId('acme') . '/notes';
        $client->postJson($url, ['title' => str_repeat('x', 121)])
            ->assertValidationErrors(['title', 'body'])
            ->assertValidationErrorRule('title', 'max')
            ->assertValidationErrorRule('body', 'required');
        $this->database()->assertEmpty('notes');
        $client->postJson($url, ['title' => 'Synthetic note', 'body' => 'Fictitious content.'])
            ->assertCreated()
            ->assertNoValidationErrors()
            ->assertJsonPath('data.title', 'Synthetic note');
    }

    public function testPermissionsMembershipAndInactiveTenantsAreEnforced(): void
    {
        $auth = new TestAuthentication($this->sessions());
        $acme = '/t/' . $this->tenantId('acme') . '/notes';
        $globex = '/t/' . $this->tenantId('globex') . '/notes';

        $viewer = $auth->actingAs($this->http(), $this->user('u-bruno'));
        $viewer->getJson($acme)->assertOk()->assertJsonCount(0, 'data');
        $viewer->postJson($acme, ['title' => 'x', 'body' => 'y'])->assertForbidden();

        $editor = $auth->actingAs($this->http(), $this->user('u-ana'));
        $editor->getJson($globex)->assertForbidden();
        $editor->getJson('/t/' . $this->tenantId('initech') . '/notes')->assertNotFound();
        $editor->getJson('/t/999999/notes')->assertForbidden();
        $this->database()->assertEmpty('notes');
    }

    public function testTenantsCannotReadEachOthersNotes(): void
    {
        $auth = new TestAuthentication($this->sessions());
        $ana = $auth->actingAs($this->http(), $this->user('u-ana'));
        $carla = $auth->actingAs($this->http(), $this->user('u-carla'));
        $acme = $this->tenantId('acme');
        $globex = $this->tenantId('globex');

        $ana->postJson("/t/{$acme}/notes", ['title' => 'Acme plan', 'body' => 'Synthetic.'])->assertCreated();
        $secret = $carla->postJson("/t/{$globex}/notes", ['title' => 'Globex plan', 'body' => 'Synthetic.'])->assertCreated();
        $globexNote = $secret->json('data.id');
        self::assertIsInt($globexNote);

        $ana->getJson("/t/{$acme}/notes/{$globexNote}")->assertNotFound()->assertDontSee('Globex plan');
        $carla->getJson("/t/{$globex}/notes/{$globexNote}")->assertOk()->assertJsonPath('data.title', 'Globex plan');
        $rows = $ana->getJson("/t/{$acme}/notes")->assertOk()->assertJsonCount(1, 'data')->json('data');
        self::assertIsArray($rows);
        /** @var list<array<string, mixed>> $rows */
        TenantIsolationAssertions::assertRowsBelongTo($rows, $this->tenants()->id('acme'));
        $this->database()->assertCount('notes', 1, ['tenant_id' => (int) $acme]);
        $this->database()->assertCount('notes', 1, ['tenant_id' => (int) $globex]);
    }

    public function testRollbackDiscardsRequestWritesAndTheirAfterCommitEvents(): void
    {
        $client = (new TestAuthentication($this->sessions()))->actingAs($this->http(), $this->user('u-ana'));
        $url = '/t/' . $this->tenantId('acme') . '/notes';

        $created = $this->database()->withinRollback(function () use ($client, $url): int {
            $client->postJson($url, ['title' => 'Rolled back', 'body' => 'Synthetic.'])->assertCreated();
            $client->postJson($url, ['title' => 'Also rolled back', 'body' => 'Synthetic.'])->assertCreated();
            $this->database()->assertCount('notes', 2);

            return 2;
        });

        self::assertSame(2, $created);
        $this->database()->assertEmpty('notes');
        // The application's transactions were savepoints of the test transaction, which never committed.
        $this->events()->assertNotDispatched(NoteCreated::class);
    }

    public function testACommittedWriteDispatchesItsEventAndPersistsUntilTheNextReset(): void
    {
        $client = (new TestAuthentication($this->sessions()))->actingAs($this->http(), $this->user('u-carla'));
        $client->postJson('/t/' . $this->tenantId('globex') . '/notes', ['title' => 'Committed', 'body' => 'Synthetic.'])->assertCreated();

        $this->database()->assertHas('notes', ['title' => 'Committed', 'author_id' => 'u-carla']);
        $this->events()->assertDispatched(NoteCreated::class, static fn (NoteCreated $event): bool => $event->tenantId === '1002', 1);
    }

    public function testFailuresDoNotExposeInternals(): void
    {
        $this->http()->get('/boom')
            ->assertServerError()
            ->assertNoSensitiveData()
            ->assertDoesNotExpose(['synthetic-secret', 'db.internal']);
    }

    public function testMethodsHeadAndOptionsFollowTheRouter(): void
    {
        $acme = '/t/' . $this->tenantId('acme') . '/notes';
        $options = $this->http()->options($acme)->assertNoContent();
        self::assertStringContainsString('POST', $options->header('Allow'));
        $this->http()->put('/session', ['x' => '1'])->assertMethodNotAllowed()->assertHeaderContains('Allow', 'POST');
        $this->http()->head('/me')->assertUnauthorized()->assertBodySame('');
        $this->http()->patch('/me')->assertMethodNotAllowed();
    }

    private function tenantId(string $name): string
    {
        return $this->tenants()->id($name)->value();
    }

    private function user(string $id): SyntheticUser
    {
        $user = $this->users()->find('default', $id);
        self::assertNotNull($user);

        return $user;
    }

    private function http(): TestClient
    {
        self::assertNotNull($this->http);

        return $this->http;
    }

    private function app(): TestApplication
    {
        self::assertNotNull($this->app);

        return $this->app;
    }

    private function database(): TestDatabase
    {
        self::assertNotNull($this->database);

        return $this->database;
    }

    private function sessions(): TestSessions
    {
        self::assertNotNull($this->sessions);

        return $this->sessions;
    }

    private function events(): RecordingEventDispatcher
    {
        self::assertNotNull($this->events);

        return $this->events;
    }

    private function tenants(): SyntheticTenants
    {
        self::assertNotNull($this->tenants);

        return $this->tenants;
    }

    private function users(): InMemoryUserProvider
    {
        self::assertNotNull($this->users);

        return $this->users;
    }
}
