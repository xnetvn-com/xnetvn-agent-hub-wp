# Plugin Check acceptance

Plugin Check 2.1.0 was installed from WordPress.org on 2026-10-04. Run checks against the installed production ZIP rather than development scratch containing downloaded upstream distributions. Source quality is covered independently by WPCS, PHPCompatibility, PHPStan and tests.

Initial package findings: languages/.gitkeep is a forbidden hidden file; the community Code of Conduct is unnecessary release metadata; Tested up to 6.9 is below the current stable series. The release exclusion list now removes .gitkeep and CODE_OF_CONDUCT.md. Real integration tests passed on WordPress 6.9 and 7.1.2 before setting Tested up to 7.1 (the readme header uses the major series, without a patch component).

Naming warnings remain visible and are not suppressed: the recorded runs used the earlier product title and counted the `wordpress` term. The frozen name xNetVN Agent Hub WP removes that term, but `wp` in the name, readme and slug is still an expected warning that the Task 6 rerun must reconfirm; it has not been observed under the new name. The checker's source explicitly documents wp as allowed but warned. Guideline 17 prohibits another project's trademark as a sole or initial slug term; the fixed slug starts with xnetvn. This evidence does not establish trademark permission or WordPress.org approval. Keep the owner-approved name and slug; directory review remains an external release gate. Revisit if the directory reviewers require a change.

The bootstrap does not call load_plugin_textdomain. Interface strings are translated only at their display hook and use the fixed text domain; installed-package checking is the acceptance evidence for U8. No manual text-domain loader is introduced for a WordPress.org-targeted plugin.

The 2026-10-05 packaged checkpoint was activated with production-only vendor files in a separate WordPress 7.1.2 installation. Plugin Check 2.1.0 reported 0 errors and 21 visible warnings: 12 input/unslash findings, 6 uninstall database findings and 3 naming findings. Exact bearer/socket/origin inputs are validated without general text rewriting; metadata is bounded/redacted before persistence. Uninstall uses prepared owned-table/options queries and WordPress deletion APIs rather than caching a removal snapshot. These findings remain visible for reviewer assessment; the static style/security checks and independent source review are separate evidence. This report is not WordPress.org approval or full M1 acceptance.

## Recorded 2026-11-04 warnings

The 2026-11-04 packaged run used Plugin Check 2.1.0 on the release ZIP built by `composer build` and reported 0 errors and 23 warnings. That run predates the display-name rename, so its naming warnings describe the earlier title. Every class is recorded below; all 23 remain visible in the report.

| Finding | Count | Disposition |
|---|---|---|
| `WordPress.Security.ValidatedSanitizedInput` unslash/sanitize | 12 | Exact bearer, socket and Origin inputs are validated without general text rewriting; `HTTP_USER_AGENT` and audit IP/UA values are bounded before use. Change only where a behavior test proves the change is safe; otherwise keep the warning visible with this evidence. |
| `WordPress.DB.*` direct queries in `uninstall.php` | 6 | Confined to uninstall; plugin-owned tables, options and user meta are removed with prepared queries and WordPress deletion APIs. Keep visible. |
| `WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude` | 2 | False positives: `src/Abilities/Packs/Taxonomy/TaxonomySchemas.php:161` and `src/Abilities/Packs/Users/UserSchemas.php:264` are schema property definitions, not `get_posts()` calls. Keep visible with this line evidence. |
| `trademarked_term` | 3 | The recorded three warnings come from the earlier title, which contained the `wordpress` term. After the rename, the expected warning is `wp` in the name, readme and slug; the Task 6 rerun must reconfirm it, because that warning has not been observed under the frozen name yet. `wp` is allowed but warned; record it and do not suppress it. The slug remains `xnetvn-agent-hub-wp`, and WordPress.org review may still raise the term. |

The package runner installs Plugin Check from WordPress.org when the isolated package site does not carry it, then requires version 2.2.0 and refuses any other version until that version is recorded and reviewed. Reproduce the check with:

```bash
python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" sync
python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec toolbox -- bash -lc 'cd /work && composer build && XNETVN_PACKAGE_BACKUP_PATH=<backup> XNETVN_PACKAGE_BACKUP_SHA256=<sha256> bash infra/remote/check-package.sh /work/dist/xnetvn-agent-hub-wp-1.0.0.zip wp69'
python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec toolbox -- bash -lc 'cd /work && XNETVN_PACKAGE_BACKUP_PATH=<backup> XNETVN_PACKAGE_BACKUP_SHA256=<sha256> bash infra/remote/check-package.sh /work/dist/xnetvn-agent-hub-wp-1.0.0.zip wp71'
```

Run WordPress 6.9 first, then 7.2. The second argument selects the core copy and the isolated table prefix: `wp69` copies the WordPress 6.9 site core, and `wp71` copies the WordPress 7.2 core of the toolbox image. Omitting it defaults to `wp71` for compatibility. The runner prints both core versions and stops when one is not the expected version.

This record is not WordPress.org approval.

