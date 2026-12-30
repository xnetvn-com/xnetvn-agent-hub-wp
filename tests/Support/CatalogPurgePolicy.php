<?php
/**
 * Unconditional protected purge-comments policy for the catalog matrix.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Support;

/** Test utility; never loaded by the distributed plugin. */
final class CatalogPurgePolicy {
	/** Wire tool name whose allowed path is protected on every original target. */
	public const REQUIRED_TOOL = 'xnetvn-purge-comments';
	/** Reason when foreign spam or trash candidates exist. */
	public const REASON_FOREIGN = 'foreign_purge_candidates';
	/** Reason when the retained site holds no foreign candidates. */
	public const REASON_RETAINED = 'retained_site_purge_prohibited';
	/** State proof recorded on both protected N/A rows. */
	public const STATE_PROOF = 'n/a_purge_protected';
	/** Original catalog targets that may never dispatch a permitted purge. */
	public const TARGETS = array( 'wp69', 'wp71', 'network-main', 'network-child' );

	/**
	 * Return the exact protected N/A reason for one target snapshot.
	 *
	 * @param int $foreign_purge Foreign spam and trash count.
	 * @return string
	 */
	public static function protected_reason( int $foreign_purge ): string {
		return 0 < $foreign_purge ? self::REASON_FOREIGN : self::REASON_RETAINED;
	}

	/**
	 * Decide whether one declared case is a permitted purge case that stays protected.
	 *
	 * @param string $payload  Declared payload factory.
	 * @param string $expected Expected outcome.
	 * @return bool
	 */
	public static function is_protected_allowed_purge( string $payload, string $expected ): bool {
		return 'comments.purge_comments' === $payload && 'allowed' === $expected;
	}

	/**
	 * Validate an original catalog target name.
	 *
	 * @param string $target Target name.
	 * @return bool
	 */
	public static function target_allowed( string $target ): bool {
		return in_array( $target, self::TARGETS, true );
	}

	/**
	 * Return the exact wire set that may legitimately lack an allowed path.
	 *
	 * Permitted purge-comments is blocked before dispatch on all four original
	 * targets at count 0 and count greater than 0, so the raw missing allowed
	 * set always contains the purge tool.
	 *
	 * @param int    $foreign_purge Foreign spam and trash count.
	 * @param string $target        Original catalog target.
	 * @return array<int,string>
	 * @throws \InvalidArgumentException For an unknown target.
	 */
	public static function missing_allowed_expected( int $foreign_purge, string $target = '' ): array {
		if ( '' !== $target && ! self::target_allowed( $target ) ) {
			throw new \InvalidArgumentException( 'Unknown catalog target.' );
		}
		// Both counts yield the same protected set; the branch keeps the contract explicit.
		if ( 0 < $foreign_purge ) {
			return array( self::REQUIRED_TOOL );
		}
		return array( self::REQUIRED_TOOL );
	}

	/**
	 * Compare the reported missing sets with the exact expected wire sets.
	 *
	 * @param array<int,string> $missing_allowed Reported names without an allowed path.
	 * @param array<int,string> $missing_denied  Reported names without a denied path.
	 * @param int               $foreign_purge   Foreign spam and trash count.
	 * @param string            $target          Original catalog target.
	 * @return bool
	 * @throws \InvalidArgumentException For an unknown target.
	 */
	public static function missing_ok( array $missing_allowed, array $missing_denied, int $foreign_purge, string $target = '' ): bool {
		sort( $missing_allowed, SORT_STRING );
		$expected = self::missing_allowed_expected( $foreign_purge, $target );
		return $expected === $missing_allowed && array() === $missing_denied;
	}

	/**
	 * Build the protected N/A row recorded before any dispatch.
	 *
	 * @param array<string,mixed> $declared      Declared case row.
	 * @param int                 $foreign_purge Foreign spam and trash count.
	 * @return array<string,mixed>
	 */
	public static function protected_na_row( array $declared, int $foreign_purge ): array {
		$reason = self::protected_reason( $foreign_purge );
		return array(
			'id'              => (string) $declared['id'],
			'tool'            => (string) $declared['tool'],
			'pack'            => (string) $declared['pack'],
			'actor'           => (string) $declared['actor'],
			'expected'        => 'na',
			'layer'           => 'na',
			'reason'          => $reason,
			'ok'              => true,
			'outcome'         => 'na',
			'http'            => null,
			'schema'          => null,
			'redacted'        => true,
			'state_unchanged' => true,
			'state_proof'     => self::STATE_PROOF,
			'observed_reason' => $reason,
		);
	}
}
