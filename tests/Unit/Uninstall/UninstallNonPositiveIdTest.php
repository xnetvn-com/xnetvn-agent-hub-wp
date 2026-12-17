<?php
/**
 * Uninstall user-meta boundary regression for non-positive user IDs.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Uninstall;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed, Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Test-only database double and fixed WordPress callback signatures.

/** Minimal shared-database substitute for the uninstall entry point. */
final class UninstallBoundaryDatabase {
	/** Table prefix.
	 *
	 * @var string
	 */
	public string $prefix = 'wp_';
	/** Options table name.
	 *
	 * @var string
	 */
	public string $options = 'wp_options';
	/** Last database error.
	 *
	 * @var string
	 */
	public string $last_error = '';

	/**
	 * Substitute bound values without querying a database.
	 *
	 * @param string $query SQL template.
	 * @param mixed  ...$args Bound values.
	 * @return string
	 */
	public function prepare( string $query, mixed ...$args ): string {
		return $query;
	}

	/**
	 * Return the input for LIKE escaping.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public function esc_like( string $text ): string {
		return $text;
	}

	/**
	 * Report a successful no-op query.
	 *
	 * @param string $query Query text.
	 * @return int
	 */
	public function query( string $query ): int {
		return 0;
	}

	/**
	 * Return no matching option names.
	 *
	 * @param string $query Query text.
	 * @return array<string>
	 */
	public function get_col( string $query ): array {
		return array();
	}
}

/** Pins that uninstall skips non-positive user IDs and never deletes other accounts.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class UninstallNonPositiveIdTest extends TestCase {

	/** Only positive user IDs reach user-meta deletion during uninstall. */
	public function test_non_positive_user_ids_are_skipped(): void {
		Monkey\setUp();
		$deleted = array();
		$lookups = array();
		Functions\when( 'wp_unschedule_hook' )->justReturn( null );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_users' )->justReturn( array( 0, -5, 7 ) );
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\expect( 'wp_die' )->never();
		Functions\when( 'delete_user_meta' )->alias(
			static function ( int $user_id, string $key ) use ( &$deleted ): bool {
				unset( $key );
				$deleted[] = $user_id;
				return true;
			}
		);
		Functions\when( 'get_user_meta' )->alias(
			static function ( int $user_id, string $key, bool $single = false ) use ( &$lookups ): string {
				unset( $key, $single );
				$lookups[] = $user_id;
				return '';
			}
		);
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test-only database substitute for the uninstall entry point.
		$GLOBALS['wpdb'] = new UninstallBoundaryDatabase();
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core uninstall guard for the actual entry point test.
			define( 'WP_UNINSTALL_PLUGIN', 'xnetvn-agent-hub-wp/xnetvn-agent-hub-wp.php' );
		}
		try {
			require dirname( __DIR__, 3 ) . '/uninstall.php';
		} finally {
			unset( $GLOBALS['wpdb'] );
			Monkey\tearDown();
		}
		self::assertSame( array( 7 ), $deleted );
		self::assertSame( array(), $lookups );
	}
}
