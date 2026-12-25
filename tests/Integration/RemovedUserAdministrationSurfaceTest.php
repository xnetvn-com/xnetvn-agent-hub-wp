<?php
/**
 * Removed user administration names, settings and tier values stay refused.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Integration;

use WP_REST_Request;
use WP_UnitTestCase;
use XNetVN\AgentHubWP\Auth\Authenticator;
use XNetVN\AgentHubWP\Auth\HeaderExtractor;
use XNetVN\AgentHubWP\Auth\KeyHasher;
use XNetVN\AgentHubWP\Auth\PepperStore;
use XNetVN\AgentHubWP\Domain\AbilityDescriptor;
use XNetVN\AgentHubWP\Domain\KeyId;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Http\RequestScope;
use XNetVN\AgentHubWP\Http\TransportGuard;
use XNetVN\AgentHubWP\Persistence\Migrator;
use XNetVN\AgentHubWP\Persistence\WpdbKeyRepository;
use XNetVN\AgentHubWP\Persistence\WpSiteSettings;
use XNetVN\AgentHubWP\Policy\Policy;
use XNetVN\AgentHubWP\RateLimit\SlidingWindowLimiter;
use XNetVN\AgentHubWP\RateLimit\WpBucketStore;
use XNetVN\AgentHubWP\Tests\Support\FrozenClock;
use XNetVN\AgentHubWP\Tests\Support\MemorySettings;

/** Every entry refuses the removed names, admin settings and admin tier. */
final class RemovedUserAdministrationSurfaceTest extends WP_UnitTestCase {
	/** Original server values.
	 *
	 * @var array<mixed>
	 */
	private array $server;
	/** Original cookie values.
	 *
	 * @var array<string,mixed>
	 */
	private array $cookies;
	/** Current REST nonce.
	 *
	 * @var string
	 */
	private string $nonce = '';
	/** Deterministic clock.
	 *
	 * @var FrozenClock
	 */
	private FrozenClock $clock;
	/** Request scope.
	 *
	 * @var RequestScope
	 */
	private RequestScope $request;

