<?php
/**
 * Gateway admission, scope hint and bounded payload tests.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Mcp;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use XNetVN\AgentHubWP\Abilities\OutputPipeline;
use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Auth\HeaderExtractor;
use XNetVN\AgentHubWP\Auth\StoredKey;
use XNetVN\AgentHubWP\Contracts\KeyRepository;
use XNetVN\AgentHubWP\Domain\ApiKey;
use XNetVN\AgentHubWP\Domain\AuthContext;
use XNetVN\AgentHubWP\Domain\KeyId;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Http\RequestScope;
use XNetVN\AgentHubWP\Http\RouteMatcher;
use XNetVN\AgentHubWP\Mcp\ServerGateway;
use XNetVN\AgentHubWP\Policy\Policy;
use XNetVN\AgentHubWP\Tests\Support\MemorySettings;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Minimal core substitutes and a fixture definition for the unit harness.

if ( ! class_exists( 'WP_REST_Server', false ) ) {
	/** Minimal REST server substitute for the unit harness. */
	class WP_REST_Server {
	}
}

if ( ! class_exists( 'WP_REST_Request', false ) ) {
	/** Minimal REST request substitute for the unit harness. */
	class WP_REST_Request {
		/**
		 * Bind the raw body.
		 *
		 * @param string $body Raw body.
		 */
		public function __construct( private string $body = '' ) {
		}

		/**
		 * Return the exact MCP route.
		 *
		 * @return string
		 */
		public function get_route(): string {
			return RouteMatcher::MCP_ROUTE;
		}

		/**
		 * Return the raw body.
		 *
		 * @return string
		 */
		public function get_body(): string {
			return $this->body;
		}
	}
}

if ( ! class_exists( 'WP_REST_Server', false ) ) {
	class_alias( __NAMESPACE__ . '\\WP_REST_Server', 'WP_REST_Server' );
}

if ( ! class_exists( 'WP_REST_Request', false ) ) {
	class_alias( __NAMESPACE__ . '\\WP_REST_Request', 'WP_REST_Request' );
}

if ( ! class_exists( 'WP_Error', false ) ) {
	require_once dirname( __DIR__, 2 ) . '/Support/StandaloneWordPressError.php';
}

/** The gateway admits only the verified owner of the presented key. */
final class GatewayAdmissionTest extends TestCase {

