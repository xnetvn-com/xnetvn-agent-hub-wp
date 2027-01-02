# Testing & Quality Assurance Guide (Testing Guide)

> **Guide to the comprehensive testing process, TDD methodology, test matrix and automation tools for xNetVN Agent Hub WP.**

---

## 1. Testing Strategy & Pyramid

The project applies a strict Test Pyramid model with the principle: **Testing is a First-Class Citizen of the source code**.

```
          /\
         /  \     End-to-End Tests (10%)
        /    \    - Playwright Browser Tests (Admin UI, WCAG 2.2 AA)
       /──────\   - Real MCP Client Execution (Claude Desktop, etc.)
      /        \
     /          \  Integration Tests (20%)
    /            \ - WP-PHPUnit with WordPress 6.9 & 7.1.2
   /──────────────\ - Multisite, MySQL Transaction, REST Gate
  /                \
 /                  \ Unit Tests (70%)
/                    \- PHPUnit 9.6, Brain Monkey, Mockery
/──────────────────────\- Pure Domain, Crypto, Policy, Contracts
```

- **Code Coverage targets (enforced by `.github/scripts/CoverageGate.php`, ADR-0019):**
  - Minimum **90%** coverage for the core `Domain`, `Auth`, `Policy` layers.
  - Minimum **80%** combined project coverage for every pull request except documentation-only pull requests that match the explicit allowlist; those are exempt from collection and never claim a measurement.
  - Minimum **70%** for each integration suite and **90%** for `unit.Domain` and `unit.PureAuth`.
  - No measure may regress below the recorded baseline `.github/coverage/M1-lines.json`.
  - The unit suite has no absolute overall floor; it is one of five suites and the integration suites exercise the WordPress runtime.
- **Testing standards:**
  - No warnings or errors are ignored.
  - Static analysis: **PHPStan Level 8 without a baseline** (0 errors).
  - WordPress formatting standards: **PHPCS WordPress-Extra + WordPress-Core + WordPress-Docs**.
  - Version compatibility: **PHPCompatibilityWP** (checks PHP 7.2 for Bootstrap files, PHP 8.2 for the entire plugin).

---

## 2. Test Suites

### 2.1 Unit Tests

- **Location:** `tests/Unit/`
- **Tools:** PHPUnit 9.6 + Brain Monkey + Mockery.
- **Purpose:** Test pure business logic, cryptographic calculations (KeyGenerator, KeyHasher, Pepper), permission resolution (TierResolver, Policy), token format validation and error simulation.
- **Command:**
  ```bash
  composer test:unit
  ```

### 2.2 Integration Tests

- **Location:** `tests/Integration/`
- **Tools:** `wp-phpunit/wp-phpunit` on a real WordPress database.
- **Purpose:**
  - Test the plugin boot lifecycle (`PluginBootTest.php`).
  - Test actual database interactions with `$wpdb` tables (`PersistenceTest.php`).
  - Test atomic key rotation transactions on MySQL InnoDB (`RotationAtomicityTest.php`).
  - Test conflict-prevention locking (`WpOwnerLock`).
  - Test Single site and Multisite Network environments (`MultisiteTest.php`).
  - Test GDPR personal data export and erasure (`AuditPrivacyTest.php`).
- **Commands (Remote Test Lab `toolbox`; single-site then multisite):**
  ```bash
  composer test:integration
  XNETVN_TEST_MULTISITE=0 composer test:integration
  XNETVN_TEST_MULTISITE=1 composer test:integration
  ```
  `composer test:integration` runs `bin/test-integration.sh`, which delegates to the lab `toolbox` outside CI. See §4 for lab setup.
- **Permanent deletion is opt-in (`XNETVN_ALLOW_DESTRUCTIVE_INTEGRATION`):** `test_purge_cutoff_requires_opt_in` always runs. Without the variable it never executes `purge-comments` and asserts that no purge row is deleted; with the value `1` it runs the purge and asserts that both purge rows are deleted, each exactly once. The disposable CI library (`WP_TESTS_DIR` equal to `/wordpress-phpunit`) counts as opted in. Set the variable inside the container command: `bin/test-integration.sh` forwards only `WP_MULTISITE`, so a value set in front of `composer test:integration` never reaches the lab.
  ```bash
  RTL_AGENT="$USER" python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec toolbox -- env XNETVN_ALLOW_DESTRUCTIVE_INTEGRATION=1 bash /work/infra/remote/run-integration.sh 6.9 --filter test_purge_cutoff_requires_opt_in --fail-on-empty-test-suite
  ```

### 2.3 Contract Tests

- **Location:** `tests/Contract/`
- **Purpose:** Ensure Ability Packs always strictly comply with the `AbilityPack` and `AbilitySpec` contracts.
- **Example test class:** `PackContractTestCase.php`.

### 2.4 End-to-End & Accessibility Tests (E2E & WCAG)

- **Location:** `tests/E2E/`
- **Tools:** Playwright Test Runner + `@axe-core/playwright`.
- **Purpose:**
  - Test user interfaces in a real browser: API key management on the Profile page and Admin Dashboard.
  - Target **WCAG 2.2 Level AA**: Color contrast, keyboard navigation and form labels for screen readers. Axe results are signals only; they do not by themselves establish WCAG conformance (see §5).
  - Test actual connections from sample MCP Clients (`McpClient.php`, `real-clients.py`).
