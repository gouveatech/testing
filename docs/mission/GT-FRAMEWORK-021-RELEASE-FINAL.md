# GT-FRAMEWORK-021: Testing v0.1.0 release and distribution homologation

> **Retomada**
> - Done and proven: annotated tag `v0.1.0` points to `29196870b38552d47d362fa1fca4ca1bcb1a2be3`; the GitHub Release is public.
> - Done and proven: the public ZIP has 82 files matching the tagged tree; full and minimal Composer consumers passed.
> - Blocker: Packagist does not currently resolve `gouveatech/testing`; initial registration belongs to the package owner.
> - Next: owner submits the repository to Packagist; do not claim Packagist homologation before indexing.

## Release status

**GitHub Release published; public ZIP homologated; Packagist pending owner registration.** No Packagist registration was attempted by this mission.

| Item | Result |
|---|---|
| Functional code approved by independent audit | `dfe231df012c4c6f288380e79cd24b783f0d01cf` |
| Release commit | `29196870b38552d47d362fa1fca4ca1bcb1a2be3` |
| Annotated tag object | `9e3c54269d836a7b803cf0bb3d2b1487962cb24a` |
| Tag target | `29196870b38552d47d362fa1fca4ca1bcb1a2be3` |
| GitHub Release | [gouveatech/testing v0.1.0](https://github.com/gouveatech/testing/releases/tag/v0.1.0) |
| Release workflow | [run 51055213975](https://github.com/gouveatech/testing/actions/runs/51055213975), passed |
| Tag CI | [run 51055213959](https://github.com/gouveatech/testing/actions/runs/51055213959), 26/26 passed |
| Packagist | Not indexed at final check; registration pending |

## Preparation and distribution

The release commit changes only `.gitattributes`, `.github/workflows/release.yml`, `CHANGELOG.md`, `README.md` and `SECURITY.md`. It contains no source or test changes after the independently approved functional SHA. The release workflow uses the repository `GITHUB_TOKEN`, gives only the release job `contents: write`, verifies the tag is annotated and points to the checked-out commit, extracts notes from the changelog, and leaves an existing release untouched.

The Composer manifest remains `gouveatech/testing`, MIT, PHP `>=8.1 <8.6`, PSR-4 `GouveaTech\Testing\` to `src/`, with stable dependency constraints. PHPUnit is a required dependency of this test toolkit; Nyholm PSR-7 and GouveaTech integrations remain optional. The public README and changelog describe the stable release and the pre-release `ResetStrategy` contract change.

The GitHub source ZIP was downloaded from the release API's `zipball_url` and measured at **118,285 bytes**, SHA-256 **`07F12787912DCA2A9B8B047DFC4B65B8589EF15FAC27CC5776DC14944D625245`**. It contains **82 files**. Every extracted file's Git blob ID matches the file at tag `v0.1.0`; required `src/`, Composer metadata, license, documentation and examples are present. `.github`, tests, scripts, `docs/mission`, `vendor`, cache/log/build artefacts and Composer lockfile are absent. Distributed examples remain included.

## Isolated Composer consumers

Because Packagist has not indexed the package, the pre-registration consumer used a temporary Composer `package` repository entry solely to label version `0.1.0` and point its `dist` at the ZIP downloaded from GitHub. It used no path or VCS repository, alias, `dev` stability, or local checkout for the Testing package. All other GouveaTech packages resolved as stable Packagist dependencies. This is evidence for the public GitHub archive and **not** a Packagist installation.

The full consumer recorded Testing `0.1.0`, dist type `zip`, reference `29196870b38552d47d362fa1fca4ca1bcb1a2be3`. `composer validate --strict` and online `composer audit --locked` passed without advisories. Default PSR-4 autoload and optimized classmap-authoritative autoload both resolved the installed package. The distributed synthetic application passed **13 tests and 210 assertions** on PHP 8.5.13 / PHPUnit 12.5.50. Its real stable integrations exercised application boot, HTTP, SQLite, sessions, authentication, authorization, multitenancy, validation and events.

A separate minimal consumer installed the same ZIP with only Testing's declared requirements. It passed strict Composer validation, online audit and a runtime smoke check; the optional Nyholm PSR-7 implementation and 10 optional GouveaTech integrations were absent. The branch and tag CI additionally cover PHP 8.1–8.5 on Ubuntu/Windows, PHPUnit 10/11/12, clean/minimal consumers, MySQL 8.4 and PostgreSQL 17 service tests, and Code Audit. Both release-preparation CI run `51054446389` and tag CI run `51055213959` completed 26/26 green.

## Packagist handoff

After the GitHub release was published, `composer show --all gouveatech/testing` in a clean project without alternative repositories returned `Package "gouveatech/testing" not found`. Thus a normal `composer require --dev gouveatech/testing:^0.1.0` has not yet been proven and must not be represented as available.

Owner action: submit `https://github.com/gouveatech/testing` at [Packagist package submission](https://packagist.org/packages/submit/). After indexing, a clean consumer must install `gouveatech/testing:0.1.0` exclusively through Packagist and verify source/dist against tag `v0.1.0` before Packagist homologation can be declared.

## Quality, limits and final state

- `composer validate --strict`: passed for the package and temporary consumers.
- Online `composer audit --locked`: no advisories for the package/consumer dependency sets.
- Code Audit changed-file scan: 0 findings; release-preparation and tag CI Code Audit/git-meta jobs passed.
- No functional defect was found in the release metadata or public archive. No tag was moved.
- The only remaining step is the owner's manual Packagist registration and subsequent Packagist-only consumer check.

**Final verdict:** **GITHUB RELEASE PUBLISHED; PUBLIC ZIP HOMOLOGATED; PACKAGIST PENDING.**
