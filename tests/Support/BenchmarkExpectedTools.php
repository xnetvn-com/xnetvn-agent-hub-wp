<?php
/**
 * Expected visible tool count derived from a real policy snapshot.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Support;

use DateTimeImmutable;
use XNetVN\AgentHubWP\Domain\AbilityDescriptor;
use XNetVN\AgentHubWP\Domain\ApiKey;
use XNetVN\AgentHubWP\Domain\AuthContext;
use XNetVN\AgentHubWP\Domain\KeyId;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Policy\Policy;
use XNetVN\AgentHubWP\Policy\SafeMcpEnvelope;

/** Test utility; never loaded by the distributed plugin. */
final class BenchmarkExpectedTools {
	/** Report label for an explicit ability allowlist. */
	public const SOURCE_ALLOW = 'policy_visibility_allow';
	/** Report label for the effective visibility set. */
	public const SOURCE_EFFECTIVE = 'policy_effective_visibility';

	/**
	 * Count the tools the real Policy admits for one normalized snapshot.
	 *
	 * @param array<string,mixed> $snapshot Non-secret key, settings, capability and descriptor snapshot.
	 * @return int
	 * @throws \InvalidArgumentException For a malformed snapshot.
	 */
	public static function count( array $snapshot ): int {
		$scope   = self::scope( $snapshot );
		$policy  = self::policy( $snapshot );
		$context = new AuthContext(
			new ApiKey( 1, new KeyId( 'aaaaaaaaaaaa' ), self::positive_int( $snapshot, 'user_id' ), 'benchmark', $scope, new DateTimeImmutable( '@0' ) ),
			'0123456789abcdef'
		);
		$count   = 0;
		foreach ( self::abilities( $snapshot ) as $row ) {
			if ( $policy->evaluate( $row, $context, 'http' )->allowed ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Report which part of the scope decided the expected count.
	 *
	 * @param array<string,mixed> $snapshot Non-secret snapshot.
	 * @return string
	 * @throws \InvalidArgumentException For a malformed snapshot.
	 */
	public static function source( array $snapshot ): string {
		return array() !== self::scope( $snapshot )->ability_allow ? self::SOURCE_ALLOW : self::SOURCE_EFFECTIVE;
	}

	/**
	 * Build the normalized delegation scope of the benchmark key.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 * @return Scope
	 * @throws \InvalidArgumentException For a malformed scope.
	 */
	private static function scope( array $snapshot ): Scope {
		$key   = $snapshot['key'] ?? null;
		$scope = is_array( $key ) ? ( $key['scope'] ?? null ) : null;
		if ( ! is_array( $scope ) ) {
			throw new \InvalidArgumentException( 'Invalid benchmark snapshot.' );
		}
		$tier = is_string( $scope['tier_max'] ?? null ) ? RiskTier::tryFrom( $scope['tier_max'] ) : null;
		if ( null === $tier ) {
			throw new \InvalidArgumentException( 'Invalid benchmark snapshot.' );
		}
		try {
			return new Scope(
				$tier,
				self::strings( $scope, 'toolsets' ),
				self::strings( $scope, 'ability_allow' ),
				self::strings( $scope, 'ability_deny' )
			);
		} catch ( \InvalidArgumentException ) {
			throw new \InvalidArgumentException( 'Invalid benchmark snapshot.' );
		}
	}

	/**
	 * Build the real Policy for the snapshot settings and owner capabilities.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 * @return Policy
	 * @throws \InvalidArgumentException For malformed settings or capabilities.
	 */
	private static function policy( array $snapshot ): Policy {
		$settings = $snapshot['settings'] ?? null;
		$caps     = $snapshot['capabilities'] ?? null;
		if ( ! is_array( $settings ) || ! is_array( $caps ) || ! is_bool( $settings['enabled'] ?? null ) || ! is_string( $settings['tier_ceiling'] ?? null ) || null === RiskTier::tryFrom( $settings['tier_ceiling'] ) ) {
			throw new \InvalidArgumentException( 'Invalid benchmark snapshot.' );
		}
		foreach ( $caps as $capability => $allowed ) {
			if ( ! is_string( $capability ) || ! is_bool( $allowed ) ) {
				throw new \InvalidArgumentException( 'Invalid benchmark snapshot.' );
			}
		}
		// Every capability answer was captured for the key owner in the snapshot.
		return new Policy(
			new MemorySettings(
				array(
					'enabled'      => $settings['enabled'],
					'tier_ceiling' => $settings['tier_ceiling'],
				)
			),
			static fn( string $capability ): bool => true === ( $caps[ $capability ] ?? false ),
			static fn(): bool => true,
			new SafeMcpEnvelope()
		);
	}

	/**
	 * Parse each normalized descriptor row.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 * @return array<int,AbilityDescriptor>
	 * @throws \InvalidArgumentException For a malformed descriptor row.
	 */
	private static function abilities( array $snapshot ): array {
		$rows = $snapshot['abilities'] ?? null;
		if ( ! is_array( $rows ) || array() === $rows ) {
			throw new \InvalidArgumentException( 'Invalid benchmark snapshot.' );
		}
		$result = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['name'] ?? null ) || ! is_string( $row['tier'] ?? null ) || ! is_string( $row['toolset'] ?? null ) || ! is_string( $row['visibility_cap'] ?? null ) ) {
				throw new \InvalidArgumentException( 'Invalid benchmark snapshot.' );
			}
			$tier = RiskTier::tryFrom( $row['tier'] );
			if ( null === $tier || '' === $row['visibility_cap'] ) {
				throw new \InvalidArgumentException( 'Invalid benchmark snapshot.' );
			}
			try {
				$result[] = new AbilityDescriptor( $row['name'], $tier, $row['toolset'], $row['visibility_cap'] );
			} catch ( \InvalidArgumentException ) {
				throw new \InvalidArgumentException( 'Invalid benchmark snapshot.' );
			}
		}
		return $result;
	}

	/**
	 * Read a required positive integer from a snapshot part.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 * @param string              $field    Field name.
	 * @return int
	 * @throws \InvalidArgumentException For a missing or invalid value.
	 */
	private static function positive_int( array $snapshot, string $field ): int {
		$key = $snapshot['key'] ?? null;
		$raw = is_array( $key ) ? ( $key[ $field ] ?? null ) : null;
		if ( ! is_int( $raw ) || $raw < 1 ) {
			throw new \InvalidArgumentException( 'Invalid benchmark snapshot.' );
		}
		return $raw;
	}

	/**
	 * Read an array of strings from a snapshot part.
	 *
	 * @param array<string,mixed> $part  Snapshot part.
	 * @param string              $field Field name.
	 * @return array<string>
	 * @throws \InvalidArgumentException For a missing or invalid list.
	 */
	private static function strings( array $part, string $field ): array {
		$values = $part[ $field ] ?? null;
		if ( ! is_array( $values ) ) {
			throw new \InvalidArgumentException( 'Invalid benchmark snapshot.' );
		}
		$result = array();
		foreach ( $values as $value ) {
			if ( ! is_string( $value ) ) {
				throw new \InvalidArgumentException( 'Invalid benchmark snapshot.' );
			}
			$result[] = $value;
		}
		return $result;
	}
}