- **Commands:**
  ```bash
  npm run test:e2e
  ```
  The lab form of this command is in §4. Run one site at a time with `--base-url "$UI_BASE_URL"`; repeat for the second site. `UI_BASE_URL` is the HTTPS address from the lab handoff (never a production URL, never committed).

### 2.5 Packaging & Plugin Check Tests

- **Location:** `tests/Packaging/` & `bin/`
- **Purpose:**
  - Package the product release `.zip` and verify its file list contains no unnecessary code, development dependencies or junk files.
  - Run the official WordPress standards checker (`Plugin Check`).
- **Command:**
  ```bash
  composer test:packaging
  ```

### 2.6 HTTP Matrix Tests

- **Location:** `infra/remote/run-http-matrix.sh`, `tests/E2E/http-matrix.php`.
- **Purpose:** Exercise the security HTTP matrix (Origin, TLS, auth, rate limits) on the lab stack. The separate network test suite was removed with the remote download tool; use the Multisite integration suite in §2.2 for network behavior.
- **Commands (Remote Test Lab `toolbox`):**
  ```bash
  composer test:http
  ```

### 2.6.1 Comment Lifecycle Review (Retained)

- **Location:** `infra/remote/run-comments-review.sh`, `tests/E2E/comments-review.php` and `tests/E2E/comments-review-fixture.php`.
- **Purpose:** Exercise the ten comment abilities through real HTTPS MCP calls: create, read, list, count, reply, update, approve, hold, spam, unspam, trash, untrash, bulk moderation, delete and purge.
- **Retention:** `wp69` retains approved, hold, spam and trash review comments and never calls purge; its CMT-09 phase is a read-only audit plus a target-only sentinel delete. `wp71` restores every review spam/trash row, re-audits immediately before each purge call, and blocks purge when any review, sentinel or foreign candidate remains. Only explicitly marked disposable comments may be deleted, and the journal records each intentional deletion. WordPress empties its own trash after `EMPTY_TRASH_DAYS` days. Setup accepts a missing review comment only when the run journals last recorded it in the trash and more than that many days have passed since the first record of that trash series, and lists it as `expired_review` in the report; any other missing review comment stops the run. The journals cannot show who deleted the comment.
- **Commands (Remote Test Lab `toolbox`):**
  ```bash
  bash /work/infra/remote/run-comments-review.sh wp69
  bash /work/infra/remote/run-comments-review.sh wp71
  ```
  Run `wp69` before `wp71`. Inside the lab toolbox the report is under `/work/.local/comments-review/<site>/<run_id>/`; the host copy is `.local/comments-review/<site>/<run_id>/`.
- **Boundary:** This suite does not replace the multisite, rate-limit, Origin/TLS, real-client or production acceptance gates.

### 2.7 UI Suite Mapping (Flow Coverage)

Each UI behavior in [UI/UX Standards](standards/ui-ux-standards.md) maps to one focused Playwright file. Filter by the listed tag; a focused tag pass never replaces the full P13 acceptance in §5.

| Suite | Spec file | Covers |
|---|---|---|
| UI-FX | `tests/E2E/ui-fixture.spec.js` | Fixture login, ownership/quota, settings restore, `390px` reflow, dataset match. |
| UI-COM | `tests/E2E/ui-common.spec.js` | Unified navigation, one heading, loading/error/retry, session guidance, reflow/`320px`, RTL, scoped styles, artifact safety. |
| UI-OV | `tests/E2E/ui-overview.spec.js` | Getting started, endpoint copy, `Unavailable` fields, error retry, header diagnostic (presence only), reflow/focus/contrast. |
| UI-TL | `tests/E2E/ui-tools.spec.js` | Catalog search by name, toolset/tier filters with AND, empty state, metadata-only listing (no run action). |
| UI-KY | `tests/E2E/ui-keys.spec.js` | Scoped filters, cross-owner denial, single-mutation guard, exact uncertain-result message without a second request, one-time key dialog (only "I have saved the key" closes; Escape and outside click do not), clearing on close/`pagehide`/failure, password for the destructive tier, profile Enter no-submit and the administrator account link. |
| UI-AC | `tests/E2E/ui-activity.spec.js` | Compact owner/field scoping, UTC conversion with timezone note, reversed-range guard, paging, text-only rendering, management denial. |
| UI-ST | `tests/E2E/ui-settings.spec.js` | Grouped fields with bounds, role-override mode, field-keyed errors from `data.params` keeping the typed value, no-value echo, trash sentence, unsaved-changes warning, reflow/focus, management denial. |
| UI-HP | `tests/E2E/ui-help.spec.js` | Four guided steps, endpoint copy, clipboard-denial fallback, keyboard troubleshooting, reflow/focus/contrast. |
| UI-NT | `tests/E2E/ui-notices.spec.js` | Environment notice cause plus next step, capability gating, reflow/focus/contrast. |
| UI-A11Y | `tests/E2E/ui-a11y.spec.js` | Per screen: axe WCAG 2.2 A/AA, 200% and 400% zoom, right-to-left, keyboard reachability, focus indicator, key dialogs, console errors. Needs the UI fixture and the lab-only mu-plugin below. |

Supporting files `tests/E2E/admin.spec.js` (admin smoke plus axe) and `tests/E2E/ui-artifacts.spec.js` (credential-like artifact scan) are not counted in the ten UI suites above.

