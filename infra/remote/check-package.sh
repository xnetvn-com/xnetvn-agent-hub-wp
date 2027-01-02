#!/usr/bin/env bash
# Validate the release artifact on an isolated, CLI-only WordPress test installation.
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote test container required.\n' >&2; exit 2; }
cd /work
archive="${1:-/work/dist/xnetvn-agent-hub-wp-1.0.0.zip}"
site="${2:-wp71}"
case "$site" in
  wp69|wp71) ;;
  *) printf 'Usage: %s <archive> [wp69|wp71]\n' "$0" >&2; exit 2 ;;
esac
[[ -f "$archive" && ! -L "$archive" ]] || { printf 'Package archive is unavailable.\n' >&2; exit 2; }
bash /work/bin/verify-zip.sh "$archive"
site_path="/work/.local/package-site-$site"
ms_path="/work/.local/package-ms-$site"
[[ "$site_path" != '/work/.local/package-site-' && ! -L "$site_path" ]] || { printf 'Unexpected package site path.\n' >&2; exit 2; }
[[ "$ms_path" != '/work/.local/package-ms-' && ! -L "$ms_path" ]] || { printf 'Unexpected package multisite path.\n' >&2; exit 2; }
package_prefix="package_${site}_"
ms_prefix="package_ms_${site}_"
state_file="/work/.local/package-lifecycle-${site}.state.json"
output_json="/work/.local/package-lifecycle-${site}.json"
[[ ! -L "$state_file" && ! -L "$output_json" ]] || { printf 'Unexpected package lifecycle output symlink.\n' >&2; exit 2; }
plugin_check_report="/work/.local/package-plugin-check-${site}.report"
plugin_check_summary="/work/.local/package-plugin-check-${site}.summary.json"
[[ ! -L "$plugin_check_report" && ! -L "$plugin_check_summary" ]] || { printf 'Unexpected Plugin Check output symlink.\n' >&2; exit 2; }
# An old report must never stand in for a run that stops before it writes one.
rm -f -- "$state_file" "$output_json" "$plugin_check_report" "$plugin_check_summary"
tested_commit=''
if [[ -f /work/.local/sync-revision && ! -L /work/.local/sync-revision ]]; then
  tested_commit="$(tr -d '[:space:]' < /work/.local/sync-revision)"
fi
[[ "$tested_commit" =~ ^[0-9a-f]{40}$ ]] || { printf 'The synced source revision stamp is unavailable.\n' >&2; exit 2; }
backup_path="${XNETVN_PACKAGE_BACKUP_PATH:-}"
backup_sha256="${XNETVN_PACKAGE_BACKUP_SHA256:-}"
if [[ -z "$backup_path" || ! "$backup_sha256" =~ ^[0-9a-f]{64}$ ]]; then
  printf 'Pass XNETVN_PACKAGE_BACKUP_PATH and XNETVN_PACKAGE_BACKUP_SHA256 of the database backup taken before this run.\n' >&2
  exit 2
fi
# Both fixtures use one core source, so one run proves one WordPress version.
# wp71 uses the WordPress 7.2 core of the toolbox image; the shared site stays as it is.
core_source="/sites/$site"
expected_core='6.9'
if [[ "$site" == 'wp71' ]]; then
  expected_core='7.2'
  core_source="$(python3 - /work/tests/Fixtures/wp72-core.json <<'PY'
import json, sys
with open(sys.argv[1], 'r', encoding='utf-8') as fh:
    print(json.load(fh)["core_dir"])
PY
)"
  [[ "$core_source" == '/opt/wp-core/7.2' ]] || { printf 'Unexpected WordPress 7.2 core directory.\n' >&2; exit 2; }
fi
[[ -d "$core_source/wp-includes" && ! -L "$core_source" ]] || { printf 'WordPress core source is unavailable: %s\n' "$core_source" >&2; exit 2; }
require_core_version() {
  local label="$1" version="$2"
  printf '%s core version: %s\n' "$label" "$version"
  [[ "$version" == "$expected_core" ]] || { printf 'Unexpected core version %s (expected %s).\n' "$version" "$expected_core" >&2; exit 2; }
}
mkdir -p "$site_path/wp-content/plugins" "$site_path/wp-content/mu-plugins"
# An earlier run may have left the core of another version in this owned fixture.
for core_dir in "$site_path/wp-admin" "$site_path/wp-includes"; do
  [[ ! -L "$core_dir" ]] || { printf 'Unexpected package core symlink.\n' >&2; exit 2; }
  if [[ -d "$core_dir" ]]; then
    rm -r -- "$core_dir"
  fi
done
# Copy core only; do not reuse browser-site configuration, plugins or database tables.
rsync -a --exclude=wp-content --exclude=wp-config.php "$core_source/" "$site_path/"
rsync -a "$core_source/wp-content/themes/" "$site_path/wp-content/themes/"
core_version="$(wp --allow-root --path="$site_path" core version)"
require_core_version 'Single-site' "$core_version"
cat > "$site_path/wp-config.php" <<'PHP'
<?php
define('DB_NAME', getenv('WORDPRESS_DB_NAME'));
define('DB_USER', getenv('WORDPRESS_DB_USER'));
define('DB_PASSWORD', getenv('RTL_DB_PASSWORD'));
define('DB_HOST', getenv('WORDPRESS_DB_HOST'));
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('WP_ENVIRONMENT_TYPE', 'local');
define('WP_DEBUG', true);
define('WP_DEBUG_DISPLAY', false);
define('WP_DEBUG_LOG', __DIR__ . '/debug.log');
define('DISABLE_WP_CRON', true);
$table_prefix = 'package_site_';
if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }
require_once ABSPATH . 'wp-settings.php';
PHP
sed -i "s/package_site_/${package_prefix}/" "$site_path/wp-config.php"
chmod 600 "$site_path/wp-config.php"
cat > "$site_path/wp-content/mu-plugins/mail-sink.php" <<'PHP'
<?php
add_filter('pre_wp_mail', static function () { return true; });
PHP
cli=(wp --allow-root --path="$site_path")
if ! "${cli[@]}" core is-installed >/dev/null 2>&1; then
  "${cli[@]}" core install --url=https://example.test --title='Isolated package validation' --admin_user=admin --admin_password="$(openssl rand -hex 24)" --admin_email=admin@example.test --skip-email
fi
# The fixture keeps its tables between runs, so they may belong to an older core.
"${cli[@]}" core update-db
cp -a "/sites/$site/wp-content/plugins/mcp-adapter" "$site_path/wp-content/plugins/"
# Install the official WordPress.org checker when this lab site does not carry it.
if [[ -d "/sites/$site/wp-content/plugins/plugin-check" ]]; then
  cp -a "/sites/$site/wp-content/plugins/plugin-check" "$site_path/wp-content/plugins/"
