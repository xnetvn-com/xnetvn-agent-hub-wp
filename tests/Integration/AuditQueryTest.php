<?php
/**
 * Audit listing contract tests.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Integration;

use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;
use XNetVN\AgentHubWP\Auth\Capabilities;
use XNetVN\AgentHubWP\Persistence\Migrator;
use XNetVN\AgentHubWP\Persistence\WpdbAuditRepository;
use XNetVN\AgentHubWP\Tests\Support\FrozenClock;

/** Proves the audit listing answers owner questions and discloses nothing else. */
final class AuditQueryTest extends WP_UnitTestCase {
	/** Fixed canary stored in three columns that must never reach the wire. */
	private const CANARY = 'CANARY-AUDIT-VALUE';

	/** Management audit path. */
	private const ROUTE = '/xnetvn-agent-hub-wp/v1/audit';

	/** Exact reviewed wire fields, in projection order. */
	private const ITEM_FIELDS = array( 'occurred_at', 'user_id', 'ability', 'outcome', 'transport' );

	/** Nonce tied to the current cookie session.
	 *
	 * @var string
	 */
	private string $nonce = '';

	/** Original cookie snapshot.
	 *
	 * @var array<string,mixed>
	 */
	private array $cookies = array();

	/** Persistence under test.
	 *
	 * @var WpdbAuditRepository
	 */
	private WpdbAuditRepository $audit;