### 2.8 MCP Role and SEO Acceptance Campaign

- **Location:** `tests/E2E/role-seo-acceptance.php` (manifest, verifier and artifact scan), `infra/remote/run-role-seo-acceptance.sh` (campaign runner) and the owned group runners `infra/remote/run-role-seo.sh`, `infra/remote/run-role-seo-network.sh` and `infra/remote/run-role-seo-network-matrix.sh`.
- **Tools:** the owned PHP MCP harness (`tests/E2E/RoleSeoHarness.php`, `tests/E2E/McpClient.php`) over real HTTPS against the installed adapter. WP-CLI only seeds the fixture, measures the after-condition and cleans up; it never replaces an MCP end-to-end call.
- **Purpose:** collect the cases of every role and SEO group of one campaign (fixture, permissions, content, media, lifecycle, stability, network) into one sanitized report and compare them with the expected manifest of that campaign.
- **MCP only:** the campaign never drives a browser. The admin UI, the frontend theme, Google indexing and the release are never marked complete by it, and an integration-only pass is never read as an MCP end-to-end pass.
- **Role semantics:** the actors `administrator`, `editor`, `author`, `contributor` and `subscriber` carry the read, write and destructive key scopes. A scope only narrows the capabilities of the current user, it never grants one. A denial counts as a pass only when the refusal class matches the expectation and no unauthorized write happened; a schema or wire error is never read as a permission denial.
- **Targets:** `wp69` (WordPress 6.9), `wp71` (WordPress 7.2 per the core version manifest; the `7.1.2` label names the test-library compatibility fixture) and the multisite `network-main` and `network-child` (WordPress 7.1.2).
- **Network URL:** the network phase uses the canonical network domain of the fresh `rtl.py plan` and `rtl.py handoff` (for example `https://xnetvn-agent-hub-wp-wpnetwork.vm-2-215.local`). The `.sslip.io` alias is not a target: WordPress multisite redirects it to the network home and drops the blog path, so the `/ui-second/` child would be unreachable. Every network command runs against the canonical domain.
- **Measured restore:** every group report carries the counts of the owned site before and after its run, with the settings and cron digests, so the verifier can tell an owned leak from a cron digest drift. The merged report of the network group carries the counts of both blogs and both of its parts; an empty counts block would leave the owned restore of that group unmeasured.
- **Controlled cron and quota:** the owned fixture snapshots the settings, the cron digest and the upload quota of the owned site before it seeds and restores them after the group. The campaign never raises the quota, the cron or the site ceiling of the lab and it disables only the drop-in cache that it enabled itself.
- **Metrics:** the report counts the cases by role, target, scope mode and variant, and carries the p50, p95, p99, the maximum and the sample count of every latency bucket, the peak memory delta per actor, the number of stability rounds and the leak-free flag. A metric that was not measured stays `unavailable`; it is never replaced by zero and never extrapolated to production load.
- **Report safety:** a report keeps the case id, the role, the target, an allowlisted status and reason, counts, timings and boolean checks. It never keeps an argument value, a response body, a post body, a cookie, a bearer token, a credential hash or a raw identifier. The verifier scans every artifact of the campaign whatever its extension, and a refusal never prints the matched text.
- **Coverage on the network blogs:** both phases run the literal B-E matrix files. The network phase runs them once per blog through `infra/remote/run-role-seo-network-matrix.sh`, one blog at a time because the two blogs share the network tables, and it runs the network matrix of the network group afterwards. Every blog therefore reports the same B-E case count as a single site (permissions 53, content 48, media 53, lifecycle 35, 189 cases per blog) plus the cases of the network group.
- **Open gates:** a red case, or a red cleanup flag whose cause is measured, can be declared as an open gate of another ticket. The list always comes from the verifier code, never from the manifest, so a campaign cannot silence a red case of its own; every gate names one ticket that exists in the local ticket store (`.local/docs/en/issues/`) and one narrow key; a cleanup flag is only a gate when the owned counts and the settings digest are unchanged and the cron digest is the only difference, and the group is listed by that ticket. The owner of a gate must also be **open**: the verifier reads the status of the ticket file and applies a gate only while that ticket is still open, so a gate of a closed ticket never hides a red case of the campaign. The verifier reports every gate separately with its owner and never counts it as a pass of this campaign, while a red case that is not declared stays a failure of this campaign and the run exits nonzero.
- **Report root:** `prepare` and `verify` refuse a report root that lives under a world-writable directory that is not sticky (for example `/tmp` on a host without the sticky bit), because another user could replace the artifacts. Use a directory inside the project, for example `.local/remote-test/role-seo/<campaign>`.
- **Lab runbook for the network phase:** the canonical network domain has no DNS record inside the toolbox container, so the acceptance runner adds one entry for it to the hosts file of that container, pointing at the lab host of the fresh plan. The change lives only inside the container of this project, it never touches the server, the firewall, Traefik or Swarm, and it disappears when the container is recreated. The browser runner of the lab does the same thing with `--add-host`.
- **Core version manifest:** `tests/Fixtures/lab-core-versions.json` is the single reviewed source of the approved WordPress core version per lab site, read through `tests/Support/LabCoreVersions.php` (`LabCoreVersions`); a missing or malformed manifest, or a site version that differs from it, is refused before any fixture action and never falls back to the observed value. The `6.9` / `7.1.2` names in this guide are test-library compatibility fixtures, not a claim about the site's current patch. A mid-campaign version change is reported as a blocked matrix outcome (distinct JSON, exit `2`); the shared wrapper still reconciles and cleans up and its merged report does not carry the version fields, so no wrapper-level blocked status is claimed.
- **Accepting a new core patch:** review the upstream release notes first, then change only that site's value in `tests/Fixtures/lab-core-versions.json` in a commit that names the reviewed announcement, and re-run the offline selftest (`php tests/E2E/role-seo-stability.php selftest`) plus the focused and full lab integration runs at the next lease gate. The current `wp71` value was measured on the lab site on 2026-11-26 (WordPress 7.1.5, security release announced 2026-11-18) and re-measured at gate33a on 2026-12-12 after the site auto-updated past it (WordPress 7.2 `Vince`, announced 2026-12-08, two stable live reads); re-measure it at the next lease gate before claiming the `7.2` manifest target green.
- **Core auto-updates in the lab:** the lab site configuration defines WP_AUTO_UPDATE_CORE as false, so a lab site keeps the core version already in its volume until a human accepts a new patch through the reviewed manifest procedure in this guide; plugin, theme and translation updates are unchanged. A version change observed on a lab site is therefore a human or image change to investigate, never a background update to accept silently.
- **Commands (offline, without a lab):**
  ```bash
  php tests/E2E/role-seo-acceptance.php selftest
  php tests/E2E/role-seo-acceptance.php fingerprint --root .
  ```

