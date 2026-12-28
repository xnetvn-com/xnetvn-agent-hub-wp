<?php
/**
 * WordPress integration bootstrap.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

$xnetvn_agent_hub_wp_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $xnetvn_agent_hub_wp_tests_dir ) {
	$xnetvn_agent_hub_wp_tests_dir = dirname( __DIR__, 2 ) . '/vendor/wp-phpunit/wp-phpunit';
}
// Permanent deletions are opt-in, because a mistaken database prefix would make them irreversible.
// The disposable library of the continuous integration container counts as opted in.
define(
	'XNETVN_AGENT_HUB_WP_TESTS_ALLOW_DESTRUCTIVE',
	'1' === getenv( 'XNETVN_ALLOW_DESTRUCTIVE_INTEGRATION' ) || '/wordpress-phpunit' === rtrim( $xnetvn_agent_hub_wp_tests_dir, '/' )
);
if ( ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress test-suite configuration constant.
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' );
}
require_once $xnetvn_agent_hub_wp_tests_dir . '/includes/functions.php';
tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		$xnetvn_agent_hub_wp_adapter = ABSPATH . 'wp-content/plugins/mcp-adapter/mcp-adapter.php';
		if ( is_readable( $xnetvn_agent_hub_wp_adapter ) ) {
			require_once $xnetvn_agent_hub_wp_adapter;
		} elseif ( '1' === getenv( 'XNETVN_RTL' ) ) {
			throw new RuntimeException( 'Lab integration requires the MCP adapter plugin file' );
		}
		require dirname( __DIR__, 2 ) . '/xnetvn-agent-hub-wp.php';
	}
);
require $xnetvn_agent_hub_wp_tests_dir . '/includes/bootstrap.php';

// PHP 8.5 deprecates functions used by owned test helpers; keep the suite
// free of test-helper deprecation output without changing supported runtime
// behavior.
if ( PHP_VERSION_ID >= 80500 ) {
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- PHP 8.5 test-helper compatibility; no path or configuration value is printed.
	error_reporting( E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED );
}

// No integration fixture may deliver email outside the isolated local test environment.
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
