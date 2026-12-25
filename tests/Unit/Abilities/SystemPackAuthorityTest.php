<?php
/**
 * Nested authority of the system tools with registered targets.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Abilities;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test-only core ability double.

use Brain\Monkey;
use Brain\Monkey\Functions;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Abilities\DefinitionFactory;
use XNetVN\AgentHubWP\Abilities\OutputPipeline;
use XNetVN\AgentHubWP\Abilities\Packs\System\SystemPack;
use XNetVN\AgentHubWP\Abilities\Packs\Users\UsersPack;
use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Abilities\SchemaBuilder;
use XNetVN\AgentHubWP\Domain\ApiKey;
use XNetVN\AgentHubWP\Domain\AuthContext;
use XNetVN\AgentHubWP\Domain\KeyId;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Http\RequestScope;
use XNetVN\AgentHubWP\Policy\Policy;
use XNetVN\AgentHubWP\Tests\Support\MemorySettings;

/** Runs the callback that the registry registers in core. */
final class AuthorityRegisteredAbility {
	/**
	 * Bind the captured registration arguments.
	 *
	 * @param array<string,mixed> $arguments Registration arguments.
	 */
	public function __construct( private array $arguments ) {
	}

	/**
	 * Return private metadata.
	 *
	 * @return array<string,mixed>
	 */
	public function get_meta(): array {
		return array();
	}

	/**
	 * Run the registered callback.
	 *
	 * @param array<string,mixed> $arguments Logical arguments.
	 * @return mixed
	 */
	public function execute( array $arguments ): mixed {
		return ( $this->arguments['execute_callback'] )( $arguments );
	}
}

/** The wrapper tool never reaches a registered tool that the key scope does not grant. */
final class SystemPackAuthorityTest extends TestCase {

	/** Prepare WordPress function mocks and the isolated error type. */
	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/Support/StandaloneWordPressError.php';
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'rest_do_request' )->justReturn( null );
		Functions\when( 'wp_roles' )->justReturn( null );
		Functions\when( 'did_action' )->justReturn( 1 );
		Functions\when( 'is_wp_error' )->alias( static fn( mixed $value ): bool => $value instanceof \WP_Error );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'get_bloginfo' )->justReturn( 'Fixture' );
		Functions\when( 'home_url' )->justReturn( 'https://example.test' );
		Functions\when( 'rest_validate_value_from_schema' )->justReturn( true );
		Functions\when( 'wp_json_encode' )->alias( static fn( mixed $value, int $flags = 0 ): string|false => json_encode( $value, $flags ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Unit test without WordPress.
	}

	/** Clean up mock state. */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/** Registered but ungranted targets answer like an unknown name; a granted target still runs. */
	public function test_execute_ability_keeps_the_target_policy(): void {
		$settings = new MemorySettings(
			array(
				'tier_ceiling'     => 'admin',
				'allow_admin_tier' => true,
			)
		);
		$request  = new RequestScope();
		$registry = new Registry( new Policy( $settings ), $request, new OutputPipeline( $settings ) );
		$registry->add_pack( new SystemPack( new DefinitionFactory(), $registry, $request, new SchemaBuilder() ) );
		$registry->add_pack( new UsersPack( new DefinitionFactory() ) );
		$abilities = array();
		Functions\when( 'wp_has_ability' )->alias(
			static function ( string $name ) use ( &$abilities ): bool {
				return isset( $abilities[ $name ] );
			}
		);
		Functions\when( 'wp_get_ability' )->alias(
			static function ( string $name ) use ( &$abilities ): ?AuthorityRegisteredAbility {
				return $abilities[ $name ] ?? null;
			}
		);
		Functions\when( 'wp_register_ability' )->alias(
			static function ( string $name, array $arguments ) use ( &$abilities ): AuthorityRegisteredAbility {
				$abilities[ $name ] = new AuthorityRegisteredAbility( $arguments );
				return $abilities[ $name ];
			}
		);
		$registry->register_abilities();
		$request->context = new AuthContext( new ApiKey( 1, new KeyId( 'abcdefghijkl' ), 7, 'Fixture', new Scope( RiskTier::Read ), new DateTimeImmutable() ), '0123456789abcdef' );
		$execute          = static fn( string $target ): mixed => $registry->execute(
			'xnetvn/execute-ability',
			array(
				'name'      => $target,
				'arguments' => array(),
			)
		);

		$unknown = $execute( 'xnetvn/does-not-exist' );
		self::assertInstanceOf( \WP_Error::class, $unknown );
		foreach ( array( 'xnetvn/update-my-profile', 'xnetvn/create-user', 'xnetvn/set-user-status' ) as $target ) {
			self::assertArrayHasKey( $target, $abilities, 'The target is registered, so only the policy can refuse it.' );
			self::assertEquals( $unknown, $execute( $target ), $target );
		}

		$granted = $execute( 'xnetvn/get-site-info' );
		self::assertIsArray( $granted );
		self::assertSame( array( 'name', 'url', 'wp_version' ), array_keys( $granted['result'] ) );
	}
}
