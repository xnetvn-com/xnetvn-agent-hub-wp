<?php
/**
 * Stored option reads keep data while the database has not confirmed absence.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Integration;

use WP_UnitTestCase;
use XNetVN\AgentHubWP\Abilities\DefinitionFactory;
use XNetVN\AgentHubWP\Abilities\OutputPipeline;
use XNetVN\AgentHubWP\Abilities\Packs\System\SystemPack;
use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Abilities\SchemaBuilder;
use XNetVN\AgentHubWP\Admin\Pages;
use XNetVN\AgentHubWP\Auth\Pepper;
use XNetVN\AgentHubWP\Auth\PepperStore;
use XNetVN\AgentHubWP\Http\RequestScope;
use XNetVN\AgentHubWP\Persistence\Migrator;
use XNetVN\AgentHubWP\Persistence\Schema;
use XNetVN\AgentHubWP\Persistence\StorageException;
use XNetVN\AgentHubWP\Persistence\WpSiteSettings;
use XNetVN\AgentHubWP\Policy\Policy;
use XNetVN\AgentHubWP\Tests\Support\FrozenClock;
use XNetVN\AgentHubWP\Tests\Support\OptionReadStates;

/** Exercises every unconfirmed read state against the real WordPress database. */
final class StoredOptionStatesTest extends WP_UnitTestCase {
	use OptionReadStates;

	/** Start every method without plugin settings or pepper rows. */
	public function set_up(): void {
		parent::set_up();
		delete_option( WpSiteSettings::OPTION );
		delete_option( PepperStore::OPTION );
		foreach ( array( WpSiteSettings::OPTION, PepperStore::OPTION, 'alloptions', 'notoptions' ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}
	}

	/**
	 * Stored settings and their raw row value.
	 *
	 * @return array{0:array<string,mixed>,1:string}
	 */
	private function prepare_settings_row(): array {
		$stored = array_merge(
			WpSiteSettings::DEFAULTS,
			array(
				'tier_ceiling'             => 'read',
				'max_keys_per_user'        => 3,
				'delete_data_on_uninstall' => false,
			)
		);
		self::assertNotSame( WpSiteSettings::DEFAULTS, $stored, 'the stored array differs from the defaults' );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Builds a raw stored row.
		$raw = serialize( $stored );
		$this->insert_raw_option( WpSiteSettings::OPTION, $raw );
		self::assertSame( $raw, $this->raw_option( WpSiteSettings::OPTION ), 'the row is prepared' );
		return array( $stored, $raw );
	}

	/**
	 * Insert one non-autoloaded option row and clear its cache entries.
	 *
	 * @param string $name Option name.
	 * @param string $raw  Raw option value.
	 */
	private function insert_raw_option( string $name, string $raw ): void {
		global $wpdb;
		delete_option( $name );
		foreach ( array( $name, 'alloptions', 'notoptions' ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}
		self::assertSame(
			1,
			$wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => $name,
					'option_value' => $raw,
					'autoload'     => 'off',
				)
			)
		);
	}

	/**
	 * Read one raw option value without the option functions.
	 *
	 * @param string $name Option name.
	 * @return string|null
	 */
	private function raw_option( string $name ): ?string {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
		return null === $value ? null : (string) $value;
	}

	/**
	 * Construct an independent page provider.
	 *
	 * @return Pages
	 */
	private function pages(): Pages {
		$settings = new WpSiteSettings();
		$registry = new Registry( new Policy( $settings ), new RequestScope(), new OutputPipeline( $settings ) );
		$registry->add_pack( new SystemPack( new DefinitionFactory(), $registry, new RequestScope(), new SchemaBuilder() ) );
		$registry->load_packs();
		return new Pages( dirname( __DIR__, 2 ) . '/xnetvn-agent-hub-wp.php', $settings, $registry );
	}

	/**
	 * Option read states.
	 *
	 * @return array<string,array{string}>
	 */
	public function read_states(): array {
		return array(
			'first' => array( 'first' ),
			'all'   => array( 'all' ),
			'cache' => array( 'cache' ),
		);
	}

	/**
	 * An unconfirmed read returns stored settings or stops as unavailable.
	 *
	 * @dataProvider read_states
	 * @param string $state Read state.
	 */
	public function test_unconfirmed_settings_are_not_replaced_by_defaults( string $state ): void {
		list( $stored, $raw ) = $this->prepare_settings_row();
		$outcome              = $this->with_option_read_state(
			$state,
			WpSiteSettings::OPTION,
			static function () {
				try {
					return ( new WpSiteSettings() )->all();
				} catch ( StorageException $exception ) {
					return $exception;
				}
			}
		);
		if ( 'all' === $state ) {
			self::assertInstanceOf( StorageException::class, $outcome );
		} else {
			self::assertSame( $stored, $outcome );
		}
		self::assertSame( $raw, $this->raw_option( WpSiteSettings::OPTION ) );
	}

