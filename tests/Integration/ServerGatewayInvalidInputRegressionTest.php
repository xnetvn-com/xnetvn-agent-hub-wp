<?php
/**
 * Regression coverage for the reviewed invalid-input MCP tool error response.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Integration;

use DateTimeImmutable;
use WP_UnitTestCase;
use XNetVN\AgentHubWP\Abilities\DefinitionFactory;
use XNetVN\AgentHubWP\Abilities\OutputPipeline;
use XNetVN\AgentHubWP\Abilities\Packs\Content\ContentPack;
use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Audit\AuditLogger;
use XNetVN\AgentHubWP\Domain\ApiKey;
use XNetVN\AgentHubWP\Domain\AuthContext;
use XNetVN\AgentHubWP\Domain\KeyId;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Http\RequestScope;
use XNetVN\AgentHubWP\Mcp\ServerGateway;
use XNetVN\AgentHubWP\Persistence\Migrator;
use XNetVN\AgentHubWP\Persistence\WpdbAuditRepository;
use XNetVN\AgentHubWP\Policy\Policy;
use XNetVN\AgentHubWP\Tests\Support\FrozenClock;
use XNetVN\AgentHubWP\Tests\Support\MemorySettings;

/** Proves the plugin boundary restores the reviewed sanitized invalid-input envelope and audit outcome. */
final class ServerGatewayInvalidInputRegressionTest extends WP_UnitTestCase {
	/** Canonical fixture ability. */
	private const ABILITY = 'xnetvn/bulk-update-posts';
	/** Wire tool name for the fixture ability. */
	private const TOOL = 'xnetvn-bulk-update-posts';
	/** Fixed reviewed invalid-input result envelope. */
	private const REVIEWED_RESULT = array(
		'content' => array(
			array(
				'type' => 'text',
				'text' => 'invalid_params: The tool arguments are invalid.',
			),
		),
		'isError' => true,
	);
	/**
	 * Fixed clock for repeatable audit rows.
	 *
	 * @var FrozenClock
	 */
	private FrozenClock $clock;
	/**
	 * Audit persistence under test.
	 *
	 * @var WpdbAuditRepository
	 */
	private WpdbAuditRepository $audit;

