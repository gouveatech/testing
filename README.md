# GouveaTech Testing

The official testing toolkit of the GouveaTech PHP Framework. It tests HTTP applications in process over PSR-7/PSR-15, runs database tests inside rollback transactions on disposable databases that a guard must authorize, and covers authentication, authorization and multitenant isolation through the framework's own contracts. It works with PHPUnit and adds no test runner.

Status: **v0.2.0 source-available release**. The previous `v0.1.0` release remains under its original MIT terms.

## Requirements

- PHP 8.1 through 8.5 and Composer 2.
- PHPUnit 10.5.62+, 11.5.50+ or 12.5.22+ (earlier releases of those lines have published security advisories).
- Source-available license: MIT + Commons Clause 1.0 + GouveaTech Commercial Integration and Attribution Addendum 1.0.

Required Composer dependencies are only `phpunit/phpunit`, `psr/http-message`, `psr/http-factory` and `psr/http-server-handler`. Each integration below needs the package it integrates with, and nothing else is installed for you:

| Toolkit part | Needs |
|---|---|
| `TestClient` without explicit factories | `nyholm/psr7` (or pass your own PSR-17 factories) |
| `TestApplicationBuilder`, `TestApplication` | `gouveatech/core` (and `gouveatech/http` for `httpKernel()`) |
| `TestDatabase`, `DatabaseAssertions`, reset strategies | `gouveatech/datalayer` 0.2 |
| `fromRegistry()`, `create()`, `seed()`, `PersistenceTestConnections` | `gouveatech/persistence` 0.2 |
| `TestSessions`, `InMemorySessionStore` | `gouveatech/session` |
| `TestAuthentication`, `SyntheticUser`, `InMemoryUserProvider` | `gouveatech/authentication` |
| `InMemoryAuthorizationData`, `AuthorizationAssertions` | `gouveatech/authorization` |
| `SyntheticTenants`, `TenantTestScope`, `TenantIsolationAssertions` | `gouveatech/multitenant` |
| `ValidationAssertions` | `gouveatech/validator` |
| `RecordingEventDispatcher` | `psr/event-dispatcher` |

`TestClock`, `CleanupStack`, `TestResponse`, `JsonPath`, `SensitiveData`, `DatabaseTarget`, `DatabaseGuard` and the optional `GouveaTech\Testing\PHPUnit\TestCase` base class work with the required dependencies alone; CI proves this with a minimal installation.

## Installation

Install the stable release as a development dependency:

~~~sh
composer require --dev gouveatech/testing:^0.2.0
~~~

To run this repository's own checks from a source checkout:

~~~sh
composer install
composer check
~~~

## Three kinds of test

| Kind | What runs | Toolkit parts |
|---|---|---|
| **Unit** | One class, no I/O. | `TestClock`, `CleanupStack`, `AuthorizationAssertions::assertVote()`, `ValidationAssertions`, `RecordingEventDispatcher` |
| **Integration** | Real framework components wired together: the container, a real database, the real Session or Authorization manager. | `TestApplicationBuilder`, `TestDatabase`, `TestSessions`, `InMemoryAuthorizationData` |
| **End to end (in process)** | A full HTTP request through the application's real middleware stack, including the login route. | `TestClient` with `TestApplication::client()` |

End to end here means "the whole application stack in one PHP process". Nothing listens on a socket and nothing leaves the process: no browser, web server or network is involved.

## HTTP tests

`TestClient` sends PSR-7 requests to any PSR-15 handler. It is immutable: every `with*()` call returns a new client.

~~~php
use GouveaTech\Testing\Http\SyntheticUpload;
use GouveaTech\Testing\Http\TestClient;

$client = (new TestClient($handler))           // https://localhost by default
    ->withHeader('Accept-Language', 'pt-BR')
    ->withCookie('theme', 'dark');

