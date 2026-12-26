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
use XNetVN\AgentHubWP\Mcp\ErrorMapper;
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
		$this->assert_single_invalid_input_audit( $settings, $request, $registry, $http, $normalized, $arguments );
	}

	/**
	 * Empty, malformed, duplicate and larger invalid shapes keep the same envelope and once-only audit.
	 *
	 * @param array<string,mixed> $arguments Invalid request arguments.
	 * @param bool                $large     Whether this shape exercises a larger body inside the input limit.
	 * @dataProvider invalid_argument_shapes
	 */
	public function test_invalid_argument_shapes_return_reviewed_envelope_and_single_invalid_input_audit_row( array $arguments, bool $large ): void {
		$message = $this->validation_message( $arguments );
		list( $settings, $request, $registry, $gateway ) = $this->boundary( RiskTier::Write );
		$http = $this->tool_request( $arguments );
		if ( $large ) {
			self::assertGreaterThan( 16384, strlen( (string) $http->get_body() ) );
			self::assertNull( $gateway->input_guard( null, rest_get_server(), $http ) );
		}
		$normalized = $gateway->normalize_denied( $this->adapter_response( $message ), rest_get_server(), $http );
		$this->assert_reviewed_envelope( $normalized );
		$this->assert_no_leak( $normalized );
		$this->assert_single_invalid_input_audit( $settings, $request, $registry, $http, $normalized, $arguments );
	}

	/**
	 * Invalid argument shapes for the reviewed schema.
	 *
	 * @return array<string,array{array<string,mixed>,bool}>
	 */
	public static function invalid_argument_shapes(): array {
		return array(
			'empty arguments'            => array( array(), false ),
			'malformed data type'        => array(
				array(
					'ids'     => 'not-an-array',
					'changes' => array( 'status' => 'pending' ),
				),
				false,
			),
			'duplicate identifiers'      => array(
				array(
					'ids'     => array( 7, 7 ),
					'changes' => array( 'status' => 'pending' ),
				),
				false,
			),
			'large payload within limit' => array(
				array(
					'ids'     => array( 1 ),
					'changes' => array( 'status' => 'CANARY-LARGE-' . str_repeat( 'x', 16384 ) ),
				),
				true,
			),
		);
	}

	/** Object-shaped wire results with revision metadata are still normalized to the reviewed envelope. */
	public function test_object_wire_result_with_projected_metadata_is_normalized(): void {
		$arguments = array(
			'ids'     => range( 1, 51 ),
			'changes' => array( 'status' => 'pending' ),
		);
		$message   = $this->validation_message( $arguments );
		list( $settings, $request, $registry, $gateway ) = $this->boundary( RiskTier::Write );
		$http       = $this->tool_request( $arguments );
		$response   = $this->adapter_response( $message, true, true );
		$normalized = $gateway->normalize_denied( $response, rest_get_server(), $http );
		$this->assert_reviewed_envelope( $normalized );
		$this->assert_no_leak( $normalized );
		$this->assert_single_invalid_input_audit( $settings, $request, $registry, $http, $normalized, $arguments );
	}

	/** A policy-refused tool keeps the uniform unavailable envelope and one audit row without leaks. */
	public function test_policy_refused_tool_invalid_input_keeps_unavailable_envelope(): void {
		$arguments = array(
			'ids'     => range( 1, 51 ),
			'changes' => array( 'status' => 'pending' ),
		);
		$message   = $this->validation_message( $arguments );
		list( $settings, $request, $registry, $gateway ) = $this->boundary( RiskTier::Read );
		$http       = $this->tool_request( $arguments );
		$normalized = $gateway->normalize_denied( $this->adapter_response( $message, true, true ), rest_get_server(), $http );
		self::assertSame( 200, $normalized->get_status() );
		$data = json_decode( (string) wp_json_encode( $normalized->get_data() ), true, 32, JSON_THROW_ON_ERROR );
		self::assertIsArray( $data );
		self::assertSame( ErrorMapper::unavailable(), $data['result'] );
		$this->assert_no_leak( $normalized );
		$logger = $this->logger( $settings, $request, $registry );
		$logger->prepare( null, rest_get_server(), $http );
		$logger->observe( $normalized, rest_get_server(), $http );
		$logger->observe( $normalized, rest_get_server(), $http );
		$logger->flush();
		$rows = $this->audit_rows();
		self::assertCount( 1, $rows );
		self::assertSame( 'error', $rows[0]['outcome'] );
		self::assertSame( self::ABILITY, $rows[0]['ability'] );
	}

	/** Unrelated provider errors, successes and cross-ability messages are never rewritten. */
	public function test_unrelated_tool_results_are_not_rewritten(): void {
		$arguments             = array(
			'ids'     => array( 1 ),
			'changes' => array( 'status' => 'pending' ),
		);
		list( , , , $gateway ) = $this->boundary( RiskTier::Write );
		$http                  = $this->tool_request( $arguments );
		$results               = array(
			'generic error'       => $this->error_result( 'Provider failure.' ),
			'conflict error'      => $this->error_result( 'conflict: The object has changed. Read it again before editing.' ),
			'unavailable error'   => ErrorMapper::unavailable(),
			'other ability error' => $this->error_result( 'Ability "xnetvn/get-post" has invalid input. Reason: input[id] is not of type integer.' ),
			'structured error'    => array_merge( $this->error_result( 'Ability "' . self::ABILITY . '" has invalid input. Reason: input[ids] must contain at most 50 items.' ), array( 'structuredContent' => array( 'updated' => array( 1 ) ) ) ),
			'successful result'   => array(
				'content'           => array(
					array(
						'type' => 'text',
						'text' => '{"updated":[1],"failed":[]}',
					),
				),
				'isError'           => false,
				'structuredContent' => array(
					'updated' => array( 1 ),
					'failed'  => array(),
				),
			),
		);
		foreach ( $results as $label => $result ) {
			$payload  = array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'result'  => $result,
			);
			$response = new \WP_REST_Response( $payload, 200 );
			$actual   = $gateway->normalize_denied( $response, rest_get_server(), $http );
			self::assertSame( $response, $actual, $label );
			self::assertSame( $payload, $actual->get_data(), $label );
		}
	}

	/** A protocol-level invalid-parameter error stays untouched and is audited once as invalid_input. */
	public function test_protocol_invalid_params_error_is_untouched_and_audited_once(): void {
		list( $settings, $request, $registry, $gateway ) = $this->boundary( RiskTier::Write );
		$http     = $this->tool_request( 'malformed' );
		$payload  = array(
			'jsonrpc' => '2.0',
			'id'      => 1,
			'error'   => array(
				'code'    => -32602,
				'message' => 'Invalid params',
			),
		);
		$response = new \WP_REST_Response( $payload, 400 );
		$actual   = $gateway->normalize_denied( $response, rest_get_server(), $http );
		self::assertSame( $response, $actual );
		self::assertSame( 400, $actual->get_status() );
		self::assertSame( $payload, $actual->get_data() );
		$logger = $this->logger( $settings, $request, $registry );
		$logger->prepare( null, rest_get_server(), $http );
		$logger->observe( $actual, rest_get_server(), $http );
		$logger->observe( $actual, rest_get_server(), $http );
		$logger->flush();
		$rows = $this->audit_rows();
		self::assertCount( 1, $rows );
		self::assertSame( 'invalid_input', $rows[0]['outcome'] );
		self::assertSame( self::ABILITY, $rows[0]['ability'] );
		self::assertSame( array(), json_decode( (string) $rows[0]['arg_keys'], true, 32, JSON_THROW_ON_ERROR ) );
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
	 * @param mixed $arguments Request arguments.
	 * @return \WP_REST_Request
	 */
	private function tool_request( mixed $arguments ): \WP_REST_Request {
		$body = wp_json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => 'tools/call',
				'params'  => array(
					'name'      => self::TOOL,
					'arguments' => array() === $arguments ? (object) array() : $arguments,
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
	 * @param string $message   Validation message.
	 * @param bool   $objects   Whether the payload uses object instances.
	 * @param bool   $projected Whether revision metadata fields are included.
	 * @return \WP_REST_Response
	 */
	private function adapter_response( string $message, bool $objects = false, bool $projected = false ): \WP_REST_Response {
		$result = $this->error_result( $message );
		if ( $projected ) {
			$result['resultType'] = 'complete';
			$result['_meta']      = array(
				'io.modelcontextprotocol/serverInfo' => array(
					'name'    => 'test',
					'version' => '0.7.4',
				),
			);
		}
		$payload = array(
			'jsonrpc' => '2.0',
			'id'      => 1,
			'result'  => $result,
		);
		if ( $objects ) {
			$payload = json_decode( (string) wp_json_encode( $payload ), false, 32, JSON_THROW_ON_ERROR );
		}
		return new \WP_REST_Response( $payload, 200 );
	}

	/**
	 * Build one adapter error result with a fixed text block.
	 *
	 * @param string $message Result text.
	 * @return array<string,mixed>
	 */
	private function error_result( string $message ): array {
		return array(
			'content' => array(
				array(
					'type' => 'text',
					'text' => $message,
				),
			),
			'isError' => true,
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
	 * Assert one deduplicated invalid_input audit row for a request.
	 *
	 * @param MemorySettings      $settings   Site settings.
	 * @param RequestScope        $request    Request boundary.
	 * @param Registry            $registry   Ability catalog.
	 * @param \WP_REST_Request    $http       Request.
	 * @param \WP_REST_Response   $normalized Normalized response.
	 * @param array<string,mixed> $arguments Request arguments keys.
	 */
	private function assert_single_invalid_input_audit( MemorySettings $settings, RequestScope $request, Registry $registry, \WP_REST_Request $http, \WP_REST_Response $normalized, array $arguments ): void {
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
		$expected_keys = array_keys( $arguments );
		sort( $expected_keys, SORT_STRING );
		self::assertSame( $expected_keys, json_decode( (string) $rows[0]['arg_keys'], true, 32, JSON_THROW_ON_ERROR ) );
		$encoded = (string) wp_json_encode( $rows );
		foreach ( array( 'pending', 'CANARY-LARGE', 'not-an-array' ) as $value ) {
			self::assertStringNotContainsString( $value, $encoded );
		}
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
		foreach ( array( self::ABILITY, self::TOOL, 'Ability "', 'Reason:', 'input[', 'has invalid input', 'pending', 'CANARY-LARGE', 'structuredContent' ) as $needle ) {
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