---

### 2.9 End-to-End Feature Proofs, Block A/B Mapping and Cache Contract

- **Site and lease convention:** all lab work uses namespace `xnetvn-agent-hub-wp` with `RTL_AGENT` set to the assigned implementer identity and `rtl.py` executed with `--dir "$PWD"` from the leased ticket worktree. Complete the single-site stack order `wp69` then `wp71` before any single-to-network transition; run `network-main` before `network-child` and roll back to the single-site stack afterwards. Verify the lease is owned by this worktree before runs and release it last, after every evidence pull and lab-backed check has passed; make no `rtl.py` call after release. For the catalog campaign stamp and pass the tested 40-hex commit through `XNETVN_MATRIX_REVISION` and `/work/.local/sync-revision`, then pass the same commit as `XNETVN_REVISION` to the settings/privacy and key lifecycle runners, and never edit `matrix.json`, `results.json` or `catalog-report.json` after a run.
- **Lab JSON pull rule:** lab JSON reports live on the lab filesystem (`/work/.local/...`). Retrieve them while the lease is still held with `python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec --dir "$PWD" toolbox -- cat <path>` and keep credentials, hashes, argument values and secrets out of every report, log and artifact.
- **Block A:** the catalog whole-matrix campaign (`infra/remote/run-catalog-role.sh <target> <campaign>` for `wp69`, `wp71`, `network-main`, `network-child`) with unconditional protected permitted-purge N/A on all four original catalog targets and permitted purge success proven only on the isolated disposable `p11purge_<8hex>_` install; the HTTP family (`composer test:http -- <site>` / `infra/remote/run-http-matrix.sh <site>`) including `N-36`; and the key lifecycle proof `infra/remote/run-key-lifecycle-e2e.sh <site>` with `tests/E2E/key-lifecycle-e2e.php`. The key lifecycle runner covers one-time secret display, scope narrowing, expiry, rotation grace and new secret, immediate revocation, owner demotion/deletion/promotion, two simultaneous rotations (`201` plus `503 unavailable` with row-integrity readback), cross-key session refusal over protocol `2025-11-25`, cache-fixture restore, ledger cleanup and exact secret scanning, writing `/work/.local/key-lifecycle/<site>.json`. Block A also covers what a stolen editor key can do (`infra/remote/run-stolen-key.sh <target>` for `wp69`, `wp71`, `network-main`, `network-child` with `tests/E2E/stolen-key-e2e.php`, cases `SK-01` to `SK-07`, summary `/work/.local/stolen-key/<target>.json`), the ten `P12-` abuse cases of the HTTP family, the protected-post and special-page suite `tests/Integration/ProtectedContentAccessTest.php`, and the tests for a foreign current user, expired nonces and each term HTML filter layer.
- **Block B:** run `infra/remote/check-package.sh <archive> <site>` first, with `XNETVN_PACKAGE_BACKUP_PATH` and `XNETVN_PACKAGE_BACKUP_SHA256` naming a database backup taken before the run, then the settings/privacy proof `infra/remote/run-settings-privacy-e2e.sh <site>` with `tests/E2E/settings-privacy-e2e.php` covering every `WpSiteSettings::DEFAULTS` field dynamically (valid runtime effect, invalid `400` refusal with unchanged storage, and the corrupt-option fail-closed contract: for each corrupt field only the MCP route answers `503` with `xnetvn_agent_hub_wp_configuration_unavailable`, while the front page, the REST index and WP-CLI keep working, no tool runs, no PHP fatal is logged and the settings are restored), audit fields/no argument-value leak/filtering, IP masking, registered personal-data export and erasure, notification capture through an owned `pre_wp_mail` MU-plugin with on/off suppression, cron hook scheduling and execution, and destructive retention/cron-expiry only inside an isolated disposable `p11audit_<8hex>_` prefix with foreign-candidate pre-mutation stop, and sentinel protection. The effect of `delete_data_on_uninstall` is read from the `check-package.sh` report of the same site and commit, never from an uninstall on `/sites/...`. Block B also covers the cache wrapper `infra/remote/run-cached-concurrency.sh <site>` that enables `cache-fixture.sh` for `wp69` and `wp71`, invokes `run-cache-concurrency.sh`, and in an `EXIT` trap disables both sites and verifies `object-cache.php` and owned state are removed; the extended packaging/lifecycle runner `infra/remote/check-package.sh <archive> <site>` with isolated `package_ms_<site>_` multisite and backup evidence; parameterised real-client runs `infra/remote/run-real-clients.sh wp69` and `wp71`; and `infra/remote/run-benchmark.sh` (`wp69` required, with `wp71` evidence recorded separately). The settings/privacy summary is `/work/.local/settings-privacy/<site>.json`. The settings proof includes the case `P12-DEFAULT-SERVER` (object `default_server` of the summary). `infra/remote/run-security-scans.sh` runs Semgrep, Trivy, `composer audit` and `npm audit` on the synced source and writes `/work/.local/security-scans/`; it fails only when a tool produced no report. Semgrep (LGPL-2.1-or-later) and Trivy (Apache-2.0) are downloaded into the lab to be run, never packaged.
- **Cache contract:** the cache wrapper owns the enable/disable boundary; enable both sites before invoking the counter workers, always disable both in an `EXIT` trap on every exit path, remove the owned `object-cache.php` drop-in and counter state for both sites, and assert clean restoration before reporting success.
- **Benchmark and client prerequisites:** `infra/remote/run-benchmark.sh <site>` needs a persistent object cache: run `infra/remote/cache-fixture.sh enable <site>` before it and `disable <site>` after it, also when it fails. `run-real-clients.sh` and `run-content-media-client.sh` read a trust bundle from `/work/.local/mcp-clients-trust/` (`lab-public-cert.pem` for `wp69`, `lab-public-cert-wp71.pem` for `wp71`, mode `0600`). It holds two public certificates: the one that `setup-client-tls.sh <site>` creates inside the site container, and the one of the lab HTTPS front end. A recreated container loses the first one, so run the setup again and update the bundle. Never copy a private key, and never take a certificate from the TLS peer under test.
- **Real client coverage:** `run-real-clients.sh <site>` makes Inspector and FastMCP each read one tool of every group (system, content, taxonomy, media, comments, users) and write with one tool of every writable group (content, taxonomy, media, comments). It checks the output against the request and the server-side start counts. After the key is revoked, `tools/list` and `tools/call` must both fail and no tool may start.
- **Trusted proxy settings:** the settings proof sends plain HTTP requests from the toolbox to the site container with the header value `HTTPS`. The lab bootstrap accepts only the lowercase value, so the answer (`200`, or `403` with `xnetvn_agent_hub_wp_insecure_transport`) comes from the plugin settings alone.
- **Stopping a runner:** a runner that restores a site starts its driver through `infra/remote/driver-group.sh`. On `INT`, `TERM` or `HUP` it ends the driver first and restores the site second. Never use `KILL`: no trap runs, so the site keeps its test settings and the private state file stays for a manual cleanup. While a kept state file exists, the settings and key runners print its path and refuse to start.
- **Old reports:** each runner deletes its previous report when it starts. The reports name the site and the tested commit; compare that commit before you use a report as evidence.

