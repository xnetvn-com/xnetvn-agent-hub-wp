<?php
/**
 * Unit computation of the four Overview status fields.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Rest;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test-only WordPress doubles must live beside the test.

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Auth\Capabilities;
use XNetVN\AgentHubWP\Auth\DelegationEligibility;
use XNetVN\AgentHubWP\Contracts\KeyRepository;
use XNetVN\AgentHubWP\Domain\ApiKey;
use XNetVN\AgentHubWP\Domain\KeyId;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Rest\SettingsController;

/** Minimal user double for the standalone status computation. */
final class OverviewFieldUser {
	/** User identity.
	 *
	 * @var int
	 */
	public int $ID;
	/** Role slugs.
	 *
	 * @var array<string>
	 */
	public array $roles;
	/** Direct capabilities.
	 *
	 * @var array<string,bool>
	 */
	public array $caps;

	/**
	 * Bind the fixture identity.
	 *
	 * @param int                $id Identity.
	 * @param array<string>      $roles Roles.
	 * @param array<string,bool> $caps Direct capabilities.
	 */
	public function __construct( int $id, array $roles, array $caps = array() ) {
		$this->ID    = $id;
		$this->roles = $roles;
		$this->caps  = $caps;
	}
}

/** Minimal REST controller base class substitute. */
class OverviewFieldRestController {
	/** REST namespace.
	 *
	 * @var string
	 */
	public string $namespace = '';
	/** REST base.
	 *
	 * @var string
	 */
	public string $rest_base = '';
}

/** Minimal role registry double. */
final class OverviewFieldRoles {
	/** Role definitions.
	 *
	 * @var array<string,mixed>
	 */
	public array $roles;

	/**
	 * Bind role definitions.
	 *
	 * @param array<string,mixed> $roles Roles.
	 */
	public function __construct( array $roles ) {
		$this->roles = $roles;
	}
}

/** Pins the four Overview status fields before the REST route consumes them. */
final class SettingsControllerOverviewFieldsTest extends TestCase {