fi
if [[ ! -d "$site_path/wp-content/plugins/plugin-check" ]]; then
  "${cli[@]}" plugin install plugin-check --activate
fi
# Pin the checker for this release; a newer version must be recorded and reviewed first.
plugin_check_version="$("${cli[@]}" plugin list --name=plugin-check --field=version)"
printf 'Plugin Check version: %s\n' "$plugin_check_version"
if [[ "$plugin_check_version" != '2.2.0' ]]; then
  printf 'Unexpected Plugin Check version %s (expected 2.2.0); record the new version and rerun.\n' "$plugin_check_version" >&2
  exit 2
fi
package_plugin="$site_path/wp-content/plugins/xnetvn-agent-hub-wp"
[[ ! -L "$package_plugin" ]] || { printf 'Unexpected package fixture symlink.\n' >&2; exit 2; }
package_log="$site_path/debug.log"
[[ ! -L "$package_log" ]] || { printf 'Unexpected package log symlink.\n' >&2; exit 2; }
helper_file="$site_path/xnetvn-package-helper.php"
token_file="$site_path/xnetvn-package-token"
ms_helper_file="$ms_path/xnetvn-package-helper.php"
ms_token_main="$ms_path/xnetvn-package-token-main"
ms_token_child="$ms_path/xnetvn-package-token-child"
ms_manifest_file="$ms_path/xnetvn-package-ms-manifest"
archive_sha256="$(sha256sum "$archive" | awk '{print $1}')"
shared_plugin="/sites/$site/wp-content/plugins/xnetvn-agent-hub-wp"
fingerprint_shared_site() {
  if [[ ! -d "$shared_plugin" || -L "$shared_plugin" ]]; then
    printf 'missing\n'
    return 0
  fi
  local src_count main_sum uninstall_sum
  src_count="$(find "$shared_plugin/src" -type f | wc -l | tr -d ' ')"
  main_sum="$(sha256sum "$shared_plugin/xnetvn-agent-hub-wp.php" | awk '{print $1}')"
  uninstall_sum="$(sha256sum "$shared_plugin/uninstall.php" | awk '{print $1}')"
  printf '%s|%s|%s\n' "$src_count" "$main_sum" "$uninstall_sum"
}
shared_site_before="$(fingerprint_shared_site)"
if [[ "$shared_site_before" == 'missing' ]]; then
  printf 'Shared site plugin directory is missing before package checks.\n' >&2
  exit 2
fi

json_set() {
  local key="$1" value="$2" kind="${3:-json}"
  python3 - "$state_file" "$key" "$value" "$kind" <<'PY'
import json, os, sys
path, key, raw, kind = sys.argv[1:5]
data = {}
if os.path.isfile(path) and not os.path.islink(path):
    with open(path, 'r', encoding='utf-8') as fh:
        try:
            loaded = json.load(fh)
            if isinstance(loaded, dict):
                data = loaded
        except Exception:
            data = {}
if kind == 'json':
    value = json.loads(raw)
elif kind == 'bool':
    value = raw == 'true'
elif kind == 'int':
    value = int(raw)
else:
    value = raw
parts = key.split('.')
target = data
for part in parts[:-1]:
    if not isinstance(target.get(part), dict):
        target[part] = {}
    target = target[part]
target[parts[-1]] = value
tmp = path + '.tmp.' + str(os.getpid())
with open(tmp, 'w', encoding='utf-8') as fh:
    json.dump(data, fh, ensure_ascii=True, separators=(',', ':'))
    fh.write('\n')
os.chmod(tmp, 0o600)
os.replace(tmp, path)
PY
}

json_get() {
  local key="$1"
  python3 - "$state_file" "$key" <<'PY'
import json, sys
path, key = sys.argv[1:3]
with open(path, 'r', encoding='utf-8') as fh:
    data = json.load(fh)
value = data
for part in key.split('.'):
    value = value[part]
if isinstance(value, bool):
    print('true' if value else 'false')
elif isinstance(value, (dict, list)):
    print(json.dumps(value, ensure_ascii=True, separators=(',', ':')))
else:
    print(value)
PY
}

json_set 'suite' 'package-lifecycle' 'string'
json_set 'site' "$site" 'string'
json_set 'tested_commit' "$tested_commit" 'string'
json_set 'archive_sha256' "$archive_sha256" 'string'
json_set 'plugin_check_version' "$plugin_check_version" 'string'
json_set 'core_version' "$core_version" 'string'
json_set 'backup_path' "$backup_path" 'string'
json_set 'backup_sha256' "$backup_sha256" 'string'

write_package_helper() {
  local target="$1"
  [[ ! -L "$target" ]] || { printf 'Unexpected package helper symlink.\n' >&2; exit 2; }
  cat > "$target" <<'PHP'
<?php
/**
 * Isolated package lifecycle helper used only inside the owned package fixtures.
 */
defined('ABSPATH') || exit;
if ('1' !== getenv('XNETVN_RTL') || !in_array(wp_get_environment_type(), array('local', 'development'), true)) {
	exit(2);
}

/**
 * Canonicalize arrays for a stable settings digest.
 *
 * @param mixed $value Value.
 * @return mixed
 */
function xnetvn_package_canonical(mixed $value): mixed {
	if (!is_array($value)) {
		return $value;
	}
	if (!array_is_list($value)) {
		ksort($value);
	}
	foreach ($value as $key => $item) {
		$value[$key] = xnetvn_package_canonical($item);
	}
	return $value;
}

/**
 * Count owned plugin state for the current blog only.
 *
 * @return array<string,mixed>
 */
function xnetvn_package_counts_site(): array {
	global $wpdb;
	$hooks = array(
		'xnetvn_agent_hub_wp_purge_audit',
		'xnetvn_agent_hub_wp_purge_audit_backlog',
		'xnetvn_agent_hub_wp_notify_expiring_keys',
		'xnetvn_agent_hub_wp_notify_expiring_keys_batch',
	);
	$plugin_tables = array(
		$wpdb->prefix . 'xnetvn_agent_hub_wp_keys',
		$wpdb->prefix . 'xnetvn_agent_hub_wp_audit',
	);
	$tables = array();
	foreach ($plugin_tables as $table) {
		$found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
		if ($table === $found) {
			$tables[] = $table;
		}
	}
	$like = $wpdb->esc_like('xnetvn_agent_hub_wp_') . '%';
	$options = $wpdb->get_col($wpdb->prepare('SELECT option_name FROM %i WHERE option_name LIKE %s ORDER BY option_name', $wpdb->options, $like));
	$cron = get_option('cron', array());
	$cron_count = 0;
	if (is_array($cron)) {
		foreach ($cron as $entries) {
			if (!is_array($entries)) {
				continue;
			}
			foreach ($entries as $hook => $events) {
				if (is_string($hook) && in_array($hook, $hooks, true) && is_array($events)) {
					$cron_count += count($events);
				}
			}
		}
	}
	$keys = in_array($plugin_tables[0], $tables, true) ? (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $plugin_tables[0])) : 0;
	$audit = in_array($plugin_tables[1], $tables, true) ? (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $plugin_tables[1])) : 0;
	$settings = get_option('xnetvn_agent_hub_wp_settings', null);
	$digest = null;
	if (is_array($settings)) {
		$digest = hash('sha256', wp_json_encode(xnetvn_package_canonical($settings)));
	}
	$log_lines = 0;
	$log_file = ABSPATH . 'debug.log';
	if (is_file($log_file) && !is_link($log_file)) {
		$lines = file($log_file, FILE_IGNORE_NEW_LINES);
		foreach (is_array($lines) ? $lines : array() as $line) {
			if (false !== stripos((string) $line, 'xnetvn')) {
				++$log_lines;
			}
		}
	}
	return array(
		'prefix'          => $wpdb->prefix,
		'tables'          => count($tables),
		'table_names'     => $tables,
		'options'         => count($options),
		'option_names'    => array_values((array) $options),
		'cron'            => $cron_count,
		'keys'            => $keys,
		'audit'           => $audit,
		'settings_digest' => $digest,
		'log_lines'       => $log_lines,
	);
}

