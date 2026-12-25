<?php
/**
 * Real database migration and credential repository tests.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Integration;

use DateTimeImmutable;
use WP_UnitTestCase;
use XNetVN\AgentHubWP\Auth\KeyHasher;
use XNetVN\AgentHubWP\Domain\KeyId;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Persistence\Migrator;
use XNetVN\AgentHubWP\Persistence\Schema;
use XNetVN\AgentHubWP\Persistence\WpdbAuditRepository;
use XNetVN\AgentHubWP\Persistence\WpdbKeyRepository;
use XNetVN\AgentHubWP\Persistence\WpPrivacyStore;
use XNetVN\AgentHubWP\Tests\Support\FrozenClock;

/** Validates schema and lifecycle against the installed WordPress database. */
final class PersistenceTest extends WP_UnitTestCase {
	/** Activity table of schema version 3, frozen as it was released to the test sites. */
	private const VERSION_3_AUDIT = "CREATE TABLE %i (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
occurred_at datetime NOT NULL,
request_id char(16) NOT NULL,
key_id char(12) NULL,
user_id bigint(20) unsigned NULL,
transport varchar(8) NOT NULL,
protocol_version varchar(16) NULL,
mcp_method varchar(40) NULL,
ability varchar(191) NULL,
outcome varchar(16) NOT NULL,
error_code varchar(64) NULL,
duration_ms int(10) unsigned NULL,
ip varchar(45) NULL,
ua_short varchar(120) NULL,
arg_keys text NULL,
principal_type varchar(16) NOT NULL DEFAULT 'user',
credential_ref varchar(16) NULL,
blog_id bigint(20) unsigned NOT NULL DEFAULT 1,
PRIMARY KEY  (id),
KEY occurred_at (occurred_at),
KEY key_time (key_id,occurred_at),
KEY user_time (user_id,occurred_at),
KEY ability_time (ability,occurred_at),
KEY blog_principal_cred_time (blog_id,principal_type,credential_ref,occurred_at)
)";
	/** Website-key table of schema version 3. */
	private const VERSION_3_SITE_KEYS = 'CREATE TABLE %i (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
