<?php
/**
 * Fail-closed repair of an unavailable policy snapshot.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Persistence;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Persistence\SettingsValidationException;
use XNetVN\AgentHubWP\Persistence\WpSiteSettings;

/** Uses no service or WordPress bootstrap. */
final class SettingsRepairTest extends TestCase {
	/** Initialize isolated WordPress function substitutes. */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	/** Remove every function substitute. */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/** Invalid explicit updates report fixed field-keyed messages and never echo submitted values. */
	public function test_invalid_update_reports_field_keyed_params_without_values(): void {
		try {
			( new WpSiteSettings() )->prepare_update(
				array(
					'allowed_origins'   => array( 'example.com' ),
					'max_keys_per_user' => 0,
				)
			);
			self::fail( 'Invalid settings must be rejected.' );
		} catch ( SettingsValidationException $exception ) {
			self::assertSame(
				array(
					'allowed_origins'   => 'Invalid allowed origin.',
					'max_keys_per_user' => 'Invalid numeric setting.',
				),
				$exception->params()
			);
			$encoded = json_encode( $exception->params(), JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Unit assertion over fixed messages.
			self::assertStringNotContainsString( 'example.com', $encoded );
		}
	}

	/** An unrelated partial preference must not rebuild an unknown security policy. */
	public function test_partial_repair_of_non_array_snapshot_is_rejected(): void {
		Functions\when( 'get_option' )->justReturn( 'invalid-policy-snapshot' );
		$this->expectException( \InvalidArgumentException::class );
		( new WpSiteSettings() )->prepare_update( array( 'notify_key_created' => false ) );
	}

	/** A complete explicit replacement may choose a restrictive new policy. */
	public function test_complete_explicit_replacement_is_accepted(): void {
		Functions\when( 'get_option' )->justReturn( 'invalid-policy-snapshot' );
		$replacement = array_merge(
			WpSiteSettings::DEFAULTS,
			array(
				'enabled'                => false,
				'tier_ceiling'           => 'read',
				'allowed_roles_override' => array(),
			)
		);
		Functions\when( 'wp_roles' )->justReturn( (object) array( 'roles' => array() ) );
		$result = ( new WpSiteSettings() )->prepare_update( $replacement );
		self::assertFalse( $result['enabled'] );
		self::assertSame( 'read', $result['tier_ceiling'] );
		self::assertSame( array(), $result['allowed_roles_override'] );
	}

	/** An unknown stored field refuses a partial update until every default key is replaced. */
	public function test_unknown_stored_field_refuses_a_partial_update(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'invented_field' => 'x',
				'tier_ceiling'   => 'read',
			)
		);
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'An unavailable policy snapshot requires a complete explicit replacement.' );
		( new WpSiteSettings() )->prepare_update( array( 'notify_key_created' => false ) );
	}

	/** A complete explicit replacement may repair stored settings with an unknown field. */
	public function test_unknown_stored_field_accepts_a_complete_replacement(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'invented_field' => 'x',
				'tier_ceiling'   => 'read',
			)
		);
		$replacement = array_merge(
			WpSiteSettings::DEFAULTS,
			array(
				'enabled'      => false,
				'tier_ceiling' => 'read',
			)
		);
		$result      = ( new WpSiteSettings() )->prepare_update( $replacement );
		self::assertSame( $replacement, $result );
	}
}
