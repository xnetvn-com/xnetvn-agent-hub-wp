<?php
/**
 * Unconditional protected purge-comments decisions for the catalog matrix.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Tests\Support\CatalogPurgePolicy;

/** Pins protected purge N/A on all four targets at count 0 and count greater than 0. */
final class CatalogPurgePolicyTest extends TestCase {

	private const TARGETS = array( 'wp69', 'wp71', 'network-main', 'network-child' );

	/** The reason distinguishes foreign candidates from the always-blocked retained site. */
	public function test_protected_reason_for_both_counts(): void {
		$this->assertSame( 'retained_site_purge_prohibited', CatalogPurgePolicy::protected_reason( 0 ) );
		$this->assertSame( 'foreign_purge_candidates', CatalogPurgePolicy::protected_reason( 1 ) );
	}

	/** Only a permitted comments purge case is protected; refusals still execute. */
	public function test_only_allowed_purge_paths_are_protected(): void {
		$this->assertTrue( CatalogPurgePolicy::is_protected_allowed_purge( 'comments.purge_comments', 'allowed' ) );
		$this->assertFalse( CatalogPurgePolicy::is_protected_allowed_purge( 'comments.purge_comments', 'denied' ) );
		$this->assertFalse( CatalogPurgePolicy::is_protected_allowed_purge( 'comments.create_comment', 'allowed' ) );
	}

	/** Every original target expects the exact protected purge missing set at both counts. */
	public function test_missing_set_and_gate_for_every_target_and_count(): void {
		foreach ( self::TARGETS as $target ) {
			foreach ( array( 0, 5 ) as $foreign ) {
				$this->assertTrue( CatalogPurgePolicy::target_allowed( $target ) );
				$this->assertSame( array( 'xnetvn-purge-comments' ), CatalogPurgePolicy::missing_allowed_expected( $foreign, $target ) );
				$this->assertTrue( CatalogPurgePolicy::missing_ok( array( 'xnetvn-purge-comments' ), array(), $foreign, $target ), $target . ':' . $foreign );
				// A permitted purge observed on an original target must fail the raw gate closed.
				$this->assertFalse( CatalogPurgePolicy::missing_ok( array(), array(), $foreign, $target ) );
				// No other missing requirement is ever waived.
				$this->assertFalse( CatalogPurgePolicy::missing_ok( array( 'xnetvn-purge-comments', 'xnetvn-get-post' ), array(), $foreign, $target ) );
				// A missing denied path always fails.
				$this->assertFalse( CatalogPurgePolicy::missing_ok( array( 'xnetvn-purge-comments' ), array( 'xnetvn-get-post' ), $foreign, $target ) );
			}
		}
		$this->assertFalse( CatalogPurgePolicy::target_allowed( 'wp70' ) );
		$this->expectException( \InvalidArgumentException::class );
		CatalogPurgePolicy::missing_allowed_expected( 0, 'wp70' );
	}

	/** Both protected N/A rows carry the exact pre-dispatch fields for both reasons. */
	public function test_protected_na_row_fields_for_both_counts(): void {
		$cases = array(
			'admin'  => array(
				'id'     => 'CAT-comments-purge-comments-admin-allowed',
				'tool'   => 'xnetvn-purge-comments',
				'pack'   => 'comments',
				'actor'  => 'editor',
				'target' => 'comment_purge_admin',
			),
			'editor' => array(
				'id'     => 'CAT-comments-purge-comments-editor-allowed',
				'tool'   => 'xnetvn-purge-comments',
				'pack'   => 'comments',
				'actor'  => 'editor',
				'target' => 'comment_purge_editor',
			),
		);
		foreach ( $cases as $case ) {
			foreach ( array( 0, 9 ) as $foreign ) {
				$row    = CatalogPurgePolicy::protected_na_row( $case, $foreign );
				$reason = CatalogPurgePolicy::protected_reason( $foreign );
				$this->assertSame( $case['id'], $row['id'] );
				$this->assertSame( 'na', $row['expected'] );
				$this->assertSame( 'na', $row['outcome'] );
				$this->assertSame( 'na', $row['layer'] );
				$this->assertTrue( $row['ok'] );
				$this->assertNull( $row['http'] );
				$this->assertSame( $reason, $row['reason'] );
				$this->assertSame( $reason, $row['observed_reason'] );
				$this->assertSame( 'n/a_purge_protected', $row['state_proof'] );
				$this->assertNotSame( 'allowed', $row['outcome'] );
			}
		}
	}
}
