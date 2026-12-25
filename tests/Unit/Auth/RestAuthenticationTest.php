<?php
/**
 * Late authentication and failure semantics with isolated external WordPress functions.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Auth;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Abilities\OutputPipeline;
use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Auth\Authenticator;
use XNetVN\AgentHubWP\Auth\Capabilities;
use XNetVN\AgentHubWP\Auth\FailureReason;
use XNetVN\AgentHubWP\Auth\HeaderExtractor;
use XNetVN\AgentHubWP\Auth\KeyHasher;
use XNetVN\AgentHubWP\Auth\PepperStore;
use XNetVN\AgentHubWP\Auth\StoredKey;
use XNetVN\AgentHubWP\Contracts\KeyRepository;
use XNetVN\AgentHubWP\Contracts\RateLimiter;
use XNetVN\AgentHubWP\Domain\ApiKey;
use XNetVN\AgentHubWP\Domain\KeyId;
use XNetVN\AgentHubWP\Domain\RateLimitResult;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Http\RequestScope;
use XNetVN\AgentHubWP\Http\RouteMatcher;
use XNetVN\AgentHubWP\Http\TransportGuard;
use XNetVN\AgentHubWP\Mcp\ServerGateway;
use XNetVN\AgentHubWP\Persistence\StorageException;
use XNetVN\AgentHubWP\Policy\Policy;
use XNetVN\AgentHubWP\Tests\Support\FrozenClock;
use XNetVN\AgentHubWP\Tests\Support\MemorySettings;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test-only WordPress doubles must live beside the test.

/** Minimal user double for bearer eligibility. */
final class AuthUser {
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
	 * @param array<string,bool> $caps Direct caps.
	 */
	public function __construct( int $id, array $roles, array $caps = array() ) {
		$this->ID    = $id;
		$this->roles = $roles;
		$this->caps  = $caps;
	}
}

/** Minimal role registry double. */
final class AuthRoles {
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

/**
 * Real token/HMAC/request logic; function substitutes are not hosted HTTP evidence.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class RestAuthenticationTest extends TestCase {
	/** Request under test.
	 *
	 * @var RequestScope
	 */
	private RequestScope $request;
	/** Current external WordPress identity.
	 *
	 * @var int
	 */
	private int $current_user = 99;
	/** Shared budget boundary substitute.
	 *
	 * @var RateLimiter
	 */
	private RateLimiter $limits;
	/** Credential repository boundary substitute.
	 *
	 * @var KeyRepository
	 */
	private KeyRepository $keys;
	/** Actual authenticator.
	 *
	 * @var Authenticator
	 */
	private Authenticator $auth;
	/** Mutable site settings.
	 *
	 * @var MemorySettings
	 */
	private MemorySettings $settings;
	/** Mutable target identity.
	 *
	 * @var AuthUser
	 */
	private AuthUser $wp_user;
	/** Mutable role registry.
	 *
	 * @var AuthRoles
	 */
	private AuthRoles $wp_roles;

