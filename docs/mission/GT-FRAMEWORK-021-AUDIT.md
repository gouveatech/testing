# GT-FRAMEWORK-021: Independent audit of Testing v0.1.0 candidate

> **Retomada**
> - Done and proven: database, session, HTTP redirect and assertion findings corrected in `dfe231df012c4c6f288380e79cd24b783f0d01cf`; local suite and static checks pass.
> - Closed decisions: destructive reset strategies produce plans; live target identity is checked before writes; cross-origin redirects permanently shed origin credentials.
> - Blocker: none. Final CI run `51037933835` completed with 26/26 jobs green.
> - Next: publish this audit report; no tag, release or Packagist registration is in scope.

**Verdict: APPROVED FOR RELEASE.** This audit found and corrected reproducible defects before release. The functional candidate is commit `dfe231df012c4c6f288380e79cd24b783f0d01cf` (`fix: harden testing database and request isolation`). No tag, GitHub Release or Packagist publication was created.

## Scope and evidence

The audit examined the database guard and reset contract, session store isolation, in-process PSR-7/PSR-15 client, redirect handling, cookie behavior, assertion output, package docs and affected regression tests. Existing candidate evidence was reused; the full existing audit was not repeated without need. Local database work used SQLite in-memory/test data only. MySQL 8.4 and PostgreSQL 17 integration ran in disposable GitHub Actions service containers.

The initial candidate was `4ecfb7b55b1f23b2dc8d58a1adc389f6ea8f96ba`. Review and targeted reproductions identified the following defects:

| Finding and reproduction | Correction and regression |
|---|---|
| A reset strategy received a writable connection, so a custom strategy could execute destructive SQL outside `TestDatabase` authorization. A qualified SQLite table name could also target an attached database instead of the authorized `main` database. | Reset strategies now return a `ResetPlan` built from `ResetContext`; the library executes planned statements only after live target verification and authorization. SQLite reset names are limited to `main`; qualified MySQL database names must match the authorized target. Regressions: `testResetPlanDoesNotWriteUntilTheAuthorizedDatabaseExecutesIt`, `testResetCannotTargetAnAttachedSqliteDatabase`, and `testMysqlResetPlanRejectsAQualifiedDifferentDatabase`. This is a candidate API contract change, before any stable release. |
| The wrapper cached database identity after connecting. Switching the same live connection to another database could leave a later reset authorized against the stale identity. | `verify()` rechecks the connection's current identity for every guarded operation, including assertions and each planned reset write. `testResetRefusesWhenTheLiveConnectionSwitchedDatabases` exercises the live switch in the MySQL CI service. |
| Regenerating an in-memory session ID unlocked the old ID before revoking it. A second store could reopen the stale ID and recover the prior session data. | The old ID is deleted while its lock is still held, then unlocked. `testRegenerationRevokesTheOldIdBeforeReleasingItsLock` proves a stale-ID request receives a fresh empty session. |
| Clearing in-memory session storage erased lock tracking while a store still held a session, allowing later state contamination. | `clear()` refuses while any session lock is held. `testStorageCannotBeClearedWhileAStoreIsActive` covers the refusal. |
| Following an explicitly allowed cross-origin redirect could forward `Authorization`, `Proxy-Authorization`, raw cookies and an outdated `Host`. On a later hop, request options could re-add origin credentials. | Once a redirect chain crosses origins, the client strips those credentials on every later hop, rebuilds cookies from the destination-scoped jar, and sets the destination `Host`. Same-origin configured credentials remain intact. `testAllowedCrossOriginRedirectDoesNotForwardOriginCredentials` and `testSameOriginRedirectKeepsTheConfiguredCredentials` cover both paths. |
| Redirect eligibility was checked against only the base URI. A relative redirect after an absolute request could be rejected even when it stayed on that request's current origin. | Redirect checks now accept the current origin or configured base origin. `testRelativeRedirectFromAnAbsoluteRequestKeepsItsCurrentOrigin` covers the case; redirects remain bounded and external requests remain in-process only. |
| A very large valid positive cookie `Max-Age` overflowed PHP's integer range and could pass a float to an integer parameter. | Cookie lifetime saturates at `PHP_INT_MAX`. `testVeryLargeMaxAgeSaturatesWithoutIntegerOverflow` is the regression. |
| `TestResponse` used wall-clock time instead of the injected test clock for cookie parsing and expiry assertions, making those checks time-dependent. | `TestClient` passes its optional clock to `TestResponse`; cookie helpers use it. `testResponseCookieAssertionsUseTheInjectedTestClock` proves deterministic behavior. |
| Database assertion failure messages included unescaped criterion strings. CR/LF, ESC and malformed UTF-8 could inject terminal controls or corrupt diagnostic output. | Criteria are truncated and JSON-encoded with invalid UTF-8 substitution before inclusion in a failure message. `testDatabaseAssertionMessagesEscapeTerminalControlsAndInvalidUtf8` reproduced the raw controls against the prior formatter and verifies safe output. Existing sensitive-column redaction remains in place. |
| The MySQL foreign-key truncate test caught any `Throwable`, including its own assertion failure, so it could pass without proving the expected database rejection. | The test now catches the DataLayer query exception and checks for a foreign-key constraint failure. This avoids the false positive in the MySQL integration suite. |

The API change is limited to the unreleased reset-strategy extension contract. The user-facing reset entry point remains guarded, and the candidate README, architecture and threat model explain the contract and its safety boundary.

## Checks and homologation

Local checks on PHP 8.5.13 / PHPUnit 10.5.67:

- PHPUnit default suite with `--fail-on-skipped`: **286 tests, 1,422 assertions, passed**.
- PHP lint: **95 PHP files**, passed.
- PHPStan maximum: **0 errors**.
- `composer validate --strict`: passed.
- `composer --no-cache audit --locked`: no advisories.
- Code Audit full scan: **111 files, 0 findings**; changed-file scan: **24 files, 0 findings**.
- `git-meta` for `origin/main..HEAD`: **1 commit, 0 findings**.

GitHub Actions run [51037933835](https://github.com/gouveatech/testing/actions/runs/51037933835) for the functional SHA completed **26/26 jobs successfully**. It covered PHP 8.1–8.5 on Ubuntu and Windows, MySQL 8.4 and PostgreSQL 17 service containers on PHP 8.1–8.5, PHPUnit 11 and 12 compatibility, clean Composer consumers on both operating systems, minimal installs and Code Audit/git-meta. No required jobs were skipped.

## Limits and residual responsibilities

- MySQL DDL may commit implicitly; the library can report that boundary but cannot roll back a commit the server has already made.
- For an already-open DataLayer connection, the public contract does not expose a trusted endpoint identity. The guard verifies the live driver and current database name/file, but cannot prove who owns the server behind a pre-open connection. Consumers must use dedicated disposable databases and credentials. Direct writes through the exposed raw connection remain the consumer's responsibility; reset plans are guarded by the toolkit.
- Local MySQL/PostgreSQL services were intentionally not used. Their actual integration evidence comes from the isolated CI services above.

These are documented platform or contract limits, not known defects in the corrected paths. No other reproducible, technically fixable defect remained after the targeted review and final checks.

## Final state

- Functional SHA: `dfe231df012c4c6f288380e79cd24b783f0d01cf`.
- Final CI: run `51037933835`, 26/26 green.
- Audit result: **APPROVED FOR RELEASE**.
- Publication: no tag, GitHub Release or Packagist registration created.
