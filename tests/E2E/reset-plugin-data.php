<?php
/**
 * Remove the plugin's own data from one website of the test server.
 *
 * Deactivate the plugin and back up the shared database first. The script
 * refuses to start anywhere but on the three known test websites, removes
 * nothing outside the prefixes listed below, and fails when plugin data is
 * left or when anything else changed.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'XNETVN_RTL' ) || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
	exit( 2 );
}

/**
 * Stop with one fixed message.
 *
 * @param int    $code Exit code: 2 before any change, 1 afterwards.
 * @param string $reason Fixed reason without site data.
 * @return never
 */
function xnetvn_agent_hub_wp_reset_stop( int $code, string $reason ): void {
	fwrite( STDERR, 'Plugin data reset stopped: ' . $reason . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Command-line message of a test script.
	exit( $code ); // phpcs:ignore WordPress.Security.EscapeOutput -- Integer exit code.
}

/**
 * Website ids in ascending order.
 *
 * @return array<int>
 */
function xnetvn_agent_hub_wp_reset_blogs(): array {
	return is_multisite() ? array_map(
		'intval',
		get_sites(
			array(
				'fields'  => 'ids',
				'number'  => 0,
				'orderby' => 'id',
			)
		)
	) : array( 1 );
}

/**
 * Every plugin table of the shared database, in name order.
 *
 * @return array<string>
 */
function xnetvn_agent_hub_wp_reset_tables(): array {
	global $wpdb;
	$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', '%' . $wpdb->esc_like( 'xnetvn_agent_hub_wp_' ) . '%' ) );
	if ( '' !== $wpdb->last_error ) {
		xnetvn_agent_hub_wp_reset_stop( 1, 'the table list is unavailable' );
	}
	sort( $tables );
	return $tables;
}

/**
 * Checksums of plugin tables that belong to somebody else.
 *
 * @param array<string> $tables Table names.
 * @return array<string,string>
 */
function xnetvn_agent_hub_wp_reset_checksums( array $tables ): array {
	global $wpdb;
	$sums = array();
	foreach ( $tables as $table ) {
		$row = $wpdb->get_row( $wpdb->prepare( 'CHECKSUM TABLE %i EXTENDED', $table ), ARRAY_N );
		if ( ! is_array( $row ) || ! isset( $row[1] ) ) {
			xnetvn_agent_hub_wp_reset_stop( 1, 'a table checksum is unavailable' );
		}
		$sums[ $table ] = (string) $row[1];
	}
	return $sums;
}

/**
 * Numbers of posts, media, comments and accounts that must not change.
 *
 * @return array<string,int>
 */
function xnetvn_agent_hub_wp_reset_content(): array {
	global $wpdb;
	$counts = array( 'accounts' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->users ) ) );
	foreach ( xnetvn_agent_hub_wp_reset_blogs() as $blog ) {
		$prefix                        = $wpdb->get_blog_prefix( $blog );
		$counts[ 'posts_' . $blog ]    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type <> %s', $prefix . 'posts', 'attachment' ) );
		$counts[ 'media_' . $blog ]    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type = %s', $prefix . 'posts', 'attachment' ) );
		$counts[ 'comments_' . $blog ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $prefix . 'comments' ) );
	}
	return $counts;
}

/**
 * Drop one table whose full name was already checked.
 *
 * @param string $table Exact name.
 */
function xnetvn_agent_hub_wp_reset_drop( string $table ): void {
	global $wpdb;
	if ( false === $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ) ) {
		xnetvn_agent_hub_wp_reset_stop( 1, 'a table could not be dropped' );
	}
}

global $wpdb;

