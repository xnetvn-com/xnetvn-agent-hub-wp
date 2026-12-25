<?php
/**
 * Real uninstall, deactivation and unavailable-schema behavior in the isolated test database.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Integration;

use WP_UnitTestCase;
use XNetVN\AgentHubWP\Audit\Retention;
use XNetVN\AgentHubWP\Auth\PepperStore;
use XNetVN\AgentHubWP\Auth\Authenticator;
use XNetVN\AgentHubWP\Auth\FailureReason;
use XNetVN\AgentHubWP\Auth\HeaderExtractor;
use XNetVN\AgentHubWP\Domain\KeyId;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Http\RequestScope;
use XNetVN\AgentHubWP\Http\TransportGuard;
use XNetVN\AgentHubWP\Persistence\DeactivationProvider;
use XNetVN\AgentHubWP\Persistence\MigrationProvider;
use XNetVN\AgentHubWP\Persistence\Migrator;
use XNetVN\AgentHubWP\Persistence\Schema;
use XNetVN\AgentHubWP\Persistence\WpdbAuditRepository;
use XNetVN\AgentHubWP\Persistence\WpdbKeyRepository;
use XNetVN\AgentHubWP\Persistence\WpSiteSettings;
use XNetVN\AgentHubWP\RateLimit\SlidingWindowLimiter;
use XNetVN\AgentHubWP\RateLimit\WpBucketStore;
use XNetVN\AgentHubWP\Tests\Support\FrozenClock;
use XNetVN\AgentHubWP\Tests\Support\MemorySettings;
use XNetVN\AgentHubWP\Tests\Support\OptionReadStates;

/** Includes the actual PHP 7.2-safe entry point with its core-only guard. */
final class UninstallTest extends WP_UnitTestCase {
	use OptionReadStates;

	/** Plugin-owned option used to prove uninstall effects. */
	private const FIXTURE_OPTION = 'xnetvn_agent_hub_wp_rl_0000000002_sec02';

	/** Deterministic clock.
	 *
	 * @var FrozenClock
	 */
	private FrozenClock $clock;