/**
 * Count owned plugin state for every site in the network.
 *
 * @return array<string,mixed>
 */
function xnetvn_package_counts_network(): array {
	$blogs = array();
	$total = array('tables' => 0, 'options' => 0, 'cron' => 0, 'keys' => 0, 'audit' => 0);
	$sites = get_sites(array('fields' => 'ids', 'number' => 100, 'orderby' => 'id', 'order' => 'ASC'));
	foreach ((array) $sites as $blog_id) {
		switch_to_blog((int) $blog_id);
		try {
			$counts = xnetvn_package_counts_site();
			$counts['blog_id'] = (int) $blog_id;
			$blogs[] = $counts;
			foreach ($total as $key => $unused) {
				$total[$key] += (int) $counts[$key];
			}
		} finally {
			restore_current_blog();
		}
	}
	$root = xnetvn_package_counts_site();
	return array(
		'blogs'      => $blogs,
		'tables'     => $total['tables'],
		'options'    => $total['options'],
		'cron'       => $total['cron'],
		'keys'       => $total['keys'],
		'audit'      => $total['audit'],
		'log_lines'  => $root['log_lines'],
	);
}

/**
 * Create one seeded key, one audit row and optionally owned cron events.
 *
 * @return array<string,mixed>
 */
function xnetvn_package_seed(): array {
	global $wpdb;
	$delete = '1' === getenv('XNETVN_PACKAGE_DELETE');
	$settings = new \XNetVN\AgentHubWP\Persistence\WpSiteSettings();
	$settings->update(array('enabled' => true, 'delete_data_on_uninstall' => $delete));
	$login = (string) getenv('XNETVN_PACKAGE_KEY_USER');
	if ('' === $login) {
		$login = 'p11pkgkey';
	}
	$user = get_user_by('login', $login);
	if (false === $user) {
		$user_id = wp_create_user($login, wp_generate_password(48, true, true), $login . '@example.test');
		if (is_wp_error($user_id)) {
			return array('ok' => false, 'error' => 'user_create');
		}
		$user = get_user_by('id', (int) $user_id);
	}
	if (false === $user) {
		return array('ok' => false, 'error' => 'user_lookup');
	}
	$user->set_role('editor');
	$clock = new \XNetVN\AgentHubWP\Support\SystemClock();
	$pepper = (new \XNetVN\AgentHubWP\Auth\PepperStore())->current();
	$generated = (new \XNetVN\AgentHubWP\Auth\KeyGenerator())->generate();
	$repo = new \XNetVN\AgentHubWP\Persistence\WpdbKeyRepository($wpdb, $clock);
	$key = $repo->insert(
		$generated->id,
		(int) $user->ID,
		'Package lifecycle key',
		new \XNetVN\AgentHubWP\Domain\Scope(\XNetVN\AgentHubWP\Domain\RiskTier::Read, array('system'), array(), array(), array()),
		$generated->hash_with($pepper),
		$pepper->id
	);
	$token = $generated->reveal();
	$target = (string) getenv('XNETVN_PACKAGE_TOKEN_FILE');
	$root = '/work/.local/package-';
	if ('' === $target || 1 !== preg_match('#\A/work/\.local/package-(site|ms)-(wp69|wp71)/[A-Za-z0-9._-]+\z#', $target) || is_link($target)) {
		return array('ok' => false, 'error' => 'token_path');
	}
	// The file must be private before it holds the token.
	if (!touch($target) || !chmod($target, 0600) || false === file_put_contents($target, $token, LOCK_EX)) {
		return array('ok' => false, 'error' => 'token_write');
	}
	$audit = new \XNetVN\AgentHubWP\Persistence\WpdbAuditRepository($wpdb);
	$audit->insert_batch(
		array(
			array(
				'occurred_at' => gmdate('Y-m-d H:i:s'),
				'request_id'  => '0123456789abcdef',
				'key_id'      => $generated->id->value,
				'user_id'     => (int) $user->ID,
				'transport'   => 'http',
				'ability'     => 'xnetvn/get-site-info',
				'outcome'     => 'success',
				'arg_keys'    => array(),
			),
		)
	);
	if ('1' === getenv('XNETVN_PACKAGE_EXTRA_CRON')) {
		wp_schedule_single_event(time() + 3600, 'xnetvn_agent_hub_wp_purge_audit');
		wp_schedule_single_event(time() + 3600, 'xnetvn_agent_hub_wp_purge_audit_backlog');
		wp_schedule_single_event(time() + 3600, 'xnetvn_agent_hub_wp_notify_expiring_keys');
		wp_schedule_single_event(time() + 3600, 'xnetvn_agent_hub_wp_notify_expiring_keys_batch', array(2));
	}
	return array('ok' => true, 'user_id' => (int) $user->ID, 'key_id' => $key->key_id->value);
}

/**
 * Verify the stored key still authenticates through the real Authenticator.
 *
 * @return array<string,mixed>
 */
