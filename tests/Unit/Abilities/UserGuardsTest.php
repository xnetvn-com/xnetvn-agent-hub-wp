<?php
/**
 * Profile projection and schema boundaries.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Abilities;

use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Abilities\Packs\Users\UserProjection;
use XNetVN\AgentHubWP\Abilities\Packs\Users\UserSchemas;

/** Projection never leaks secrets and schemas stay strict. */
final class UserGuardsTest extends TestCase {
	/** Projection allowlist and privacy groups. */
	public function test_projection_allowlist(): void {
		$record = array(
			'id'             => 42,
			'name'           => 'Mai Tran',
			'slug'           => 'mai-tran',
			'roles'          => array( 'author' ),
			'email'          => 'mai@example.test',
			'username'       => 'mai.tran',
			'user_pass'      => 'secret',
			'avatar_urls'    => array( 'x' ),
			'capabilities'   => array( 'edit_posts' => true ),
			'session_tokens' => array( 'x' ),
		);
		$proj   = new UserProjection( static fn( int $id ): bool => $id >= 0 );
		$out    = $proj->project( $record, array() );
		self::assertArrayNotHasKey( 'email', $out );
		self::assertArrayNotHasKey( 'username', $out );
		self::assertArrayNotHasKey( 'user_pass', $out );
		self::assertArrayNotHasKey( 'avatar_urls', $out );
		self::assertArrayNotHasKey( 'capabilities', $out );
		self::assertArrayNotHasKey( 'session_tokens', $out );
		self::assertArrayNotHasKey( 'status', $out );
		self::assertArrayNotHasKey( 'protected', $out );
		self::assertArrayNotHasKey( 'ban', $out );
		self::assertSame( 42, $out['id'] );
		$with = $proj->project( $record, array( 'email', 'username' ) );
		self::assertSame( 'mai@example.test', $with['email'] );
	}

	/** Schemas are strict and never contain passwords. */
	public function test_schemas_strict_no_password(): void {
		foreach ( array( 'get-my-profile' ) as $tool ) {
			$in  = UserSchemas::input( $tool );
			$out = UserSchemas::output( $tool );
			self::assertSame( 'object', $in['type'] );
			self::assertFalse( $in['additionalProperties'] );
			self::assertSame( 'object', $out['type'] );
			self::assertFalse( $out['additionalProperties'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Unit test without WordPress.
			$json = json_encode( array( $in, $out ) );
			self::assertStringNotContainsStringIgnoringCase( 'password', is_string( $json ) ? $json : '' );
		}
		$profile = UserSchemas::output( 'get-my-profile' );
		self::assertArrayNotHasKey( 'status', $profile['properties'] );
		self::assertArrayNotHasKey( 'protected', $profile['properties'] );
		self::assertArrayNotHasKey( 'ban', $profile['properties'] );
	}
}