Official sources, verified 2026-10-04:
- https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/
- https://developer.wordpress.org/plugins/wordpress-org/how-your-readme-txt-works/
- https://wordpress.org/plugins/plugin-check/
- https://developer.wordpress.org/plugins/internationalization/how-to-internationalize-your-plugin/

## Plugin Check 2.2.0 and WordPress 7.2

On 2026-12-17, the official WordPress.org plugin information API reported version `2.2.0`, `requires` `6.3`, `tested` `7.0.9`, `requires_php` `7.4`, and download URL https://downloads.wordpress.org/plugin/plugin-check.2.2.0.zip; the download URL returned HTTP 200. The lab package checker pin in `infra/remote/check-package.sh` now requires version 2.2.0 and refuses any other version. The dated Plugin Check 2.1.0 records above remain the history of those runs. The section "Recorded 2027-01-02 warnings" holds the first packaged run under 2.2.0.

WordPress 7.2 compatibility was proved before setting `Tested up to: 7.2`. On 2026-12-17, on frozen main commit `6d11fc5c7fa78218047b9553fc3f81c08b20de8e`, the integration suite passed with `XNETVN_TEST_MULTISITE=0` (531 tests, 11483 assertions, 20 skipped) and `XNETVN_TEST_MULTISITE=1` (531 tests, 11660 assertions, 1 skipped); both runs exited 0 and `wp core version` printed `7.2` before and after each run.

Official sources, verified 2026-12-17:
- https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request%5Bslug%5D=plugin-check
- https://downloads.wordpress.org/plugin/plugin-check.2.2.0.zip

## Strict evaluation of the report

`infra/remote/check-package.sh` asks Plugin Check for `strict-json` with the fields `file,line,column,type,code,message` and passes the report to `bin/check-plugin-check-report.py`. Every error stops the run. Each group of warnings with the same file and code needs one entry in `infra/remote/plugin-check-allowed-warnings.json` with the same count and a reviewed reason. An empty report, text around the report, another count and an entry without a matching warning also stop the run. `composer check:plugin-check` runs the self-test of the parser.

Plugin Check 2.2.0 enables its runtime checks only when `plugin check` directly follows `wp` on the command line; with an option before it, the checks are left out without a message. The runner puts the options last and first requests one runtime check, which fails when runtime checks are off. Earlier lab runs of this script had the options first, so by the checker source they covered the static checks only.

The warning list was empty for the first run, so that run was rejected as intended. Its groups were reviewed against the source and then entered with a reason each.

## Recorded 2027-01-02 warnings

On 2027-01-02, the release ZIP built from commit `df587e1a45a4deecaf3b99b66fb7e05067e8664f` (sha256 `affb48224d19528aee1e528256bb6b64ba6e22057db3663c74ab19afc2135de4`) was checked with Plugin Check 2.2.0, static and runtime checks, on WordPress 6.9 and WordPress 7.2. Both runs reported 0 errors and the same 25 warnings in 17 groups. The runtime checks added no warning.

| Finding | Count | Disposition |
|---|---|---|
| `WordPress.Security.ValidatedSanitizedInput` unslash/sanitize | 11 | `AuditLogger.php` 2, `Authenticator.php` 3, `HeaderExtractor.php` 2, `KeyService.php` 2, `RouteGate.php` 2. IP address and Origin are validated, the user agent is limited and redacted, and the credential is compared exactly. |
| `WordPress.DB.*` in `uninstall.php` | 8 | Three prepared statements are counted as direct and uncached queries; the other two findings are the table removal and a bounded user meta query. |
| `src/Persistence/StoredOption.php` database read | 2 | One prepared read confirms that an option is really missing. |
| `WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude` | 1 | False positive: a schema property in `TaxonomySchemas.php`, not a query argument. |
| `trademarked_term` | 3 | `wp` in the plugin name (main file and readme) and in the slug. |

The `trademarked_term` message says that `wp` cannot be used at all, while the source of the same checker lists `wp` as allowed with a warning and reports it as a warning. The name and the slug stay as the owner approved them. The directory reviewers decide, and this record does not predict their answer.

The exact entries are in `infra/remote/plugin-check-allowed-warnings.json`. This run is not WordPress.org approval.

## Identity of an MCP request

`src/` calls `wp_set_current_user` in one place, `rest_result()` in `src/Auth/Authenticator.php`, on the `rest_authentication_errors` filter. The call is limited to the MCP route: the method returns the earlier result unchanged when `RouteMatcher::is_mcp_route()` is false or when another check has already refused the request. WordPress may have cached a user from a login cookie before this point, so the method replaces that user with the verified owner of the bearer key, or with user 0 when the key is refused.

The identity lasts for this request only. The plugin creates no login cookie and no session: invariant `INV-011` in `bin/check-repo-invariants.sh` rejects a call of `wp_set_auth_cookie` or `wp_signon` in `src/`. `test_identity_is_reset_after_failure` in `tests/Integration/AuthenticatorTest.php` covers the change from an accepted key to a revoked one.
