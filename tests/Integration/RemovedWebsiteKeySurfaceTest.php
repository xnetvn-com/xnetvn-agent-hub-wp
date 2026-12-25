<?php
/**
 * The removed website keys leave no route and no tool input behind.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Integration;

use WP_REST_Request;
use WP_UnitTestCase;

/** Every key belongs to one account, and content always belongs to the account that writes it. */
final class RemovedWebsiteKeySurfaceTest extends WP_UnitTestCase {

	/**
	 * The removed route and the four tools that accepted another author.
	 *
	 * @return array<string,array{string,array<string,mixed>}>
	 */
	public function surfaces(): array {
		return array(
			'management route'       => array( '/site-keys', array() ),
			'create-post'            => array( 'xnetvn/create-post', array( 'title' => 'Fixture' ) ),
			'duplicate-post'         => array( 'xnetvn/duplicate-post', array( 'id' => 1 ) ),
			'upload-media-from-url'  => array( 'xnetvn/upload-media-from-url', array( 'url' => 'https://example.test/pixel.png' ) ),
			'upload-media-from-data' => array(
				'xnetvn/upload-media-from-data',
				array(
					'filename'    => 'pixel.png',
					'mime_type'   => 'image/png',
					'data_base64' => 'iVBORw0KGgo=',
				),
			),
		);
	}

	/**
	 * The route answers 404 and each input schema refuses only the author field.
	 *
	 * @dataProvider surfaces
	 * @param string              $name Route or tool name.
	 * @param array<string,mixed> $input Input that the tool accepts.
	 */
	public function test_removed_website_key_surface( string $name, array $input ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( '/site-keys' === $name ) {
			foreach ( array( '', '/1', '/1/rotate' ) as $suffix ) {
				foreach ( array( 'GET', 'POST', 'PATCH', 'DELETE' ) as $method ) {
					$response = rest_do_request( new WP_REST_Request( $method, '/xnetvn-agent-hub-wp/v1/site-keys' . $suffix ) );
					self::assertSame( 404, $response->get_status(), $method . $suffix );
					self::assertSame( 'rest_no_route', $response->get_data()['code'], $method . $suffix );
				}
			}
			return;
		}
		$ability = wp_get_ability( $name );
		self::assertInstanceOf( \WP_Ability::class, $ability );
		self::assertTrue( rest_validate_value_from_schema( $input, $ability->get_input_schema(), 'input' ) );
		$input['author'] = get_current_user_id();
		$refused         = rest_validate_value_from_schema( $input, $ability->get_input_schema(), 'input' );
		self::assertWPError( $refused );
		self::assertSame( 'rest_additional_properties_forbidden', $refused->get_error_code() );
		$before = (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->posts}" );
		$result = $ability->execute( $input );
		self::assertWPError( $result );
		self::assertSame( 'ability_invalid_input', $result->get_error_code() );
		self::assertSame( $before, (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->posts}" ) );
	}
}