	/** Set up WordPress function mocks. */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'did_action' )->justReturn( 0 );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		if ( ! defined( 'XNETVN_AGENT_HUB_WP_VERSION' ) ) {
			define( 'XNETVN_AGENT_HUB_WP_VERSION', '1.0.0' );
		}
		if ( ! defined( 'REST_REQUEST' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress core defines this request constant.
			define( 'REST_REQUEST', true );
		}
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate the core route in this unit harness.
		$GLOBALS['wp'] = (object) array( 'query_vars' => array( 'rest_route' => RouteMatcher::MCP_ROUTE ) );
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_XNETVN_API_KEY'] );
	}

	/** Reset WordPress function mocks and globals. */
	protected function tearDown(): void {
		unset( $GLOBALS['wp'], $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_XNETVN_API_KEY'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	/** Only the owner of the verified key is admitted. */
	public function test_admission_requires_the_verified_owner(): void {
		$request          = new RequestScope();
		$request->context = $this->context( 5 );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		self::assertTrue( $this->call( $this->gateway( $request ), 'admits_request' ) );
		self::assertTrue( $this->transport( $request ) );

		foreach ( array( 6, 0 ) as $other ) {
			Functions\when( 'get_current_user_id' )->justReturn( $other );
			self::assertFalse( $this->call( $this->gateway( $request ), 'admits_request' ) );
			self::assertFalse( $this->transport( $request ) );
		}

		foreach ( array( 5, 0 ) as $current ) {
			Functions\when( 'get_current_user_id' )->justReturn( $current );
			self::assertFalse( $this->call( $this->gateway( new RequestScope() ), 'admits_request' ) );
			self::assertFalse( $this->transport( new RequestScope() ) );
		}
	}

	/** The scope hint reads the repository only for a well-formed key token. */
	public function test_scope_hint_reads_only_a_well_formed_token(): void {
		$context                       = $this->context( 5 );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer xnv_' . str_repeat( 'a', 12 ) . '_' . str_repeat( 'A', 43 );
		$found                         = $this->createMock( KeyRepository::class );
		$found->expects( self::once() )->method( 'find_by_key_id' )->willReturn( new StoredKey( $context->key, str_repeat( 'a', 64 ), 1 ) );
		self::assertSame( $context->key->scope, $this->call( $this->gateway( new RequestScope(), $found ), 'scope_hint' ) );

		$never = $this->createMock( KeyRepository::class );
		$never->expects( self::never() )->method( 'find_by_key_id' );
		foreach ( array( 'xnv_not-a-valid-token', 'xns_not-a-valid-token', 'xns_' . str_repeat( 'a', 12 ) . '_' . str_repeat( 'A', 43 ) ) as $token ) {
			$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
			self::assertNull( $this->call( $this->gateway( new RequestScope(), $never ), 'scope_hint' ), $token );
		}
	}

	/** The result and body bounds never require an identity. */
	public function test_bound_paths_do_not_read_an_identity(): void {
		Functions\expect( 'get_current_user_id' )->never();
		$gateway = $this->gateway( new RequestScope() );
		$server  = $this->fake_server();

		self::assertSame( array( 'ok' => 1 ), $gateway->tool_result( array( 'ok' => 1 ), array(), 'xnetvn/get-site-info', new \stdClass(), $server ) );

		$sanitized = $gateway->tool_result( new \WP_Error( 'rest_forbidden', 'Provider detail' ), array(), 'xnetvn/get-site-info', new \stdClass(), $server );
		self::assertInstanceOf( \WP_Error::class, $sanitized );
		self::assertSame( 'xnetvn_agent_hub_wp_forbidden', $sanitized->get_error_code() );
		self::assertStringNotContainsString( 'Provider detail', $sanitized->message );
		self::assertStringNotContainsString( 'rest_forbidden', $sanitized->get_error_code() . $sanitized->message );

		$rest_server = new \WP_REST_Server();
		self::assertNull( $gateway->input_guard( null, $rest_server, new \WP_REST_Request( '{"jsonrpc":"2.0"}' ) ) );

		$oversized = $gateway->input_guard( null, $rest_server, new \WP_REST_Request( str_repeat( 'a', 16777217 ) ) );
		self::assertInstanceOf( \WP_Error::class, $oversized );
		self::assertSame( 'xnetvn_agent_hub_wp_payload_limit', $oversized->get_error_code() );
		self::assertSame( 413, $oversized->data['status'] );

		$invalid = $gateway->input_guard( null, $rest_server, new \WP_REST_Request( '{' ) );
		self::assertInstanceOf( \WP_Error::class, $invalid );
		self::assertSame( 'xnetvn_agent_hub_wp_invalid_payload', $invalid->get_error_code() );
		self::assertSame( 400, $invalid->data['status'] );
	}

	/**
	 * Build the gateway with an optional credential store.
	 *
	 * @param RequestScope       $request Request boundary.
	 * @param KeyRepository|null $keys    Key store.
	 * @return ServerGateway
	 */
	private function gateway( RequestScope $request, ?KeyRepository $keys = null ): ServerGateway {
		$settings = new MemorySettings(
			array(
				'enabled'                 => true,
				'fallback_header_enabled' => false,
			)
		);
		$registry = new Registry( new Policy( $settings ), $request, new OutputPipeline( $settings ) );
		return new ServerGateway( $registry, $request, $settings, static fn(): string => '0.7.0', $keys, new HeaderExtractor( $settings ) );
	}

	/**
	 * Build a verified key identity.
	 *
	 * @param int $user_id User id.
	 * @return AuthContext
	 */
	private function context( int $user_id ): AuthContext {
		return new AuthContext( new ApiKey( 1, new KeyId( 'abcdefghijkl' ), $user_id, 'Fixture', new Scope( RiskTier::Read ), new DateTimeImmutable() ), '0123456789abcdef' );
	}

	/**
	 * Run the permission callback that the adapter receives.
	 *
	 * @param RequestScope $request Request boundary.
	 * @return bool
	 */
	private function transport( RequestScope $request ): bool {
		$adapter = new class() {
			/** Captured arguments.
			 *
			 * @var array<mixed>
			 */
			public array $args = array();

			/**
			 * Capture the create_server call.
			 *
			 * @param mixed ...$args Arguments.
			 * @return object
			 */
			public function create_server( mixed ...$args ): object {
				$this->args = $args;
				return new \stdClass();
			}
		};
		$this->gateway( $request )->create( $adapter );
		return ( $adapter->args[12] )();
	}

	/**
	 * Build a fake adapter server.
	 *
	 * @return object
	 */
	private function fake_server(): object {
		return new class() {
			/**
			 * Return the owned server id.
			 *
			 * @return string
			 */
			public function get_server_id(): string {
				return ServerGateway::SERVER_ID;
			}
		};
	}

	/**
	 * Invoke one private method.
	 *
	 * @param ServerGateway $gateway Gateway.
	 * @param string        $method  Method.
	 * @return mixed
	 */
	private function call( ServerGateway $gateway, string $method ): mixed {
		$reflection = new ReflectionMethod( ServerGateway::class, $method );
		$reflection->setAccessible( true );
		return $reflection->invoke( $gateway );
	}
}