function xnetvn_package_key_check(): array {
	global $wpdb;
	$target = (string) getenv('XNETVN_PACKAGE_TOKEN_FILE');
	if ('' === $target || !is_file($target) || is_link($target)) {
		return array('ok' => false, 'reason' => 'token_missing');
	}
	$token = trim((string) file_get_contents($target));
	if ('' === $token) {
		return array('ok' => false, 'reason' => 'token_empty');
	}
	$login = (string) getenv('XNETVN_PACKAGE_KEY_USER');
	if ('' === $login) {
		$login = 'p11pkgkey';
	}
	$owner = get_user_by('login', $login);
	if (false === $owner) {
		return array('ok' => false, 'reason' => 'owner_missing');
	}
	$_SERVER['HTTPS'] = 'on';
	$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
	$clock = new \XNetVN\AgentHubWP\Support\SystemClock();
	$settings = new \XNetVN\AgentHubWP\Persistence\WpSiteSettings();
	$request = new \XNetVN\AgentHubWP\Http\RequestScope();
	$auth = new \XNetVN\AgentHubWP\Auth\Authenticator(
		new \XNetVN\AgentHubWP\Persistence\WpdbKeyRepository($wpdb, $clock),
		new \XNetVN\AgentHubWP\Auth\PepperStore(),
		$settings,
		new \XNetVN\AgentHubWP\Auth\HeaderExtractor($settings),
		new \XNetVN\AgentHubWP\RateLimit\SlidingWindowLimiter(new \XNetVN\AgentHubWP\RateLimit\WpBucketStore($wpdb), $clock),
		new \XNetVN\AgentHubWP\Http\TransportGuard($settings),
		$request,
		$clock
	);
	$user_id = $auth->authenticate();
	$ok = $user_id === (int) $owner->ID
		&& $request->context instanceof \XNetVN\AgentHubWP\Domain\AuthContext
		&& $request->context->user_id === (int) $owner->ID;
	return array(
		'ok'       => $ok,
		'user_id'  => (int) $user_id,
		'owner_id' => (int) $owner->ID,
	);
}

/**
 * Perform one cookie-authenticated REST management status request.
 *
 * @return array<string,mixed>
 */
function xnetvn_package_rest_check(): array {
	$admin = get_user_by('login', 'admin');
	if (false === $admin) {
		return array('ok' => false, 'reason' => 'admin_missing');
	}
	wp_set_current_user((int) $admin->ID);
	$session = WP_Session_Tokens::get_instance((int) $admin->ID)->create(time() + 3600);
	$cookie = wp_generate_auth_cookie((int) $admin->ID, time() + 3600, 'logged_in', $session);
	$_COOKIE[LOGGED_IN_COOKIE] = $cookie;
	$nonce = wp_create_nonce('wp_rest');
	$request = new WP_REST_Request('GET', '/xnetvn-agent-hub-wp/v1/status');
	$request->set_header('x-wp-nonce', $nonce);
	$response = rest_do_request($request);
	$data = $response->get_data();
	return array(
		'ok'        => 200 === $response->get_status() && is_array($data) && !empty($data['endpoint']),
		'status'    => (int) $response->get_status(),
		'endpoint'  => is_array($data) ? (string) ($data['endpoint'] ?? '') : '',
		'key_count' => is_array($data) ? (int) ($data['key_count'] ?? 0) : 0,
		'is_error'  => is_wp_error($data),
	);
}

$action = (string) getenv('XNETVN_PACKAGE_ACTION');
if ('counts' === $action) {
	echo wp_json_encode(xnetvn_package_counts_site());
	return;
}
if ('counts-ms' === $action) {
	echo wp_json_encode(xnetvn_package_counts_network());
	return;
}
if ('seed' === $action) {
	echo wp_json_encode(xnetvn_package_seed());
	return;
}
if ('key-check' === $action) {
	echo wp_json_encode(xnetvn_package_key_check());
	return;
}
if ('rest-check' === $action) {
	echo wp_json_encode(xnetvn_package_rest_check());
	return;
}
exit(3);
PHP
  chmod 0644 "$target"
}
write_package_helper "$helper_file"

. /work/infra/remote/driver-group.sh
planted=0
cleanup_package_fixture() {
  stop_driver || true
  if [[ "$planted" == '1' ]]; then
    "${cli[@]}" option delete xnetvn_agent_hub_wp_planted_leftover >/dev/null 2>&1 || true
  fi
  rm -f -- "$token_file" "$ms_token_main" "$ms_token_child" "$helper_file" "$ms_helper_file" "$state_file" "$plugin_check_report" "$plugin_check_summary" 2>/dev/null || true
}
trap cleanup_package_fixture EXIT

# Clean the previous install, its exact tables, its options and its log before
# the first activation. An old stored settings row closes the next version,
# and a stored "keep my data" choice would make uninstall keep the tables.
if [[ -d "$package_plugin" ]]; then
  rm -r -- "$package_plugin"
fi
"${cli[@]}" eval '
global $wpdb;
foreach ( array( "xnetvn_agent_hub_wp_keys", "xnetvn_agent_hub_wp_audit" ) as $suffix ) {
	$table = $wpdb->prefix . $suffix;
	if ( false === $wpdb->query( $wpdb->prepare( "DROP TABLE IF EXISTS %i", $table ) ) ) {
		WP_CLI::error( "Package fixture table cleanup failed." );
	}
}
$like = $wpdb->esc_like( "xnetvn_agent_hub_wp_" ) . "%";
foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM %i WHERE option_name LIKE %s", $wpdb->options, $like ) ) as $option ) {
	delete_option( $option );
}
'
rm -f -- "$package_log" "$token_file"
planted=0

install_package() {
  [[ ! -e "$package_plugin" && ! -L "$package_plugin" ]] || { printf 'Package plugin directory exists before extraction.\n' >&2; exit 2; }
  unzip -oq "$archive" -d "$site_path/wp-content/plugins"
  [[ -d "$package_plugin" && ! -L "$package_plugin" ]] || { printf 'Packaged plugin directory unavailable.\n' >&2; exit 2; }
  "${cli[@]}" plugin activate xnetvn-agent-hub-wp
  "${cli[@]}" eval 'if (!wp_get_ability("xnetvn/get-session-info")) { WP_CLI::error("Packaged system ability unavailable."); } WP_CLI::success("Packaged system ability registered.");'
}

uninstall_package() {
  # Only the unpacked copy inside this disposable package site is uninstalled.
  "${cli[@]}" plugin uninstall xnetvn-agent-hub-wp --deactivate
  [[ ! -e "$package_plugin" && ! -L "$package_plugin" ]] || { printf 'Package plugin directory remained after uninstall.\n' >&2; exit 1; }
}

