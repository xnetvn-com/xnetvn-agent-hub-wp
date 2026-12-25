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
bash /work/bin/verify-zip.sh "$archive"
site_path="/work/.local/package-site-$site"
mkdir -p "$site_path/wp-content/plugins" "$site_path/wp-content/mu-plugins"
# Copy core only; do not reuse browser-site configuration, plugins or database tables.
rsync -a --exclude=wp-content --exclude=wp-config.php "/sites/$site/" "$site_path/"
rsync -a "/sites/$site/wp-content/themes/" "$site_path/wp-content/themes/"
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
sed -i "s/package_site_/package_${site}_/" "$site_path/wp-config.php"
chmod 600 "$site_path/wp-config.php"
cat > "$site_path/wp-content/mu-plugins/mail-sink.php" <<'PHP'
<?php
add_filter('pre_wp_mail', static function () { return true; });
PHP
cli=(wp --allow-root --path="$site_path")
if ! "${cli[@]}" core is-installed >/dev/null 2>&1; then
  "${cli[@]}" core install --url=https://example.test --title='Isolated package validation' --admin_user=admin --admin_password="$RTL_ADMIN_PASSWORD" --admin_email=admin@example.test --skip-email
fi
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
planted=0
cleanup_package_fixture() {
  if [[ "$planted" == '1' ]]; then
    "${cli[@]}" option delete xnetvn_agent_hub_wp_planted_leftover >/dev/null 2>&1 || true
  fi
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
rm -f -- "$package_log"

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

"${cli[@]}" plugin activate mcp-adapter plugin-check
install_package
"${cli[@]}" plugin check xnetvn-agent-hub-wp --require="$site_path/wp-content/plugins/plugin-check/cli.php" --format=json
# Uninstall and reinstall the unpacked archive twice. Each uninstall is checked
# for leftover tables, options and plugin log lines; the final check follows a
# last uninstall, where the planted leftover option must be reported.
for round in 1 2; do
  uninstall_package
  check_leftovers
  install_package
done
uninstall_package
if [[ "${XNETVN_PACKAGE_PLANT_LEFTOVER:-0}" == '1' ]]; then
  "${cli[@]}" option add xnetvn_agent_hub_wp_planted_leftover 1 >/dev/null
  planted=1
fi
check_leftovers
printf 'Package uninstall left no plugin table, option or log line.\n'
sha256sum "$archive"
