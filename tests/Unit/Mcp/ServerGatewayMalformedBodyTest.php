<?php
/**
 * Null-body boundary regressions for the MCP gateway hooks.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Mcp;

use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Abilities\OutputPipeline;
use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Auth\HeaderExtractor;
use XNetVN\AgentHubWP\Http\RequestScope;
use XNetVN\AgentHubWP\Http\RouteMatcher;
use XNetVN\AgentHubWP\Mcp\ServerGateway;
use XNetVN\AgentHubWP\Policy\Policy;
use XNetVN\AgentHubWP\Tests\Support\MemorySettings;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Minimal core substitutes for the unit harness.

/** Minimal REST server substitute for the unit harness. */
class MalformedBodyServer {
}

/** Minimal REST request substitute that can return a null body. */
class MalformedBodyRequest {
	/**
	 * Bind the raw body.
	 *
	 * @param string|null $body Raw body.
	 */
	public function __construct( private ?string $body = '' ) {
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
	 * Return the nullable raw body.
	 *
	 * @return string|null
	 */
	public function get_body(): ?string {
		return $this->body;
	}
}

/** Minimal REST response substitute for the unit harness. */
class MalformedBodyResponse {
	/** Response status.
	 *
	 * @var int
	 */
	private int $status;
	/** Response data.
	 *
	 * @var mixed
	 */
	private mixed $data;

	/**
	 * Bind response data and status.
	 *
	 * @param mixed $data Response data.
	 * @param int   $status HTTP status.
	 */
	public function __construct( mixed $data, int $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}

	/**
	 * Return the HTTP status.
	 *
	 * @return int
	 */
	public function get_status(): int {
		return $this->status;
	}

	/**
	 * Return the response data.
	 *
	 * @return mixed
	 */
	public function get_data(): mixed {
		return $this->data;
	}
}

/** Pins null bodies as empty bounded input on both gateway hooks.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ServerGatewayMalformedBodyTest extends TestCase {

	/** Install isolated core-class aliases. */
	protected function setUp(): void {
		parent::setUp();
		if ( ! class_exists( 'WP_Error', false ) ) {
			require_once dirname( __DIR__, 2 ) . '/Support/StandaloneWordPressError.php';
		}
		if ( ! class_exists( 'WP_REST_Server', false ) ) {
			class_alias( MalformedBodyServer::class, 'WP_REST_Server' );
		}
		if ( ! class_exists( 'WP_REST_Request', false ) ) {
			class_alias( MalformedBodyRequest::class, 'WP_REST_Request' );
		}
		if ( ! class_exists( 'WP_REST_Response', false ) ) {
			class_alias( MalformedBodyResponse::class, 'WP_REST_Response' );
		}
	}

	/** A null request body passes the input guard as an empty body without warnings. */
	public function test_input_guard_accepts_a_null_body(): void {
		$gateway = $this->gateway();
		$server  = new \WP_REST_Server();
		$result  = $gateway->input_guard( null, $server, new \WP_REST_Request( null ) );
		self::assertNull( $result );
	}

	/** A null request body leaves the response unchanged without warnings. */
	public function test_normalize_denied_accepts_a_null_body(): void {
		$gateway  = $this->gateway();
		$server   = new \WP_REST_Server();
		$response = new \WP_REST_Response( array( 'jsonrpc' => '2.0' ), 200 );
		$result   = $gateway->normalize_denied( $response, $server, new \WP_REST_Request( null ) );
		self::assertSame( $response, $result );
	}

	/**
	 * Build the gateway without external stores.
	 *
	 * @return ServerGateway
	 */
	private function gateway(): ServerGateway {
		$settings = new MemorySettings(
			array(
				'enabled'                 => true,
				'fallback_header_enabled' => false,
			)
		);
		$request  = new RequestScope();
		$registry = new Registry( new Policy( $settings ), $request, new OutputPipeline( $settings ) );
		return new ServerGateway( $registry, $request, $settings, static fn(): string => '0.7.0', null, new HeaderExtractor( $settings ) );
	}
}