$client->get('/notes', query: ['page' => 2])->assertOk()->assertJsonPath('meta.page', 2);
$client->postJson('/notes', ['title' => 'Synthetic'])->assertCreated()->assertJsonCount(1, 'data');
$client->post('/upload', ['label' => 'x'], files: ['file' => SyntheticUpload::fakeImage('a.png')])->assertOk();
$client->head('/notes')->assertOk();
$client->options('/notes')->assertHeaderContains('Allow', 'GET');
~~~

Methods: `get`, `head`, `options`, `post`, `put`, `patch`, `delete`, the JSON variants `getJson`, `postJson`, `putJson`, `patchJson` and `deleteJson`, and `request($method, $uri, $options)` with the options `query`, `headers`, `cookies`, `form`, `json`, `body` and `server` (`form`, `json` and `body` are mutually exclusive). Uploads are synthetic `UploadedFileInterface` objects (`SyntheticUpload::fromString()`, `fakeImage()`, `failed()`).

**Cookies and sessions.** Each client has a cookie jar that follows RFC 6265 domain, path, `Secure` and expiry rules, so a session cookie set by one response is sent with the next request.

**Redirects** are not followed unless you ask. `followingRedirects($max, $allowedHosts)` follows up to `$max` hops (1 to 20), only to the current or base origin or to hosts you list in `$allowedHosts`, switching to `GET` after 301/302/303 and keeping the method on 307/308. Every hop is still handled in process by the same handler. After a redirect crosses origins, `Authorization`, proxy credentials, raw request cookies and stale `Host` values stay stripped for the rest of that redirect chain; the cookie jar sends only cookies scoped for each destination. A redirect to any other host throws `ExternalRedirectException` before anything is requested: the toolkit never sends a request outside the handler.

**Assertions** (`TestResponse`), all chainable:

- status: `assertStatus`, `assertOk`, `assertCreated`, `assertNoContent`, `assertBadRequest`, `assertUnauthorized`, `assertForbidden`, `assertNotFound`, `assertMethodNotAllowed`, `assertUnprocessable`, `assertSuccessful`, `assertClientError`, `assertServerError`;
- headers: `assertHeader`, `assertHeaderContains`, `assertHeaderMissing`;
- cookies: `assertCookie`, `assertCookieMissing`, `assertCookieExpired`, `assertCookieAttributes` (`Secure`, `HttpOnly`, `SameSite`, path);
- text: `assertSee`, `assertDontSee`, `assertSeeText`, `assertDontSeeText`, `assertBodySame`;
- JSON: `assertJson` (subset), `assertExactJson`, `assertJsonPath`, `assertJsonMissingPath`, `assertJsonCount`. Paths use dots, with `\.` for a literal dot;
- redirects: `assertRedirect`, `assertRedirectContains`;
- validation: `assertValidationErrors` (field list or `field => message fragment`), `assertValidationErrorRule`, `assertNoValidationErrors`. Both shapes of the GouveaTech Validator output are understood;
- leaks: `assertDoesNotExpose($secrets)` searches the body and headers for each secret, including its JSON-escaped, URL-encoded, HTML-escaped and base64 forms; `assertNoSensitiveData()` looks for password hashes, private keys, stack traces, PHP errors, SQL error states, credential-bearing DSNs and bearer tokens.

Failure messages show a short, redacted excerpt of the body and never print the secret they found.

Database assertion messages redact values for secret-like column names and JSON-escape string criteria, including terminal controls and invalid UTF-8, before displaying them.

## Application tests

~~~php
use GouveaTech\Testing\Application\TestApplicationBuilder;

$app = TestApplicationBuilder::create(['APP_KEY' => 'synthetic'], ['app' => ['name' => 'notes']])
    ->withProvider(new NotesServiceProvider())
    ->override(MailerInterface::class, new RecordingMailer())   // replaces a provider's entry
    ->provide(ClockInterface::class, $frozenClock)              // registers a new entry before the providers
    ->boot();