	/** Prepare the isolated audit table. */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$this->clock = new FrozenClock( 1791158400 );
		( new Migrator( $wpdb, $this->clock ) )->migrate();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit' ) );
		$this->audit = new WpdbAuditRepository( $wpdb );
	}

	/** Reset the current user. */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** Invalid arguments return the exact reviewed envelope and one invalid_input audit row per call. */
	public function test_invalid_arguments_return_reviewed_envelope_and_single_invalid_input_audit_row(): void {
		$arguments = array(
			'ids'     => range( 1, 51 ),
			'changes' => array( 'status' => 'pending' ),
		);
		$message   = $this->validation_message( $arguments );
		self::assertStringStartsWith( 'Ability "' . self::ABILITY . '" has invalid input.', $message );
		list( $settings, $request, $registry, $gateway ) = $this->boundary( RiskTier::Write );
		$http       = $this->tool_request( $arguments );
		$response   = $this->adapter_response( $message );
		$normalized = $gateway->normalize_denied( $response, rest_get_server(), $http );
		$this->assert_reviewed_envelope( $normalized );
		$this->assert_no_leak( $normalized );
		$logger = $this->logger( $settings, $request, $registry );
		$logger->prepare( null, rest_get_server(), $http );
		$logger->observe( $normalized, rest_get_server(), $http );
		$logger->observe( $normalized, rest_get_server(), $http );
		$logger->flush();
		$logger->flush();
		$rows = $this->audit_rows();
		self::assertCount( 1, $rows );
		self::assertSame( 'invalid_input', $rows[0]['outcome'] );
		self::assertSame( self::ABILITY, $rows[0]['ability'] );
		self::assertSame( array( 'changes', 'ids' ), json_decode( (string) $rows[0]['arg_keys'], true, 32, JSON_THROW_ON_ERROR ) );
		self::assertStringNotContainsString( 'pending', (string) wp_json_encode( $rows ) );
	}

	/**
	 * Build the allowed or refused request boundary for the fixture ability.
	 *
	 * @param RiskTier $tier Key scope tier.
	 * @return array{MemorySettings,RequestScope,Registry,ServerGateway}
	 */
	private function boundary( RiskTier $tier ): array {
		$user = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user );
		$settings         = new MemorySettings(
			array(
				'enabled'      => true,
				'tier_ceiling' => 'write',
			)
		);
		$request          = new RequestScope();
		$request->context = new AuthContext(
			new ApiKey( 1, new KeyId( 'abcdefghijkl' ), $user, 'Fixture key', new Scope( $tier, array( 'content' ) ), new DateTimeImmutable( '2026-11-17T00:00:00Z' ) ),
			'0123456789abcdef'
		);
		$registry         = new Registry( new Policy( $settings ), $request, new OutputPipeline( $settings ) );
		$definition       = null;
		foreach ( ( new ContentPack( new DefinitionFactory() ) )->definitions() as $candidate ) {
			if ( self::TOOL === $candidate->tool_name() ) {
				$registry->add( $candidate );
				$definition = $registry->for_tool( self::TOOL );
			}
		}
		self::assertNotNull( $definition );
		self::assertSame( RiskTier::Write === $tier, $registry->allowed( $definition ) );
		$gateway = new ServerGateway( $registry, $request, $settings, static fn(): string => '0.7.4' );
		return array( $settings, $request, $registry, $gateway );
	}

	/**
	 * Produce the genuine WordPress ability validation error text.
	 *
	 * @param array<string,mixed> $arguments Invalid request arguments.
	 * @return string
	 */
	private function validation_message( array $arguments ): string {
		$ability = wp_get_ability( self::ABILITY );
		self::assertInstanceOf( \WP_Ability::class, $ability );
		$error = $ability->validate_input( $arguments );
		self::assertWPError( $error );
		self::assertSame( 'ability_invalid_input', $error->get_error_code() );
		return (string) $error->get_error_message();
	}

	/**
	 * Build one HTTP tools/call request.
	 *
	 * @param array<string,mixed> $arguments Request arguments.
	 * @return \WP_REST_Request
	 */
	private function tool_request( array $arguments ): \WP_REST_Request {
		$body = wp_json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => 'tools/call',
				'params'  => array(
					'name'      => self::TOOL,
					'arguments' => $arguments,
				),
			)
		);
		self::assertIsString( $body );
		$request = new \WP_REST_Request( 'POST', '/xnetvn-agent-hub-wp/mcp' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( $body );
		return $request;
	}

	/**
	 * Build the adapter 0.7.x error result wire shape.
	 *
	 * @param string $message Validation message.
	 * @return \WP_REST_Response
	 */
	private function adapter_response( string $message ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'result'  => array(
					'content' => array(
						array(
							'type' => 'text',
							'text' => $message,
						),
					),
					'isError' => true,
				),
			),
			200
		);
	}

	/**
	 * Bind an audit logger to the isolated database.
	 *
	 * @param MemorySettings $settings Site settings.
	 * @param RequestScope   $request  Request boundary.
	 * @param Registry       $registry Ability catalog.
	 * @return AuditLogger
	 */
	private function logger( MemorySettings $settings, RequestScope $request, Registry $registry ): AuditLogger {
		return new AuditLogger( $this->audit, $request, $settings, $this->clock, $registry );
	}

	/**
	 * Assert the exact reviewed invalid-input envelope.
	 *
	 * @param \WP_REST_Response $response Normalized response.
	 */
	private function assert_reviewed_envelope( \WP_REST_Response $response ): void {
		self::assertSame( 200, $response->get_status() );
		$data = json_decode( (string) wp_json_encode( $response->get_data() ), true, 32, JSON_THROW_ON_ERROR );
		self::assertIsArray( $data );
		self::assertSame( '2.0', $data['jsonrpc'] );
		self::assertSame( 1, $data['id'] );
		self::assertSame( self::REVIEWED_RESULT, $data['result'] );
		self::assertArrayNotHasKey( 'structuredContent', $data['result'] );
	}

	/**
	 * Assert no ability metadata or schema reason remains on the wire.
	 *
	 * @param \WP_REST_Response $response Normalized response.
	 */
	private function assert_no_leak( \WP_REST_Response $response ): void {
		$encoded = wp_json_encode( $response->get_data() );
		self::assertIsString( $encoded );
		foreach ( array( self::ABILITY, self::TOOL, 'Ability "', 'Reason:', 'input[', 'has invalid input', 'pending' ) as $needle ) {
			self::assertStringNotContainsString( $needle, $encoded );
		}
	}

	/**
	 * Read raw audit rows in insertion order.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function audit_rows(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit' ), ARRAY_A );
	}
}