	/** Bind deterministic crypto and substitute only external storage/platform operations. */
	protected function setUp(): void {
		parent::setUp();
		require dirname( __DIR__, 2 ) . '/Support/StandaloneWordPressError.php';
		Monkey\setUp();
		define( 'REST_REQUEST', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated core request marker.
		$GLOBALS['wp']                 = (object) array( 'query_vars' => array( 'rest_route' => RouteMatcher::MCP_ROUTE ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- An isolated unit process has no WordPress routing object.
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer xnv_abcdefghijkl_' . str_repeat( 'A', 43 );
		$_SERVER['REMOTE_ADDR']        = '203.0.113.7';
		Functions\when( 'get_option' )->justReturn(
			array(
				'id'    => 1,
				'value' => base64_encode( str_repeat( 'P', 32 ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Fixed non-production pepper bytes.
			)
		);
		if ( ! class_exists( 'WP_User', false ) ) {
			class_alias( AuthUser::class, 'WP_User' );
		}
		if ( ! class_exists( 'WP_Roles', false ) ) {
			class_alias( AuthRoles::class, 'WP_Roles' );
		}
		$this->wp_user  = new AuthUser( 7, array( 'editor' ) );
		$this->wp_roles = new AuthRoles(
			array(
				'editor'        => array(
					'capabilities' => array(
						'edit_posts'      => true,
						'unfiltered_html' => true,
					),
				),
				'administrator' => array(
					'capabilities' => array(
						'manage_options' => true,
						'edit_posts'     => true,
					),
				),
			)
		);
		Functions\when( 'get_userdata' )->alias( fn(): mixed => $this->wp_user );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'wp_roles' )->alias( fn(): AuthRoles => $this->wp_roles );
		Functions\when( 'apply_filters' )->alias( static fn( string $tag, mixed $value ): mixed => $value );
		Functions\when( 'user_can' )->alias(
			static fn( mixed $user, string $capability ): bool => Capabilities::USE === $capability || 'edit_posts' === $capability
		);
		Functions\when( 'is_ssl' )->justReturn( true );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'is_wp_error' )->alias( static fn( mixed $value ): bool => $value instanceof \WP_Error );
		Functions\when( 'wp_set_current_user' )->alias(
			function ( int $id ): void {
				$this->current_user = $id;
			}
		);
		$this->keys = $this->createMock( KeyRepository::class );
		$key        = new ApiKey( 1, new KeyId( 'abcdefghijkl' ), 7, 'Auth REST fixture', new Scope( RiskTier::Read ), new \DateTimeImmutable( '@1791072000' ) );
		$this->keys->method( 'find_by_key_id' )->willReturn( new StoredKey( $key, KeyHasher::hash( str_repeat( 'A', 43 ), str_repeat( 'P', 32 ) ), 1 ) );
		$this->limits = $this->createMock( RateLimiter::class );
		$this->limits->method( 'check' )->willReturn( new RateLimitResult( true, 0, 99, 1.0 ) );
		$this->request  = new RequestScope();
		$this->settings = new MemorySettings( array( 'enabled' => true ) );
		$this->auth     = $this->authenticator( $this->limits );
	}

	/** Remove all substitutes; process isolation owns the core constant and server globals. */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}
	/** A late cached cookie is replaced only by the verified key owner. */
	public function test_late_authentication_replaces_cookie_actor(): void {
		self::assertTrue( $this->auth->rest_result( null ) );
		self::assertSame( 7, $this->current_user );
		self::assertSame( 7, $this->request->context->user_id );
		self::assertSame( 7, $this->auth->determine_user( 99 ) );
		self::assertTrue( $this->auth->rest_result( null ) );
		self::assertSame( 7, $this->current_user );
	}
	/** Earlier Origin/transport denials cannot be overwritten by a valid credential. */
	public function test_prior_error_is_preserved_without_authentication(): void {
		$error = new \WP_Error( 'origin_denied', 'Forbidden', array( 'status' => 403 ) );
		self::assertSame( $error, $this->auth->rest_result( $error ) );
		self::assertFalse( $this->request->attempted );
		self::assertSame( 99, $this->current_user );
	}
	/** Both early/late hooks leave other REST and management identities untouched. */
	public function test_other_route_does_not_authenticate(): void {
		$GLOBALS['wp']->query_vars['rest_route'] = '/xnetvn-agent-hub-wp/v1/keys';
		self::assertSame( 99, $this->auth->determine_user( 99 ) );
		self::assertNull( $this->auth->rest_result( null ) );
		self::assertFalse( $this->request->attempted );
	}
	/** Missing credentials clear cookie identity and return the generic401 challenge category. */
	public function test_missing_key_clears_cookie_identity(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$result = $this->auth->rest_result( null );
		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 401, $result->data['status'] );
		self::assertSame( 'Authentication required.', $result->message );
		self::assertSame( 0, $this->current_user );
		self::assertNull( $this->request->context );
	}
	/** A cookie identity that core restores after a failed attempt is cleared again. */
	public function test_attempted_failure_clears_a_late_cookie_identity(): void {
		foreach ( array( 'xnv_abcdefghijkl_' . str_repeat( 'B', 43 ), 'xns_abcdefghijkl_' . str_repeat( 'A', 43 ), 'invalid' ) as $token ) {
			$this->request->reset();
			$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
			self::assertSame( 0, $this->auth->determine_user( 99 ), $token );
			$this->current_user = 99;
			$result             = $this->auth->rest_result( null );
			self::assertInstanceOf( \WP_Error::class, $result, $token );
			self::assertSame( 0, $this->current_user, $token );
			self::assertNull( $this->request->context, $token );
		}
	}
	/** A token of the removed website keys gets the same public answer as any malformed token. */
	public function test_old_website_token_answers_like_a_malformed_token(): void {
		$answers = array();
		foreach ( array( 'invalid', 'xns_abcdefghijkl_' . str_repeat( 'A', 43 ) ) as $token ) {
			$this->request->reset();
			$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
			$answers[]                     = $this->auth->rest_result( null );
			self::assertSame( FailureReason::Malformed, $this->request->failure, $token );
		}
		self::assertInstanceOf( \WP_Error::class, $answers[0] );
		self::assertSame( 401, $answers[0]->data['status'] );
		self::assertEquals( $answers[0], $answers[1] );
	}
	/** Unavailable shared storage produces503, never an empty budget or success. */
	public function test_unavailable_storage_is_not_a_zero_budget(): void {
		$unavailable = $this->createMock( RateLimiter::class );
		$unavailable->method( 'check' )->willThrowException( new StorageException( 'Unavailable test backend' ) );
		$result = $this->authenticator( $unavailable )->rest_result( null );
		self::assertSame( 503, $result->data['status'] );
		self::assertSame( FailureReason::Unavailable, $this->request->failure );
		self::assertNull( $this->request->context );
		self::assertSame( 0, $this->current_user );
	}
	/** A storage failure while the last use is recorded, before the identity is bound, is not a success. */
	public function test_last_use_storage_failure_is_not_a_success(): void {
		$this->keys->method( 'touch_last_used' )->willThrowException( new \RuntimeException( 'storage canary' ) );
		$result = $this->auth->rest_result( null );
		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 503, $result->data['status'] );
		self::assertStringNotContainsString( 'canary', $result->message );
		self::assertNull( $this->request->context );
		self::assertSame( 0, $this->current_user );
	}
	/** A listener that throws after the identity is bound clears that identity and is not a success. */
	public function test_throwing_authenticated_action_clears_the_bound_identity(): void {
		$bound = null;
		Actions\expectDone( 'xnetvn_agent_hub_wp_key_authenticated' )->once()->whenHappen(
			function () use ( &$bound ): void {
				$bound = $this->request->context?->user_id;
				throw new \RuntimeException( 'hook canary' );
			}
		);
		$result = $this->auth->rest_result( null );
		self::assertSame( 7, $bound, 'The listener runs after the identity is bound.' );
		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 503, $result->data['status'] );
		self::assertStringNotContainsString( 'canary', $result->message );
		self::assertNull( $this->request->context );
		self::assertSame( 0, $this->current_user );
	}
	/** A failed attempt stays failed within its request and does not reach the next one. */
	public function test_failure_is_kept_until_the_request_is_reset(): void {
		$token                         = $_SERVER['HTTP_AUTHORIZATION'];
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer xnv_abcdefghijkl_' . str_repeat( 'B', 43 );
		self::assertInstanceOf( \WP_Error::class, $this->auth->rest_result( null ) );
		$_SERVER['HTTP_AUTHORIZATION'] = $token;
		self::assertInstanceOf( \WP_Error::class, $this->auth->rest_result( null ) );
		self::assertSame( 0, $this->current_user );
		$this->request->reset();
		self::assertTrue( $this->auth->rest_result( null ) );
		self::assertSame( 7, $this->current_user );
	}
	/** The transport opens only for an identity that the real authenticator bound, never for a cookie alone. */
	public function test_transport_opens_only_for_the_authenticated_key(): void {
		define( 'XNETVN_AGENT_HUB_WP_VERSION', '1.0.0' );
		Functions\when( 'did_action' )->justReturn( 0 );
		Functions\when( 'get_current_user_id' )->alias( fn(): int => $this->current_user );
		$adapter  = new class() {
			/** Permission callback of the transport.
			 *
			 * @var \Closure|null
			 */
			public ?\Closure $permission = null;

			/**
			 * Capture the create_server call.
			 *
			 * @param mixed ...$args Arguments.
			 * @return object
			 */
			public function create_server( mixed ...$args ): object {
				$this->permission = $args[12];
				return new \stdClass();
			}
		};
		$registry = new Registry( new Policy( $this->settings ), $this->request, new OutputPipeline( $this->settings ) );
		( new ServerGateway( $registry, $this->request, $this->settings, static fn(): string => '0.7.0' ) )->create( $adapter );
		self::assertInstanceOf( \Closure::class, $adapter->permission );
		self::assertTrue( $this->auth->rest_result( null ) );
		self::assertTrue( ( $adapter->permission )() );

		$this->request->reset();
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$this->current_user = 7;
		$refused            = $this->auth->rest_result( null );
		self::assertInstanceOf( \WP_Error::class, $refused );
		self::assertSame( 'xnetvn_agent_hub_wp_authentication_required', $refused->get_error_code() );
		$this->current_user = 7;
		self::assertFalse( ( $adapter->permission )(), 'A cookie identity without a key never opens the transport.' );
	}
	/** A exhausted key budget returns429 with the measured retry delay available. */
	public function test_key_budget_denies_verified_credentials(): void {
		$limited = $this->createMock( RateLimiter::class );
		$limited->method( 'check' )->willReturnCallback( static fn( string $scope ): RateLimitResult => 'key' === $scope ? new RateLimitResult( false, 75, 0, 121.0 ) : new RateLimitResult( true, 0, 10, 0.0 ) );
		$result = $this->authenticator( $limited )->rest_result( null );
		self::assertSame( 429, $result->data['status'] );
		self::assertSame( FailureReason::RateLimited, $this->request->failure );
		self::assertSame( 75, $this->request->budget->retry_after );
		self::assertNull( $this->request->context );
	}
	/** An unknown key and a wrong secret answer alike, and an exhausted key budget stays hidden behind the secret. */
	public function test_failures_do_not_reveal_that_a_key_exists(): void {
		$limited = $this->createMock( RateLimiter::class );
		$limited->method( 'check' )->willReturnCallback( static fn( string $scope ): RateLimitResult => 'key' === $scope ? new RateLimitResult( false, 75, 0, 121.0 ) : new RateLimitResult( true, 0, 10, 0.0 ) );
		$auth                          = $this->authenticator( $limited );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer xnv_abcdefghijkl_' . str_repeat( 'B', 43 );
		$wrong                         = $auth->rest_result( null );
		self::assertSame( FailureReason::BadSecret, $this->request->failure );
		$this->request->reset();
		$this->keys = $this->createMock( KeyRepository::class );
		$this->keys->method( 'find_by_key_id' )->willReturn( null );
		$unknown = $this->authenticator( $limited )->rest_result( null );
		self::assertSame( FailureReason::UnknownKey, $this->request->failure );
		self::assertInstanceOf( \WP_Error::class, $wrong );
		self::assertInstanceOf( \WP_Error::class, $unknown );
		self::assertSame( 401, $wrong->data['status'] );
		self::assertEquals( $wrong, $unknown );
	}
	/** WordPress slashing is removed once at the request boundary before metadata is stored. */
	public function test_last_used_user_agent_is_unslashed(): void {
		Functions\when( 'wp_unslash' )->alias( static fn( string $value ): string => stripslashes( $value ) );
		$_SERVER['HTTP_USER_AGENT'] = 'Client \\"quoted\\" \\\\ path';
		$this->keys->expects( self::once() )->method( 'touch_last_used' )->with( 1, '203.0.113.7', 'Client "quoted" \\ path' );
		self::assertSame( 7, $this->auth->authenticate() );
	}
	/** Site disablement and insecure transport remain independent of a valid secret. */
	public function test_site_and_transport_can_deny_a_valid_key(): void {
		$this->settings->update( array( 'enabled' => false ) );
		self::assertSame( 0, $this->auth->authenticate() );
		self::assertSame( FailureReason::SiteDisabled, $this->request->failure );
		$this->settings->update( array( 'enabled' => true ) );
		$this->request->reset();
		Functions\when( 'is_ssl' )->justReturn( false );
		self::assertSame( 0, $this->auth->authenticate() );
		self::assertSame( FailureReason::InsecureTransport, $this->request->failure );
	}

	/** A protected owner is refused at the bearer boundary before last-use recording. */
	public function test_protected_owner_bearer_is_refused(): void {
		$this->wp_user->roles  = array( 'administrator' );
		$this->wp_roles->roles = array(
			'administrator' => array(
				'capabilities' => array(
					'manage_options' => true,
					'edit_posts'     => true,
				),
			),
		);

		$this->keys->expects( self::never() )->method( 'touch_last_used' );

		$result = $this->auth->rest_result( null );
		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 403, $result->data['status'] );
		self::assertSame( FailureReason::OwnerForbidden, $this->request->failure );
		self::assertNull( $this->request->context );
		self::assertSame( 0, $this->current_user );
	}

	/**
	 * Reuse real request/header/crypto code with the selected external budget boundary.
	 *
	 * @param RateLimiter $limits Shared budget dependency.
	 * @return Authenticator
	 */
	private function authenticator( RateLimiter $limits ): Authenticator {
		return new Authenticator( $this->keys, new PepperStore(), $this->settings, new HeaderExtractor( $this->settings ), $limits, new TransportGuard( $this->settings ), $this->request, new FrozenClock( 1791072000 ) );
	}
}
