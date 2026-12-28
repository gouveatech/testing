# Changelog

All notable changes to this project are documented here. This project follows [Semantic Versioning](https://semver.org/); before 1.0, a minor version may contain breaking changes, which are listed explicitly.

## 0.2.0 — 2026-12-28

### Changed

- The license is now source-available under MIT + Commons Clause 1.0 + GouveaTech Commercial Integration and Attribution Addendum 1.0. The published `v0.1.0` release remains under its original MIT terms. Runtime code and public APIs are unchanged.

## 0.1.0 — 2026-12-22

First stable release of the GouveaTech PHP Framework testing toolkit.

### Added

- **HTTP:**
  - `TestClient`: an in-process PSR-7/PSR-15 client with every HTTP method (GET, HEAD, OPTIONS, POST, PUT, PATCH, DELETE and the JSON variants), headers, query, forms, JSON, raw bodies, synthetic uploads, attributes and server parameters.
  - An RFC 6265 cookie jar.
  - Redirects that are off by default and, when enabled, limited to the same host or to explicitly allowed hosts.
- **Responses:** `TestResponse` with assertions for:
  - status, headers, cookies and cookie attributes, text, JSON subsets and exact JSON, JSON paths and counts, and redirects;
  - validation errors in both GouveaTech Validator shapes;
  - absence of secrets (in raw, JSON, URL, HTML and base64 forms) and of sensitive content, with redacted failure messages.
- **Application:**
  - `TestApplicationBuilder` and `TestApplication`: a fresh Core application per boot with an explicit environment, an `APP_ENV=test` default and opt-in, `provide()` and `override()` (which refuses unknown entries), Core `TEST` scopes, PSR-17 factories from the container and leak-checked shutdown.
  - `TestClock`: deterministic and moving forward only.
- **Database:**
  - `DatabaseTarget` and `DatabaseGuard`: refusal by default, an explicit destructive opt-in, an exact allowlist, test-name and production-marker rules, a denylist, a remote-host allowlist, detection of ambiguous configurations and DSNs, and server-side verification of the connected database.
  - `TestDatabase`:
    - rollback transactions that never adopt a consumer's transaction;
    - savepoints through Persistence;
    - detection of implicit commits;
    - record assertions;
    - factories and seeders;
    - explicit `DeleteRows`, `TruncateTables` and `DropTables` resets;
    - SQLite file removal.
  - `PersistenceTestConnections::sharedRegistry()` for HTTP database tests.
  - Supports MySQL, PostgreSQL and SQLite.
- **Sessions:** `InMemorySessionStore` (the official store contract), `TestSessions` (sessions created by the official manager, unknown and malformed cookies, idle and lifetime expiry on the test clock, open-session detection).
- **Authentication:** `TestAuthentication` with three named levels: simulation, session-backed `actingAs()` and real end-to-end login. Also `actingAsGuest()`, `SyntheticUser`, `InMemoryUserProvider`, a rate limiter and an incident reporter.
- **Authorization:** `InMemoryAuthorizationData` (tenant-bound role, permission and membership providers), `AuthorizationAssertions` over the real manager and policies, and `RecordingAuditHook`.
- **Multitenancy:** `SyntheticTenants`, `TenantTestScope` (explicit contexts and Fiber tracking with leak detection) and `TenantIsolationAssertions`.
- `ValidationAssertions` and `RecordingEventDispatcher`.
- **Lifecycle:** `CleanupStack` (LIFO, aggregated failures) and the optional PHPUnit base class `GouveaTech\Testing\PHPUnit\TestCase`.
- **Synthetic application:** `examples/synthetic-app`, a notes service built from stable GouveaTech packages, with a distributed homologation suite on SQLite, MySQL 8.4 and PostgreSQL 17.
- **CI:**
  - PHP 8.1 to 8.5 on Ubuntu and Windows, real MySQL 8.4 and PostgreSQL 17 servers, and PHPUnit 11.5 and 12 (the supported PHPUnit releases exclude every version with a published security advisory);
  - PHPStan at level max;
  - a Composer consumer, a minimal installation, and the Code Audit and Git metadata checks.

### Security and compatibility

- Destructive reset strategies now return a declarative `ResetPlan` from `ResetContext`; they do not receive a writable connection. Custom strategies written for pre-release candidates must implement this contract before upgrading to v0.1.0.
- Reset execution revalidates the live database identity and authorization before writes. SQLite reset targets are confined to the authorized `main` database.
- Cross-origin redirect chains discard origin credentials and raw cookies; session ID regeneration revokes the old ID before releasing its lock.