## 3. Comprehensive Pre-commit Checks (Pre-commit Quality Gate)

To ensure all source code meets standards 100% before creating a commit or Pull Request:

```bash
# Run all quality checks (Lint, Analyse, Unit Test)
composer check
```

The `composer check` command is equivalent to running these sequentially:

1. `composer lint`: Check PSR/WordPress coding standards.
2. `composer lint:bootstrap`: Check PHP 7.2 syntax compatibility for bootstrap files.
3. `composer analyse`: Highest-level static analysis with PHPStan Level 8.
4. `composer test:unit`: Run all Unit Tests.
5. `composer check:runner-prefix-guard`: Check that every lab runner refuses a non-disposable table prefix before PHPUnit (`tests/Tooling/check-runner-prefix-guard.py --self-test`, service-free).

`composer check` also runs `composer check:docs`, which compares the documented setting defaults with `WpSiteSettings::DEFAULTS` (`bin/check-settings-docs.py`) and verifies English/Vietnamese documentation parity plus every relative documentation link (`bin/check-docs-parity.py`).

---

## 4. Testing in the Remote Test Lab

Heavy tests, multithreaded load tests, browser E2E compatibility checks and security HTTP matrix tests run on the shared test server through the `lc-udev-remote-test-lab` skill (`rtl.py`). Do not run services, databases or browsers locally for these suites.

### 4.1 Setup and Preflight

```bash
python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" preflight
python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" plan --compose-file compose.yaml --site wp69:80 --site wp71:80
```

Read the plan output (free RAM, disk, limits, projects). A blocking preflight or plan finding stops the run; diagnose with `rtl.py diagnose --fetch` and distinguish environment failures from project bugs.

### 4.2 Start the Lab (Two Sites)

```bash
npm run remote:plan
npm run remote:up
```