check_leftovers() {
  local tables options
  tables="$("${cli[@]}" eval '
global $wpdb;
$names = array( $wpdb->prefix . "xnetvn_agent_hub_wp_keys", $wpdb->prefix . "xnetvn_agent_hub_wp_audit" );
$placeholders = implode( ", ", array_fill( 0, count( $names ), "%s" ) );
$found = $wpdb->get_col( $wpdb->prepare( "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ($placeholders)", $names ) );
echo implode( ", ", (array) $found );
')"
  options="$("${cli[@]}" eval '
global $wpdb;
$like = $wpdb->esc_like( "xnetvn_agent_hub_wp_" ) . "%";
echo implode( ", ", (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM %i WHERE option_name LIKE %s", $wpdb->options, $like ) ) );
')"
  if [[ -n "$tables" ]]; then
    printf 'Plugin table remains in the package site: %s\n' "$tables" >&2
    exit 1
  fi
  if [[ -n "$options" ]]; then
    printf 'Plugin option remains in the package site: %s\n' "$options" >&2
    exit 1
  fi
  if [[ -f "$package_log" ]] && grep -qi 'xnetvn' "$package_log"; then
    printf 'Plugin log line remains in %s.\n' "$package_log" >&2
    exit 1
  fi
}

helper_call() {
  local path="$1" action="$2" env_extra="${3:-}"
  if [[ -n "$env_extra" ]]; then
    env XNETVN_PACKAGE_ACTION="$action" $env_extra wp --allow-root --path="$path" eval-file "$path/xnetvn-package-helper.php"
  else
    env XNETVN_PACKAGE_ACTION="$action" wp --allow-root --path="$path" eval-file "$path/xnetvn-package-helper.php"
  fi
}

helper_call_blog() {
  local path="$1" url="$2" action="$3" env_extra="${4:-}"
  if [[ -n "$env_extra" ]]; then
    env XNETVN_PACKAGE_ACTION="$action" $env_extra wp --allow-root --path="$path" --url="$url" eval-file "$path/xnetvn-package-helper.php"
  else
    env XNETVN_PACKAGE_ACTION="$action" wp --allow-root --path="$path" --url="$url" eval-file "$path/xnetvn-package-helper.php"
  fi
}

reset_single_site() {
  if [[ -e "$package_plugin" && ! -L "$package_plugin" ]]; then
    rm -r -- "$package_plugin"
  elif [[ -L "$package_plugin" ]]; then
    printf 'Unexpected package plugin symlink.\n' >&2
    exit 2
  fi
  "${cli[@]}" eval '
global $wpdb;
foreach ( array( "xnetvn_agent_hub_wp_keys", "xnetvn_agent_hub_wp_audit" ) as $suffix ) {
	$table = $wpdb->prefix . $suffix;
	if ( false === $wpdb->query( $wpdb->prepare( "DROP TABLE IF EXISTS %i", $table ) ) ) {
		WP_CLI::error( "Package fixture table cleanup failed." );
	}
}
$like = $wpdb->esc_like( "xnetvn_agent_hub_wp_" ) . "%";
foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM %i WHERE option_name LIKE %s", $wpdb->options, $like ) ) as $option ) {
	delete_option( $option );
}
'
  rm -f -- "$package_log" "$token_file"
  planted=0
}

drop_owned_tables() {
  local prefix="$1" pattern="$2"
  [[ "$prefix" =~ ^package_(ms_)?(wp69|wp71)_$ ]] || { printf 'Unexpected owned package prefix.\n' >&2; exit 2; }
  env XNETVN_DROP_PREFIX="$prefix" XNETVN_DROP_PATTERN="$pattern" php -r '
$prefix = (string) getenv("XNETVN_DROP_PREFIX");
$pattern = (string) getenv("XNETVN_DROP_PATTERN");
if (1 !== preg_match("/\\Apackage_(ms_)?(wp69|wp71)_\\z/", $prefix) || "" === $pattern) {
    fwrite(STDERR, "Refusing package prefix cleanup.\n");
    exit(2);
}
$host = (string) getenv("WORDPRESS_DB_HOST");
$user = (string) getenv("WORDPRESS_DB_USER");
$pass = getenv("RTL_DB_PASSWORD");
if (false === $pass) {
    $pass = getenv("WORDPRESS_DB_PASSWORD");
}
$name = (string) getenv("WORDPRESS_DB_NAME");
$db = @new mysqli($host, $user, (string) $pass, $name);
if ($db->connect_errno) {
    fwrite(STDERR, "Package database connection unavailable.\n");
    exit(2);
}
$like = $db->real_escape_string($prefix) . "%";
$result = $db->query("SHOW TABLES LIKE \x27" . $like . "\x27");
if (false === $result) {
    fwrite(STDERR, "Package table listing unavailable.\n");
    exit(2);
}
while ($row = $result->fetch_row()) {
    $table = (string) $row[0];
    if (1 !== preg_match($pattern, $table)) {
        continue;
    }
    $quoted = "`" . str_replace("`", "``", $table) . "`";
    if (false === $db->query("DROP TABLE IF EXISTS " . $quoted)) {
        fwrite(STDERR, "Package table cleanup failed.\n");
        exit(2);
    }
}
$db->close();
'
}

counts_single() {
  helper_call "$site_path" counts
}

seed_single() {
  local delete_flag="$1" extra_cron="$2"
  local seeded='' counts=''
  seeded="$(helper_call "$site_path" seed "XNETVN_PACKAGE_DELETE=$delete_flag XNETVN_PACKAGE_EXTRA_CRON=$extra_cron XNETVN_PACKAGE_TOKEN_FILE=$token_file XNETVN_PACKAGE_KEY_USER=p11pkgkey")"
  assert_json_true "package seed" "$seeded" "ok"
  counts="$(counts_single)"
  python3 - "$counts" "$extra_cron" <<'PY' || { printf 'Package seed counts are incomplete.\n' >&2; exit 1; }
import json, sys
data = json.loads(sys.argv[1])
minimum_cron = 2 if sys.argv[2] == "1" else 1
sys.exit(0 if data["tables"] == 2 and data["keys"] == 1 and data["audit"] == 1 and data["options"] >= 1 and data["cron"] >= minimum_cron else 1)
PY
}

key_check_single() {
  helper_call "$site_path" key-check "XNETVN_PACKAGE_TOKEN_FILE=$token_file XNETVN_PACKAGE_KEY_USER=p11pkgkey"
}

rest_check_path() {
  local path="$1"
  helper_call "$path" rest-check
}

assert_json_eq() {
  local label="$1" left="$2" right="$3"
  [[ "$left" == "$right" ]] || { printf 'Package lifecycle assertion failed: %s\n' "$label" >&2; exit 1; }
}

assert_json_true() {
  local label="$1" json="$2" key="$3"
  python3 - "$json" "$key" <<'PY' || { printf 'Package lifecycle assertion failed: %s\n' "$label" >&2; exit 1; }
import json, sys
data = json.loads(sys.argv[1])
value = data
for part in sys.argv[2].split('.'):
    value = value[part]
if value is not True:
    sys.exit(1)
PY
}

"${cli[@]}" plugin activate mcp-adapter plugin-check
install_package
# Plugin Check enables its runtime checks only when "plugin check" directly follows
# wp; otherwise it skips them without a message. Keep the options behind them.
plugin_check=(wp plugin check xnetvn-agent-hub-wp --allow-root --path="$site_path" --require="$site_path/wp-content/plugins/plugin-check/cli.php")
# This runtime check is unknown, and the command fails, when runtime checks are off.
"${plugin_check[@]}" --checks=enqueued_scripts_scope >/dev/null
install -m 0600 /dev/null "$plugin_check_report"
install -m 0600 /dev/null "$plugin_check_summary"
"${plugin_check[@]}" --format=strict-json --fields=file,line,column,type,code,message > "$plugin_check_report"
python3 -I -B /work/bin/check-plugin-check-report.py "$plugin_check_report" --allowlist /work/infra/remote/plugin-check-allowed-warnings.json --summary "$plugin_check_summary"
json_set 'plugin_check' "$(cat "$plugin_check_summary")" json
# Uninstall and reinstall the unpacked archive twice. Each uninstall is checked
# for leftover tables, options and plugin log lines; the final check follows a
# last uninstall, where the planted leftover option must be reported.
delete_rounds=()
for round in 1 2; do
  seed_single 1 1
  "${cli[@]}" eval 'if (0 >= (int) get_option("xnetvn_agent_hub_wp_db_version", 0)) { WP_CLI::error("Package fixture migration version missing."); }'
  before_delete="$(counts_single)"
  uninstall_package
  check_leftovers
  after_delete="$(counts_single)"
  assert_json_eq "delete round ${round} tables" "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["tables"])' "$after_delete")" '0'
  assert_json_eq "delete round ${round} options" "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["options"])' "$after_delete")" '0'
  assert_json_eq "delete round ${round} cron" "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["cron"])' "$after_delete")" '0'
  assert_json_eq "delete round ${round} log lines" "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["log_lines"])' "$after_delete")" '0'
  delete_rounds+=("$(python3 - "$round" "$before_delete" "$after_delete" <<'PY'
import json, sys
print(json.dumps({"round": int(sys.argv[1]), "before": json.loads(sys.argv[2]), "after": json.loads(sys.argv[3])}, ensure_ascii=True, separators=(',', ':')))
PY
)")
  install_package
done
# Preserve the existing final uninstall and optional planted-leftover check.
seed_single 1 1
final_before_delete="$(counts_single)"
uninstall_package
if [[ "${XNETVN_PACKAGE_PLANT_LEFTOVER:-0}" == '1' ]]; then
  "${cli[@]}" option add xnetvn_agent_hub_wp_planted_leftover 1 >/dev/null
  planted=1
fi
check_leftovers
final_after_delete="$(counts_single)"
if [[ "$planted" == '1' ]]; then
  "${cli[@]}" option delete xnetvn_agent_hub_wp_planted_leftover >/dev/null
  planted=0
fi
assert_json_eq "final delete tables" "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["tables"])' "$final_after_delete")" '0'
assert_json_eq "final delete options" "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["options"])' "$final_after_delete")" '0'
assert_json_eq "final delete cron" "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["cron"])' "$final_after_delete")" '0'
assert_json_eq "final delete log lines" "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["log_lines"])' "$final_after_delete")" '0'
delete_rounds+=("$(python3 - "$final_before_delete" "$final_after_delete" <<'PY'
import json, sys
print(json.dumps({"round": "final", "before": json.loads(sys.argv[1]), "after": json.loads(sys.argv[2])}, ensure_ascii=True, separators=(',', ':')))
PY
)")
json_set 'cases.uninstall_data_deleted' "$(python3 - "${delete_rounds[@]}" <<'PY'
import json, sys
rounds = [json.loads(item) for item in sys.argv[1:]]
print(json.dumps({"ok": True, "rounds": rounds}, ensure_ascii=True, separators=(',', ':')))
PY
)" json
json_set 'tables_after_delete' "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["tables"])' "$final_after_delete")" int
json_set 'options_after_delete' "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["options"])' "$final_after_delete")" int
json_set 'cron_after_delete' "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["cron"])' "$final_after_delete")" int
json_set 'log_lines_after_delete' "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["log_lines"])' "$final_after_delete")" int
json_set 'rounds_delete_clean' 'true' bool
json_set 'uninstall_data_deleted' 'true' bool