$app->run(fn () => $app->container()->get(NotesService::class)->archiveOld());  // one Core TEST scope
$response = $app->client()->get('/health');
$app->shutdown();
~~~

- Every `boot()` builds a new `Application`, container and configuration, so nothing a test resolves is visible to the next one. The builder itself is immutable.
- The environment is exactly what you pass. It is never read from the process, and `APP_ENV` defaults to `test`. Booting with another `APP_ENV` requires `allowingNonTestEnvironment()`.
- `override()` fails the boot when no provider registered the entry, which catches typos. `provide()` fails when the entry already exists. Services a provider captured directly instead of resolving them from the container are not affected; this is a real limit of the container.
- `run()` opens a Core execution scope of type `TEST`; scoped services are disposed when it closes, also when the operation throws. `shutdown()` refuses to hide an execution scope still open in a suspended Fiber (`StateLeakException`).
- `TestClock` starts at 2026-01-01T00:00:00Z, moves only forward through `advance()` and refuses the real clock (`set('now')`).

## Database tests

Database writes need two things: a **disposable database** and a **guard** that authorizes it.

~~~php
use GouveaTech\DataLayer\ConnectionConfig;
use GouveaTech\Testing\Database\DatabaseGuard;
use GouveaTech\Testing\Database\Reset\TruncateTables;
use GouveaTech\Testing\Database\TestDatabase;

$db = TestDatabase::connect($config, DatabaseGuard::fromProcessEnvironment());

$db->withinRollback(function () use ($db): void {
    // writes made here, also by the application under test, are rolled back afterwards
    $db->assertHas('notes', ['title' => 'Synthetic', 'deleted_at' => null]);
    $db->assertCount('notes', 1, ['tenant_id' => 1001]);
});

$db->reset(new TruncateTables(['notes', 'tenants'], disableForeignKeyChecks: true));
~~~

### The guard

A target is authorized only when **all** of these hold. `APP_ENV=test` on its own is never enough.

1. `APP_ENV` is exactly `test`.
2. `GT_TESTING_DESTRUCTIVE` is exactly `1`.
3. The target is listed in `GT_TESTING_DATABASES`, compared exactly: `mysql://127.0.0.1:3306/app_test`, `pgsql://localhost:5432/app_test`, `sqlite:///abs/path/app_test.sqlite` or `sqlite::memory:`. Entries are separated by spaces, commas or new lines.
4. The database name (or SQLite file name) has a `test`, `tests` or `testing` segment (`app_test`, `testing_notes`; not `latest` or `contest`).
5. No production marker (`prod`, `production`, `live`, `prd`) appears as a segment of the host, database, user or file name.
6. The target is not listed, and its database name does not appear, in `GT_TESTING_FORBIDDEN_DATABASES`.
7. A host other than loopback must also be listed in `GT_TESTING_REMOTE_HOSTS`.
8. The configuration is unambiguous: a variable with different values in `getenv()`, `$_ENV` and `$_SERVER` refuses everything.

The DSN is parsed without connecting. Anything that could make the target ambiguous is refused: repeated or unknown parameters, several hosts, a PostgreSQL DSN without a host, values libpq could re-split, `;;`, SQLite URI or query file names. After connecting, the guard asks the server which database it is actually using (`DATABASE()`, `current_database()`, `PRAGMA database_list`) and refuses a mismatch. Guarded database operations check the live identity again, and reset statements are checked individually. Reset strategies produce plans; they do not receive a writable connection. SQLite resets are confined to `main`, and a qualified MySQL table must name the authorized database.

Assertions also recheck the current database identity. Refusals name the rule that failed and never print credentials. The guard verifies driver and current database name (or SQLite main file); it cannot attest that a server with that same database name belongs to the consumer. Use a dedicated disposable server and credentials that cannot access production. The `connection()` accessor intentionally exposes the DataLayer connection for integration work; SQL executed directly through it is the consumer's responsibility, outside the toolkit guard.

