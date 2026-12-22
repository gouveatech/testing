# GT-FRAMEWORK-021: Testing / Testkit 0.1.0 candidate

> **Retomada**
> - Feito e provado: toolkit completo em `main` (código candidato `4ecfb7b`), CI run 50949199486 com os 26 jobs verdes (PHP 8.1–8.5 Ubuntu/Windows, MySQL 8.4 + PostgreSQL 17, PHPUnit 11.5/12.5, consumidor, instalação mínima, Code Audit e git-meta).
> - Decisões fechadas: três níveis de autenticação (`simulate`, `actingAs` por sessão real, login E2E); registry compartilhado só em teste; resets explícitos; suítes `default`/`databases` no lugar de grupos (o PHPUnit 10 e o 12 divergem na sintaxe de `--exclude-group`).
> - Bloqueio atual: nenhum. Aguardando auditoria independente; sem tag, Release ou Packagist.
> - Próximo passo: auditoria independente da candidata; depois, missão de release.

**Status:** candidate pushed to `main` of https://github.com/gouveatech/testing; the complete CI matrix passed. Ready for independent audit. No tag, GitHub Release or Packagist registration was created.

## Candidate

- Code candidate: `4ecfb7b55b1f23b2dc8d58a1adc389f6ea8f96ba` (`test: split default and database suites so every PHPUnit major runs the same configuration`).
- History (all with the official identity, no co-authorship):
  1. `8d20a0e` feat: add the GouveaTech testing toolkit 0.1.0 candidate
  2. `09136b4` fix(scripts): capture consumer command output in files to avoid pipe deadlocks
  3. `0509119` fix: exclude server groups with repeated options, as PHPUnit 12 requires
  4. `26c7c03` build: require PHPUnit releases without published security advisories
  5. `4ecfb7b` test: split default and database suites so every PHPUnit major runs the same configuration
- This report is published in a documentation-only commit after the candidate.
- CI run for the candidate: https://github.com/gouveatech/testing/actions/runs/50949199486. All 26 jobs succeeded.
- No other repository was changed. The published packages were used only as Composer dependencies.

## Functionality

| Area | Public API |
|---|---|
| HTTP | `Http\TestClient`, `Http\TestResponse`, `Http\Cookie`, `Http\CookieJar`, `Http\SyntheticUpload`, `Http\RedirectHop` |
| Application | `Application\TestApplicationBuilder`, `Application\TestApplication`, `Clock\TestClock` |
| Database | `Database\DatabaseTarget`, `Database\DatabaseGuard`, `Database\TestDatabase`, `Database\DatabaseAssertions`, `Database\PersistenceTestConnections`, `Database\Reset\{ResetStrategy, DeleteRows, TruncateTables, DropTables}` |
| Session | `Session\InMemorySessionStorage`, `Session\InMemorySessionStore`, `Session\TestSessions`, `Session\SessionTestClock` |
| Authentication | `Authentication\TestAuthentication`, `SyntheticUser`, `InMemoryUserProvider`, `InMemoryAuthenticationRateLimiter`, `RecordingIncidentReporter` |
| Authorization | `Authorization\InMemoryAuthorizationData`, `AuthorizationAssertions`, `RecordingAuditHook` |
| Multitenant | `Multitenant\SyntheticTenants`, `TenantTestScope`, `TenantIsolationAssertions` |
| Other | `Validation\ValidationAssertions`, `Events\RecordingEventDispatcher`, `Lifecycle\CleanupStack`, `Support\JsonPath`, `Support\SensitiveData`, `PHPUnit\TestCase` |
| Exceptions | `Exception\TestingException` (interface), `InvalidTestConfigurationException`, `UnsafeDatabaseOperationException`, `TransactionOwnershipException`, `ImplicitCommitException`, `ExternalRedirectException`, `TooManyRedirectsException`, `StateLeakException`, `CleanupFailedException` |

Internal (not public contract): `Application\ServiceDefinitionProvider`, `Database\Internal\*`, `Database\Reset\TableList`.

Requirement coverage, mission section by section:

- **§4 HTTP.**
  - In-process PSR-7/15 client: all seven methods plus the JSON variants, headers, an RFC 6265 cookie jar, query, forms, JSON, synthetic uploads, test sessions through `TestSessions`, and redirects that are off by default and limited to the request's host or explicitly allowed hosts.
  - `TestResponse` covers every listed assertion family. Its failure messages are redacted.
  - No network code: an external redirect throws `ExternalRedirectException` before any request is built.
- **§5 Application.**
  - A fresh Core application per boot, built from an explicit environment that is never read from the process; the `APP_ENV=test` default needs an explicit opt-in to change.
  - `provide()` and `override()`; `override()` refuses unknown entries.
  - Core `TEST` scopes, disposed after exceptions.
  - A deterministic `TestClock`.
  - `CleanupStack`, plus leak checks for scopes left in suspended Fibers.
- **§6 Database.**
  - DataLayer and Persistence 0.2.0 on SQLite, MySQL 8.4 and PostgreSQL 17.
  - Rollback transactions, with Persistence savepoints and after-commit callbacks discarded.
  - `assertHas`, `assertMissing`, `assertCount` and `assertEmpty`, with bound values.
  - Explicit resets, factories and seeders.
  - MySQL DDL is detected as an implicit commit and never assumed to be rolled back.
  - Consumer transactions are refused, never adopted.
- **§7 Protection.**
  - A guard with eight rules; `APP_ENV=test` alone is refused.
  - DSN ambiguity refusals.
  - Server-side verification of the connected database.
  - Re-authorization before every write.
  - Tested adversarially: about 70 refusal cases.
- **§8 Auth.**
  - Three named levels: simulation, session-backed and end to end. Simulation is proven to be ignored by the real middleware.
  - Guest, invalid, expired (idle and lifetime) and malformed sessions.
  - Permissions, policies and voters, denials, and authorized and unauthorized tenants through the real `AuthorizationManager`.
- **§9 Multitenant.**
  - Synthetic tenants, explicit contexts, switching, nested restore after exceptions, Fiber isolation, suspended-Fiber leak detection and `drainFibers()`.
  - Cross-tenant assertions.
- **§11 Homologation.**
  - `examples/synthetic-app` is a notes service built from stable Packagist packages: Core, HTTP, Session, Authentication, Authorization (strict multitenant), Multitenant, Validator, Events, DataLayer and Persistence.
  - Its 13 scenarios run on SQLite, MySQL 8.4 and PostgreSQL 17 locally and in CI.
  - The suite is distributed and runs from `vendor/` in the consumer check.

## Tests and results

| Check | Result |
|---|---|
| Default suite, local, PHP 8.5.13 / PHPUnit 10.5.67, Windows | 275 tests, 1363 assertions, OK (`--fail-on-skipped`) |
| Default suite, local, PHP 8.1.25 | 275 tests, 1363 assertions, OK |
| Default suite on PHPUnit 11.5.50 and 12.5.22/12.5.50 (scratch copy) | 275 tests, OK on each |
| `databases` suite (42 tests: integration and synthetic app on MySQL and PostgreSQL) | CI, PHP 8.1–8.5, OK with `--fail-on-skipped` and `GT_TESTING_REQUIRE_*=1` |
| PHPStan level max, no baseline (src, tests, examples, scripts) | 0 errors |
| `composer validate --strict` | valid |
| `composer audit --locked` (online) | no advisories |
| Lint | 92 files |
| Consumer check (`git archive` → clean project → synthetic suite from `vendor/`) | OK locally (PHPUnit 12.5 resolved) and in CI on Ubuntu and Windows |
| Minimal install (no optional package, no PSR-7 implementation) | OK locally and in CI (PHP 8.1 and 8.5, Ubuntu and Windows) |
| Code Audit 1.1.0 `scan --changed` and `scan . --fail-on low` | 0 findings |
| git-meta (`--range HEAD`, policy `git-guard/policy.json`) | 5 commits, 0 findings |

Server tests ran only in CI service containers: no database was created on the local MySQL service, following the governance rule on new databases.

## Defects found and fixed during the mission

Each was reproduced by a test before the fix and is kept as a regression:

1. `SensitiveData::encodings()` missed secrets in PHP's default JSON form (`\/` escaped). It now covers every JSON flag combination.
2. **PostgreSQL DSN host injection:** pdo_pgsql turns `;` into spaces before libpq parses the string, so `options=-c host=prod` added a second host, and libpq keeps the last one. Values with whitespace, quotes or backslashes are now refused; single-quoted values without those characters are still accepted, as the official `ConnectionConfig::pgsql()` produces.
3. A DSN with `;;` or empty parameters could be read differently by PDO and is now refused.
4. `TestApplicationBuilder::create(['APP_ENV' => 'production'])` was silently forced to `test`, because the `+` operator keeps the left-hand array's keys. The explicit refusal and `allowingNonTestEnvironment()` now work as documented.
5. `TableList` raised a `TypeError` for non-string table names instead of a clear refusal.
6. `TestDatabase::seed()` inside `withinRollback()` on a DataLayer-only handle failed, because a new manager cannot nest. The handle now uses one manager for both.
7. `removeSqliteFile()` emitted a PHP warning on Windows before throwing; under `failOnWarning` or an error-to-exception handler, the explicit refusal never surfaced. The warning is now captured, the OS reason is appended, and unreachable handles are collected first.
8. `TestClock` accepted `''` and `'now'`, which read the real clock. Both are refused.
9. `InMemoryUserProvider::add()` silently replaced a user with the same identifier. It now refuses; use `replace()`.
10. Consumer scripts deadlocked on Composer's stderr (pipe buffering). Output is now captured in files.
11. **Group exclusion:** PHPUnit 10 refuses a repeated `--exclude-group` and PHPUnit 12 ignores comma lists. The server tests are now a separate `databases` suite, and the default suite excludes them, in both configurations.
12. **Vulnerable PHPUnit releases:** the constraint allowed releases with published advisories (PKSA-z3gr-8qht-p93v, PKSA-qccq-2pht-gg3w, PKSA-5jz8-6tcw-pbk4). It is now `^10.5.62 || ^11.5.50 || ^12.5.22`.

## Real technical limitations

These are limitations, not defects:

- **MySQL commits implicitly on DDL.** No rollback can undo it. The toolkit detects it (`ImplicitCommitException`, proven on MySQL 8.4 in CI) and offers explicit resets.
- **Persistence's `ConnectionRegistry` is a scoped service.** In-process HTTP requests open their own connections, so rollback across requests requires the documented test-only shared registry (`PersistenceTestConnections::sharedRegistry()` with `override()`).
- **Windows refuses to delete an open file.** An SQLite file held by any live PDO handle, including one referenced by an exception trace, cannot be removed until that reference is released. Removal throws explicitly.
- **Captured services cannot be overridden.** `override()` replaces container entries; an object a provider captured in a closure keeps its reference.
- **Application statics are out of reach.** Leak checks cover the toolkit's objects, not statics or globals of the application under test.
- **The guard checks names, not ownership.** It verifies names, identities and the server-reported database; it cannot prove that a database is disposable.

## Security review (mission §10)

| Topic | Where it is handled |
|---|---|
| SQL injection in assertions | Validated identifiers and bound values; positional and non-scalar criteria are refused (`TestDatabaseTest`) |
| Improper database reset | The guard, re-authorization, explicit table lists, no `CASCADE`, refusal while a transaction is open |
| Credential leakage | Redacted messages and identities, `#[\SensitiveParameter]`, no password stored in `DatabaseTarget` |
| Global mutable state | Nothing static in the toolkit; a fresh application, clock and storage per test |
| Session contamination | The official store contract, per-ID locks, no adoption of unknown IDs, values copied by value |
| Accidental authorization bypass | Named levels; simulation ignored by the middleware (proven); decisions only from the real manager |
| Unexpected external calls | No network code; external redirects refused before the request is built |
| Misuse of fixtures | Synthetic ID ranges, duplicate refusal, writes only through the authorized handle |
| Incomplete cleanup after failures | LIFO stack that runs everything and aggregates failures; leak checks after every test |

Trust boundaries and consumer responsibilities are documented in `docs/THREAT-MODEL.md` and `SECURITY.md`.

## Pending items and owner decisions

- Independent audit of this candidate.
- Release (tag, GitHub Release, Packagist) and the inventory entry are left to a later mission, as instructed.