	/**
	 * An unconfirmed settings row is not replaced by seeded defaults.
	 *
	 * @dataProvider read_states
	 * @param string $state Read state.
	 */
	public function test_unconfirmed_settings_row_is_not_seeded( string $state ): void {
		if ( isset( get_registered_settings()[ WpSiteSettings::OPTION ] ) ) {
			unregister_setting( 'xnetvn_agent_hub_wp', WpSiteSettings::OPTION );
		}
		self::assertFalse( has_filter( 'default_option_' . WpSiteSettings::OPTION, 'filter_default_option' ), 'no default is registered yet' );
		list( , $raw ) = $this->prepare_settings_row();
		$this->with_option_read_state(
			$state,
			WpSiteSettings::OPTION,
			function () {
				$this->pages()->settings_api();
			}
		);
		self::assertSame( $raw, $this->raw_option( WpSiteSettings::OPTION ) );
		self::assertArrayHasKey( WpSiteSettings::OPTION, get_registered_settings() );
	}

	/**
	 * An accepted update changes only its field; an unconfirmed one leaves the row untouched.
	 *
	 * @dataProvider read_states
	 * @param string $state Read state.
	 */
	public function test_unconfirmed_settings_survive_an_update( string $state ): void {
		list( $stored, $raw ) = $this->prepare_settings_row();
		$outcome              = $this->with_option_read_state(
			$state,
			WpSiteSettings::OPTION,
			static function () {
				try {
					return ( new WpSiteSettings() )->update( array( 'max_keys_per_user' => 4 ) );
				} catch ( StorageException $exception ) {
					return $exception;
				}
			}
		);
		if ( 'all' === $state ) {
			self::assertInstanceOf( StorageException::class, $outcome );
			self::assertSame( $raw, $this->raw_option( WpSiteSettings::OPTION ) );
			return;
		}
		$expected                      = $stored;
		$expected['max_keys_per_user'] = 4;
		self::assertSame( $expected, $outcome );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Compares the stored row bytes.
		self::assertSame( serialize( $expected ), $this->raw_option( WpSiteSettings::OPTION ) );
	}

	/**
	 * A refused save keeps the stored row while the read state is unconfirmed.
	 *
	 * @dataProvider read_states
	 * @param string $state Read state.
	 */
	public function test_unconfirmed_settings_survive_a_refused_save( string $state ): void {
		list( , $raw ) = $this->prepare_settings_row();
		$updates       = array( array( 'unknown_policy' => '1' ) );
		if ( 'all' === $state ) {
			$updates[] = array( 'max_keys_per_user' => '4' );
		}
		$died = $this->with_option_read_state(
			$state,
			WpSiteSettings::OPTION,
			function () use ( $updates ) {
				$this->pages()->settings_api();
				$died = 0;
				foreach ( $updates as $update ) {
					try {
						update_option( WpSiteSettings::OPTION, $update );
					} catch ( \WPDieException $exception ) {
						self::assertSame( 503, $exception->getCode() );
						++$died;
					}
				}
				return $died;
			}
		);
		self::assertSame( 'all' === $state ? count( $updates ) : 0, $died );
		self::assertSame( $raw, $this->raw_option( WpSiteSettings::OPTION ) );
	}

	/**
	 * An unconfirmed pepper read keeps the stored pepper or stops as unavailable.
	 *
	 * @dataProvider read_states
	 * @param string $state Read state.
	 */
	public function test_unconfirmed_pepper_is_kept( string $state ): void {
		$before = ( new PepperStore() )->current();
		$raw    = $this->raw_option( PepperStore::OPTION );
		self::assertIsString( $raw );
		$outcome = $this->with_option_read_state(
			$state,
			PepperStore::OPTION,
			static function () {
				try {
					return ( new PepperStore() )->current();
				} catch ( StorageException $exception ) {
					return $exception;
				}
			}
		);
		if ( 'all' === $state ) {
			self::assertInstanceOf( StorageException::class, $outcome );
		} else {
			self::assertInstanceOf( Pepper::class, $outcome );
			self::assertSame( $before->id, $outcome->id );
			self::assertTrue( hash_equals( $before->reveal(), $outcome->reveal() ), 'the pepper value is unchanged' );
		}
		self::assertTrue( $raw === $this->raw_option( PepperStore::OPTION ), 'the raw pepper row is unchanged' );
	}

	/**
	 * An unconfirmed schema version keeps the stored row and stops as unavailable.
	 *
	 * @dataProvider read_states
	 * @param string $state Read state.
	 */
	public function test_unconfirmed_schema_version_is_kept( string $state ): void {
		$previous = $this->raw_option( Migrator::VERSION_OPTION );
		$raw      = (string) ( Schema::VERSION + 1 );
		$this->insert_raw_option( Migrator::VERSION_OPTION, $raw );
		try {
			$outcome = $this->with_option_read_state(
				$state,
				Migrator::VERSION_OPTION,
				static function () {
					global $wpdb;
					try {
						( new Migrator( $wpdb, new FrozenClock( time() ) ) )->migrate();
					} catch ( StorageException $exception ) {
						return $exception;
					}
					return null;
				}
			);
			self::assertInstanceOf( StorageException::class, $outcome );
			self::assertSame( $raw, $this->raw_option( Migrator::VERSION_OPTION ) );
		} finally {
			if ( null === $previous ) {
				delete_option( Migrator::VERSION_OPTION );
			} else {
				$this->insert_raw_option( Migrator::VERSION_OPTION, $previous );
			}
		}
	}
}
