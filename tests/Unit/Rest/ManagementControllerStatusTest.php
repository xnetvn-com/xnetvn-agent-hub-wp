<?php
/**
 * HTTP status boundary regression for the management controller base.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Rest;

use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Rest\ManagementController;
use XNetVN\AgentHubWP\Rest\ManagementGate;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Minimal core substitutes for the unit harness.

/** Minimal REST controller base class substitute. */
class ManagementStatusRestController {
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

/** Minimal REST response substitute that stores status and headers. */
class ManagementStatusResponse {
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
	/** Response headers.
	 *
	 * @var array<string,string>
	 */
	private array $headers;

	/**
	 * Bind response state.
	 *
	 * @param mixed                $data Response data.
	 * @param int                  $status HTTP status.
	 * @param array<string,string> $headers Response headers.
	 */
	public function __construct( mixed $data, int $status = 200, array $headers = array() ) {
		$this->data    = $data;
		$this->status  = $status;
		$this->headers = $headers;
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

	/**
	 * Return the response headers.
	 *
	 * @return array<string,string>
	 */
	public function get_headers(): array {
		return $this->headers;
	}
}

/** Pins the HTTP range guard on management responses.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ManagementControllerStatusTest extends TestCase {

	/** Install isolated core-class aliases. */
	protected function setUp(): void {
		parent::setUp();
		if ( ! class_exists( 'WP_REST_Controller', false ) ) {
			class_alias( ManagementStatusRestController::class, 'WP_REST_Controller' );
		}
		if ( ! class_exists( 'WP_REST_Response', false ) ) {
			class_alias( ManagementStatusResponse::class, 'WP_REST_Response' );
		}
	}

	/** Out-of-range HTTP statuses are refused before core constructs a response. */
	public function test_response_rejects_out_of_range_statuses(): void {
		$controller = $this->controller();
		foreach ( array( 99, 600, -1 ) as $status ) {
			try {
				$controller->respond( array( 'ok' => true ), $status );
				self::fail( 'Expected invalid status rejection for ' . $status . '.' );
			} catch ( \InvalidArgumentException $exception ) {
				self::assertSame( 'Invalid HTTP status.', $exception->getMessage() );
			}
		}
	}

	/** A valid status keeps the no-store and nosniff headers. */
	public function test_response_keeps_safe_headers(): void {
		$response = $this->controller()->respond( array( 'ok' => true ), 200 );
		self::assertInstanceOf( \WP_REST_Response::class, $response );
		self::assertSame( 200, $response->get_status() );
		self::assertSame(
			array(
				'Cache-Control'          => 'no-store',
				'X-Content-Type-Options' => 'nosniff',
			),
			$response->get_headers()
		);
	}

	/**
	 * Build a controller that exposes the protected response boundary.
	 *
	 * @return ManagementController
	 */
	private function controller(): ManagementController {
		return new class( new ManagementGate() ) extends ManagementController {
			/**
			 * Expose the protected response boundary.
			 *
			 * @param mixed $data Response data.
			 * @param int   $status HTTP status.
			 * @return \WP_REST_Response
			 */
			public function respond( mixed $data, int $status = 200 ): \WP_REST_Response {
				return $this->response( $data, $status );
			}
		};
	}
}