	/** Prepare WordPress function mocks and local class aliases. */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		if ( ! class_exists( 'WP_User', false ) ) {
			class_alias( OverviewFieldUser::class, 'WP_User' );
		}
		if ( ! class_exists( 'WP_Roles', false ) ) {
			class_alias( OverviewFieldRoles::class, 'WP_Roles' );
		}
		if ( ! class_exists( 'WP_REST_Controller', false ) ) {
			class_alias( OverviewFieldRestController::class, 'WP_REST_Controller' );
		}
		Functions\when( 'get_userdata' )->justReturn( false );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'is_super_admin' )->justReturn( false );
		Functions\when( 'wp_roles' )->justReturn( new \WP_Roles( array() ) );
		Functions\when( 'apply_filters' )->alias( static fn( string $tag, mixed $value ): mixed => $value );
		Functions\when( 'user_can' )->justReturn( false );
		Functions\when( 'get_users' )->justReturn( array() );
	}

	/** Remove every function substitute. */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/** Enabled, active count and last use follow the repository state. */
	public function test_overview_fields_return_booleans_and_counts(): void {
		$keys = $this->createMock( KeyRepository::class );
		$keys->expects( self::once() )->method( 'count_all' )->with( array( 'state' => 'active' ) )->willReturn( 3 );
		$keys->method( 'list_all' )->with(
			array(
				'state'    => 'active',
				'page'     => 1,
				'per_page' => 100,
			)
		)->willReturn( array( $this->key( 1, null ) ) );
		$fields = $this->fields( array( 'enabled' => true ), $keys );
		self::assertSame( array( 'enabled', 'has_eligible_account', 'active_key_count', 'has_used_key' ), array_keys( $fields ) );
		self::assertTrue( $fields['enabled'] );
		self::assertFalse( $fields['has_eligible_account'] );
		self::assertSame( 3, $fields['active_key_count'] );
		self::assertFalse( $fields['has_used_key'] );
		self::assertFalse( $this->fields( array(), $this->idleKeys() )['enabled'], 'the switch defaults to false' );
	}

	/** A used active key on a later page still sets has_used_key. */
	public function test_has_used_key_reads_later_pages(): void {
		$unused = array();
		for ( $index = 0; $index < 100; ++$index ) {
			$unused[] = $this->key( $index + 1, null );
		}
		$pages = array();
		$keys  = $this->createMock( KeyRepository::class );
		$keys->method( 'count_all' )->willReturn( 101 );
		$keys->method( 'list_all' )->willReturnCallback(
			function ( array $filter ) use ( $unused, &$pages ) {
				$pages[] = $filter['page'];
				return 1 === $filter['page'] ? $unused : array( $this->key( 101, new \DateTimeImmutable( '@1791158400' ) ) );
			}
		);
		$fields = $this->fields( array(), $keys );
		self::assertTrue( $fields['has_used_key'] );
		self::assertSame( array( 1, 2 ), $pages );
		self::assertSame( 101, $fields['active_key_count'] );
	}

	/** A site with an eligible editor account reports true; a protected-only site reports false. */
	public function test_has_eligible_account_checks_site_accounts_with_bounded_query(): void {
		$queries = array();
		Functions\when( 'get_users' )->alias(
			static function ( array $args ) use ( &$queries ): array {
				$queries[] = $args;
				return array( 1, 9 );
			}
		);
		Functions\when( 'get_userdata' )->alias(
			static fn( int $id ): mixed => match ( $id ) {
			1 => new \WP_User( 1, array( 'administrator' ), array( 'manage_options' => true ) ),
			9 => new \WP_User( 9, array( 'editor' ) ),
			default => false,
			}
		);
		Functions\when( 'wp_roles' )->justReturn(
			new \WP_Roles(
				array(
					'administrator' => array(
						'capabilities' => array(
							'manage_options' => true,
							'edit_posts'     => true,
						),
					),
					'editor'        => array( 'capabilities' => array( 'edit_posts' => true ) ),
				)
			)
		);
		Functions\when( 'user_can' )->alias( static fn( mixed $user, string $capability ): bool => Capabilities::USE === $capability );
		$fields = $this->fields( array(), $this->idleKeys() );
		self::assertTrue( $fields['has_eligible_account'] );
		self::assertSame( 'edit_posts', $queries[0]['capability'] );
		self::assertSame( 100, $queries[0]['number'], 'the candidate query is bounded' );

		Functions\when( 'get_users' )->justReturn( array( 1 ) );
		self::assertFalse( $this->fields( array(), $this->idleKeys() )['has_eligible_account'], 'a protected administrator alone is not eligible' );

		$override_queries = array();
		Functions\when( 'get_users' )->alias(
			static function ( array $args ) use ( &$override_queries ): array {
				$override_queries[] = $args;
				return 'subscriber' === ( $args['role'] ?? '' ) ? array( 5 ) : array();
			}
		);
		Functions\when( 'get_userdata' )->alias( static fn( int $id ): mixed => 5 === $id ? new \WP_User( 5, array( 'subscriber' ) ) : false );
		Functions\when( 'wp_roles' )->justReturn( new \WP_Roles( array( 'subscriber' => array( 'capabilities' => array( 'read' => true ) ) ) ) );
		self::assertTrue( $this->fields( array( 'allowed_roles_override' => array( 'subscriber' ) ), $this->idleKeys() )['has_eligible_account'] );
		self::assertSame( 'subscriber', $override_queries[0]['role'] );
	}

	/**
	 * Build one ApiKey fixture without a secret.
	 *
	 * @param int                     $id Row identity.
	 * @param \DateTimeImmutable|null $last_used_at Last use.
	 * @return ApiKey
	 */
	private function key( int $id, ?\DateTimeImmutable $last_used_at ): ApiKey {
		$key_id = str_pad( strtr( (string) $id, '0189', 'bcde' ), 12, 'a', STR_PAD_LEFT );
		return new ApiKey( $id, new KeyId( $key_id ), 9, 'Fixture ' . $id, new Scope( RiskTier::Read ), new \DateTimeImmutable( '@1791158400' ), null, $last_used_at );
	}

	/**
	 * Build a repository mock with no keys.
	 *
	 * @return KeyRepository
	 */
	private function idleKeys(): KeyRepository {
		$keys = $this->createMock( KeyRepository::class );
		$keys->method( 'count_all' )->willReturn( 0 );
		$keys->method( 'list_all' )->willReturn( array() );
		return $keys;
	}

	/**
	 * Invoke the private overview_fields computation without the full controller wiring.
	 *
	 * @param array<string,mixed> $settings Validated settings.
	 * @param KeyRepository       $keys Key repository.
	 * @return array<string,mixed>
	 */
	private function fields( array $settings, KeyRepository $keys ): array {
		$reflection = new \ReflectionClass( SettingsController::class );
		$controller = $reflection->newInstanceWithoutConstructor();
		foreach ( array(
			'keys'        => $keys,
			'eligibility' => new DelegationEligibility(),
		) as $name => $value ) {
			$property = $reflection->getProperty( $name );
			$property->setAccessible( true );
			$property->setValue( $controller, $value );
		}
		$method = $reflection->getMethod( 'overview_fields' );
		$method->setAccessible( true );
		$result = $method->invoke( $controller, $settings );
		if ( ! is_array( $result ) ) {
			self::fail( 'overview_fields must return an array.' );
		}
		return $result;
	}
}