### Rollback, ownership and resets

- `withinRollback()` refuses to start when a transaction is already open on the connection, because that transaction belongs to someone else (`TransactionOwnershipException`). It never commits, rolls back or adopts a transaction it did not open.
- With Persistence, the test transaction is opened through the `TransactionManager`, so the application's own transactions become savepoints and `afterCommit()` callbacks of rolled-back work never run.
- **MySQL commits implicitly on DDL** (`CREATE`, `ALTER`, `DROP`, `TRUNCATE`...). When the transaction ended before the rollback, `withinRollback()` throws `ImplicitCommitException` instead of pretending the changes were undone; reset explicitly. PostgreSQL and SQLite roll DDL back.
- Resets are explicit: `DeleteRows`, `TruncateTables` (restarts identities; on MySQL, `disableForeignKeyChecks` brackets the operation and restores checks in every exit path) and `DropTables`. Table names are listed by you and validated; nothing is discovered automatically. Strategies return plans, and `TestDatabase` revalidates the live database before each planned statement. SQLite resets are limited to `main`; qualified MySQL names must match the authorized database. Built-in strategies do not add `CASCADE`. A reset refuses to run while a transaction is open.
- A custom `ResetStrategy` receives a `ResetContext`, not a writable `Connection`, and returns a `ResetPlan` of parameterized `ResetStatement` values. Custom strategies are trusted application code; keep their SQL explicit and safe. The built-in strategies validate qualified names against the target.
- `create(Factory)` and `seed(...)` write through Persistence factories and seeders on the authorized connection.
- `TestDatabase::removeSqliteFile()` deletes an authorized SQLite file and its journal files. On Windows a file cannot be deleted while any PDO handle is open; the method then throws instead of leaving the file behind silently.

### Applications with Persistence: one shared connection

`PersistenceServiceProvider` registers `ConnectionRegistry` as a scoped service, so each HTTP request opens its own connection, which cannot see or roll back the test's transaction. For database tests through HTTP, install one shared registry:

~~~php
$registry = PersistenceTestConnections::sharedRegistry(['default' => $config]);
$app = $builder->override(ConnectionRegistry::class, $registry)->boot();
$db = TestDatabase::fromRegistry($registry, $config, DatabaseGuard::fromProcessEnvironment());
~~~

This topology exists only in tests: production keeps one connection per scope.

## Authentication and authorization

`TestAuthentication` separates three levels and names them plainly:

| Level | Method | What is real |
|---|---|---|
| **Simulation** | `simulate($client, $user)` | Nothing is checked. The identity is only a request attribute, suitable for handler tests without middleware. The real `AuthenticationMiddleware` ignores it, so a simulation can never pass for a login. |
| **Session-backed** | `actingAs($client, $user)` | A real session created through the official `SessionManager`; the real Session and Authentication middleware run and re-validate the identity against the user provider on every request. Only the password check of the login form is skipped. |
| **End to end** | post synthetic credentials to the application's login route | Everything, including password verification, rate limiting and session regeneration. |

`actingAsGuest()` removes the session cookie and any simulated identity. `TestSessions` adds the session states: `withUnknownSession()`, `withMalformedSessionCookie()`, `expireByInactivity()` and `expireByLifetime()` (through the test clock), plus `assertNoOpenSessions()`. `InMemoryUserProvider` and `SyntheticUser` implement the official user contracts; changing a user's version revokes existing identities, as in production.

`InMemoryAuthorizationData` implements the official role, permission and tenant-membership providers. Every assignment is bound to one tenant, or explicitly to none. `AuthorizationAssertions` builds official `AuthorizationRequest` objects and checks the decisions of a **real** `AuthorizationManager` (`assertGranted`, `assertDenied` with an optional reason code, `assertUnavailable`) or the votes of one policy or voter (`assertVote`, `assertNotSupported`). The toolkit never decides anything itself.

