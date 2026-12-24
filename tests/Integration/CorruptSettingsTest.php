<?php
/**
 * Entry points outside the administration pages while the stored settings are corrupt.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Integration;

use WP_REST_Request;
use WP_UnitTestCase;
use XNetVN\AgentHubWP\Persistence\StorageException;
use XNetVN\AgentHubWP\Persistence\WpSiteSettings;

/** A damaged settings option never takes the front page or the REST index down. */
final class CorruptSettingsTest extends WP_UnitTestCase {
	/** Store the invalid value and start from a REST server that is not built yet. */
	public function set_up(): void {
		parent::set_up();
		remove_all_filters( 'sanitize_option_' . WpSiteSettings::OPTION );
		update_option( WpSiteSettings::OPTION, 'broken', false );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Rebuild the server so that every route registers under corrupt settings.
	}

	/** Drop the REST server built under corrupt settings. */
	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Later tests build their own server.
		parent::tear_down();
	}

	/** Prove that the settings service refuses the stored value. */
	private function assert_settings_are_corrupt(): void {
		try {
			( new WpSiteSettings() )->all();
			self::fail( 'The stored settings must be corrupt.' );
		} catch ( StorageException $error ) {
			self::assertSame( 'Site settings are unavailable.', $error->getMessage() );
		}
	}

	/** The front page resolves and prints its head and footer hooks. */
	public function test_front_page_renders_with_corrupt_settings(): void {
		$this->assert_settings_are_corrupt();
		$title = 'Corrupt settings front page';
		self::factory()->post->create( array( 'post_title' => $title ) );
		$this->go_to( home_url( '/' ) );
		self::assertTrue( is_home(), 'the request resolves to the front page' );
		self::assertFalse( is_404() );
		ob_start();
		try {
			wp_head();
			while ( have_posts() ) {
				the_post();
				the_title( '<h2>', '</h2>' );
			}
			wp_footer();
		} finally {
			$html = (string) ob_get_clean();
		}
		self::assertStringContainsString( $title, $html );
		self::assertStringNotContainsString( 'broken', $html, 'the stored value is never echoed' );
	}

	/** The REST index answers and still lists the management namespace. */
	public function test_rest_index_answers_with_corrupt_settings(): void {
		$this->assert_settings_are_corrupt();
		$response = rest_do_request( new WP_REST_Request( 'GET', '/' ) );
		self::assertSame( 200, $response->get_status() );
		self::assertContains( 'xnetvn-agent-hub-wp/v1', $response->get_data()['namespaces'] );
	}
}