	/** Install the schema and start every method from a clean default state. */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$this->clock = new FrozenClock( time() );
		( new Migrator( $wpdb, $this->clock ) )->migrate();
		// The isolated database keeps rows across tests; remove only this suite's plugin-owned fixtures.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit' ) );
		delete_option( WpSiteSettings::OPTION );
	}

	/** Restore real plugin tables even if an assertion fails after uninstall. */
	public function tear_down(): void {
		global $wpdb;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		( new Migrator( $wpdb, new FrozenClock( time() ) ) )->migrate();
		parent::tear_down();
	}
	/** A deliberate preservation choice keeps data while all cron is removed. */
	public function test_preservation_keeps_tables_and_options(): void {
		global $wpdb;
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		update_option( WpSiteSettings::OPTION, array( 'delete_data_on_uninstall' => false ), false );
		add_option( 'xnetvn_agent_hub_wp_rl_0000000001_fixture', '1', '', false );
		( new WpdbKeyRepository( $wpdb, $this->clock ) )->insert( new KeyId( 'abcdefghijkl' ), $user, 'Keep-data fixture', $this->scope(), str_repeat( 'a', 64 ), 1 );
		( new WpdbAuditRepository( $wpdb ) )->insert_batch(
			array(
				array(
					'occurred_at' => '2026-01-01 00:00:00',
					'request_id'  => '0123456789abcdef',
					'transport'   => 'http',
					'outcome'     => 'success',
					'arg_keys'    => array(),
					'key_id'      => 'abcdefghijkl',
					'user_id'     => $user,
				),
			)
		);
		wp_schedule_single_event( time() + 60, 'xnetvn_agent_hub_wp_purge_audit' );
		wp_schedule_single_event( time() + 60, 'xnetvn_agent_hub_wp_purge_audit_backlog' );
		wp_schedule_single_event( time() + 60, 'xnetvn_agent_hub_wp_notify_expiring_keys' );
		wp_schedule_single_event( time() + 60, 'xnetvn_agent_hub_wp_notify_expiring_keys_batch', array( 2 ) );
		$this->run_uninstall();
		self::assertFalse( wp_next_scheduled( 'xnetvn_agent_hub_wp_purge_audit' ) );
		self::assertFalse( wp_next_scheduled( 'xnetvn_agent_hub_wp_purge_audit_backlog' ) );
		self::assertFalse( wp_next_scheduled( 'xnetvn_agent_hub_wp_notify_expiring_keys' ) );
		self::assertFalse( wp_next_scheduled( 'xnetvn_agent_hub_wp_notify_expiring_keys_batch', array( 2 ) ) );
		self::assertSame( '1', get_option( 'xnetvn_agent_hub_wp_rl_0000000001_fixture' ) );
		foreach ( array( 'keys', 'audit' ) as $suffix ) {
			self::assertNotNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'xnetvn_agent_hub_wp_' . $suffix ) ) ) );
		}
		self::assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys' ) ) );
		self::assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE key_id = %s', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit', 'abcdefghijkl' ) ) );
	}

	/**
	 * Stored settings without a readable uninstall choice.
	 *
	 * @return array<string,array{string}>
	 */
	public function unreadable_choices(): array {
		return array(
			'serialized false' => array( 'b:0;' ),
			'plain string'     => array( 'broken' ),
			'null choice'      => array( 'a:1:{s:24:"delete_data_on_uninstall";N;}' ),
		);
	}

	/**
	 * A stored choice that cannot be read keeps the data, as an explicit choice to keep does.
	 *
	 * @dataProvider unreadable_choices
	 * @param string $raw Raw stored settings row.
	 */
	public function test_unreadable_choice_keeps_data( string $raw ): void {
		global $wpdb;
		$user = self::factory()->user->create();
		update_user_meta( $user, 'xnetvn_agent_hub_wp_notifications', '0' );
		update_option( 'xnetvn_agent_hub_wp_rl_0000000001_fixture', '1', false );
		self::assertSame(
			1,
			$wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => WpSiteSettings::OPTION,
					'option_value' => $raw,
					'autoload'     => 'off',
				)
			)
		);
		foreach ( array( WpSiteSettings::OPTION, 'alloptions', 'notoptions' ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}
		self::assertSame( $raw, $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, WpSiteSettings::OPTION ) ), 'the row is prepared' );
		$this->run_uninstall();
		foreach ( array( 'keys', 'audit' ) as $suffix ) {
			self::assertNotNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'xnetvn_agent_hub_wp_' . $suffix ) ) ) );
		}
		self::assertSame( $raw, $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, WpSiteSettings::OPTION ) ) );
		self::assertSame( '1', get_option( 'xnetvn_agent_hub_wp_rl_0000000001_fixture' ) );
		self::assertSame( (string) Schema::VERSION, (string) get_option( Migrator::VERSION_OPTION ) );
		self::assertSame( '0', get_user_meta( $user, 'xnetvn_agent_hub_wp_notifications', true ) );
	}

	/** Default deletion affects only exact plugin-owned names and tables. */
	public function test_default_deletion_is_owned_and_complete(): void {
		global $wpdb;
		$user = self::factory()->user->create();
		update_user_meta( $user, 'xnetvn_agent_hub_wp_notifications', '0' );
		delete_option( WpSiteSettings::OPTION );
		update_option( 'xnetvn_agent_hub_wp_pepper', 'synthetic', false );
		update_option( 'xnetvn_agent_hub_wp_rl_0000000001_fixture', '1', false );
		update_option( 'unrelated_xnetvn_agent_hub_wp_fixture', 'keep', false );
		update_option( 'xnetvnXagentXhubXwpXfixture', 'keep', false );
		wp_schedule_single_event( time() + 60, Retention::CONTINUE_HOOK );
		wp_schedule_single_event( time() + 60, 'xnetvn_agent_hub_wp_notify_expiring_keys_batch', array( 2 ) );
		( new WpdbKeyRepository( $wpdb, $this->clock ) )->insert( new KeyId( 'abcdefghijkl' ), $user, 'Delete-data fixture', $this->scope(), str_repeat( 'c', 64 ), 1 );
		( new WpdbAuditRepository( $wpdb ) )->insert_batch(
			array(
				array(
					'occurred_at' => '2026-01-01 00:00:00',
					'request_id'  => '0123456789abcdef',
					'transport'   => 'http',
					'outcome'     => 'success',
					'arg_keys'    => array(),
					'key_id'      => 'abcdefghijkl',
					'user_id'     => $user,
				),
			)
		);
		$admin           = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$unrelated_table = $wpdb->prefix . 'fr25_unrelated';
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i ( id int unsigned NOT NULL )', $unrelated_table ) );
		$this->expectOutputString( '' );
		$this->run_uninstall();
		self::assertSame( '', get_user_meta( $user, 'xnetvn_agent_hub_wp_notifications', true ) );
		self::assertFalse( get_option( 'xnetvn_agent_hub_wp_pepper' ) );
		self::assertFalse( get_option( Migrator::VERSION_OPTION ) );
		self::assertFalse( get_option( 'xnetvn_agent_hub_wp_rl_0000000001_fixture' ) );
		self::assertSame( 'keep', get_option( 'unrelated_xnetvn_agent_hub_wp_fixture' ) );
		self::assertSame( 'keep', get_option( 'xnetvnXagentXhubXwpXfixture' ) );
		self::assertFalse( wp_next_scheduled( Retention::CONTINUE_HOOK ) );
		self::assertFalse( wp_next_scheduled( 'xnetvn_agent_hub_wp_notify_expiring_keys_batch', array( 2 ) ) );
		try {
			foreach ( array( 'keys', 'audit' ) as $suffix ) {
				self::assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'xnetvn_agent_hub_wp_' . $suffix ) ) ) );
			}
			self::assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_value LIKE %s', $wpdb->options, '%' . $wpdb->esc_like( str_repeat( 'c', 64 ) ) . '%' ) ) );
			self::assertNotNull( get_userdata( $admin ) );
			$admin_user = get_userdata( $admin );
			self::assertInstanceOf( \WP_User::class, $admin_user );
			self::assertSame( array( 'administrator' ), $admin_user->roles );
			self::assertSame( 'keep', get_option( 'unrelated_xnetvn_agent_hub_wp_fixture' ) );
			self::assertNotNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $unrelated_table ) ) ) );
			self::assertTrue( xnetvn_agent_hub_wp_uninstall_site() );
			foreach ( array( 'keys', 'audit' ) as $suffix ) {
				self::assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'xnetvn_agent_hub_wp_' . $suffix ) ) ) );
			}
		} finally {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $unrelated_table ) );
		}
		( new Migrator( $wpdb, new FrozenClock( time() ) ) )->migrate();
	}

	/** Deactivation clears owned cron and keeps credentials. */
	public function test_deactivation_clears_owned_cron_and_keeps_credentials(): void {
		global $wpdb;
		$user  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$table = $wpdb->prefix . 'xnetvn_agent_hub_wp_keys';
		( new WpdbKeyRepository( $wpdb, $this->clock ) )->insert( new KeyId( 'abcdefghijkl' ), $user, 'Deactivation fixture', $this->scope(), str_repeat( 'a', 64 ), 1 );
		wp_schedule_single_event( time() + 60, 'xnetvn_agent_hub_wp_purge_audit' );
		wp_schedule_single_event( time() + 60, 'xnetvn_agent_hub_wp_purge_audit_backlog' );
		wp_schedule_single_event( time() + 60, 'xnetvn_agent_hub_wp_notify_expiring_keys' );
		wp_schedule_single_event( time() + 60, 'xnetvn_agent_hub_wp_notify_expiring_keys_batch', array( 2 ) );
		$keys_before  = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		$audit_before = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit' ) );
		( new DeactivationProvider( XNETVN_AGENT_HUB_WP_FILE ) )->unschedule( false );
		self::assertFalse( wp_next_scheduled( 'xnetvn_agent_hub_wp_purge_audit' ) );
		self::assertFalse( wp_next_scheduled( 'xnetvn_agent_hub_wp_purge_audit_backlog' ) );
		self::assertFalse( wp_next_scheduled( 'xnetvn_agent_hub_wp_notify_expiring_keys' ) );
		self::assertFalse( wp_next_scheduled( 'xnetvn_agent_hub_wp_notify_expiring_keys_batch', array( 2 ) ) );
		self::assertSame( $keys_before, $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ) );
		self::assertSame( $audit_before, $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit' ) ) );
	}

	/** Missing key storage fails closed and the next migration recreates it. */
	public function test_authentication_fails_closed_when_the_key_table_is_absent(): void {
		global $wpdb;
		$settings = new MemorySettings( array( 'allowed_origins' => array() ) );
		$limits   = new SlidingWindowLimiter( new WpBucketStore( $wpdb ), $this->clock );
		$request  = new RequestScope();
		$auth     = new Authenticator( new WpdbKeyRepository( $wpdb, $this->clock ), new PepperStore(), $settings, new HeaderExtractor( $settings ), $limits, new TransportGuard( $settings ), $request, $this->clock );
		$table    = $wpdb->prefix . 'xnetvn_agent_hub_wp_keys';
		$server   = array(
			'HTTP_AUTHORIZATION' => $_SERVER['HTTP_AUTHORIZATION'] ?? null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored unchanged after the test.
			'REMOTE_ADDR'        => $_SERVER['REMOTE_ADDR'] ?? null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Restored unchanged after the test.
		);
		$suppress = $wpdb->suppress_errors( true );
		try {
			$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer xnv_aaaaaaaaaaaa_' . str_repeat( 'A', 43 );
			$_SERVER['REMOTE_ADDR']        = '203.0.113.7';
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			self::assertSame( 0, $auth->authenticate() );
			self::assertSame( FailureReason::Unavailable, $request->failure );
			self::assertSame( 503, $request->failure->status() );
			self::assertNull( $request->context );
		} finally {
			$wpdb->suppress_errors( $suppress );
			foreach ( $server as $name => $value ) {
				if ( null === $value ) {
					unset( $_SERVER[ $name ] );
				} else {
					$_SERVER[ $name ] = $value;
				}
			}
		}
		delete_option( Migrator::VERSION_OPTION );
		$wpdb->last_error = '';
		( new MigrationProvider( XNETVN_AGENT_HUB_WP_FILE, new Migrator( $wpdb, $this->clock ) ) )->ensure_schema();
		self::assertNotNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) );
		self::assertSame( (string) Schema::VERSION, (string) get_option( Migrator::VERSION_OPTION ) );
	}

	/** Network uninstall respects each site's delete-data choice and leaves no orphaned reference. */
	public function test_network_uninstall_respects_each_site_choice(): void {
		$this->skipWithoutMultisite();
		global $wpdb;
		$main = max( 1, (int) get_current_blog_id() );
		update_option( WpSiteSettings::OPTION, array( 'delete_data_on_uninstall' => false ), false );
		$first  = self::factory()->blog->create();
		$second = self::factory()->blog->create();
		$hooks  = array( 'xnetvn_agent_hub_wp_purge_audit', 'xnetvn_agent_hub_wp_purge_audit_backlog', 'xnetvn_agent_hub_wp_notify_expiring_keys', 'xnetvn_agent_hub_wp_notify_expiring_keys_batch' );
		try {
			foreach ( array( $main, $first, $second ) as $blog_id ) {
				switch_to_blog( $blog_id );
				if ( $blog_id !== $main ) {
					( new Migrator( $wpdb, $this->clock ) )->migrate();
					$user = self::factory()->user->create( array( 'role' => 'editor' ) );
					( new WpdbKeyRepository( $wpdb, $this->clock ) )->insert( new KeyId( 'abcdefghijkl' ), $user, 'Network fixture', $this->scope(), str_repeat( 'a', 64 ), 1 );
					( new WpdbAuditRepository( $wpdb ) )->insert_batch(
						array(
							array(
								'occurred_at' => '2026-01-01 00:00:00',
								'request_id'  => '0123456789abcdef',
								'transport'   => 'http',
								'outcome'     => 'success',
								'arg_keys'    => array(),
								'key_id'      => 'abcdefghijkl',
								'user_id'     => $user,
							),
						)
					);
				}
				foreach ( $hooks as $hook ) {
					wp_schedule_single_event( time() + 60, $hook, 'xnetvn_agent_hub_wp_notify_expiring_keys_batch' === $hook ? array( 2 ) : array() );
				}
				restore_current_blog();
			}
			switch_to_blog( $first );
			update_option( WpSiteSettings::OPTION, array( 'delete_data_on_uninstall' => false ), false );
			restore_current_blog();
			$this->run_uninstall();
			foreach ( array( $main, $first ) as $blog_id ) {
				switch_to_blog( $blog_id );
				foreach ( array( 'keys', 'audit' ) as $suffix ) {
					self::assertNotNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'xnetvn_agent_hub_wp_' . $suffix ) ) ) );
				}
				foreach ( $hooks as $hook ) {
					self::assertFalse( wp_next_scheduled( $hook, 'xnetvn_agent_hub_wp_notify_expiring_keys_batch' === $hook ? array( 2 ) : array() ) );
				}
				restore_current_blog();
			}
			switch_to_blog( $first );
			self::assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i a JOIN %i s ON s.key_id = a.key_id AND s.user_id = a.user_id WHERE a.key_id = %s', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys', 'abcdefghijkl' ) ) );
			restore_current_blog();
			switch_to_blog( $second );
			foreach ( array( 'keys', 'audit' ) as $suffix ) {
				self::assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'xnetvn_agent_hub_wp_' . $suffix ) ) ) );
			}
			foreach ( $hooks as $hook ) {
				self::assertFalse( wp_next_scheduled( $hook, 'xnetvn_agent_hub_wp_notify_expiring_keys_batch' === $hook ? array( 2 ) : array() ) );
			}
			restore_current_blog();
		} finally {
			if ( get_current_blog_id() !== $main ) {
				restore_current_blog();
			}
			switch_to_blog( $main );
			delete_option( WpSiteSettings::OPTION );
			( new Migrator( $wpdb, $this->clock ) )->migrate();
			restore_current_blog();
		}
	}

	/**
	 * Option read states.
	 *
	 * @return array<string,array{string}>
	 */
	public function option_read_states(): array {
		return array(
			'first' => array( 'first' ),
			'all'   => array( 'all' ),
			'cache' => array( 'cache' ),
		);
	}

	/**
	 * An unconfirmed uninstall choice keeps tables, options and user preferences.
	 *
	 * @dataProvider option_read_states
	 * @param string $state Read state.
	 */
	public function test_unconfirmed_choice_keeps_data( string $state ): void {
		global $wpdb;
		$user = self::factory()->user->create();
		update_user_meta( $user, 'xnetvn_agent_hub_wp_notifications', '0' );
		update_option( 'xnetvn_agent_hub_wp_rl_0000000001_fixture', '1', false );
		update_option( self::FIXTURE_OPTION, '1', false );
		$settings = array_merge(
			WpSiteSettings::DEFAULTS,
			array(
				'tier_ceiling'             => 'read',
				'max_keys_per_user'        => 3,
				'delete_data_on_uninstall' => false,
			)
		);
		self::assertNotSame( WpSiteSettings::DEFAULTS, $settings, 'the stored array differs from the defaults' );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Builds a raw stored row.
		$raw = serialize( $settings );
		self::assertSame(
			1,
			$wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => WpSiteSettings::OPTION,
					'option_value' => $raw,
					'autoload'     => 'off',
				)
			)
		);
		try {
			$this->with_option_read_state(
				$state,
				WpSiteSettings::OPTION,
				function () {
					$this->run_uninstall();
				}
			);
			foreach ( array( 'keys', 'audit' ) as $suffix ) {
				self::assertNotNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'xnetvn_agent_hub_wp_' . $suffix ) ) ) );
			}
			self::assertSame( $raw, $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, WpSiteSettings::OPTION ) ) );
			self::assertSame( '1', get_option( 'xnetvn_agent_hub_wp_rl_0000000001_fixture' ) );
			self::assertSame( '1', get_option( self::FIXTURE_OPTION ) );
			self::assertSame( '0', get_user_meta( $user, 'xnetvn_agent_hub_wp_notifications', true ) );
		} finally {
			remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
			( new Migrator( $wpdb, $this->clock ) )->migrate();
			foreach ( array( 'xnetvn_agent_hub_wp_rl_0000000001_fixture', self::FIXTURE_OPTION ) as $option ) {
				delete_option( $option );
			}
		}
	}

	/** Settings without the uninstall choice still delete tables and plugin options. */
	public function test_settings_without_choice_delete_the_data(): void {
		global $wpdb;
		update_option( self::FIXTURE_OPTION, '1', false );
		$raw = 'a:1:{s:7:"enabled";b:1;}';
		self::assertSame(
			1,
			$wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => WpSiteSettings::OPTION,
					'option_value' => $raw,
					'autoload'     => 'off',
				)
			)
		);
		foreach ( array( WpSiteSettings::OPTION, self::FIXTURE_OPTION, 'alloptions', 'notoptions' ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}
		try {
			$this->run_uninstall();
			foreach ( array( 'keys', 'audit' ) as $suffix ) {
				self::assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'xnetvn_agent_hub_wp_' . $suffix ) ) ) );
			}
			self::assertNull( $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, WpSiteSettings::OPTION ) ) );
			self::assertFalse( get_option( self::FIXTURE_OPTION ) );
		} finally {
			remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
			( new Migrator( $wpdb, $this->clock ) )->migrate();
			delete_option( self::FIXTURE_OPTION );
		}
	}

	/**
	 * In a network only the site with unreadable settings keeps its data and user preferences stay.
	 */
	public function test_network_uninstall_keeps_the_site_with_unreadable_settings(): void {
		$this->skipWithoutMultisite();
		global $wpdb;
		$main   = max( 1, (int) get_current_blog_id() );
		$second = self::factory()->blog->create();
		$third  = self::factory()->blog->create();
		$user   = self::factory()->user->create();
		$sites  = array( $main, $second, $third );
		update_user_meta( $user, 'xnetvn_agent_hub_wp_notifications', '0' );
		try {
			foreach ( $sites as $blog_id ) {
				switch_to_blog( $blog_id );
				try {
					( new Migrator( $wpdb, $this->clock ) )->migrate();
					delete_option( WpSiteSettings::OPTION );
					update_option( self::FIXTURE_OPTION, '1', false );
					if ( $blog_id === $second ) {
						self::assertSame(
							1,
							$wpdb->insert(
								$wpdb->options,
								array(
									'option_name'  => WpSiteSettings::OPTION,
									'option_value' => 'b:0;',
									'autoload'     => 'off',
								)
							)
						);
					}
					foreach ( array( WpSiteSettings::OPTION, self::FIXTURE_OPTION, 'alloptions', 'notoptions' ) as $key ) {
						wp_cache_delete( $key, 'options' );
					}
				} finally {
					restore_current_blog();
				}
			}
			$this->run_uninstall();
			foreach ( $sites as $blog_id ) {
				switch_to_blog( $blog_id );
				try {
					if ( $blog_id === $second ) {
						foreach ( array( 'keys', 'audit' ) as $suffix ) {
							self::assertNotNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'xnetvn_agent_hub_wp_' . $suffix ) ) ) );
						}
						self::assertSame( 'b:0;', $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, WpSiteSettings::OPTION ) ) );
						self::assertSame( '1', get_option( self::FIXTURE_OPTION ) );
					} else {
						foreach ( array( 'keys', 'audit' ) as $suffix ) {
							self::assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'xnetvn_agent_hub_wp_' . $suffix ) ) ) );
						}
						self::assertFalse( get_option( self::FIXTURE_OPTION ) );
					}
				} finally {
					restore_current_blog();
				}
			}
			self::assertSame( '0', get_user_meta( $user, 'xnetvn_agent_hub_wp_notifications', true ) );
		} finally {
			remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
			foreach ( $sites as $blog_id ) {
				switch_to_blog( $blog_id );
				try {
					delete_option( WpSiteSettings::OPTION );
					delete_option( self::FIXTURE_OPTION );
					( new Migrator( $wpdb, $this->clock ) )->migrate();
				} finally {
					restore_current_blog();
				}
			}
		}
	}

	/** Build a bounded editorial scope. */
	private function scope(): Scope {
		return new Scope( RiskTier::Write, array( 'content', 'media' ), array( 'xnetvn/create-post' ), array( 'xnetvn/delete-post' ) );
	}

	/** Run only with the WordPress uninstall guard in the test environment. */
	private function run_uninstall(): void {
		// Core's test harness rewrites DROP into DROP TEMPORARY; this test must exercise the real plugin tables in the isolated test database.
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core uninstall guard for the actual entry point test.
			define( 'WP_UNINSTALL_PLUGIN', 'xnetvn-agent-hub-wp/xnetvn-agent-hub-wp.php' );
		}
		require dirname( __DIR__, 2 ) . '/uninstall.php';
	}
}