// One exact row per test website: path, prefix, database, network, and the prefix of its integration tests.
$xnetvn_agent_hub_wp_reset_target = null;
foreach ( array(
	array( '/sites/wp69/', 'site69_', 'agent_hub_test', false, 'integration69_' ),
	array( '/sites/wp71/', 'site71_', 'agent_hub_test', false, 'integration71_' ),
	array( '/sites/wpnetwork/', 'ui_network_', 'agent_hub_ui_network', true, null ),
) as $xnetvn_agent_hub_wp_reset_row ) {
	if ( array_slice( $xnetvn_agent_hub_wp_reset_row, 0, 4 ) === array( ABSPATH, $wpdb->base_prefix, DB_NAME, is_multisite() ) && $wpdb->prefix === $wpdb->base_prefix ) {
		$xnetvn_agent_hub_wp_reset_target = $xnetvn_agent_hub_wp_reset_row;
	}
}
if ( null === $xnetvn_agent_hub_wp_reset_target ) {
	xnetvn_agent_hub_wp_reset_stop( 2, 'this is not a known test website' );
}

$xnetvn_agent_hub_wp_reset_plugin = 'xnetvn-agent-hub-wp/xnetvn-agent-hub-wp.php';
$xnetvn_agent_hub_wp_reset_active = defined( 'XNETVN_AGENT_HUB_WP_VERSION' ) || ( is_multisite() && array_key_exists( $xnetvn_agent_hub_wp_reset_plugin, (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
foreach ( xnetvn_agent_hub_wp_reset_blogs() as $xnetvn_agent_hub_wp_reset_blog ) {
	$xnetvn_agent_hub_wp_reset_active = $xnetvn_agent_hub_wp_reset_active || in_array( $xnetvn_agent_hub_wp_reset_plugin, (array) ( is_multisite() ? get_blog_option( $xnetvn_agent_hub_wp_reset_blog, 'active_plugins', array() ) : get_option( 'active_plugins', array() ) ), true );
}
if ( $xnetvn_agent_hub_wp_reset_active ) {
	xnetvn_agent_hub_wp_reset_stop( 2, 'the plugin is still active' );
}

$xnetvn_agent_hub_wp_reset_owned = '/\A(?:' . $xnetvn_agent_hub_wp_reset_target[1] . ( null === $xnetvn_agent_hub_wp_reset_target[4] ? '' : '|' . $xnetvn_agent_hub_wp_reset_target[4] ) . ')(?:[1-9][0-9]*_)?xnetvn_agent_hub_wp_(?:keys|audit|site_keys)\z/';
$xnetvn_agent_hub_wp_reset_other = static fn(): array => array_values( array_filter( xnetvn_agent_hub_wp_reset_tables(), static fn( string $table ): bool => 1 !== preg_match( $xnetvn_agent_hub_wp_reset_owned, $table ) ) );
$xnetvn_agent_hub_wp_reset_sums  = xnetvn_agent_hub_wp_reset_checksums( $xnetvn_agent_hub_wp_reset_other() );
$xnetvn_agent_hub_wp_reset_kept  = xnetvn_agent_hub_wp_reset_content();

// Uninstall can end the process early; the reset succeeds only after the last check below.
$xnetvn_agent_hub_wp_reset_done = false;
register_shutdown_function(
	static function () use ( &$xnetvn_agent_hub_wp_reset_done ): void {
		if ( ! $xnetvn_agent_hub_wp_reset_done ) {
			exit( 1 );
		}
	}
);

// Without stored settings, uninstall removes the data instead of keeping it.
foreach ( xnetvn_agent_hub_wp_reset_blogs() as $xnetvn_agent_hub_wp_reset_blog ) {
	if ( is_multisite() ) {
		delete_blog_option( $xnetvn_agent_hub_wp_reset_blog, 'xnetvn_agent_hub_wp_settings' );
	} else {
		delete_option( 'xnetvn_agent_hub_wp_settings' );
	}
	if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT option_id FROM %i WHERE option_name = %s', $wpdb->get_blog_prefix( $xnetvn_agent_hub_wp_reset_blog ) . 'options', 'xnetvn_agent_hub_wp_settings' ) ) || '' !== $wpdb->last_error ) {
		xnetvn_agent_hub_wp_reset_stop( 1, 'the stored settings could not be removed' );
	}
}
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	define( 'WP_UNINSTALL_PLUGIN', $xnetvn_agent_hub_wp_reset_plugin ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core guard of the real uninstall file.
}
require dirname( __DIR__, 2 ) . '/uninstall.php';

// The table of the removed website keys, and the leftovers of the integration tests of this website.
foreach ( xnetvn_agent_hub_wp_reset_tables() as $xnetvn_agent_hub_wp_reset_table ) {
	if ( 1 === preg_match( $xnetvn_agent_hub_wp_reset_owned, $xnetvn_agent_hub_wp_reset_table ) && ( str_ends_with( $xnetvn_agent_hub_wp_reset_table, 'xnetvn_agent_hub_wp_site_keys' ) || ! str_starts_with( $xnetvn_agent_hub_wp_reset_table, $wpdb->base_prefix ) ) ) {
		xnetvn_agent_hub_wp_reset_drop( $xnetvn_agent_hub_wp_reset_table );
	}
}

wp_cache_flush();
$xnetvn_agent_hub_wp_reset_left = count( array_filter( xnetvn_agent_hub_wp_reset_tables(), static fn( string $table ): bool => 1 === preg_match( $xnetvn_agent_hub_wp_reset_owned, $table ) ) );
foreach ( xnetvn_agent_hub_wp_reset_blogs() as $xnetvn_agent_hub_wp_reset_blog ) {
	$xnetvn_agent_hub_wp_reset_options = $wpdb->get_blog_prefix( $xnetvn_agent_hub_wp_reset_blog ) . 'options';
	$xnetvn_agent_hub_wp_reset_left   += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name LIKE %s OR ( option_name = %s AND option_value LIKE %s )', $xnetvn_agent_hub_wp_reset_options, $wpdb->esc_like( 'xnetvn_agent_hub_wp_' ) . '%', 'cron', '%' . $wpdb->esc_like( 'xnetvn_agent_hub_wp_' ) . '%' ) );
	if ( '' !== $wpdb->last_error ) {
		xnetvn_agent_hub_wp_reset_stop( 1, 'the final check could not read the options' );
	}
}
$xnetvn_agent_hub_wp_reset_left += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE meta_key = %s', $wpdb->usermeta, 'xnetvn_agent_hub_wp_notifications' ) );
if ( '' !== $wpdb->last_error || 0 !== $xnetvn_agent_hub_wp_reset_left ) {
	xnetvn_agent_hub_wp_reset_stop( 1, 'plugin data is left' );
}
if ( xnetvn_agent_hub_wp_reset_checksums( $xnetvn_agent_hub_wp_reset_other() ) !== $xnetvn_agent_hub_wp_reset_sums ) {
	xnetvn_agent_hub_wp_reset_stop( 1, 'a plugin table of another website changed' );
}
if ( xnetvn_agent_hub_wp_reset_content() !== $xnetvn_agent_hub_wp_reset_kept ) {
	xnetvn_agent_hub_wp_reset_stop( 1, 'posts, media, comments or accounts changed' );
}

$xnetvn_agent_hub_wp_reset_done = true;
echo wp_json_encode(
	array(
		'reset'              => true,
		'prefix'             => $wpdb->base_prefix,
		'kept_content'       => $xnetvn_agent_hub_wp_reset_kept,
		'other_tables'       => $xnetvn_agent_hub_wp_reset_sums,
		// Uninstall keeps the roles of banned accounts on purpose, so that an administrator can restore them.
		'kept_ban_snapshots' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE meta_key LIKE %s', $wpdb->usermeta, '%' . $wpdb->esc_like( 'xnetvn_agent_hub_wp_ban_snapshot' ) ) ),
	)
) . "\n";