# Data kept: delete_data_on_uninstall=false keeps tables, options, key, settings
# and audit rows; after reinstall and activation the stored key authenticates.
reset_single_site
install_package
seed_single 0 0
kept_before="$(counts_single)"
uninstall_package
[[ ! -e "$package_plugin" && ! -L "$package_plugin" ]] || { printf 'Data-kept uninstall removed plugin directory.\n' >&2; exit 1; }
kept_after_uninstall="$(counts_single)"
install_package
kept_after_reinstall="$(counts_single)"
key_after_kept="$(key_check_single)"
kept_counts_equal="$(python3 - "$kept_before" "$kept_after_uninstall" "$kept_after_reinstall" <<'PY'
import json, sys
before = json.loads(sys.argv[1])
middle = json.loads(sys.argv[2])
after = json.loads(sys.argv[3])
keys = ["tables", "options", "keys", "audit", "settings_digest"]
ok = all(before[k] == middle[k] == after[k] for k in keys) and before["keys"] >= 1 and before["audit"] >= 1 and before["options"] >= 1
print("true" if ok else "false")
PY
)"
python3 - "$kept_after_uninstall" "$kept_after_reinstall" <<'PY' || { printf 'Data-kept uninstall lost stored data.\n' >&2; exit 1; }
import json, sys
for raw in sys.argv[1:3]:
    data = json.loads(raw)
    if not (data["tables"] >= 2 and data["keys"] >= 1 and data["audit"] >= 1 and data["options"] >= 1 and data["settings_digest"]):
        sys.exit(1)
PY
assert_json_eq "data kept counts equal" "$kept_counts_equal" 'true'
assert_json_true "data kept key" "$key_after_kept" "ok"
kept_key_works="$(python3 -c 'import json,sys; print("true" if json.loads(sys.argv[1])["ok"] is True else "false")' "$key_after_kept")"
json_set 'data_kept_counts_equal' "$kept_counts_equal" bool
json_set 'key_works_after_data_kept' "$kept_key_works" bool
json_set 'cases.uninstall_data_kept' "$(python3 - "$kept_before" "$kept_after_uninstall" "$kept_after_reinstall" "$key_after_kept" <<'PY'
import json, sys
print(json.dumps({"ok": True, "before": json.loads(sys.argv[1]), "after_uninstall": json.loads(sys.argv[2]), "after_reinstall": json.loads(sys.argv[3]), "key_check": json.loads(sys.argv[4])}, ensure_ascii=True, separators=(',', ':')))
PY
)" json