## Multitenant tests

- `SyntheticTenants` creates tenants with IDs from 1001 upwards (or `synthetic-` text IDs), active or inactive, plus their registry and Authorization references.
- `TenantTestScope` runs code in explicit tenant contexts through the official `TenantScope`, which restores the previous context in every exit path. It tracks the Fibers it starts: a Fiber still suspended at the end of the test is a leak. `drainFibers()` finishes them.
- `TenantIsolationAssertions::assertCrossTenantDenied()` requires a cross-tenant attempt to fail with `TenantAccessDeniedException`; `assertRowsBelongTo()` checks the tenant column of query results.

## The optional PHPUnit base class

`GouveaTech\Testing\PHPUnit\TestCase` ties everything to the test's lifetime: `bootApplication()` shuts the application down afterwards, `cleanup()` runs callbacks in reverse order, and `tenantScope()` and `testSessions()` register leak checks. Cleanup and checks run after every test, whether it passed, failed or threw. All failures are reported together in one `CleanupFailedException`, and a failing cleanup never hides another. Tests with their own base class can use the components directly with a `CleanupStack`.

## The synthetic application

[`examples/synthetic-app`](examples/synthetic-app) is a small notes service built only from stable GouveaTech packages: Core, HTTP, Session, Authentication, Authorization (strict multitenant), Multitenant, Validator, Events, DataLayer and Persistence. Its test suite demonstrates every part of the toolkit with synthetic data:

- login, logout, revocation, and expired, unknown or malformed sessions;
- permissions, tenant membership, inactive tenants and cross-tenant reads;
- validation errors;
- rollback of HTTP writes, including their after-commit events;
- responses that must not expose internals.

The same scenarios run on SQLite, MySQL 8.4 and PostgreSQL 17.

~~~sh
vendor/bin/phpunit -c vendor/gouveatech/testing/examples/synthetic-app/phpunit.xml.dist
~~~

The default suite runs on SQLite, using a temporary file authorized explicitly. The MySQL and PostgreSQL classes form the `databases` suite (`--testsuite databases`). They need a disposable server database, the guard variables, and `GT_TESTING_<DRIVER>_DSN`, `_USER` and `_PASSWORD`. Without a DSN they are skipped with a visible reason; with `GT_TESTING_REQUIRE_<DRIVER>=1` a missing server fails instead, which is how CI runs them. This repository's own `phpunit.xml.dist` is split the same way.

## Quality gates

CI runs, without baselines or silent skips:

- PHPUnit on PHP 8.1 to 8.5, on Ubuntu and Windows;
- the server suites against MySQL 8.4 and PostgreSQL 17 with `--fail-on-skipped`;
- PHPUnit 11.5 and 12;
- PHPStan at level max;
- `composer validate --strict` and `composer audit --locked`;
- lint;
- a Composer consumer that installs the `git archive` and runs the synthetic application from `vendor/`;
- a minimal installation without optional packages;
- the GouveaTech Code Audit and Git metadata checks.

## Documentation

- [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md): components, lifecycles and design decisions.
- [docs/THREAT-MODEL.md](docs/THREAT-MODEL.md): trust boundaries, threats, mitigations and consumer responsibilities.
- [docs/ai/README.md](docs/ai/README.md): a compact guide for AI coding assistants.
- [SECURITY.md](SECURITY.md) and [CHANGELOG.md](CHANGELOG.md).

## License

Starting with `v0.2.0`, this package is source-available under the MIT License,
Commons Clause 1.0 and GouveaTech Commercial Integration and Attribution
Addendum 1.0. The terms permit free use, modification and integration in
commercial software and SaaS, while restricting sale of the library itself or
a substantially equivalent derivative. Retain the included copyright,
license and attribution notices. This combined license is not approved by the
Open Source Initiative.

The published `v0.1.0` release remains under its original MIT terms. See
[LICENSE](LICENSE) for the complete terms for this version.
