# Threat Model

The assets a testing toolkit can harm are not the application under test. They are the **databases reachable from a developer machine or CI runner**, the **secrets** in that environment, and the **truth of the test results**. This document lists the trust boundaries, the threats the toolkit addresses, how it addresses them, and what remains the consumer's responsibility.

## Trust boundaries

| Boundary | Trusted side | Untrusted or uncertain side |
|---|---|---|
| Process environment → `DatabaseGuard` | The explicit opt-in variables | Copied `.env` files, inherited shell variables, contradictory `getenv`/`$_ENV`/`$_SERVER` values |
| Connection configuration → database server | The parsed, authorized target | Whatever the server actually serves for that DSN |
| Test code → toolkit | Test authors (trusted code) | Data flowing through tests: response bodies, criteria values, table names built from data |
| Toolkit → failure output (CI logs) | Redacted messages | Raw response bodies, exception traces, driver errors |
| Test → next test | A fresh application, clock, cookie jar, sessions and tenant scope per test | Statics and globals of the application under test |
| `TestClient` → outside world | The PSR-15 handler | Any network host |

## Threats and mitigations

### T1. Destroying a database that is not disposable

*Scenario:* a developer runs the suite with a `.env` pointing at a shared or production database. Or `APP_ENV=test` is set while the DSN still names the real database.

*Mitigations:*

- Writes performed through guarded `TestDatabase` operations are checked; resets are plans executed by `TestDatabase` with a live connection identity check before each statement. Assertions also recheck connection identity. SQL executed directly by consumer test code through the exposed `Connection` is outside the guard.
- `APP_ENV=test` is necessary and never sufficient. A separate `GT_TESTING_DESTRUCTIVE=1` is also needed, and so is an **exact** entry in `GT_TESTING_DATABASES`. Host spelling, port and driver must all match: `localhost` and `127.0.0.1` are different entries, and there are no wildcards.
- The database (or file) name must contain a `test`/`tests`/`testing` segment. A production marker (`prod`, `production`, `live`, `prd`) in the host, database, user or file name refuses the target even when it is listed.
- `GT_TESTING_FORBIDDEN_DATABASES` refuses a target by identity or by database name on any host. An entry both allowed and forbidden refuses everything.
- Non-loopback hosts need a second opt-in, `GT_TESTING_REMOTE_HOSTS`.
- A variable with contradictory values across `getenv()`, `$_ENV` and `$_SERVER` makes the whole configuration ambiguous, and everything is refused.
- After connecting and before each later `TestDatabase` operation, the server is asked which database it serves; a mismatch is refused. This catches a changed current database and SQLite file mismatches. Reset plans are executed statement by statement with this check.
- The guard checks the driver and database name/file, but DataLayer does not expose a trusted actual server endpoint for an already-open `Connection`. A foreign server with the same database name cannot be ruled out by this check alone; consumers must use dedicated disposable credentials and infrastructure that cannot reach production.

*Tested adversarially* in `tests/Unit/Database/DatabaseGuardTest.php`, `DatabaseTargetTest.php` and `TestDatabaseTest.php`, and against real servers in `tests/Integration`.

### T2. An ambiguous DSN reaching a different database than the one authorized

*Scenario:* the guard parses one database name while PDO or libpq connects to another.

*Mitigations:* the parser refuses:

- repeated parameters (case-insensitive) and unknown parameters (`user=` on MySQL, `service`/`hostaddr` on PostgreSQL);
- empty parameters and `;;`, which PDO may read differently;
- several hosts, a host together with a socket, and a PostgreSQL DSN without a host (libpq defaults);
- PostgreSQL values containing whitespace, quotes or backslashes. pdo_pgsql turns `;` into spaces, so `options=-c host=prod` would otherwise add a second host, and libpq keeps the last one;
- database names that are not plain identifiers, including libpq connection strings in `dbname`;
- SQLite `file:` URIs, query strings and the anonymous temporary database.

Paths are normalized (`..`, case on Windows) before comparison.

### T3. SQL injection or reset escape through table identifiers

*Mitigations:* table and column names go through DataLayer's identifier validation, and every criterion value is a bound parameter. Positional criteria, non-scalar values and non-string table names are refused with a clear exception before any SQL runs. Reset strategies only produce plans; the guarded handle executes them. SQLite qualified names are restricted to `main`, MySQL qualified names must use the authorized database, and PostgreSQL names remain within the already-verified database. Built-in plans add no `CASCADE` and include only explicitly listed tables. Custom strategies are trusted code and must produce safe SQL.

### T4. Interfering with transactions the consumer owns

