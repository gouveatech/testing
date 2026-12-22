# Architecture

GouveaTech Testing is a library of components that a PHPUnit test composes. It contains no runner, no global state and no service locator. Every object belongs to the test that created it.

## Design principles

1. **Reuse the official contracts.** Sessions are created by the official `SessionManager`, identities by `AuthenticatedIdentity`, decisions by the real `AuthorizationManager`, tenant contexts by `TenantScope`, transactions by DataLayer or Persistence. The toolkit supplies in-memory adapters for the provider interfaces, and assertions over the real results.
2. **Refuse rather than guess.** Ambiguous database targets, unknown overrides, an `APP_ENV` other than `test`, open foreign transactions and redirects to foreign hosts all throw.
3. **Explicit over automatic.** Reset strategies list their tables; remote hosts and destructive operations need their own opt-in; identity simulation has a name that says so.
4. **Per-test lifetime.** Applications, clocks, cookie jars, session storage and tenant scopes are created per test and cleaned up in every exit path.
5. **Optional integrations are optional.** Only PHPUnit and the PSR HTTP interfaces are required. Classes that need an optional package reference it only in the signatures of the methods that use it, so they load without it. A minimal installation runs in CI.

## Components

~~~
src/
  Http/            TestClient, TestResponse, Cookie, CookieJar, SyntheticUpload, RedirectHop
  Application/     TestApplicationBuilder, TestApplication, ServiceDefinitionProvider (internal)
  Database/        DatabaseTarget, DatabaseGuard, TestDatabase, DatabaseAssertions,
                   PersistenceTestConnections, Reset/{DeleteRows, TruncateTables, DropTables}
  Session/         InMemorySessionStorage, InMemorySessionStore, TestSessions, SessionTestClock
  Authentication/  SyntheticUser, InMemoryUserProvider, InMemoryAuthenticationRateLimiter,
                   RecordingIncidentReporter, TestAuthentication
  Authorization/   InMemoryAuthorizationData, AuthorizationAssertions, RecordingAuditHook
  Multitenant/     SyntheticTenants, TenantTestScope, TenantIsolationAssertions
  Validation/      ValidationAssertions
  Events/          RecordingEventDispatcher
  Lifecycle/       CleanupStack
  Clock/           TestClock
  Support/         JsonPath, SensitiveData
  PHPUnit/         TestCase (optional base class)
  Exception/       TestingException and its implementations
~~~

## HTTP flow

`TestClient::request()` builds a `ServerRequestInterface` with the PSR-17 factories: the URI is resolved against the base URI, then query, headers, cookies from the jar plus explicit ones, form, JSON, raw body or multipart, uploaded files, attributes and server parameters are added. The request goes to `RequestHandlerInterface::handle()`, and the response's `Set-Cookie` headers feed the jar.

When redirects are enabled, the client checks each `Location` against the current/base origin and allowed hosts before building the next request, applies the method rules of RFC 9110 and records each hop (`RedirectHop`). After an origin change it continues stripping authorization/proxy credentials, raw cookies and stale `Host` values on later hops, and restores only destination-scoped cookies from the jar. The result is a `TestResponse`, which keeps the final PSR-7 response, the last request and the hops. Bodies are read once and cached.

Multipart requests leave the body empty and fill `parsedBody` and `uploadedFiles`, exactly as a PHP SAPI would. JSON requests leave `parsedBody` null, because body parsing is the application's middleware's job.

## Application lifecycle

`TestApplicationBuilder::boot()` creates a Core `Application` from scratch. Test-provided entries come from an internal provider registered before the application providers, so providers that register only absent defaults keep them. Overrides come from another internal provider that depends on every registered provider, including module providers. It runs last and uses `Container::replace()`, which fails for unknown entries.

`TestApplication::run()` executes in a Core `TEST` scope. `client()` builds a `TestClient` for the HTTP kernel, using the container's PSR-17 factories. `shutdown()` is idempotent and checks for leaked scopes first.

## Database flow

~~~
ConnectionConfig ──DatabaseTarget::fromConfig──▶ identity (no connection yet)
        │                                             │
        │                          DatabaseGuard::authorize (rules 1–8)
        ▼                                             │
Connection::connect ◀─────────────────────────────────┘
        │
DatabaseGuard::verifyConnection (confirm live driver and database identity)
        │
TestDatabase ── each operation ── verify live database identity
        │
reset strategy ── read-only ResetPlan ── verify before each statement ── execute
~~~

`withinRollback()` runs the test callback inside `TransactionManager::transaction()` when Persistence is installed. It uses the registry's manager, or one created for the handle, so nested transactions become savepoints. Without Persistence it uses `Connection::transaction()`. The callback's normal return is turned into a private `RollbackSignal` exception, so the manager rolls back. After the callback the handle checks that its transaction is still open; if not, it throws `ImplicitCommitException`.

Persistence registers `ConnectionRegistry` as a scoped service. In-process HTTP requests would therefore each get their own connection, which cannot see the test transaction. `PersistenceTestConnections::sharedRegistry()` builds one registry for the test to install with `override()`, so all scopes share one connection and one transaction manager.

## Authentication levels

`TestAuthentication::actingAs()` writes `AuthenticatedIdentity::toSessionValue()` under the official session key through a real `SessionManager`, then gives the client the session cookie. On the next request the real `SessionMiddleware` opens that session and the real `AuthenticationMiddleware` re-validates the identity against the user provider. A version change, removal or disablement of the user therefore revokes it, as in production.

`simulate()` only sets the request attribute. The middleware never reads it, because it trusts only the session.

## Cleanup model

`CleanupStack` is LIFO. `run()` executes every callback, collects the failures and throws one `CleanupFailedException`, chaining the test's own failure when given. It ignores re-entrant calls and also runs callbacks deferred during cleanup. The base `TestCase` runs the stack in a final `#[After]` method and then the registered leak checks, so each test starts from a clean state whatever happened in the previous one.

## Decisions and real limitations

- **MySQL DDL cannot be rolled back.** The toolkit detects and reports it; resets are explicit.
- **DatabaseGuard cannot prove server ownership for an already-open connection.** DataLayer does not expose a trusted endpoint from `Connection`; the guard verifies driver and current database name. Consumers must supply dedicated disposable infrastructure and credentials.
- **One shared connection for HTTP database tests.** This is required by Persistence's scoped registry. It is a test-only topology, documented and opt-in.
- **Services captured by providers are not overridable.** `override()` replaces container entries. An object a provider captured in a closure at registration time keeps its reference.
- **SQLite files on Windows** cannot be deleted while any PDO handle is open, including one held by an exception trace. Removal throws instead of leaving the file behind silently.
- **Leak checks cover the toolkit's objects.** Statics and globals of the application under test are outside its reach.
- **The guard checks names and identities, not ownership.** A disposable database must be disposable by construction (a CI service container, a dedicated local database).
