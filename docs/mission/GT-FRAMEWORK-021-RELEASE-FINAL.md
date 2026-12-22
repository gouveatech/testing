# GT-FRAMEWORK-021: Testing v0.1.0 release and distribution homologation

> **Retomada**
> - Done and proven: annotated tag `v0.1.0` remains at `29196870b38552d47d362fa1fca4ca1bcb1a2be3`; the GitHub Release is public.
> - Done and proven: Packagist indexes stable `v0.1.0`, with source and dist at the tag target.
> - Done and proven: Packagist-only full and minimal consumers passed; PHP 8.1 and 8.5 suites passed in both autoload modes.
> - Next: none; Packagist homologation is complete, with evidence below.

## Release status

**GitHub Release published; Packagist v0.1.0 installed and homologated from dist.** The existing annotated tag was preserved.

| Item | Result |
|---|---|
| Functional code approved by independent audit | `dfe231df012c4c6f288380e79cd24b783f0d01cf` |
| Release commit | `29196870b38552d47d362fa1fca4ca1bcb1a2be3` |
| Annotated tag object | `9e3c54269d836a7b803cf0bb3d2b1487962cb24a` |
| Tag target | `29196870b38552d47d362fa1fca4ca1bcb1a2be3` |
| GitHub Release | [gouveatech/testing v0.1.0](https://github.com/gouveatech/testing/releases/tag/v0.1.0) |
| Release workflow | [run 51055213975](https://github.com/gouveatech/testing/actions/runs/51055213975), passed |
| Tag CI | [run 51055213959](https://github.com/gouveatech/testing/actions/runs/51055213959), 26/26 passed |
| Packagist | [Stable v0.1.0 indexed](https://packagist.org/packages/gouveatech/testing); source and dist references both equal `29196870b38552d47d362fa1fca4ca1bcb1a2be3` |

## Preparation and distribution

The release commit changes only `.gitattributes`, `.github/workflows/release.yml`, `CHANGELOG.md`, `README.md` and `SECURITY.md`. It contains no source or test changes after the independently approved functional SHA. The release workflow uses the repository `GITHUB_TOKEN`, gives only the release job `contents: write`, verifies the tag is annotated and points to the checked-out commit, extracts notes from the changelog, and leaves an existing release untouched.

The Composer manifest remains `gouveatech/testing`, MIT, PHP `>=8.1 <8.6`, PSR-4 `GouveaTech\Testing\` to `src/`, with stable dependency constraints. PHPUnit is a required dependency of this test toolkit; Nyholm PSR-7 and GouveaTech integrations remain optional. The public README and changelog describe the stable release and the pre-release `ResetStrategy` contract change.

The GitHub source ZIP was downloaded from the release API's `zipball_url` and measured at **118,285 bytes**, SHA-256 **`07F12787912DCA2A9B8B047DFC4B65B8589EF15FAC27CC5776DC14944D625245`**. It contains **82 files**. Every extracted file's Git blob ID matches the file at tag `v0.1.0`; required `src/`, Composer metadata, license, documentation and examples are present. `.github`, tests, scripts, `docs/mission`, `vendor`, cache/log/build artefacts and Composer lockfile are absent. Distributed examples remain included.

## Isolated Composer consumers

Before Packagist registration, the earlier pre-registration consumer used a temporary Composer `package` repository entry to test the GitHub ZIP. That historical check did not prove Packagist installation. This mission independently repeated the install with clean consumers and no repository overrides, using Packagist's own metadata and dist URL.

The full consumer recorded Testing `0.1.0`, dist type `zip`, reference `29196870b38552d47d362fa1fca4ca1bcb1a2be3`. `composer validate --strict` and online `composer audit --locked` passed without advisories. Default PSR-4 autoload and optimized classmap-authoritative autoload both resolved the installed package. The distributed synthetic application passed **13 tests and 210 assertions** on PHP 8.5.13 / PHPUnit 12.5.50. Its real stable integrations exercised application boot, HTTP, SQLite, sessions, authentication, authorization, multitenancy, validation and events.

A separate minimal consumer installed the same ZIP with only Testing's declared requirements. It passed strict Composer validation, online audit and a runtime smoke check; the optional Nyholm PSR-7 implementation and 10 optional GouveaTech integrations were absent. The branch and tag CI additionally cover PHP 8.1–8.5 on Ubuntu/Windows, PHPUnit 10/11/12, clean/minimal consumers, MySQL 8.4 and PostgreSQL 17 service tests, and Code Audit. Both release-preparation CI run `51054446389` and tag CI run `51055213959` completed 26/26 green.

## Packagist-only consumer homologation

The public Packagist metadata reports `v0.1.0`, source `https://github.com/gouveatech/testing.git`, and ZIP dist `https://api.github.com/repos/gouveatech/testing/zipball/29196870b38552d47d362fa1fca4ca1bcb1a2be3`. Both refs equal the annotated tag target. The remote tag object remains `9e3c54269d836a7b803cf0bb3d2b1487962cb24a`; its target is `29196870b38552d47d362fa1fca4ca1bcb1a2be3`.

Three clean temporary consumers ran `composer require --dev gouveatech/testing:0.1.0` with a fresh Composer home/cache, no `repositories` key, no global Composer configuration, and default stable resolution. Testing was installed as a ZIP dist. Source and dist refs in each lock file match the tag. An 82-file comparison of the installed package against `git archive v0.1.0` matched every file's SHA-256.

The full consumers resolved only stable packages and passed `composer validate --strict` and online `composer audit --locked` without advisories. The PHP 8.1.25 consumer used PHPUnit 10.5.67; PHP 8.5.13 used PHPUnit 12.5.50. The distributed synthetic application passed **13 tests and 210 assertions** under both PHP versions with default autoload and again with optimized classmap-authoritative autoload. Scenarios covered the in-process HTTP kernel, MVC, disposable SQLite, `ResetPlan`/`ResetContext`, sessions, authentication, authorization, tenant isolation, Validator, Events, credential redaction, and rollback/after-commit behavior. The `gouveatech/mvc` v0.1.0 integration and its distributed quick-start also ran from Packagist-installed packages under PHP 8.1 and 8.5.

A separate minimal consumer resolved 30 stable packages, including Testing's declared requirements, with zero optional GouveaTech integrations and no Nyholm PSR-7 implementation. Its dependency-independent Testing contracts and PSR interfaces autoloaded under PHP 8.1 and PHP 8.5. Session adapters were exercised in the full consumers where the optional Session package was installed.

## Quality, limits and final state

- `composer validate --strict`: passed for the package and temporary consumers.
- Online `composer audit --locked`: no advisories for the package/consumer dependency sets.
- Code Audit changed-file scan: 0 findings; release-preparation and tag CI Code Audit/git-meta jobs passed.
- No functional defect was found in public installation or the consumer scenarios. No tag was moved.
- Code Audit and git-meta reported zero findings for the release documentation commits; the release/tag CI and prior report-commit CI were green.

**Final verdict:** **APPROVED, PUBLISHED AND HOMOLOGATED THROUGH PACKAGIST.**