`npm run remote:plan` renders and lints the two-site plan (`wp69:80`, `wp71:80`). `npm run remote:up` syncs, starts the stack and creates both WordPress sites. Keep lab volumes on stop; never purge or delete real data.

### 4.3 Test Addresses (`UI_BASE_URL` and `--base-url`)

```bash
python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" handoff --dir "$PWD"
UI_BASE_URL="<HTTPS address from the handoff for one site>"
```

Set `UI_BASE_URL` in the shell from the `rtl.py handoff` of the matching site namespace. It is a test address, not a credential; never commit it and never invent it. Every E2E invocation below reads that variable through `--base-url "$UI_BASE_URL"`. Run the selected suites once per site (`wp69`, then `wp71`).

Every `rtl.py` command for this lab uses the registered namespace `xnetvn-agent-hub-wp`; do not pass `--name` to override it.

### 4.4 Run the Suites

```bash
# Security HTTP matrix
composer test:http

# Focused UI suites, one site at a time
RTL_AGENT="$USER" python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" e2e --dir "$PWD" --base-url "$UI_BASE_URL" -- sh -c 'npm ci --ignore-scripts --no-audit --no-fund && npx playwright test --config=tests/E2E/playwright.remote.config.js --grep UI-OV'
```

Replace the `--grep` tag with the suite from §2.7 (`UI-FX`, `UI-COM`, `UI-OV`, `UI-TL`, `UI-KY`, `UI-AC`, `UI-ST`, `UI-HP`, `UI-NT`, `UI-A11Y`). Integration and HTTP suites use §2.2 and §2.6. UI checks cover viewports `390px`/`768px`/`1440px` and reflow `320px`, English plus RTL, Unicode and long names, keyboard, focus, labels, contrast, loading, empty, error, success, and expired-session or lost-permission cases where applicable.

`UI-A11Y` is part of the `ui-*.spec.js` set, so the P13 command below needs the UI fixture and the right-to-left mu-plugin `tests/E2E/ui-a11y-rtl.php`. The related lab tools:

```bash
TOOLBOX=(python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec --dir "$PWD" toolbox --)
"${TOOLBOX[@]}" cp /work/tests/E2E/ui-a11y-rtl.php /sites/wp69/wp-content/mu-plugins/xnetvn-a11y-rtl.php
# ... run the suite with --grep UI-A11Y, then remove the copy:
"${TOOLBOX[@]}" rm /sites/wp69/wp-content/mu-plugins/xnetvn-a11y-rtl.php

# Queries, peak memory and server time with the plugin off and on (only deactivates)
"${TOOLBOX[@]}" env XNETVN_RTL=1 python3 -I /work/tests/E2E/cost-on-off.py wp69

# Temporary translation: build the PO, check it with msgfmt, install, then remove
python3 -I tests/E2E/ui-i18n-po.py languages/xnetvn-agent-hub-wp.pot tests/E2E/zz-vi.po && msgfmt --check -o /dev/null tests/E2E/zz-vi.po
"${TOOLBOX[@]}" bash /work/tests/E2E/ui-i18n-lab.sh wp69 install /work/tests/E2E/zz-vi.po
# With the translation installed, run the two translated tests. They are skipped without UI_TRANSLATED=1; other UI tests expect English
RTL_AGENT="$USER" python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" e2e --dir "$PWD" --base-url "$UI_BASE_URL" -- sh -c 'npm ci --ignore-scripts --no-audit --no-fund && UI_TRANSLATED=1 npx playwright test tests/E2E/ui-tools.spec.js tests/E2E/ui-settings.spec.js --config=tests/E2E/playwright.remote.config.js --grep "UI-TL-09|UI-ST-12"'
# ... delete tests/E2E/zz-vi.po afterwards; never commit it
"${TOOLBOX[@]}" bash /work/tests/E2E/ui-i18n-lab.sh wp69 remove
```

Before 2027-01 the Playwright projects `firefox` and `webkit` of `playwright.remote.config.js` had no `browserName` and ran in Chromium: earlier records of three browsers from this configuration are Chromium evidence only.

The P13 acceptance suite is `tests/E2E/admin.spec.js` plus every `tests/E2E/ui-*.spec.js` file. Run it without a tag filter, once per single-site lab:

```bash
RTL_AGENT="$USER" python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" e2e --dir "$PWD" --base-url "$UI_BASE_URL" -- sh -c 'npm ci --ignore-scripts --no-audit --no-fund && npx playwright test tests/E2E/admin.spec.js tests/E2E/ui-*.spec.js --config=tests/E2E/playwright.remote.config.js'
```

On the multisite network, use the canonical `.local` domain (the alias loses the blog path), append `/ui-second/` for the child target, and run only the network acceptance group:

```bash
RTL_AGENT="$USER" python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" e2e --dir "$PWD" --base-url "$UI_BASE_URL" -- sh -c 'npm ci --ignore-scripts --no-audit --no-fund && npx playwright test tests/E2E/ui-acceptance.spec.js --grep "@ui-acc-net" --config=tests/E2E/playwright.remote.config.js'
```

`tests/E2E/seo-review.spec.js` belongs to the retained S6 article flow, requires the S6 handoff, and is out of P13; never add it to the suite above.

The catalog role matrix runs in phases, because one `rtl.py exec` call is limited to 600 s and one pass takes longer. `XNETVN_CATALOG_PHASE` selects the phase; every phase of one target uses the same campaign:

```bash
TESTED_COMMIT="$(git rev-parse HEAD)"
CATALOG_CAMPAIGN="cat-$(date -u +%Y%m%dT%H%M%SZ)"
for phase in main auth-subscriber-1 auth-subscriber-2 auth-anonymous-1 auth-anonymous-2 finish; do
  RTL_AGENT="$USER" python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec toolbox -- env XNETVN_MATRIX_REVISION="$TESTED_COMMIT" XNETVN_CATALOG_PHASE="$phase" bash /work/infra/remote/run-catalog-role.sh wp69 "$CATALOG_CAMPAIGN" || break
done
```

Stop at the first phase that fails. `main` creates the fixture that the later phases need. Each phase before `finish` reports only its own matrix exit code; `finish` merges the phases, cleans up and gives the verdict in its report and exit code. Without the variable the runner does everything in one pass (`all`).

The benchmark (`infra/remote/run-benchmark.sh`) lists the 13 real tools of its read key: five system and eight content tools. Never compare its numbers with the earlier 60-tool checkpoints, such as `docs/en/reports/M1-60-tools.json`.

#### 4.4.1 Machine measurement of contrast and motion (`UI-MANUAL`)

The suite `tests/E2E/ui-manual-equivalence.spec.js` measures by machine what the manual list of UI-04 asks for. It is read only: it never creates, revokes or edits a key.

```bash
# One run per site: the address of wp69 first, then the address of wp71.
RTL_AGENT="$USER" python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" e2e --dir "$PWD" --base-url "$UI_BASE_URL" -- sh -c 'npm ci --ignore-scripts --no-audit --no-fund && npx playwright test --config=tests/E2E/playwright.remote.config.js --grep UI-MANUAL'
```

The evidence of a run lands in `.local/remote-test/<timestamp>/`: `ui-manual-equivalence.json` and one `ui-manual/<variant>--<engine>.json` per variant and engine. The thresholds of the suite are fixed and are never lowered to make a case green:

| Threshold | Value |
|---|---|
| Contrast of normal text (WCAG 2.2 SC 1.4.3) | 4.5:1 |
| Contrast of large text | 3:1 |
| axe violations of `.xnetvn-agent-hub` (`wcag2a`, `wcag2aa`) | 0 in every measured variant |
| `forced-colors: active` | 0 axe violations and a minimum ratio of 4.5:1 |
| `prefers-reduced-motion: reduce` | 0 animated and 0 transitioning elements inside the hub |

The variants are the reference viewport, the zoom levels 200 % and 400 %, the Arabic locale with `dir="rtl"`, the admin colour schemes `fresh`, `light` and `midnight`, the colour schemes of the browser and `forced-colors: active`, and the reduced motion. The admin colour schemes are emulated with the stylesheet of the picker of the profile page and the matching body class; the stylesheet of a scheme is printed after the stylesheet of the plugin, so a rule of the plugin that must win over the core needs a higher specificity than the rule of the core (`.wp-core-ui .button` is 0-2-0). The plugin states its own colours for the buttons of the hub and names the colours of the system palette in the block `@media (forced-colors: active)`; it never changes a file of the core and never sets `forced-color-adjust: none`.

#### 4.4.2 Remove the plugin data of one test site

`tests/E2E/reset-plugin-data.php` removes the plugin's own tables, options, scheduled events and notification preferences from one test site. It runs the real `uninstall.php`, then drops the old `site_keys` table and the plugin tables left by the integration tests of the same site. It starts only on `wp69`, `wp71` and `wpnetwork` of the lab and only while the plugin is inactive (exit code 2). It fails with exit code 1 when plugin data is left, including a ban snapshot or a password reset time that uninstall keeps on an account, or when a post, a media file, a comment, an account or a plugin table of another site changed.

Back up the shared database and check that the backup can be restored first. Then run, for each site:

```bash
bash /work/infra/remote/run-wp.sh wp69 plugin deactivate xnetvn-agent-hub-wp
bash /work/infra/remote/run-wp.sh wp69 eval-file /work/tests/E2E/reset-plugin-data.php --use-include
bash /work/infra/remote/run-wp.sh wp69 plugin activate xnetvn-agent-hub-wp
```

These commands run inside the toolbox through `rtl.py exec toolbox -- bash -c '…'`. Do not run `rtl.py up` between them, because it activates the plugin again.

### 4.5 Run the MCP Acceptance Campaign

The campaign runs two sequential phases of the same namespace: `single` first, then the reviewed single-to-network transition of the base runbook, then `network`, then the reviewed rollback to `single`. The runner never starts, stops or converts a stack by itself, and the two phases never run back to back.