	/** Prepare the schema and clear only this site's plugin audit rows. */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$this->cookies = $_COOKIE;
		( new Migrator( $wpdb, new FrozenClock( 1791158400 ) ) )->migrate();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit' ) );
		$this->audit = new WpdbAuditRepository( $wpdb );
	}

	/** Remove only fixture cookies. */
	public function tear_down(): void {
		$_COOKIE = $this->cookies;
		parent::tear_down();
	}

	/** A non-manager cannot read the activity of the whole website or of another owner. */
	public function test_editor_cannot_widen_the_listing(): void {
		$fixture = $this->seed_fixture();
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->login( $editor );
		$probes = array(
			'all rows'    => array( 'all' => true ),
			'other owner' => array( 'user_id' => $fixture['admin'] ),
		);
		foreach ( $probes as $label => $params ) {
			$response = $this->listing( $params );
			self::assertSame( 403, $response->get_status(), $label );
			self::assertSame( 'xnetvn_agent_hub_wp_management_unavailable', $response->get_data()['code'], $label );
		}
	}

	/** A withdrawn management capability is rechecked on the next request. */
	public function test_capability_loss_is_rechecked(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->login( $admin );
		self::assertSame( 200, $this->listing( array( 'all' => true ) )->get_status() );
		$withdraw = static function ( array $allcaps ): array {
			unset( $allcaps[ Capabilities::MANAGE ] );
			return $allcaps;
		};
		add_filter( 'user_has_cap', $withdraw, 20, 1 );
		try {
			self::assertSame( 403, $this->listing( array( 'all' => true ) )->get_status() );
		} finally {
			remove_filter( 'user_has_cap', $withdraw, 20 );
		}
		self::assertSame( 200, $this->listing( array( 'all' => true ) )->get_status() );
	}

	/** A manager reads exact types and no storage-only field, filtered by key, owner or website. */
	public function test_manager_filters_and_wire_contract(): void {
		$fixture = $this->seed_fixture();
		$this->login( $fixture['admin'] );

		$own = $this->listing( array( 'key_id' => 'abcdefghijkl' ) );
		self::assertSame( 200, $own->get_status() );
		self::assertSame( 'no-store', $own->get_headers()['Cache-Control'] );
		$page = $own->get_data();
		self::assertSame( array( 'items', 'total', 'page', 'per_page' ), array_keys( $page ) );
		self::assertSame( 1, $page['total'] );
		self::assertCount( 1, $page['items'] );
		$item = $page['items'][0];
		self::assertSame( self::ITEM_FIELDS, array_keys( $item ) );
		self::assertSame( $fixture['admin'], $item['user_id'] );
		self::assertSame( '2026-11-18 00:00:00', $item['occurred_at'] );
		self::assertSame( 'success', $item['outcome'] );
		self::assertSame( 'http', $item['transport'] );
		self::assertNull( $item['ability'] );

		$all = $this->listing( array( 'all' => true ) );
		self::assertSame( 200, $all->get_status() );
		self::assertSame( 3, $all->get_data()['total'] );
		self::assertSame( array( $fixture['other'], null, $fixture['admin'] ), array_column( $all->get_data()['items'], 'user_id' ) );
		foreach ( $all->get_data()['items'] as $row ) {
			self::assertSame( self::ITEM_FIELDS, array_keys( $row ) );
		}
		self::assertStringNotContainsString( self::CANARY, (string) wp_json_encode( $all->get_data() ) );

		$other = $this->listing( array( 'user_id' => $fixture['other'] ) );
		self::assertSame( 1, $other->get_data()['total'] );
		self::assertSame( $fixture['other'], $other->get_data()['items'][0]['user_id'] );

		$cookies = $_COOKIE;
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		try {
			self::assertSame( 401, $this->listing( array(), false )->get_status() );
		} finally {
			$_COOKIE = $cookies;
		}
	}

	/** Paging reports the honest total, a bounded item and an empty page past the end. */
	public function test_manager_pagination_is_honest(): void {
		$fixture = $this->seed_fixture();
		$this->login( $fixture['admin'] );
		$paged = $this->listing(
			array(
				'all'      => true,
				'per_page' => 1,
				'page'     => 2,
			)
		);
		self::assertSame( 200, $paged->get_status() );
		self::assertIsInt( $paged->get_data()['total'] );
		self::assertSame( 3, $paged->get_data()['total'] );
		self::assertSame( 2, $paged->get_data()['page'] );
		self::assertSame( 1, $paged->get_data()['per_page'] );
		self::assertCount( 1, $paged->get_data()['items'] );
		$beyond = $this->listing(
			array(
				'all'  => true,
				'page' => 99,
			)
		);
		self::assertSame( 200, $beyond->get_status() );
		self::assertSame( 3, $beyond->get_data()['total'] );
		self::assertSame( 99, $beyond->get_data()['page'] );
		self::assertSame( array(), $beyond->get_data()['items'] );
	}

	/** An ordinary user reads only own rows; bad syntax is refused and unknown parameters are inert. */
	public function test_editor_scope_and_syntax(): void {
		$this->seed_fixture();
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->insert(
			array(
				'user_id' => $editor,
				'key_id'  => 'lmnopqrstuvw',
			)
		);
		$this->login( $editor );
		$before = $this->audit_row_count();
		$own    = $this->listing();
		self::assertSame( 200, $own->get_status() );
		self::assertSame( 1, $own->get_data()['total'] );
		self::assertSame( $editor, $own->get_data()['items'][0]['user_id'] );

		$foreign = $this->listing( array( 'key_id' => 'abcdefghijkl' ) );
		$missing = $this->listing( array( 'key_id' => 'zzzzzzzzzzzz' ) );
		self::assertSame( 200, $foreign->get_status() );
		self::assertSame( 0, $foreign->get_data()['total'] );
		self::assertSame( $foreign->get_data(), $missing->get_data(), 'A foreign key identifier must look like a missing one.' );

		self::assertSame( 400, $this->listing( array( 'key_id' => 'ABCDEFGHIJKL' ) )->get_status() );

		$inert = $this->listing(
			array(
				'orderby' => 'id',
				'columns' => '*',
				'where'   => '1',
			)
		);
		self::assertSame( 200, $inert->get_status() );
		self::assertSame( 1, $inert->get_data()['total'] );
		self::assertSame( self::ITEM_FIELDS, array_keys( $inert->get_data()['items'][0] ) );

		// Filters of the removed website keys are unknown parameters: they never widen the own scope.
		foreach ( array( 'site', 'user', 'anonymous' ) as $kind ) {
			$old = $this->listing(
				array(
					'principal_type' => $kind,
					'credential_ref' => 'xns:abcdefghijkl',
				)
			);
			self::assertSame( 200, $old->get_status(), $kind );
			self::assertSame( $own->get_data(), $old->get_data(), $kind );
		}
		self::assertSame( $before, $this->audit_row_count() );
	}

	/** Paging bounds and the read-only method surface never change stored rows. */
	public function test_bounds_and_read_only_surface(): void {
		$fixture = $this->seed_fixture();
		$this->login( $fixture['admin'] );
		$before = $this->audit_row_count();
		$full   = $this->listing(
			array(
				'all'      => true,
				'per_page' => 100,
			)
		);
		self::assertSame( 200, $full->get_status() );
		self::assertSame( 3, $full->get_data()['total'] );
		self::assertSame( 100, $full->get_data()['per_page'] );
		foreach ( array( array( 'per_page' => 101 ), array( 'page' => 0 ) ) as $params ) {
			self::assertSame( 400, $this->listing( $params )->get_status() );
		}
		$post = new WP_REST_Request( 'POST', self::ROUTE );
		$post->set_header( 'x-wp-nonce', $this->nonce );
		$response = rest_do_request( $post );
		self::assertSame( 404, $response->get_status() );
		self::assertSame( 'rest_no_route', $response->get_data()['code'] );
		self::assertSame( $before, $this->audit_row_count() );
	}

	/** Activity of another website of the network never enters this website's listing. */
	public function test_multisite_blog_isolation(): void {
		$this->skipWithoutMultisite();
		global $wpdb;
		$owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->insert( array( 'user_id' => $owner ) );
		$second = self::factory()->blog->create();
		switch_to_blog( $second );
		try {
			( new Migrator( $wpdb, new FrozenClock( 1791158400 ) ) )->migrate();
			$row = array_merge(
				$this->row(),
				array(
					'user_id' => $owner,
					'outcome' => 'denied',
				)
			);
			self::assertSame( 2, ( new WpdbAuditRepository( $wpdb ) )->insert_batch( array( $row, $row ) ) );
		} finally {
			restore_current_blog();
		}
		$this->login( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$all = $this->listing( array( 'all' => true ) );
		self::assertSame( 200, $all->get_status() );
		self::assertSame( 1, $all->get_data()['total'] );
		self::assertSame( array( 'success' ), array_column( $all->get_data()['items'], 'outcome' ) );
		$ignored = $this->listing(
			array(
				'all'     => true,
				'blog_id' => $second,
			)
		);
		self::assertSame( $all->get_data(), $ignored->get_data() );
	}

	/**
	 * Seed the three current-site rows of the manager contract.
	 *
	 * @return array{admin:int,other:int}
	 */
	private function seed_fixture(): array {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->insert(
			array(
				'user_id' => $admin,
				'key_id'  => 'abcdefghijkl',
			)
		);
		$this->insert();
		$this->insert(
			array(
				'user_id' => $other,
				'key_id'  => 'bcdefghijklm',
			)
		);
		return array(
			'admin' => $admin,
			'other' => $other,
		);
	}

	/**
	 * Add one whitelisted audit row with the canary in every storage-only column.
	 *
	 * @param array<string,mixed> $overrides Row fields.
	 */
	private function insert( array $overrides = array() ): void {
		$this->audit->insert_batch( array( array_merge( $this->row(), $overrides ) ) );
	}

	/**
	 * Build a valid whitelisted audit row.
	 *
	 * @return array<string,mixed>
	 */
	private function row(): array {
		return array(
			'occurred_at' => '2026-11-18 00:00:00',
			'request_id'  => '0123456789abcdef',
			'transport'   => 'http',
			'outcome'     => 'success',
			'arg_keys'    => array( 'id', self::CANARY ),
			'ip'          => self::CANARY,
			'ua_short'    => self::CANARY,
		);
	}

	/**
	 * Dispatch one audit listing request.
	 *
	 * @param array<string,mixed> $params Query parameters.
	 * @param bool                $nonce Include the REST nonce.
	 * @return WP_REST_Response
	 */
	private function listing( array $params = array(), bool $nonce = true ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', self::ROUTE );
		if ( $nonce ) {
			$request->set_header( 'x-wp-nonce', $this->nonce );
		}
		$request->set_query_params( $params );
		return rest_do_request( $request );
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
	 * Count stored audit rows on the current site without trusting a response.
	 *
	 * @return int
	 */
	private function audit_row_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit' ) );
	}
}