*Mitigations:* `withinRollback()` and `reset()` refuse to run while any transaction is open on the connection, whether it was opened directly or through a Persistence `TransactionManager`. They never commit, roll back or adopt it.

### T5. Believing that rollback undid what it did not

*Scenario:* MySQL commits implicitly on DDL, or code under test commits behind the manager's back. The test passes and leaves data behind.

*Mitigation:* the toolkit checks after the callback that its transaction is still open; otherwise it throws `ImplicitCommitException`, chaining the test's own failure if there was one. CI proves this with MySQL DDL. Explicit reset strategies exist for this case.

### T6. Secrets leaking into CI logs

*Mitigations:*

- Failure messages carry a redacted, length-limited excerpt of the body.
- Values of secret-looking columns (`pass`, `secret`, `token`, `hash`, `key`, `salt`, `otp`, `pin`) are replaced in database assertion messages.
- Other string criteria are length-limited and JSON-escaped, so terminal controls and invalid UTF-8 cannot forge CI log lines.
- `assertDoesNotExpose()` reports the index and length of a found secret, never its value.
- Guard refusals print the credential-free identity only.
- `SyntheticUser` redacts its hash in dumps, and `DatabaseTarget` never stores a password.

*Residual risk:* PHP traces of PDO exceptions may include connection arguments when `zend.exception_ignore_args=Off`.

### T7. State leaking between tests

*Mitigations:*

- Each `boot()` creates a new application, container and configuration, and the builder is immutable.
- The environment is never read from the process.
- Execution scopes are disposed after `run()`, also on exceptions, and `shutdown()` refuses to hide a scope left open in a suspended Fiber.
- Clocks, cookie jars, session storage and tenant scopes are per-test objects, and nothing in the toolkit is static or global.
- The base class runs cleanups in reverse order and then the leak checks (open tenant contexts, suspended Fibers, open sessions), after every test. It aggregates all failures and never lets one cleanup failure stop the rest.

*Residual risk:* statics and globals of the application under test are outside the toolkit's reach.

### T8. Session contamination and fixation in tests

*Mitigations:*

- The in-memory session store follows the official contract: changes are buffered until `close()`, `abort()` discards them, and a regenerated ID is revoked before its lock is released, so another scope cannot reopen the previous identity.
- Each ID is locked while open, so two scopes cannot open the same session.
- Storage refuses `clear()` while a session is open, preserving the lock and leak-detection state.
- An unknown or malformed requested ID is replaced by a fresh one, never adopted.
- Session values pass the Session package's validator, which allows only scalars and arrays, copied by value.

### T9. Accidental authorization bypass

*Scenario:* a test injects an identity, the middleware is skipped, and the suite reports authentication as working.

*Mitigations:*

- Three levels with distinct names: `simulate()` (attribute only, ignored by the real middleware), `actingAs()` (a real session, real middleware, re-validated on each request) and real end-to-end login.
- The synthetic application proves that a simulated identity is rejected by the middleware.
- Authorization assertions only report decisions of the real manager or policy.
- Authorization assignments are bound to one tenant, so a grant in tenant A cannot leak into tenant B or into the no-tenant context.

### T10. Unexpected external calls

*Mitigations:*

- `TestClient` calls the handler in process and has no network code.
- Redirects are not followed by default. When they are, only the current/base origin and explicitly allowed hosts are followed. After the first cross-origin hop, authorization/proxy credentials, raw cookies and stale `Host` values stay stripped for the rest of that chain; destination-scoped jar cookies are rebuilt for each hop.
- The toolkit opens no connection other than the configured database.

### T11. Misuse of fixtures

*Mitigations:*

- Synthetic tenants use IDs from 1001 upwards (or `synthetic-` text IDs), away from typical seed IDs.
- Duplicate users and tenant labels are refused.
- Factories and seeders write only through the authorized handle.

### T12. Incomplete cleanup after failures

*Mitigations:*

- `CleanupStack` runs every callback even when some fail, and chains the test's own failure so it is never hidden.
- Applications are shut down and SQLite files removed in the deferred cleanup.
- `removeSqliteFile()` collects unreachable handles first, then throws, never warns, when Windows still holds the file open.

## Consumer responsibilities

1. Create dedicated, disposable test databases and credentials that cannot reach production. The guard checks names and identities, not ownership.
2. Keep the guard variables out of shared `.env` files used for anything other than tests.
3. Use only synthetic data. Never import production dumps into a guarded database.
4. Keep at least one real end-to-end login test. Session-backed `actingAs()` skips only the credential check, but it still skips it.
5. Do not publish raw exception traces from database tests.
6. Reset explicitly after tests that run DDL on MySQL.
7. Keep application state out of statics, or reset it in your own cleanup.
