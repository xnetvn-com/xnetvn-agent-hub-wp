# ADR-0019: Coverage enforcement policy

Status: Accepted (2026-10-31). Owner reviewed the threshold model on 2026-10-31 and chose the documented 1.0 policy instead of the stricter numbers that the CI gate declared on 2026-10-28. Amended on 2026-11-05 (A1), 2026-12-02 (A2), 2026-12-25 (A3, A4) and 2026-12-26 (A5, A6).

## Context

Commit `1d58adb` introduced numeric coverage thresholds in `.github/scripts/CoverageGate.php`. The enforced numbers were `combined.overall >= 95`, `combined.Domain|Auth|Policy >= 90`, `unit.overall >= 80`, four integration suites `>= 70`, `unit.Domain|PureAuth >= 90`, plus a no-regression comparison against `.ecc/coverage/M1-lines.json` (now `.github/coverage/M1-lines.json`).

The native coverage run on `0882134` measured `combined.overall 6533/7857 = 83.15%`, `combined.Auth 391/435 = 89.89%`, and `unit.overall 1416/7841 = 18.06%`. The gate never passed on `main`, so every pull request inherited a red required job.

Two project sources disagree with the gate:

- `docs/en/TESTING.md` §1 and `docs/vi/TESTING.md` §1 promised 90% for `Domain`, `Auth` and `Policy` and **80% project-wide** for releases, not 95% combined and not 80% per unit suite.
- `.ecc/coverage/M1-lines.json` (now `.github/coverage/M1-lines.json`) records `unit.overall 572/2794 = 20.47%`. The unit suite is not a whole-plugin filter: the four integration suites exercise the WordPress runtime. An 80% unit floor therefore contradicted the recorded baseline and the documented design.

The coverage gate is a release-quality signal, not a substitute for behaviour tests. Lowering a floor without keeping the anti-regression rule would hide real losses.

## Decisions

- D1 (owner, 2026-10-31): enforce the documented 1.0 thresholds per pull request:
  - `combined.overall >= 80`
  - `combined.Domain >= 90`, `combined.Auth >= 90`, `combined.Policy >= 90`
  - each integration suite `>= 70`
  - `unit.Domain >= 90`, `unit.PureAuth >= 90`
- D2 (owner, 2026-10-31): remove the absolute `unit.overall >= 80` floor. The unit suite keeps the no-regression comparison (`572/2794` baseline) instead of an absolute target that the suite was never designed to meet.
- D3: keep the no-regression rule for every measure recorded in the baseline: `combined.overall`, `combined.Domain`, `combined.Auth`, `combined.Policy`, `unit.Domain`, `unit.PureAuth`, and `unit.overall`.
- D4: keep the skip contract that accepts exactly 22 single-site and 11 multisite skips for cases that cannot run on
  that site, and rejects every other skip count. The 22 single-site skips are 11 multisite-only cases and 11 lab-only
  `RoleSeoStabilityTest` cases; the multisite run skips only the 11 lab-only cases. The
  figures are the ones the executable gate enforces in `.github/scripts/CoverageGate.php`. Amendment A2 explains the
  earlier figure of 31, A3 the figure 27, A4 the single-site figure 22 and the earlier multisite figure 12, and A6 the
  multisite figure 11.
- D5: do not lower any threshold again without a new owner decision and a superseding ADR.

## Amendments

- A1 (owner, 2026-11-05): documentation-only pull requests are exempt from coverage collection. The exemption uses the same allowlist as the source gate (`docs/**`, root `README.md`, `CONTRIBUTING.md`, `SECURITY.md`, `SUPPORT.md`, `CODE_OF_CONDUCT.md`, `CHANGELOG.md`). Every other pull request keeps D1–D4 unchanged. The required check reports success with an explicit notice and never claims a measurement. This exemption does not lower any threshold, does not change the release coverage requirement and does not relax the no-regression rule for source changes.

## Consequences

