<?php
/**
 * Permanently prohibited operation names stay refused under any prefix.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Policy;

use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Policy\HardDeny;

/** The removed user administration names are forbidden everywhere. */
final class HardDenyTest extends TestCase {
	/**
	 * Names added to the permanent denylist by removing user administration.
	 *
	 * @return array<string,array{string}>
	 */
	public function forbidden_names(): array {
		$names = array(
			'create-user',
			'update-user',
			'set-user-role',
			'delete-user',
			'send-password-reset',
			'set-user-status',
			'terminate-user-sessions',
			'activate-plugin',
			'deactivate-plugin',
			'install-plugin',
			'update-plugin',
			'delete-plugin',
			'get-debug-log-tail',
			'export-content',
			'update-core',
			'update-theme',
			'update-translations',
			'list-privacy-requests',
			'export-personal-data',
			'update-settings-sensitive',
			'list-users',
			'get-user',
			'list-roles',
			'get-user-capabilities',
			'update-my-profile',
		);
		$cases = array();
		foreach ( $names as $name ) {
			$cases[ $name ] = array( $name );
		}
		return $cases;
	}

	/**
	 * Every removed name is refused with a foreign prefix.
	 *
	 * @dataProvider forbidden_names
	 * @param string $name Local operation name.
	 */
	public function test_foreign_prefix_is_forbidden( string $name ): void {
		self::assertCount( 25, $this->forbidden_names() );
		self::assertTrue( HardDeny::forbidden( 'other/' . $name ), 'other/' . $name );
		self::assertTrue( HardDeny::forbidden( 'third-party/' . $name ), 'third-party/' . $name );
	}

	/** A remaining reviewed operation stays outside the permanent denylist. */
	public function test_remaining_profile_read_is_not_forbidden(): void {
		self::assertFalse( HardDeny::forbidden( 'xnetvn/get-my-profile' ) );
		self::assertFalse( HardDeny::forbidden( 'other/get-my-profile' ) );
		self::assertFalse( HardDeny::forbidden( 'other/get-post' ) );
	}
}
