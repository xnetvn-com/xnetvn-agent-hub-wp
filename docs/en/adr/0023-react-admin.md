<!--
  Copyright (c) 2026 xNetVN Inc.
  Website: https://xnetvn.com/
  License: Apache License 2.0 (https://www.apache.org/licenses/LICENSE-2.0)
  Contact: license@xnetvn.net
-->

# ADR-0023: React admin interface build tool and dependency contract

- Status: Accepted (2026-12-26). P07 recorded the decision and the measured
  evidence; P08 moved this ADR into `docs/en/adr/`, applied the dependency,
  build, packaging and CI changes and replaced the Overview, Tools and Help
  screens with the React shell.
- Related: approved plan step 5 (P07/P08/P09), FR P08 (new admin shell),
  FR P09 (Keys, profile keys, Activity, Settings), ADR-0019 (coverage policy),
  ADR-0022 (no outbound requests; shows the ADR layout this file follows).

## Context

The admin screens will move to React components that WordPress provides
(components, element, api-fetch, i18n, a11y, notices). Plan step 5 requires a
JavaScript build tool whose dependency tree reports no audit advisory and a
build that emits the WordPress dependency file next to every entry point.
P07 must try `@wordpress/scripts` first with `npm audit fix` and the existing
`overrides` in `package.json`; if the audit is not clean, it must use esbuild
(MIT) and define the externals list, the dependency file and the extraction of
translatable strings. No interface code, test change or shipped asset is made
in P07.

The plan and the ticket quoted 2026-12-24 figures for `@wordpress/scripts`
38.0.1 (1,197 packages, 15 advisories, 2 high). No log in the repository
produced those figures. P07 re-measured them in a temporary directory outside
the repository and records the actual numbers below.

## Decision

1. **Build tool: esbuild 0.28.2, licence MIT.** The `@wordpress/scripts`
   attempt was not clean (see Evidence), so the ticket's fallback applies.
   esbuild is invoked from a small repository-owned script
   `bin/build-admin.mjs` (added by P08) through the esbuild JavaScript API with
   one dependency-extraction plugin. No third-party WordPress esbuild plugin
   is added; the tool, its version and its licence are recorded here.
2. **Package scripts.** `package.json` gains two scripts used by P08 and P09:
   - `"build:admin": "node bin/build-admin.mjs"`
   - `"test:js": "jest"`
   `test:js` is the chosen JavaScript test runner, Jest 30.5.2 (MIT).
3. **Exact development dependency versions** (all development-only; nothing
   enters the WordPress ZIP, `.distignore` excludes `node_modules`,
   `package*.json`, `build` and `dist`):
   - `esbuild` **0.28.2** (MIT) — chosen build tool.
   - WordPress-provided runtime packages, installed by the npm tag `wp-6.9`:
     `@wordpress/a11y` **4.33.1**, `@wordpress/api-fetch` **7.33.1**,
     `@wordpress/components` **30.6.5**, `@wordpress/element` **6.33.1**,
     `@wordpress/i18n` **6.6.1**, `@wordpress/notices` **5.33.1**
     (GPL-2.0-or-later, development-only dependencies of the build/tests).
   - Peer pins required by those packages: `react` **18.3.1** and
     `react-dom` **18.3.1** (MIT). They satisfy the `^18` peers of
     `@wordpress/components` 30.6.5 and `@wordpress/notices` 5.33.1; React is
     never imported directly and is never bundled (FR P08 Out of Scope).
   - Jest stack (chosen test runner): `jest` **30.5.2**,
     `jest-environment-jsdom` **30.5.2**, `babel-jest` **30.5.2** (MIT);
     `@wordpress/jest-preset-default` **14.2.0** and
     `@wordpress/babel-preset-default` **10.4.1** (GPL-2.0-or-later,
     development-only); `@babel/core` **7.29.21** (MIT).
   - Existing `overrides` stay unchanged. Two overrides are added for the new
     tree and recorded here: `uuid` **11.1.1** (fixes GHSA-w5hq-g745-h8pq
     reached through `@wordpress/components` 30.6.5, which declares
     `uuid ^9.0.1`) and `parse5` **8.1.1** (fixes GHSA-wp8c-jm64-5g84 reached
     through `jest-environment-jsdom` 30.5.2 / `jsdom` 26.1.0). Both overrides
     are development-only; the clean-audit claim is measured on the installed
     tree with plain `npm audit`, not `--package-lock-only`.
4. **Externals list.** Every `@wordpress/*` import is mapped to a WordPress
   script handle and global; the build plugin resolves the specifier into a
   tiny `module.exports = window.wp.<global>` module, so the bundle contains
   no copy of any WordPress library. Unmapped `@wordpress/*` imports and a
   direct `react` or `react-dom` import fail the build.

   | Import specifier | Script handle | Global |
   |---|---|---|
   | `@wordpress/a11y` | `wp-a11y` | `window.wp.a11y` |
   | `@wordpress/api-fetch` | `wp-api-fetch` | `window.wp.apiFetch` |
   | `@wordpress/components` | `wp-components` | `window.wp.components` |
   | `@wordpress/element` | `wp-element` | `window.wp.element` |
   | `@wordpress/i18n` | `wp-i18n` | `window.wp.i18n` |
   | `@wordpress/notices` | `wp-notices` | `window.wp.notices` |

   `react` and `react-dom` are not in the externals map and are never imported
   directly. WordPress core registers the `react` (18.3.1.1), `react-dom` and
   `react-jsx-runtime` handles whose UMD builds set `window.React` and
   `window.ReactDOM` (WP 7.2 `wp-includes/script-loader.php:84-86,102-104`;
   WP 6.9 `wp-includes/script-loader.php:91-93,109-111`;
   `wp-includes/js/dist/vendor/react.js:13` and `react-dom.js:13`), and
   `@wordpress/element` depends on the `react`, `react-dom` and
   `wp-escape-html` handles. The plugin neither lists `react`/`react-dom` in
   the externals map nor depends on those globals: `@wordpress/element`
   (`wp-element`) is its single React instance, and the build guard rejects a
   direct `react`, `react-dom` or unmapped `@wordpress/*` import.
5. **Dependency file and stylesheet pattern.** Each entry point writes one PHP
   file next to its bundle: `assets/admin/<entry>.asset.php` (for example
   `assets/admin/index.asset.php`). Each file returns:

   ```php
   <?php
   return array(
       'dependencies' => array( 'wp-a11y', 'wp-api-fetch', 'wp-components', 'wp-element', 'wp-i18n', 'wp-notices' ),
       'version' => '<12-hex content hash of the emitted .js and .css files>',
   );
   ```

   `dependencies` is the sorted list of the six handles from the externals
   map; keeping all six gives every build the same WordPress dependency
   contract, and unused handles are harmless. `version` is a content hash of
   the built script and stylesheet. `bin/build-admin.mjs` also copies
   `resources/admin/index.css` to `assets/admin/index.css` byte for byte, so
   the built stylesheet stays deterministic and its selectors stay scoped
   inside `.xnetvn-*`. The bundle files, their `.asset.php` files and the
   copied stylesheet under `assets/admin/` are committed; P08 registers the
   built `index.js` and `index.css` with the dependencies and version from
   `index.asset.php` on the React shell screens, and its integration test
   reads every `assets/admin/*.asset.php` and asserts every listed handle is
   registered. P08 also checks that a rebuild reproduces the committed output
   byte for byte in the tooling CI job.
6. **Translatable-string extraction.** Keep WP-CLI's `wp i18n make-pot`
   (already used by `bin/make-pot.sh`) as the single extractor. It scans PHP
   and JavaScript (`__`, `_x`, `_n`, `sprintf` translator comments) and always
   skips `*.min.js`. In P08 the exclude list adds only
   `resources/admin/**/*.test.js`; `resources/admin` and `assets` stay
   included until P09 removes the legacy admin script and stylesheet. After
   P09 the exclude list skips both `resources/admin/**/*.test.js` and the
   generated `assets` directory, so every live admin string is extracted from
   the `resources/admin/` sources and the built bundle is not scanned twice.
   Amended 2027-01-01: `assets` is scanned again. WordPress finds the script
   translation file by the path of the enqueued bundle, so a template without
   `assets/admin/index.js` references left every admin screen untranslated.
   Each string now references both its source and the bundle, and
   `tests/Unit/Tooling/ScriptTranslationReferencesTest.php` fails otherwise.
   The command below is the original spike command, kept as a record; the
   current one is in `bin/make-pot.sh` (POT generated with 4 strings):

   ```bash
   wp i18n make-pot . languages/xnetvn-agent-hub-wp.pot \
     --slug=xnetvn-agent-hub-wp --domain=xnetvn-agent-hub-wp \
     --exclude=vendor,node_modules,assets,tests,bin,.local,docs,resources/admin/**/*.test.js
   ```

   Built files must not use a `.min.js` name, because the extraction tool
   skips them.
7. **Reason.** `@wordpress/scripts` 38.0.1 is GPL-2.0-or-later and, after
   `npm install --ignore-scripts`, `npm audit fix --ignore-scripts` and the
   existing `overrides`, still reported 17 advisories (3 low, 8 moderate,
   6 high) on the installed tree; fixing them requires `--force`/breaking
   version changes, and lowering the audit scope or threshold is out of
   scope. esbuild (MIT) gives the required bundle, externals and dependency
   file with a small development-only tree whose installed tree reports
   `found 0 vulnerabilities` under plain `npm audit` and under
   `npm audit --package-lock-only`. Host measured: Node v24.18.0, npm 12.2.3.

## Evidence (P07, temporary directory outside the repository)

Spike directory `/tmp/opencode/p07-spike/` (not committed); evidence copies
under
`/home/udev/xdev/projects/githubcom/wordpress/xnetvn-agent-hub-wp/.local/docs/reports/audit/2026/12/2026-12-24_14-00_wporg-remediation/p07-logs/`.

### Attempt 1 — `@wordpress/scripts` 38.0.1 (GPL-2.0-or-later), rejected

- Installed in `/tmp/opencode/p07-spike/spike` from copies of root
  `package.json` and `package-lock.json` with install scripts off
  (`npm install --ignore-scripts`), with `@wordpress/scripts` 38.0.1 and the
  six `@wordpress/*` `wp-6.9` packages, `react`/`react-dom` 18.3.1 pins and
  the Jest stack; the existing `overrides` unchanged.
- Package count: `added 1699 packages` (`npm ls --all` exit 0; 1,700
  `npm ls --all --parseable` entries including the root; 967 top-level
  `node_modules` directories; lockfile 1,730 `node_modules/` entries).
- `npm audit fix --ignore-scripts` exit 1; plain `npm audit` after it:
  **17 vulnerabilities (3 low, 8 moderate, 6 high)**; `npm audit` exit 1.
  Fixes require `npm audit fix --force` and downgrades/upgrades of the pinned
  packages (for example `@wordpress/scripts@35.0.0`,
  `@wordpress/components@45.2.1`, `jest-environment-jsdom@30.4.1`), which is
  not allowed and not clean. Logs: `p07-logs/scripts-attempt/`.
- Additional finding recorded: in `@wordpress/scripts` 38.x the
  `test-unit-js` script runs Vitest 5, not Jest; the Jest path is
  `wp-scripts test-unit-jest`, a maintenance adapter, so P08 would inherit a
  toolchain that is migrating away from the ticket's chosen Jest runner.

### Attempt 2 — esbuild 0.28.2 (MIT), chosen

- Directory `/tmp/opencode/p07-spike/spike-esbuild`; copies of root
  `package.json` and `package-lock.json`; install scripts off; exact pins as
  in Decision 3; existing `overrides` plus `uuid` 11.1.1 and `parse5` 8.1.1.
- `npm install --ignore-scripts --no-audit --no-fund`: `added 864 packages in
  26s`; audit immediately after: `found 0 vulnerabilities`.
- Exact AC-001 check run after `rm -rf node_modules assets` in that directory:

  ```text
  npm ci --ignore-scripts && npm ls --all && npm run build:admin && test -n "$(ls assets/admin)" && npm audit
  ```

  Result: exit code 0; `npm ls --all` exit 0; `npm ci --ignore-scripts`
  reported `added 864 packages, and audited 865 packages`; `npm run
  build:admin` wrote `assets/admin/index.js` and
  `assets/admin/index.asset.php` (non-empty `assets/admin`); plain `npm audit`
  printed `found 0 vulnerabilities`. `npm audit --package-lock-only` also
  exited 0 with `found 0 vulnerabilities`. Logs:
  `p07-logs/esbuild-spike/esbuild-ac001.log`,
  `esbuild-install.log`, `esbuild-audit-1.log`,
  `esbuild-audit-lock-only.log`.
- `npm run test:js -- --runInBand`: `Test Suites: 1 passed, 1 total; Tests: 1
  passed, 1 total` (Jest, not Vitest). Log:
  `p07-logs/esbuild-spike/esbuild-test-js-1.log`.
- Generated dependency file `assets/admin/index.asset.php` returned
  `dependencies => ['wp-a11y', 'wp-api-fetch', 'wp-components',
  'wp-element', 'wp-i18n', 'wp-notices']` and `version =>
  'e1b1c00d732f'`; the bundle has no bundled React or WordPress library.
- Handles verified on WordPress 6.9 (lab `wp69`, namespace
  `xnetvn-agent-hub-wp`): `wp-a11y OK`, `wp-api-fetch OK`, `wp-components
  OK`, `wp-element OK`, `wp-i18n OK`, `wp-notices OK` (log
  `p07-logs/ac002-wp69-handles.log`).
- Handles verified against official `wordpress-7.2.zip` downloaded from
  wordpress.org (`md5 5207d4ff716330a6edff7225007a19ae`, WordPress `7.2`):
  AC-002 loop exit 0 with no `MISSING` line; all six handles found in
  `wordpress/wp-includes/assets/script-loader-packages.php` (`a11y.js`,
  `api-fetch.js`, `components.js`, `element.js`, `i18n.js`, `notices.js`).
  Logs `p07-logs/ac002-wp72-handles.log` (empty = no missing) and
  `p07-logs/ac002-wp72-summary.log`; `wp71` (7.1.2) is not a substitute.
- Translatable strings: `wp i18n make-pot` generated the POT with the four
  spike strings from `resources/admin/index.js` (log
  `p07-logs/esbuild-spike/make-pot.log`, `spike.pot`).
- Node v24.18.0, npm 12.2.3; spike sources and build script copied to
  `p07-logs/esbuild-spike/` for the P08 implementer to copy, not to ship.

### P08 implementation (2026-12-26)

- `bin/build-admin.mjs` keeps the six-entry externals map, rejects direct
  `react`/`react-dom` and unmapped `@wordpress/*` imports, emits
  `assets/admin/index.js` and `assets/admin/index.asset.php` (six sorted
  handles plus a hash of script and stylesheet) and copies
  `resources/admin/index.css` to `assets/admin/index.css`.
- The React shell, Overview, Tools and Help screens live in `resources/admin/`
  and are registered as handle `xnetvn-agent-hub-wp-admin-app`. Keys, Activity,
  Settings and the profile screens keep the earlier readable admin script and
  stylesheet pair (without the `.min` siblings) until P09 replaces them.
- The previous minified admin asset pair and its helper script are deleted.
  Packaging copies `resources` through `.distignore` (test files excluded) and
  `bin/verify-zip.sh` requires `resources/admin` and `assets/admin`; the CI
  `tooling` job rebuilds the bundle and fails on a diff under `assets/admin`.
- `GET /status` gains `enabled`, `has_eligible_account`, `active_key_count`
  and `has_used_key`. The ticket wording "the current user's delegation
  eligibility" cannot be true for any `/status` caller because every caller
  holds site management, which `DelegationEligibility` always denies as a
  protected account; `has_eligible_account` is therefore computed as "at
  least one bounded candidate account on this site passes
  `DelegationEligibility::check()`", which lets the Overview checklist show
  the item open and done from real state. The candidate window is the first
  100 account IDs in ascending order (or up to 100 per role when an override
  list is configured), so on a site with more than 100 candidates an eligible
  account outside the window can leave the field false; the field is a status
  hint, not an exhaustive account audit.

### P09 implementation (2026-12-26)

- Keys, the profile keys section, Activity and Settings move into the same
  `resources/admin/` React application (FR_v1.0_2026-12-24_02). The profile
  section mounts the bare Keys component without the management shell or the
  `/status` read; the other views render inside `Shell`.
- The one-time key dialog uses the `@wordpress/components` Modal with
  `shouldCloseOnClickOutside=false`, `shouldCloseOnEsc=false` and
  `isDismissible=false`; only "I have saved the key" closes it, and closing,
  `pagehide` or a failed request clears the key and password from state and the
  page. A lost create or rotate response is never resent and shows the fixed
  uncertain-result sentence.
- Settings renders grouped cards for the 24 stored settings through native
  labeled controls and saves via `PUT /settings` with the cookie nonce;
  `options.php` is no longer used. `PUT /settings` answers 400 with
  `data.params` keyed by setting name and never the submitted value, backed
  by `SettingsValidationException` and covered for all six list settings at
  both the schema and service layers. Unsaved changes warn before leaving.
- The legacy admin script and stylesheet are deleted; the old minified pair
  and helper were already gone. `bin/verify-zip.sh` and the packaging fixture
  require the built files under `assets/admin/`, and `bin/make-pot.sh` excludes
  the generated `assets` directory while `resources/admin/` stays scanned. (Superseded 2027-01-01: see decision 6.)

## Consequences

- P08 and P09 add the pins, the two overrides, the `build:admin`/`test:js`
  scripts and `bin/build-admin.mjs`; P09 removes the legacy admin script and
  stylesheet and adds the `assets` exclusion to `bin/make-pot.sh` after the
  screens move. (Superseded 2027-01-01: see decision 6.)
- The admin bundle never bundles React or a library WordPress already
  provides; every WordPress package import maps to a `wp-*` handle listed in
  `assets/admin/<entry>.asset.php`.
- The CI audit (`.github/workflows/dependency-audit.yml`) stays at plain
  `npm audit --package-lock-only` with no scope or threshold change; plain
  `npm audit` on the installed tree must stay at 0 vulnerabilities.
- Development-only dependencies stay out of the WordPress ZIP; the build
  output, its dependency file and the copied stylesheet under `assets/admin/`
  ship in the ZIP and are rebuilt and verified by CI.
- A future migration to Vitest or a newer `@wordpress/scripts` is a separate
  decision and requires a new clean-audit measurement.

## Rollback

The P07 work made no repository change; its spike and evidence stay outside
the repository. P08's repository changes are on its feature branch and roll
back with a revert of that branch: the build script, pins, lockfile, copied
build output, packaging/CI edits and React screens leave together, and the
deleted minified files and their helper script return with the revert. No
stored data changes.