key_id varchar(12) NOT NULL,
blog_id bigint(20) unsigned NOT NULL,
name varchar(100) NOT NULL,
secret_hash varchar(64) NOT NULL,
pepper_id int(10) unsigned NOT NULL,
scope_json longtext NOT NULL,
expires_at datetime NOT NULL,
created_at datetime NOT NULL,
created_by bigint(20) unsigned NULL,
revoked_at datetime NULL,
revoked_by bigint(20) unsigned NULL,
revoke_reason varchar(64) NULL,
last_used_at datetime NULL,
last_used_ip varchar(45) NULL,
last_used_ua varchar(255) NULL,
PRIMARY KEY  (id),
UNIQUE KEY key_id (key_id),
KEY blog_active (blog_id,revoked_at,expires_at)
)';
	/** Test clock.
	 *
	 * @var FrozenClock
	 */
	private FrozenClock $clock;
	/** Repository under test.
	 *
	 * @var WpdbKeyRepository
	 */
	private WpdbKeyRepository $keys;

	/** Prepare the schema and empty plugin-owned test tables. */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$this->clock = new FrozenClock( 1791072000 );
		( new Migrator( $wpdb, $this->clock ) )->migrate();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit' ) );
		$this->keys = new WpdbKeyRepository( $wpdb, $this->clock );
	}

	/** Migration is idempotent and creates the specified indexes/nullable fields. */
	public function test_schema_is_idempotent(): void {
		global $wpdb;
		$migrator = new Migrator( $wpdb, $this->clock );
		self::assertTrue( $migrator->migrate() );
		self::assertTrue( $migrator->migrate() );
		self::assertSame( (string) Schema::VERSION, (string) get_option( 'xnetvn_agent_hub_wp_db_version' ) );
		$row = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys' ), ARRAY_N );
		self::assertStringContainsString( 'secret_hash', $row[1] );
		self::assertStringContainsString( 'UNIQUE KEY', $row[1] );
		self::assertStringContainsString( 'last_used_ip', $row[1] );
		self::assertStringContainsString( 'varchar(45)', $row[1] );
	}

	/** A fresh installation creates the key table and the activity table, and nothing else. */
	public function test_fresh_schema_has_two_tables(): void {
		global $wpdb;
		$this->with_real_tables(
			function () use ( $wpdb ): void {
				self::assertTrue( ( new Migrator( $wpdb, $this->clock ) )->migrate() );
				self::assertSame( array( $wpdb->prefix . 'xnetvn_agent_hub_wp_audit', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys' ), $this->plugin_tables() );
				self::assertSame( '4', (string) get_option( Migrator::VERSION_OPTION ) );
				self::assertSame(
					array( 'id', 'occurred_at', 'request_id', 'key_id', 'user_id', 'transport', 'protocol_version', 'mcp_method', 'ability', 'outcome', 'error_code', 'duration_ms', 'ip', 'ua_short', 'arg_keys' ),
					$wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit' ) )
				);
				$indexes = array_unique( $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit' ), 2 ) );
				sort( $indexes );
				self::assertSame( array( 'PRIMARY', 'ability_time', 'key_time', 'occurred_at', 'user_time' ), $indexes );
			}
		);
	}

	/** Version 3 upgrades without an error; its leftover table, columns and index are ignored, not dropped. */
	public function test_upgrade_from_version_3(): void {
		global $wpdb;
		$this->with_real_tables(
			function () use ( $wpdb ): void {
				self::assertTrue( ( new Migrator( $wpdb, $this->clock ) )->migrate() );
				$audit = $wpdb->prefix . 'xnetvn_agent_hub_wp_audit';
				$sites = $wpdb->prefix . 'xnetvn_agent_hub_wp_site_keys';
				$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $audit ) );
				foreach ( array(
					$audit => self::VERSION_3_AUDIT,
					$sites => self::VERSION_3_SITE_KEYS,
				) as $table => $statement ) {
					self::assertNotFalse( $wpdb->query( $wpdb->prepare( $statement, $table ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Frozen literal of the previous schema.
				}
				$user  = self::factory()->user->create( array( 'role' => 'editor' ) );
				$key   = $this->keys->insert( new KeyId( 'abcdefghijkl' ), $user, 'Version 3 key', new Scope( RiskTier::Read ), str_repeat( 'a', 64 ), 1 );
				$event = array(
					'occurred_at' => '2026-10-01 00:00:00',
					'request_id'  => '0123456789abcdef',
					'transport'   => 'http',
					'outcome'     => 'success',
				);
				self::assertSame(
					1,
					$wpdb->insert(
						$audit,
						$event + array(
							'user_id'        => $user,
							'key_id'         => 'abcdefghijkl',
							'credential_ref' => 'xnv:abcdefghijkl',
						)
					)
				);
				self::assertSame(
					1,
					$wpdb->insert(
						$audit,
						$event + array(
							'principal_type' => 'site',
							'credential_ref' => 'xns:abcdefghijkl',
						)
					)
				);
				self::assertSame(
					1,
					$wpdb->insert(
						$sites,
						array(
							'key_id'      => 'abcdefghijkl',
							'blog_id'     => 1,
							'name'        => 'Old website key',
							'secret_hash' => str_repeat( 'b', 64 ),
							'pepper_id'   => 1,
							'scope_json'  => '{}',
							'expires_at'  => '2027-01-01 00:00:00',
							'created_at'  => '2026-10-01 00:00:00',
						)
					)
				);
				update_option( Migrator::VERSION_OPTION, 3, false );
				$wpdb->last_error = '';

				self::assertTrue( ( new Migrator( $wpdb, $this->clock ) )->migrate() );
				self::assertSame( '', $wpdb->last_error );
				self::assertSame( '4', (string) get_option( Migrator::VERSION_OPTION ) );
				self::assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $sites ) ) );
				self::assertContains( 'principal_type', $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $audit ) ) );
				self::assertSame( 'Version 3 key', $this->keys->find_by_id( $key->id )?->name );

				$activity = new WpdbAuditRepository( $wpdb );
				self::assertSame(
					1,
					$activity->insert_batch(
						array(
							$event + array(
								'user_id'  => $user,
								'arg_keys' => array(),
							),
						)
					)
				);
				self::assertSame( 2, $activity->query( array( 'user_id' => $user ) )['total'] );
				self::assertSame( 3, $activity->query()['total'] );
				$export = ( new WpPrivacyStore( $wpdb ) )->export_for_user( $user, 1 );
				self::assertCount( 1, $export['keys'] );
				self::assertCount( 2, $export['audit'] );
				self::assertArrayNotHasKey( 'credential_ref', $export['audit'][0] );
				self::assertTrue( ( new WpPrivacyStore( $wpdb ) )->erase_for_user( $user, 100 )['done'] );
				self::assertNull( $this->keys->find_by_id( $key->id ) );
				self::assertSame( 0, $activity->query( array( 'user_id' => $user ) )['total'] );
				self::assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $sites ) ) );
			}
		);
	}

	/** Rows written under the first schema version survive the migration unchanged. */
	public function test_first_version_rows_survive_the_migration(): void {
		global $wpdb;
		$user  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$key   = $this->keys->insert( new KeyId( 'abcdefghijkl' ), $user, 'First version key', new Scope( RiskTier::Read ), str_repeat( 'a', 64 ), 1 );
		$audit = new WpdbAuditRepository( $wpdb );
		$audit->insert_batch(
			array(
				array(
					'occurred_at' => '2026-01-01 00:00:00',
					'request_id'  => '0123456789abcdef',
					'transport'   => 'http',
					'outcome'     => 'success',
					'arg_keys'    => array(),
				),
			)
		);
		$read   = static fn(): array => array(
			$wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys' ), ARRAY_A ),
			$wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit' ), ARRAY_A ),
		);
		$before = $read();
		self::assertSame( (string) $key->id, (string) $before[0][0]['id'] );
		update_option( Migrator::VERSION_OPTION, 1, false );
		self::assertTrue( ( new Migrator( $wpdb, $this->clock ) )->migrate() );
		self::assertSame( Schema::VERSION, (int) get_option( Migrator::VERSION_OPTION ) );
		self::assertSame( $before, $read() );
	}

	/**
	 * Run one schema test on real, freshly dropped plugin tables and leave a clean current schema behind.
	 *
	 * @param callable():void $test Assertions.
	 */
	private function with_real_tables( callable $test ): void {
		global $wpdb;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$reset = function () use ( $wpdb ): void {
			foreach ( array( 'keys', 'audit', 'site_keys' ) as $suffix ) {
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_' . $suffix ) );
			}
			delete_option( Migrator::VERSION_OPTION );
			delete_option( Migrator::LOCK_OPTION );
		};
		$reset();
		self::assertSame( array(), $this->plugin_tables() );
		try {
			$test();
		} finally {
			// Table changes commit; undo only what follows them, then keep the clean schema for the next test.
			$wpdb->query( 'ROLLBACK' );
			wp_cache_flush();
			$reset();
			( new Migrator( $wpdb, $this->clock ) )->migrate();
			$wpdb->query( 'COMMIT' );
		}
	}

	/**
	 * Real plugin tables of the current website, in name order.
	 *
	 * @return array<string>
	 */
	private function plugin_tables(): array {
		global $wpdb;
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'xnetvn_agent_hub_wp_' ) . '%' ) );
		sort( $tables );
		return $tables;
	}

	/** Create, verify, list and revoke preserve scope and never expose a hash. */
	public function test_key_lifecycle(): void {
		$user   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$scope  = new Scope( RiskTier::Write, array( 'content' ), array(), array(), array( '203.0.113.0/24' ), new DateTimeImmutable( '2027-01-01T00:00:00Z' ) );
		$secret = str_repeat( 'A', 43 );
		$pepper = str_repeat( 'B', 32 );
		$hash   = KeyHasher::hash( $secret, $pepper );
		$key    = $this->keys->insert( new KeyId( 'abcdefghijkl' ), $user, 'Fixture', $scope, $hash, 1, '203.0.113.7' );
		$stored = $this->keys->find_by_key_id( $key->key_id );
		self::assertNotNull( $stored );
		self::assertTrue( $stored->verify_secret( $secret, $pepper ) );
		self::assertFalse( $stored->verify_secret( 'Wrong', $pepper ) );
		self::assertSame( $user, $stored->key->user_id );
		self::assertSame( $scope->toolsets, $stored->key->scope->toolsets );
		self::assertCount( 1, $this->keys->list_for_user( $user ) );
		self::assertCount( 0, $this->keys->list_for_user( $user + 1 ) );
		self::assertSame( 1, $this->keys->count_active_for_user( $user ) );
		self::assertSame( $key->name, $this->keys->find_by_id( $key->id )->name );
		self::assertStringNotContainsString( $hash, var_export( $stored, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Verify secret-hash export safety.
		self::assertTrue( $this->keys->revoke( $key->id, $user, 'owner_request' ) );
		self::assertTrue( $this->keys->find_by_id( $key->id )->is_revoked() );
		self::assertSame( 0, $this->keys->count_active_for_user( $user ) );
	}

	/** Narrow scope updates succeed and widening is rejected. */
	public function test_scope_update_never_widens(): void {
		$user = self::factory()->user->create();
		$key  = $this->keys->insert( new KeyId( 'abcdefghijkl' ), $user, 'Fixture', new Scope( RiskTier::Write, array( 'content' ) ), str_repeat( 'a', 64 ), 1 );
		self::assertTrue( $this->keys->update_scope( $key->id, new Scope( RiskTier::Read, array( 'content' ) ) ) );
		self::assertFalse( $this->keys->update_scope( $key->id, new Scope( RiskTier::Write, array( 'content' ) ) ) );
		self::assertSame( RiskTier::Read, $this->keys->find_by_id( $key->id )->scope->tier_max );
	}

	/** Last-used writes are throttled to once per five minutes. */
	public function test_touch_is_throttled(): void {
		$user = self::factory()->user->create();
		$key  = $this->keys->insert( new KeyId( 'abcdefghijkl' ), $user, 'Fixture', new Scope( RiskTier::Read ), str_repeat( 'a', 64 ), 1 );
		self::assertTrue( $this->keys->touch_last_used( $key->id, '203.0.113.1', 'test' ) );
		$this->clock->timestamp += 299;
		self::assertFalse( $this->keys->touch_last_used( $key->id, '203.0.113.2', 'test' ) );
		$this->clock->timestamp += 1;
		self::assertTrue( $this->keys->touch_last_used( $key->id, '203.0.113.2', 'test' ) );
	}

	/** A damaged restriction makes the key unavailable; it is never read as an empty restriction. */
	public function test_damaged_restrictions_fail_closed(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'xnetvn_agent_hub_wp_keys';
		$user  = self::factory()->user->create();
		$key   = $this->keys->insert( new KeyId( 'abcdefghijkl' ), $user, 'Fixture', new Scope( RiskTier::Read ), str_repeat( 'a', 64 ), 1 );
		foreach ( array( 'toolsets', 'ability_allow', 'ability_deny', 'ip_allowlist' ) as $column ) {
			$original = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $key->id ), ARRAY_A );
			self::assertSame( 1, $wpdb->update( $table, array( $column => '{' ), array( 'id' => $key->id ) ), $column );
			foreach ( array(
				fn() => $this->keys->find_by_key_id( $key->key_id ),
				fn() => $this->keys->find_by_id( $key->id ),
				fn() => $this->keys->list_all(),
			) as $read ) {
				try {
					$read();
					self::fail( 'A damaged restriction was accepted: ' . $column );
				} catch ( \XNetVN\AgentHubWP\Persistence\StorageException $exception ) {
					self::assertSame( 'Credential metadata is unavailable.', $exception->getMessage() );
				}
			}
			$wpdb->update( $table, array( $column => $original[ $column ] ), array( 'id' => $key->id ) );
		}
		self::assertSame( 'Fixture', $this->keys->find_by_id( $key->id )?->name );
	}

	/** Stored peer metadata is bounded by characters and an invalid address is not stored. */
	public function test_last_use_metadata_is_bounded_by_characters(): void {
		global $wpdb;
		$user = self::factory()->user->create();
		$key  = $this->keys->insert( new KeyId( 'abcdefghijkl' ), $user, 'Fixture', new Scope( RiskTier::Read ), str_repeat( 'a', 64 ), 1 );
		self::assertTrue( $this->keys->touch_last_used( $key->id, 'not-an-ip', str_repeat( 'ệ', 600 ) ) );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT last_used_ip, last_used_ua FROM %i WHERE id = %d', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys', $key->id ), ARRAY_A );
		self::assertNull( $row['last_used_ip'] );
		self::assertSame( str_repeat( 'ệ', 255 ), $row['last_used_ua'] );
	}

	/** Duplicate lookup identifiers do not replace an existing credential. */
	public function test_identifier_is_unique(): void {
		$user = self::factory()->user->create();
		$this->keys->insert( new KeyId( 'abcdefghijkl' ), $user, 'First', new Scope( RiskTier::Read ), str_repeat( 'a', 64 ), 1 );
		$this->expectException( \XNetVN\AgentHubWP\Persistence\KeyCollision::class );
		$this->keys->insert( new KeyId( 'abcdefghijkl' ), $user, 'Second', new Scope( RiskTier::Read ), str_repeat( 'b', 64 ), 1 );
	}

	/** Safe audit batches and bounded retention preserve recent records. */
	public function test_audit_batch_and_retention(): void {
		global $wpdb;
		$audit = new WpdbAuditRepository( $wpdb );
		$rows  = array();
		for ( $i = 0; $i < 3; ++$i ) {
			$rows[] = array(
				'occurred_at' => '2026-01-01 00:00:00',
				'request_id'  => '0123456789abcdef',
				'transport'   => 'http',
				'outcome'     => 'success',
				'arg_keys'    => array( 'id' ),
			);
		}
		$rows[] = array(
			'occurred_at' => '2026-10-04 00:00:00',
			'request_id'  => 'fedcba9876543210',
			'transport'   => 'stdio',
			'outcome'     => 'denied',
			'arg_keys'    => array(),
		);
		self::assertSame( 4, $audit->insert_batch( $rows ) );
		self::assertCount( 3, $audit->query( array( 'outcome' => 'success' ), 1 )['items'] );
		self::assertSame( 2, $audit->purge_older_than( '2026-07-01 00:00:00', 2 ) );
		self::assertSame( 1, $audit->purge_older_than( '2026-07-01 00:00:00', 2 ) );
		self::assertSame( 1, $audit->query( array(), 1 )['total'] );
	}

	/** A held lease prevents concurrent DDL and an expired lease can be claimed. */
	public function test_migration_lease(): void {
		global $wpdb;
		delete_option( Migrator::VERSION_OPTION );
		add_option( Migrator::LOCK_OPTION, ( $this->clock->now() + 120 ) . ':other-worker', '', false );
		self::assertFalse( ( new Migrator( $wpdb, $this->clock ) )->migrate() );
		self::assertFalse( get_option( Migrator::VERSION_OPTION ) );
		$this->clock->timestamp += 121;
		self::assertTrue( ( new Migrator( $wpdb, $this->clock ) )->migrate() );
		self::assertFalse( get_option( Migrator::LOCK_OPTION ) );
	}

	/** A future database version is never downgraded. */
	public function test_future_version_is_rejected(): void {
		global $wpdb;
		update_option( Migrator::VERSION_OPTION, Schema::VERSION + 1 );
		$this->expectException( \XNetVN\AgentHubWP\Persistence\StorageException::class );
		( new Migrator( $wpdb, $this->clock ) )->migrate();
	}

	/** Placeholder-like data stays data in optional audit filters. */
	public function test_audit_filter_does_not_reinterpret_placeholders(): void {
		global $wpdb;
		$audit = new WpdbAuditRepository( $wpdb );
		self::assertSame( 0, $audit->query( array( 'ability' => "xnetvn/%s' OR 1=1 --" ) )['total'] );
	}

	/** Credentials are not accepted as arbitrary additional audit fields. */
	public function test_audit_rejects_credential_fields(): void {
		global $wpdb;
		$this->expectException( \InvalidArgumentException::class );
		( new WpdbAuditRepository( $wpdb ) )->insert_batch( array( array( 'Authorization' => 'canary' ) ) );
	}
}
