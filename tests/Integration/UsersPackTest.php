<?php
/**
 * Users pack profile read permissions and privacy.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Integration;

use WP_UnitTestCase;
use XNetVN\AgentHubWP\Abilities\DefinitionFactory;
use XNetVN\AgentHubWP\Abilities\OutputPipeline;
use XNetVN\AgentHubWP\Abilities\Packs\Users\UsersPack;
use XNetVN\AgentHubWP\Abilities\ReasonMapper;
use XNetVN\AgentHubWP\Persistence\WpSiteSettings;

/** Uses real core users and the users controller. */
final class UsersPackTest extends WP_UnitTestCase {
	/**
	 * Tools.
	 *
	 * @var array<string,\XNetVN\AgentHubWP\Contracts\AbilitySpec>
	 */
	private array $tools = array();
	/**
	 * Settings.
	 *
	 * @var WpSiteSettings
	 */
	private WpSiteSettings $settings;

	/** Real core server and an editor actor. */
	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Reset the core REST fixture.
		$wp_rest_server = new \WP_REST_Server();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Register real core controller fixtures.
		do_action( 'rest_api_init', $wp_rest_server );
		$actor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $actor );
		$this->settings = new WpSiteSettings();
		foreach ( ( new UsersPack( new DefinitionFactory() ) )->definitions() as $tool ) {
			$this->tools[ $tool->descriptor()->name ] = $tool;
		}
	}

	/**
	 * Execute a schema-valid request through final output checks.
	 *
	 * @param string              $name Tool.
	 * @param array<string,mixed> $args Arguments.
	 * @return mixed
	 */
	private function call( string $name, array $args = array() ): mixed {
		$tool = $this->tools[ 'xnetvn/' . $name ];
		if ( true !== rest_validate_value_from_schema( $args, $tool->input_schema() ) ) {
			return ReasonMapper::error( 'invalid_params' );
		}
		$result = $tool->execute( $args );
		return ( new OutputPipeline( $this->settings ) )->process( $result, $tool->output_schema() );
	}

	/** One strict contract. */
	public function test_contract(): void {
		self::assertCount( 1, $this->tools );
		self::assertArrayHasKey( 'xnetvn/get-my-profile', $this->tools );
		\XNetVN\AgentHubWP\Tests\Contract\PackContractTestCase::assert_pack_contract( new UsersPack( new DefinitionFactory() ) );
	}

	/** My profile is readable. */
	public function test_my_profile_readable(): void {
		$res = $this->call( 'get-my-profile', array() );
		self::assertIsArray( $res );
		self::assertSame( get_current_user_id(), $res['id'] );
	}

	/** Default profile output hides sensitive and removed fields. */
	public function test_my_profile_hides_sensitive_fields(): void {
		$res = $this->call( 'get-my-profile', array() );
		self::assertIsArray( $res );
		self::assertArrayNotHasKey( 'email', $res );
		self::assertArrayNotHasKey( 'username', $res );
		self::assertArrayNotHasKey( 'status', $res );
		self::assertArrayNotHasKey( 'protected', $res );
		self::assertArrayNotHasKey( 'ban', $res );
	}

	/** Canary values never reach audit. */
	public function test_canary_absent_from_audit(): void {
		global $wpdb;
		$canary = 'CANARY-' . wp_rand();
		$this->call( 'get-my-profile', array( 'fields' => array( $canary ) ) );
		$table = $wpdb->prefix . 'xnetvn_agent_hub_wp_audit';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Canary audit check.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $exists !== $table ) {
			self::markTestSkipped( 'Audit table unavailable.' );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table name via %i placeholder.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 20', $table ), ARRAY_A );
		self::assertStringNotContainsString( $canary, wp_json_encode( $rows ? $rows : array() ) );
	}

	/** A profile without visible metadata carries an empty JSON object. */
	public function test_empty_profile_meta_is_a_json_object(): void {
		$this->unregister_all_meta_keys();
		$result = $this->call( 'get-my-profile', array( 'fields' => array( 'meta' ) ) );
		self::assertIsArray( $result );
		$text = (string) wp_json_encode( $result );
		self::assertStringContainsString( '"meta":{}', $text );
		$schema = json_decode( (string) wp_json_encode( $this->tools['xnetvn/get-my-profile']->output_schema() ) );
		self::assertTrue( ( new \Opis\JsonSchema\Validator() )->validate( json_decode( $text ), $schema )->isValid() );
	}
}