# Same ZIP installed over itself while the plugin is active.
reset_single_site
install_package
seed_single 1 0
over_before="$(counts_single)"
over_output="$(mktemp /work/.local/package-install-over-XXXXXX)"
set +e
"${cli[@]}" plugin install "$archive" --force >"$over_output" 2>&1
over_exit=$?
set -e
over_fatals="$(grep -ciE 'fatal error|parse error' "$over_output" || true)"
rm -f -- "$over_output"
assert_json_eq "install over self exit" "$over_exit" '0'
assert_json_eq "install over self fatals" "$over_fatals" '0'
"${cli[@]}" plugin is-active xnetvn-agent-hub-wp >/dev/null 2>&1 || "${cli[@]}" plugin activate xnetvn-agent-hub-wp
over_after="$(counts_single)"
key_after_over="$(key_check_single)"
over_equal="$(python3 - "$over_before" "$over_after" <<'PY'
import json, sys
before = json.loads(sys.argv[1])
after = json.loads(sys.argv[2])
print("true" if all(before[k] == after[k] for k in ["tables", "options", "cron", "keys", "audit", "settings_digest"]) else "false")
PY
)"
assert_json_eq "install over self counts" "$over_equal" 'true'
assert_json_true "install over self key" "$key_after_over" "ok"
over_key_works="$(python3 -c 'import json,sys; print("true" if json.loads(sys.argv[1])["ok"] is True else "false")' "$key_after_over")"
json_set 'same_zip_ok' 'true' bool
json_set 'install_over_self' 'true' bool
json_set 'cases.install_over_self' "$(python3 - "$over_before" "$over_after" "$key_after_over" <<'PY'
import json, sys
print(json.dumps({"ok": True, "fatals": 0, "before": json.loads(sys.argv[1]), "after": json.loads(sys.argv[2]), "key_check": json.loads(sys.argv[3])}, ensure_ascii=True, separators=(',', ':')))
PY
)" json

# Deactivate and reactivate the plugin on the isolated site.
reset_single_site
install_package
seed_single 1 0
react_before="$(counts_single)"
"${cli[@]}" plugin deactivate xnetvn-agent-hub-wp
"${cli[@]}" plugin activate xnetvn-agent-hub-wp
react_after="$(counts_single)"
key_after_react="$(key_check_single)"
react_equal="$(python3 - "$react_before" "$react_after" <<'PY'
import json, sys
before = json.loads(sys.argv[1])
after = json.loads(sys.argv[2])
print("true" if all(before[k] == after[k] for k in ["tables", "options", "cron", "keys", "audit", "settings_digest"]) else "false")
PY
)"
assert_json_eq "deactivate reactivate counts" "$react_equal" 'true'
assert_json_true "deactivate reactivate key" "$key_after_react" "ok"
react_key_works="$(python3 -c 'import json,sys; print("true" if json.loads(sys.argv[1])["ok"] is True else "false")' "$key_after_react")"
json_set 'reactivate_ok' 'true' bool
json_set 'deactivate_reactivate' 'true' bool
json_set 'cases.deactivate_reactivate' "$(python3 - "$react_before" "$react_after" "$key_after_react" <<'PY'
import json, sys
print(json.dumps({"ok": True, "before": json.loads(sys.argv[1]), "after": json.loads(sys.argv[2]), "key_check": json.loads(sys.argv[3])}, ensure_ascii=True, separators=(',', ':')))
PY
)" json

# Disposable multisite package install with its own package_ms_<site>_ prefix.
if [[ -e "$ms_path" ]]; then
  [[ ! -L "$ms_path" ]] || { printf 'Unexpected package multisite symlink.\n' >&2; exit 2; }
  # Prove right before the drop that an earlier run of this script made it.
  if [[ ! -f "$ms_manifest_file" || -L "$ms_manifest_file" || "$(cat "$ms_manifest_file")" != "package-ms-owner $site $ms_prefix" ]]; then
    printf 'The package multisite at %s has no valid owner manifest; reconcile it first.\n' "$ms_path" >&2
    exit 2
  fi
  drop_owned_tables "$ms_prefix" "/\\Apackage_ms_${site}_[A-Za-z0-9_]+\\z/"
  rm -rf -- "$ms_path"
fi
mkdir "$ms_path"
printf 'package-ms-owner %s %s\n' "$site" "$ms_prefix" > "$ms_manifest_file"
chmod 0600 "$ms_manifest_file"
mkdir -p "$ms_path/wp-content/plugins" "$ms_path/wp-content/mu-plugins"
rsync -a --exclude=wp-content --exclude=wp-config.php "$core_source/" "$ms_path/"
rsync -a "$core_source/wp-content/themes/" "$ms_path/wp-content/themes/"
ms_core_version="$(wp --allow-root --path="$ms_path" core version)"
require_core_version 'Multisite' "$ms_core_version"
json_set 'ms_core_version' "$ms_core_version" 'string'
cat > "$ms_path/wp-config.php" <<PHP
<?php
define('DB_NAME', getenv('WORDPRESS_DB_NAME'));
define('DB_USER', getenv('WORDPRESS_DB_USER'));
define('DB_PASSWORD', getenv('RTL_DB_PASSWORD'));
define('DB_HOST', getenv('WORDPRESS_DB_HOST'));
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('WP_ENVIRONMENT_TYPE', 'local');
define('WP_DEBUG', true);
define('WP_DEBUG_DISPLAY', false);
define('WP_DEBUG_LOG', __DIR__ . '/debug.log');
define('DISABLE_WP_CRON', true);
define('WP_ALLOW_MULTISITE', true);
\$table_prefix = '${ms_prefix}';
if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }
require_once ABSPATH . 'wp-settings.php';
PHP
chmod 600 "$ms_path/wp-config.php"
cat > "$ms_path/wp-content/mu-plugins/mail-sink.php" <<'PHP'
<?php
add_filter('pre_wp_mail', static function () { return true; });
PHP
write_package_helper "$ms_helper_file"
ms_cli=(wp --allow-root --path="$ms_path")
"${ms_cli[@]}" core install --url=https://example.test --title='Isolated package multisite validation' --admin_user=admin --admin_password="$(openssl rand -hex 24)" --admin_email=admin@example.test --skip-email
ms_install_exit=0
set +e
"${ms_cli[@]}" core multisite-install --subdomains=0 --url=https://example.test --title='Isolated package multisite validation' --admin_user=admin --admin_password="$(openssl rand -hex 24)" --admin_email=admin@example.test --skip-email >/dev/null 2>&1
ms_install_exit=$?
set -e
assert_json_eq "multisite install exit" "$ms_install_exit" '0'
python3 - "$ms_path/wp-config.php" <<'PY'
from pathlib import Path
import sys
path = Path(sys.argv[1])
text = path.read_text()
block = """define('MULTISITE', true);
define('SUBDOMAIN_INSTALL', false);
define('DOMAIN_CURRENT_SITE', 'example.test');
define('PATH_CURRENT_SITE', '/');
define('SITE_ID_CURRENT_SITE', 1);
define('BLOG_ID_CURRENT_SITE', 1);
"""
if "define('MULTISITE'" not in text:
    marker = "require_once ABSPATH"
    if marker not in text:
        raise SystemExit(1)
    text = text.replace(marker, block + marker, 1)
    path.write_text(text)
