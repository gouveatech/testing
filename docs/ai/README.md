# GouveaTech Testing: guide for AI coding assistants

Read this before writing tests with `gouveatech/testing`. It lists the patterns to use and the mistakes to avoid.

## Rules

1. **Never point a test at a database that is not disposable.** Do not add production or shared databases to `GT_TESTING_DATABASES`. Do not weaken the guard, and never construct a `DatabaseGuard` with a broader allowlist to make a refusal go away. Fix the configuration instead: a dedicated `*_test` database, an exact allowlist entry, `GT_TESTING_DESTRUCTIVE=1`.
2. **Use synthetic data only**, such as `example.test` e-mails and tenants from `SyntheticTenants`.
3. **Do not present `simulate()` as authentication.** Use `actingAs()` for session-backed tests, and keep one real end-to-end login test per application.
4. **Do not assume rollback undid DDL on MySQL.** Expect `ImplicitCommitException` and reset explicitly.
5. **Do not open a transaction before `withinRollback()`.** It refuses foreign transactions by design.
6. **Do not add a test runner** or replace PHPUnit's; the toolkit is a set of components.

## Patterns

### HTTP request through the real application

~~~php
$app = $this->bootApplication(TestApplicationBuilder::create()->withProvider(...));
$client = $app->client();
$client->postJson('/notes', ['title' => 'Synthetic'])->assertCreated()->assertJsonPath('data.title', 'Synthetic');
~~~

### Session-backed user (real middleware)

~~~php
$sessions = $this->testSessions();
$auth = new TestAuthentication($sessions);
$client = $auth->actingAs($app->client(), $user);   // $user: SyntheticUser known to the app's user provider
$client->get('/me')->assertOk();
$auth->actingAsGuest($client)->get('/me')->assertUnauthorized();
$sessions->expireByInactivity();                    // next request sees an expired session
~~~

The application must use `$sessions->provider()` as its session provider, so both share the same storage and clock.

### Database test with rollback through HTTP (Persistence)

~~~php
$registry = PersistenceTestConnections::sharedRegistry(['default' => $config]);
$app = $this->bootApplication($builder->override(ConnectionRegistry::class, $registry));
$db = TestDatabase::fromRegistry($registry, $config, DatabaseGuard::fromProcessEnvironment());
$db->withinRollback(function () use ($app, $db): void {
    $app->client()->postJson('/notes', [...])->assertCreated();
    $db->assertHas('notes', ['title' => 'Synthetic']);
});
$db->assertMissing('notes', ['title' => 'Synthetic']);
~~~

### Authorization decision

~~~php
$request = AuthorizationAssertions::request($user, 'notes.write', $tenants->reference('acme'));
AuthorizationAssertions::assertGranted($manager, $request);
AuthorizationAssertions::assertDenied($manager, AuthorizationAssertions::request($user, 'notes.write', $tenants->reference('globex')), 'tenant_membership_denied');
~~~

### Tenant isolation with Fibers

~~~php
$scope = $this->tenantScope();                       // leak-checked after the test
$scope->run($tenants->context('acme'), fn () => ...);
$fiber = $scope->startFiber(fn () => $scope->run($tenants->context('globex'), fn () => Fiber::suspend()));
$scope->drainFibers();                                // or the test fails with a leak
~~~

### Secrets must not appear in responses

~~~php
$response->assertDoesNotExpose([$syntheticPassword, $apiKey])->assertNoSensitiveData();
~~~

## Exceptions and what they mean

| Exception | Meaning | Correct reaction |
|---|---|---|
| `UnsafeDatabaseOperationException` | The guard refused the target. | Fix the environment or the DSN; never widen the guard. |
| `TransactionOwnershipException` | A transaction was already open. | Do not open transactions around `withinRollback()` or `reset()`. |
| `ImplicitCommitException` | The test transaction ended early (MySQL DDL). | Reset explicitly; move DDL out of the rollback. |
| `ExternalRedirectException` | A redirect pointed at a host that was not allowed. | Assert the redirect instead of following it, or allow that host explicitly. |
| `StateLeakException` | A scope, tenant context, Fiber or session outlived the test. | Close it in the test. |
| `CleanupFailedException` | One or more cleanups or leak checks failed. | Read `failures()`; the previous exception is the test's own failure. |
| `InvalidTestConfigurationException` | The toolkit was used incorrectly (unknown override, invalid path, missing package...). | Fix the test. |