- The gate now matches `docs/en/TESTING.md` and `docs/vi/TESTING.md`; the documentation describes the enforced numbers explicitly.
- Recovering the no-regression measures required new behaviour tests instead of a threshold edit: `tests/Unit/Abilities/RegistryTest.php`, `tests/Unit/Abilities/OutputPipelineTest.php`, `tests/Unit/Auth/ServiceWiringTest.php`, `tests/Unit/Domain/ValueObjectGuardsTest.php`, and the idempotent `tests/Support/StandaloneWordPressError.php` fixture.
- Local evidence at this change: `unit.overall 1627/7846 = 20.74%` (above the `20.47%` baseline), `combined.overall 6574/7862 = 83.62%`, `combined.Auth 395/435 = 90.81%`, `combined.Domain 68/69 = 98.55%`, `unit.Domain 68/69 = 98.55%`.
- Raising the numbers later is a normal ratchet: add tests first, then change this ADR and the gate in the same reviewed pull request. The 95/80 numbers may return as release gates once the source reaches them with measured evidence.
- The gate remains a numeric check on measured lines. It does not replace integration, runtime, client or production acceptance.
- A2 (owner, 2026-12-02): accept 31 single-site skips in place of 17, because the remediation added 14 test cases that genuinely cannot run single-site: 3 cases are guarded by the three new `skipWithoutMultisite()` call sites, 1 case is guarded by the pre-existing `skipWithoutMultisite()` call site, and 10 cases carry a direct `! is_multisite()` guard on 6 distinct direct guard sites. Ten distinct guard sites reach the 14 cases in total (4 helper, 6 direct), so the case count and the guard-site count differ. The multisite figure stays 12. No coverage percentage threshold is lowered, and the no-regression rule is unchanged.
- A3 (2026-12-25, with ADR-0021): accept 27 single-site skips in place of 31. Removing the website keys removed six multisite-only cases, and two of them continue as cases for account keys in `AuditQueryTest` and `MultisiteTest`. Measured with the whole integration suite on WordPress 6.9 and the test directory that wp-env uses: 454 tests with 27 skips single-site and 12 skips multisite. The multisite figure stays 12. No coverage percentage threshold is lowered, and the no-regression rule is unchanged.
- A4 (2026-12-25, with ADR-0021): accept 22 single-site skips in place of 27. Removing the user administration tools deleted the multisite user-protection integration test with its five multisite-only cases, so 10 multisite-only cases remain; with the 11 lab-only `RoleSeoStabilityTest` cases and the 1 case that needs the audit table the single-site figure is 22. The multisite figure stays 12. Measured in the remote lab on WordPress 6.9 the whole integration suite gave `Tests: 419, Skipped: 11` single-site and `Tests: 419, Skipped: 1` multisite, because there `RoleSeoStabilityTest` runs and the audit table is available; the gate figures describe the wp-env suite, where the 11 lab-only cases skip and the audit table is unavailable, as in A3. No coverage percentage threshold is lowered, and the no-regression rule is unchanged.
- A5 (2026-12-26, with ADR-0022): the single-site and multisite skip counts stay 22 and 12 after the remote download tool, its integration test and the separate network suite are removed, because none of them carried an expected skip. Measured in the remote lab on WordPress 6.9, the whole integration suite gave `Tests: 406, Skipped: 11` single-site and `Tests: 406, Skipped: 1` multisite: `RoleSeoStabilityTest` runs in the lab and the audit table is available, leaving the 10 multisite-only cases single-site and the 1 audit case multisite. In wp-env the unchanged gate figures count the 11 lab-only `RoleSeoStabilityTest` cases and the 1 audit case in both modes, plus the 10 multisite-only cases single-site. No coverage percentage threshold is lowered, and the no-regression rule is unchanged.
- A6 (2026-12-26, with BUG_v1.0_2026-12-25_02): accept 11 multisite skips in place of 12, while the single-site figure stays 22. The fix adds the multisite-only `UninstallTest::test_network_uninstall_keeps_the_site_with_unreadable_settings` case, raising the multisite-only count from 10 to 11, and `UsersPackTest::test_canary_absent_from_audit` runs instead of skipping, so single-site stays 11 + 11 = 22 and multisite is 11. Measured on the hosted wp-env matrix at `3293096` (Native coverage run `51866777488`): `Tests: 429, Assertions: 7726, Skipped: 22` on both single-site legs and `Tests: 429, Assertions: 7807, Skipped: 11` on both multisite legs. No coverage percentage threshold is lowered, and the no-regression rule is unchanged.