PY
cp -a "/sites/$site/wp-content/plugins/mcp-adapter" "$ms_path/wp-content/plugins/"
unzip -oq "$archive" -d "$ms_path/wp-content/plugins"
"${ms_cli[@]}" plugin activate --network mcp-adapter xnetvn-agent-hub-wp
if ! "${ms_cli[@]}" site list --field=url 2>/dev/null | grep -qxF 'https://example.test/second/'; then
  "${ms_cli[@]}" site create --slug=second --title='Agent Hub Second Site' --email=admin@example.test
fi
ms_main_url='https://example.test/'
ms_child_url='https://example.test/second/'
env XNETVN_PACKAGE_ACTION=seed XNETVN_PACKAGE_DELETE=1 XNETVN_PACKAGE_EXTRA_CRON=1 XNETVN_PACKAGE_TOKEN_FILE="$ms_token_main" XNETVN_PACKAGE_KEY_USER=p11mskey wp --allow-root --path="$ms_path" --url="$ms_main_url" eval-file "$ms_helper_file" >/dev/null
env XNETVN_PACKAGE_ACTION=seed XNETVN_PACKAGE_DELETE=1 XNETVN_PACKAGE_EXTRA_CRON=1 XNETVN_PACKAGE_TOKEN_FILE="$ms_token_child" XNETVN_PACKAGE_KEY_USER=p11mskey wp --allow-root --path="$ms_path" --url="$ms_child_url" eval-file "$ms_helper_file" >/dev/null
ms_main_check="$(env XNETVN_PACKAGE_ACTION=rest-check wp --allow-root --path="$ms_path" --url="$ms_main_url" eval-file "$ms_helper_file")"
ms_child_check="$(env XNETVN_PACKAGE_ACTION=rest-check wp --allow-root --path="$ms_path" --url="$ms_child_url" eval-file "$ms_helper_file")"
ms_main_key="$(env XNETVN_PACKAGE_ACTION=key-check XNETVN_PACKAGE_TOKEN_FILE="$ms_token_main" XNETVN_PACKAGE_KEY_USER=p11mskey wp --allow-root --path="$ms_path" --url="$ms_main_url" eval-file "$ms_helper_file")"
ms_child_key="$(env XNETVN_PACKAGE_ACTION=key-check XNETVN_PACKAGE_TOKEN_FILE="$ms_token_child" XNETVN_PACKAGE_KEY_USER=p11mskey wp --allow-root --path="$ms_path" --url="$ms_child_url" eval-file "$ms_helper_file")"
assert_json_true "multisite main REST" "$ms_main_check" "ok"
assert_json_true "multisite child REST" "$ms_child_check" "ok"
assert_json_true "multisite main key" "$ms_main_key" "ok"
assert_json_true "multisite child key" "$ms_child_key" "ok"
ms_before="$(env XNETVN_PACKAGE_ACTION=counts-ms wp --allow-root --path="$ms_path" eval-file "$ms_helper_file")"
python3 - "$ms_before" <<'PY' || { printf 'Multisite seed counts are incomplete.\n' >&2; exit 1; }
import json, sys
data = json.loads(sys.argv[1])
blogs = data["blogs"]
sys.exit(0 if len(blogs) == 2 and all(b["tables"] == 2 and b["keys"] == 1 and b["audit"] == 1 and b["options"] >= 1 and b["cron"] >= 2 and b["settings_digest"] for b in blogs) else 1)
PY
"${ms_cli[@]}" plugin deactivate --network xnetvn-agent-hub-wp
"${ms_cli[@]}" plugin uninstall xnetvn-agent-hub-wp
[[ ! -e "$ms_path/wp-content/plugins/xnetvn-agent-hub-wp" && ! -L "$ms_path/wp-content/plugins/xnetvn-agent-hub-wp" ]] || { printf 'Multisite package plugin directory remained.\n' >&2; exit 1; }
ms_after="$(env XNETVN_PACKAGE_ACTION=counts-ms wp --allow-root --path="$ms_path" eval-file "$ms_helper_file")"
assert_json_eq "multisite tables after delete" "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["tables"])' "$ms_after")" '0'
assert_json_eq "multisite options after delete" "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["options"])' "$ms_after")" '0'
assert_json_eq "multisite cron after delete" "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["cron"])' "$ms_after")" '0'
assert_json_eq "multisite log lines after delete" "$(python3 -c 'import json,sys; print(json.loads(sys.argv[1])["log_lines"])' "$ms_after")" '0'
python3 - "$ms_after" <<'PY' || { printf 'Multisite blog table or option leftovers remain.\n' >&2; exit 1; }
import json, sys
data = json.loads(sys.argv[1])
blogs = data["blogs"]
sys.exit(0 if len(blogs) == 2 and all(b["tables"] == 0 and b["options"] == 0 and b["cron"] == 0 and b["keys"] == 0 and b["audit"] == 0 for b in blogs) else 1)
PY
json_set 'ms_tables_after_delete' '0' int
json_set 'ms_options_after_delete' '0' int
json_set 'cases.multisite' "$(python3 - "$ms_before" "$ms_after" "$ms_main_check" "$ms_child_check" "$ms_main_key" "$ms_child_key" <<'PY'
import json, sys
print(json.dumps({
    "ok": True,
    "before": json.loads(sys.argv[1]),
    "after": json.loads(sys.argv[2]),
    "main_rest": json.loads(sys.argv[3]),
    "child_rest": json.loads(sys.argv[4]),
    "main_key": json.loads(sys.argv[5]),
    "child_key": json.loads(sys.argv[6]),
}, ensure_ascii=True, separators=(',', ':')))
PY
)" json

reset_single_site
shared_site_after="$(fingerprint_shared_site)"
assert_json_eq "shared site plugin untouched" "$shared_site_after" "$shared_site_before"
json_set 'shared_site_untouched' 'true' bool
key_works_after="$(python3 - "$(json_get 'key_works_after_data_kept')" "$over_key_works" "$react_key_works" "$ms_main_key" "$ms_child_key" <<'PY'
import json, sys
values = [sys.argv[1] == "true", sys.argv[2] == "true", sys.argv[3] == "true"]
for raw in sys.argv[4:]:
    values.append(json.loads(raw).get("ok") is True)
print("true" if all(values) else "false")
PY
)"
assert_json_eq "all key works" "$key_works_after" 'true'
json_set 'key_works_after' 'true' bool
json_set 'uninstall_data_kept' 'true' bool
json_set 'ms_ok' 'true' bool

if [[ ! -f "$state_file" || -L "$state_file" ]]; then
  printf 'Package lifecycle state unavailable.\n' >&2
  exit 1
fi
chmod 600 "$state_file"
mv -- "$state_file" "$output_json"
printf 'Package lifecycle summary written to %s\n' "$output_json"
sha256sum "$archive"
