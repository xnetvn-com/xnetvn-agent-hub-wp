<?php
/**
 * Users shared security foundation.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Abilities;

use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Abilities\ReasonMapper;
use XNetVN\AgentHubWP\Policy\HardDeny;

/** Foundation contracts for the reduced Users pack. */
final class UsersFoundationTest extends TestCase {
	/** The removed user administration names are permanently forbidden. */
	public function test_removed_user_tools_are_forbidden(): void {
		foreach ( array( 'create-user', 'update-user', 'set-user-role', 'set-user-status', 'send-password-reset', 'terminate-user-sessions', 'update-my-profile', 'list-users', 'get-user', 'list-roles', 'get-user-capabilities' ) as $name ) {
			self::assertTrue( HardDeny::forbidden( 'xnetvn/' . $name ), $name );
		}
		self::assertFalse( HardDeny::forbidden( 'xnetvn/get-my-profile' ) );
	}

	/** The four removed reason codes are absent from the public vocabulary. */
	public function test_removed_reason_codes_are_absent(): void {
		foreach ( array( 'duplicate_user', 'protected_account', 'role_unavailable', 'cooldown_active' ) as $reason ) {
			self::assertSame( 'internal_error', ReasonMapper::reason( 'xnetvn_agent_hub_wp_' . $reason ), $reason );
		}
		self::assertSame( 'tool_unavailable', ReasonMapper::reason( 'xnetvn_agent_hub_wp_tool_unavailable' ) );
	}

	/** Core user codes that a profile read can meet keep safe reasons. */
	public function test_core_user_codes_map(): void {
		self::assertSame( 'not_found', ReasonMapper::reason( 'rest_user_invalid_id', 404 ) );
		self::assertSame( 'forbidden', ReasonMapper::reason( 'rest_user_cannot_view', 403 ) );
		self::assertSame( 'invalid_params', ReasonMapper::reason( 'rest_user_invalid_username', 400 ) );
		self::assertSame( 'invalid_params', ReasonMapper::reason( 'rest_user_invalid_argument', 400 ) );
		self::assertSame( 'forbidden', ReasonMapper::reason( 'no_password_reset', 0 ) );
		self::assertSame( 'not_found', ReasonMapper::reason( 'invalidcombo', 0 ) );
		self::assertSame( 'internal_error', ReasonMapper::reason( 'retrieve_password_email_failure', 0 ) );
	}
}
