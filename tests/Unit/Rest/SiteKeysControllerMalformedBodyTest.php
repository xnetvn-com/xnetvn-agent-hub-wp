<?php
/**
 * Null-body boundary regression for the site key management controller.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Rest;

use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Rest\SiteKeysController;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Minimal core substitutes for the unit harness.

/** Minimal REST controller base class substitute. */
class MalformedBodyRestController {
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

/** Minimal REST request substitute that can return a null body. */
class MalformedBodyControllerRequest {
	/**
	 * Bind the raw body.
	 *
	 * @param string|null $body Raw body.
	 */
	public function __construct( private ?string $body = '' ) {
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
class MalformedBodyControllerResponse {
}

/** Pins a null body as an empty invalid body rather than a deprecation.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class SiteKeysControllerMalformedBodyTest extends TestCase {

	/** Install isolated core-class aliases. */
	protected function setUp(): void {
		parent::setUp();
		if ( ! class_exists( 'WP_Error', false ) ) {
			require_once dirname( __DIR__, 2 ) . '/Support/StandaloneWordPressError.php';
		}
		if ( ! class_exists( 'WP_REST_Controller', false ) ) {
			class_alias( MalformedBodyRestController::class, 'WP_REST_Controller' );
		}
		if ( ! class_exists( 'WP_REST_Request', false ) ) {
			class_alias( MalformedBodyControllerRequest::class, 'WP_REST_Request' );
		}
		if ( ! class_exists( 'WP_REST_Response', false ) ) {
			class_alias( MalformedBodyControllerResponse::class, 'WP_REST_Response' );
		}
	}

	/** A null body is refused as a 400 management error without warnings. */
	public function test_object_body_refuses_a_null_body(): void {
		$controller = ( new \ReflectionClass( SiteKeysController::class ) )->newInstanceWithoutConstructor();
		$method     = new \ReflectionMethod( SiteKeysController::class, 'object_body' );
		$method->setAccessible( true );
		$result = $method->invoke( $controller, new \WP_REST_Request( null ), array() );
		self::assertInstanceOf( \WP_Error::class, $result );
		self::assertSame( 'xnetvn_agent_hub_wp_management_unavailable', $result->get_error_code() );
		self::assertSame( array( 'status' => 400 ), $result->data );
	}
}