```bash
set -o pipefail
ROLE_SEO_CAMPAIGN="role-seo-$(date -u +%Y%m%dT%H%M%SZ)"
php tests/E2E/role-seo-acceptance.php prepare --campaign "$ROLE_SEO_CAMPAIGN" --report-dir ".local/remote-test/role-seo/$ROLE_SEO_CAMPAIGN"
composer check
RTL_AGENT=codex python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" preflight
RTL_AGENT=codex python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" sync --compose-file compose.yaml --dry-run
RTL_AGENT=codex python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec --compose-file compose.yaml toolbox -- bash /work/infra/remote/run-role-seo-acceptance.sh single "$ROLE_SEO_CAMPAIGN" | tee ".local/remote-test/role-seo/$ROLE_SEO_CAMPAIGN/single.log"
# Reviewed single-to-network transition; the phase below needs the network stack active.
RTL_AGENT=codex python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec --compose-file compose.ui-network.yaml toolbox -- bash /work/infra/remote/run-role-seo-acceptance.sh network "$ROLE_SEO_CAMPAIGN" | tee ".local/remote-test/role-seo/$ROLE_SEO_CAMPAIGN/network.log"
php tests/E2E/role-seo-acceptance.php verify --campaign "$ROLE_SEO_CAMPAIGN" --report-dir ".local/remote-test/role-seo/$ROLE_SEO_CAMPAIGN"
```

`prepare` creates the report root with mode `0700` after checking that no path component is a symlink or foreign owned, and refuses a campaign that still holds data. Each phase prints exactly one JSON block between `ROLE_SEO_REPORT_BEGIN` and `ROLE_SEO_REPORT_END`; the verifier parses those two markers, compares the observed cases with the expected manifest and refuses a missing or duplicated block, a malformed JSON block, a missing, unknown or duplicated case, a fingerprint that differs from the manifest, a false cleanup flag and an artifact that carries credential-shaped content.

The code fingerprint is the SHA-256 over the sorted relative paths and the bytes of `src/`, the text files of `tests/`, `infra/remote/`, `composer.lock`, `xnetvn-agent-hub-wp.php` and `uninstall.php`. The same code computes it on the receiving machine and on the synced copy of the lab, so both phases must carry the same fingerprint; a change of the code between the phases invalidates the first one.

The private state of the campaign (the raw group reports and the fixture ledgers) stays on the lab. Only the sanitized phase block travels to the receiving machine, and the verifier scans the report directory before the hand-off.

One `rtl.py exec` call is limited to 600 s, so a longer phase (for example the `single` phase with five `stability` rounds on both sites) runs in the background **inside** the toolbox container and its own report is retrieved verbatim: start `nohup … "$ROLE_SEO_CAMPAIGN" > <report-dir>/<phase>.console.log 2>&1 &`, wait for the `ROLE_SEO_REPORT_END` block, then write that block verbatim into `<phase>.log` for `verify`. Running the network matrix through its raw runner needs the canonical domain in the toolbox container's `/etc/hosts` (the acceptance runner does this in `ensure_canonical_dns`). Never raise the 600 s limit, never run two rounds in parallel and never swap the `single`-before-`network` order.

---

## 5. Target Versus Observed (Acceptance Record)

`git diff --check` proves whitespace only; it never proves runtime, hosted CI, real-client, host or production readiness. P13 comprehensive acceptance ran on 2026-11-04: 198/198 on `wp69` and `wp71`, 6/6 on network main and child, Chromium/Firefox/WebKit, zero skips. Evidence: `.local/remote-test/20261104T102449Z` (`wp69`), `.local/remote-test/20261104T103736Z` (`wp71`), `.local/remote-test/20261104T105310Z` (network main), `.local/remote-test/20261104T105421Z` (network child). This evidence was recorded on the 2026-11-04 frozen artifact before the post-audit commits; the current revision requires a fresh P13 run. Correction: that configuration ran every project in Chromium, so this record is Chromium evidence only (see §4.4).

| Claim | Target | Observed in this revision |
|---|---|---|
| PHP quality gate | `composer check` exit 0 | Per-run result only; record command, revision and environment. |
| Integration (`XNETVN_TEST_MULTISITE=0/1`), network, HTTP matrix | Green on both sites | Per-run result only; see run record. |
| UI suites `UI-FX/COM/OV/TL/KY/AC/ST/HP/NT` | Green per suite on `wp69` and `wp71` | Per-run result only; a focused tag never replaces full acceptance. |
| MCP role and SEO acceptance campaign (§2.8, §4.5) | Expected manifest equals the observed cases on `wp69`, `wp71`, `network-main` and `network-child`; no missing, unknown or duplicated case; `fail=0`, `skip=0`; owned cleanup verified | Per-run result only; the campaign report and the verifier output are the evidence. |
| MCP campaign metrics (§2.8) | Real p50, p95, sample count, memory delta and round count | Per-run result only; an unmeasured metric stays `unavailable` and never becomes zero. |
| Trusted TLS, real MCP clients (Claude, ChatGPT and others), hosted CI, host and production | Separately evidenced | Unverified in this revision; the lab exception of the self-signed certificate covers the lab clients only. |
| Axe automated checks | 0 axe violations on changed UI | Signal only; never read as WCAG conformance. |
| WCAG 2.2 AA conformance | Conform per [UI/UX Standards](standards/ui-ux-standards.md) | Not established; manual WCAG, keyboard and screen-reader verification remain separately owned. |
| P13 acceptance | Three browsers, two sites, multisite green | Last evidenced 2026-11-04 on the pre-audit artifact; current revision pending. |
| Manual, screen-reader, real-client, hosted CI, host, production | Separately evidenced | Unverified in this revision. |

Record each run with time, revision, site (`wp69`/`wp71`), browser, role, command and the `UI_BASE_URL` source (`rtl.py handoff`); keep credentials, hashes and argument values out of logs and artifacts.
