# Security Policy

## Supported versions

The latest stable release is v0.1.0. Security fixes target the latest published stable release. Pre-release candidate commits are not supported versions.

## Reporting a vulnerability

Do not post exploit details or sensitive information in a public issue. Use GitHub's private vulnerability reporting for this repository when it is available:

https://github.com/gouveatech/testing/security/advisories/new

If it is unavailable, contact the GouveaTech maintainers through the organization profile and ask for a private channel. Include affected versions, reproduction steps and impact. Do not include real credentials, customer data or credential-bearing DSNs.

## Scope

This is a development dependency. It must never be installed in production (`composer require --dev`) and never run against production systems. Its security goal is to keep a test run from damaging data it was not meant to touch, from leaking secrets into logs, and from making a broken application look correct.

## What the toolkit guarantees

- **Destructive database operations are refused by default.** Writes, resets and file removal need `APP_ENV=test`, `GT_TESTING_DESTRUCTIVE=1`, an exact allowlist entry, a test-named database without production markers and, for remote hosts, a second allowlist. The connected database is confirmed with the server. See [docs/THREAT-MODEL.md](docs/THREAT-MODEL.md).
- **Assertions cannot inject SQL.** Table and column names are validated identifiers, and values are always bound parameters.
- **The toolkit never adopts a transaction it did not open** and reports an implicit commit (MySQL DDL) instead of hiding it.
- **Nothing leaves the process.** The HTTP client calls the PSR-15 handler directly and refuses redirects to hosts that were not allowed. Nothing in the toolkit opens a network connection except the database connection you configure.
- **Failure messages do not print secrets.** Values of secret-looking columns, detected hashes, keys, tokens and credential DSNs are redacted. Literal secrets given to `assertDoesNotExpose()` are never echoed.
- **Simulated identities cannot pass for real logins.** `simulate()` sets a request attribute that the real authentication middleware ignores.
- **State does not survive a test.** The base class runs cleanups and leak checks after every test, passed or failed, and reports every failure together.

## Consumer responsibilities

- Point the guard only at disposable databases created for tests, with dedicated credentials that cannot reach production. The guard cannot verify who owns a database.
- Keep CI secrets for test databases scoped to the test job. Never reuse production passwords.
- Use only synthetic data in fixtures, factories and seeders. CPF/CNPJ generators can produce numbers that belong to real people or companies; keep them inside test databases.
- Treat fixtures, factories, seeders and test providers as trusted code: never load them from uploads or user-controlled paths.
- PHP exception traces can include connection arguments when `zend.exception_ignore_args` is off. Do not publish raw traces from database tests.
- A session-backed `actingAs()` skips the password check. Keep at least one real end-to-end login test per application.