	/** Prepare isolated cookie, server and schema state. */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$this->server  = $_SERVER;
		$this->cookies = $_COOKIE;
		$this->clock   = new FrozenClock( 1791072000 );
		$this->request = new RequestScope();
		( new Migrator( $wpdb, $this->clock ) )->migrate();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys' ) );
	}

	/** Restore global request data. */
	public function tear_down(): void {
		$_SERVER = $this->server;
		$_COOKIE = $this->cookies;
		$this->request->reset();
		parent::tear_down();
	}

	/** None of the eleven removed tools exists in the ability registry or the policy. */
	public function test_removed_tools_are_absent_over_stdio(): void {
		$removed = array(
			'create-user',
			'update-user',
			'set-user-role',
			'set-user-status',
			'send-password-reset',
			'terminate-user-sessions',
			'update-my-profile',
			'list-users',
			'get-user',
			'list-roles',
			'get-user-capabilities',
		);
		$policy  = new Policy( new MemorySettings() );
		foreach ( $removed as $name ) {
			$canonical = 'xnetvn/' . $name;
			self::assertFalse( wp_has_ability( $canonical ), $canonical . ' must not be registered.' );
			self::assertNull( wp_get_ability( $canonical ), $canonical . ' must not resolve.' );
			$decision = $policy->evaluate( new AbilityDescriptor( $canonical, RiskTier::Read, 'users', 'read' ), null, 'stdio' );
			self::assertFalse( $decision->allowed, $canonical . ' must be refused over STDIO.' );
			self::assertSame( 'operation_outside_safe_envelope', $decision->reason, $canonical . ' must be refused by the envelope.' );
		}
	}

	/** The removed admin settings are refused and stored state is unchanged. */
	public function test_rest_refuses_the_removed_admin_settings(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->login( $admin );
		$before = get_option( WpSiteSettings::OPTION );
		$first  = $this->call( 'PUT', '/settings', array( 'allow_admin_tier' => true ) );
		self::assertSame( 400, $first->get_status(), 'allow_admin_tier must be unknown.' );
		self::assertSame( $before, get_option( WpSiteSettings::OPTION ) );
		$second = $this->call( 'PUT', '/settings', array( 'tier_ceiling' => 'admin' ) );
		self::assertSame( 400, $second->get_status(), 'admin ceiling must be refused.' );
		self::assertSame( $before, get_option( WpSiteSettings::OPTION ) );
		$stored = get_option( WpSiteSettings::OPTION );
		self::assertFalse( is_array( $stored ) && array_key_exists( 'allow_admin_tier', $stored ) );
	}

	/** A new key cannot request the admin tier and nothing is stored. */
	public function test_rest_refuses_a_key_with_the_admin_tier(): void {
		global $wpdb;
		$owner = self::factory()->user->create(
			array(
				'role'      => 'editor',
				'user_pass' => 'Fixture-only-password-05',
			)
		);
		$this->login( $owner );
		$response = $this->call(
			'POST',
			'/keys',
			array(
				'name'             => 'Admin tier fixture',
				'tier_max'         => 'admin',
				'current_password' => 'Fixture-only-password-05',
			)
		);
		self::assertSame( 400, $response->get_status() );
		$table = $wpdb->prefix . 'xnetvn_agent_hub_wp_keys';
		self::assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ) );
	}

	/** A stored key row with the admin tier is refused without a fatal error. */
	public function test_stored_admin_tier_key_is_unavailable(): void {
		global $wpdb;
		$_SERVER['HTTPS']              = 'on';
		$_SERVER['REMOTE_ADDR']        = '203.0.113.44';
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer xnv_abcdefghijkl_' . str_repeat( 'A', 43 );
		$owner                         = self::factory()->user->create( array( 'role' => 'editor' ) );
		$peppers                       = new PepperStore();
		$keys                          = new WpdbKeyRepository( $wpdb, $this->clock );
		$row                           = $keys->insert(
			new KeyId( 'abcdefghijkl' ),
			$owner,
			'Stored admin tier fixture',
			new Scope( RiskTier::Read ),
			KeyHasher::hash( str_repeat( 'A', 43 ), $peppers->current()->reveal() ),
			$peppers->current()->id
		);
		$table                         = $wpdb->prefix . 'xnetvn_agent_hub_wp_keys';
		$updated                       = $wpdb->update( $table, array( 'tier_max' => 'admin' ), array( 'id' => $row->id ) );
		self::assertSame( 1, $updated );
		$settings = new WpSiteSettings();
		$auth     = new Authenticator(
			$keys,
			$peppers,
			$settings,
			new HeaderExtractor( $settings ),
			new SlidingWindowLimiter( new WpBucketStore( $wpdb ), $this->clock ),
			new TransportGuard( $settings ),
			$this->request,
			$this->clock
		);
		wp_set_current_user( $owner );
		self::assertSame( 0, $auth->authenticate() );
		self::assertSame( 'unavailable', $this->request->failure?->value );
		self::assertSame( 503, $this->request->failure?->status() );
		self::assertNull( $this->request->context );
		$response = $auth->rest_result( null );
		self::assertWPError( $response );
		self::assertSame( 'xnetvn_agent_hub_wp_unavailable', $response->get_error_code() );
		self::assertSame( 503, (int) $response->get_error_data()['status'] );
		self::assertNull( $this->request->context );
	}

	/**
	 * Set a real logged-in cookie and create its REST nonce.
	 *
	 * @param int $user Owner.
	 */
	private function login( int $user ): void {
		wp_set_current_user( $user );
		$token                       = \WP_Session_Tokens::get_instance( $user )->create( time() + HOUR_IN_SECONDS );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user, time() + HOUR_IN_SECONDS, 'logged_in', $token );
		$this->nonce                 = wp_create_nonce( 'wp_rest' );
	}

	/**
	 * Dispatch one JSON management request.
	 *
	 * @param string              $method HTTP method.
	 * @param string              $path Relative management path.
	 * @param array<string,mixed> $body Fields.
	 * @return \WP_REST_Response
	 */
	private function call( string $method, string $path, array $body = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, '/xnetvn-agent-hub-wp/v1' . $path );
		$request->set_header( 'x-wp-nonce', $this->nonce );
		if ( in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( wp_json_encode( (object) $body ) );
		}
		return rest_do_request( $request );
	}
}
