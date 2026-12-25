<?php
/**
 * Delegation intersection truth table.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Policy;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Domain\AbilityDescriptor;
use XNetVN\AgentHubWP\Domain\ApiKey;
use XNetVN\AgentHubWP\Domain\AuthContext;
use XNetVN\AgentHubWP\Domain\Decision;
use XNetVN\AgentHubWP\Domain\KeyId;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Policy\Policy;
use XNetVN\AgentHubWP\Policy\SafeMcpEnvelope;
use XNetVN\AgentHubWP\Tests\Support\MemorySettings;

/** Every independent policy term must succeed; filters may only deny more. */
final class PolicyTest extends TestCase {
	/**
	 * Check all 27 ability/key/site tier combinations.
	 *
	 * @dataProvider tiers
	 * @param RiskTier $ability_tier Ability risk.
	 * @param RiskTier $key_tier Key ceiling.
	 * @param RiskTier $site_tier Site ceiling.
	 * @param bool     $expected Expected result.
	 */
	public function test_tier_intersection( RiskTier $ability_tier, RiskTier $key_tier, RiskTier $site_tier, bool $expected ): void {
		$policy  = new Policy(
			new MemorySettings(
				array(
					'enabled'      => true,
					'tier_ceiling' => $site_tier->value,
				)
			),
			static fn(): bool => true,
			static fn( Decision $decision ): Decision => $decision
		);
		$ability = new AbilityDescriptor( 'xnetvn/get-post', $ability_tier, 'content', 'edit_posts' );
		self::assertSame( $expected, $policy->evaluate( $ability, $this->context( new Scope( $key_tier, array( 'content' ) ) ), 'http' )->allowed );
	}
	/**
	 * Independent numerical truth table.
	 *
	 * @return array<array{RiskTier,RiskTier,RiskTier,bool}>
	 */
	public function tiers(): array {
		$values = array( RiskTier::Read, RiskTier::Write, RiskTier::Destructive );
		$cases  = array();
		foreach ( $values as $i => $ability ) {
			foreach ( $values as $j => $key ) {
				foreach ( $values as $k => $site ) {
					$cases[] = array( $ability, $key, $site, $i <= $j && $i <= $k );
				}
			}
		}
		return $cases;
	}
	/** Missing HTTP identity cannot be granted by a filter. */
	public function test_http_requires_context_even_if_filter_grants(): void {
		$policy  = new Policy( new MemorySettings( array( 'enabled' => true ) ), static fn(): bool => true, static fn(): Decision => Decision::permit() );
		$ability = new AbilityDescriptor( 'xnetvn/get-post', RiskTier::Read, 'content', 'read' );
		self::assertFalse( $policy->evaluate( $ability, null, 'http' )->allowed );
		self::assertTrue( $policy->evaluate( $ability, null, 'stdio' )->allowed );
		self::assertFalse( $policy->evaluate( $ability, null, 'unknown' )->allowed );
	}
	/** Capability, toolset, allowlist, denylist, site switch and admin flag are independent. */
	public function test_independent_denial_terms(): void {
		$ability  = new AbilityDescriptor( 'xnetvn/get-post', RiskTier::Read, 'content', 'read' );
		$pass     = static fn(): bool => true;
		$identity = static fn( Decision $decision ): Decision => $decision;
		$policy   = new Policy( new MemorySettings( array( 'enabled' => true ) ), $pass, $identity );
		self::assertFalse( $policy->evaluate( $ability, $this->context( new Scope( RiskTier::Read, array( 'media' ) ) ), 'http' )->allowed );
		self::assertFalse( $policy->evaluate( $ability, $this->context( new Scope( RiskTier::Read, array( 'content' ), array( 'xnetvn/get-site-info' ) ) ), 'http' )->allowed );
		self::assertFalse( $policy->evaluate( $ability, $this->context( new Scope( RiskTier::Read, array( 'content' ), array(), array( 'xnetvn/get-post' ) ) ), 'http' )->allowed );
		self::assertFalse( ( new Policy( new MemorySettings( array( 'enabled' => true ) ), static fn(): bool => false, $identity ) )->evaluate( $ability, $this->context( new Scope( RiskTier::Read, array( 'content' ) ) ), 'http' )->allowed );
		self::assertFalse( ( new Policy( new MemorySettings( array( 'enabled' => false ) ), $pass, $identity ) )->evaluate( $ability, null, 'stdio' )->allowed );
		$destructive = new AbilityDescriptor( 'xnetvn/delete-post', RiskTier::Destructive, 'content', 'delete_posts' );
		self::assertFalse(
			( new Policy(
				new MemorySettings(
					array(
						'enabled'      => true,
						'tier_ceiling' => 'write',
					)
				),
				$pass,
				$identity
			) )->evaluate(
				$destructive,
				$this->context( new Scope( RiskTier::Destructive, array( 'content' ) ) ),
				'http'
			)->allowed
		);
		$denied = new Policy( new MemorySettings( array( 'enabled' => true ) ), $pass, static fn(): Decision => Decision::deny( 'extension_denied' ) );
		self::assertSame( 'extension_denied', $denied->evaluate( $ability, $this->context( new Scope( RiskTier::Read, array( 'content' ) ) ), 'http' )->reason );
	}
	/** The static envelope admits only reviewed names. */
	public function test_safe_envelope_truth_table(): void {
		$envelope = new SafeMcpEnvelope();

		foreach ( array( 'xnetvn/get-post', 'xnetvn/discover-abilities', 'xnetvn/get-my-profile' ) as $name ) {
			self::assertTrue( $envelope->evaluate( $name )->allowed, $name );
		}

		foreach ( array( 'xnetvn/set-user-status', 'xnetvn/create-user', 'xnetvn/update-my-profile', 'xnetvn/list-users', 'xnetvn/fixture-read', 'other/get-data', 'xnetvn/list-content-authors' ) as $name ) {
			$decision = $envelope->evaluate( $name );
			self::assertFalse( $decision->allowed, $name );
			self::assertSame( 'operation_outside_safe_envelope', $decision->reason, $name );
		}
	}

	/** Envelope refusal precedes every configurable policy term. */
	public function test_safe_envelope_denies_before_policy_terms(): void {
		$policy  = new Policy(
			new MemorySettings(
				array(
					'enabled'      => true,
					'tier_ceiling' => 'destructive',
				)
			),
			static fn(): bool => true,
			static fn(): Decision => Decision::permit()
		);
		$ability = new AbilityDescriptor( 'xnetvn/create-user', RiskTier::Read, 'users', 'read' );
		$context = $this->context( new Scope( RiskTier::Read, array( 'users' ) ) );
		$denied  = $policy->evaluate( $ability, $context, 'http' );
		self::assertFalse( $denied->allowed );
		self::assertSame( 'operation_outside_safe_envelope', $denied->reason );

		$reviewed = new AbilityDescriptor( 'xnetvn/get-post', RiskTier::Read, 'content', 'read' );
		self::assertTrue( $policy->evaluate( $reviewed, $this->context( new Scope( RiskTier::Read, array( 'content' ) ) ), 'http' )->allowed );
		$profile = new AbilityDescriptor( 'xnetvn/get-my-profile', RiskTier::Read, 'users', 'read' );
		self::assertTrue( $policy->evaluate( $profile, $this->context( new Scope( RiskTier::Read, array( 'users' ) ) ), 'http' )->allowed );
	}

	/** A boolean answer of an extension can deny a permitted tool and never widens the key scope. */
	public function test_boolean_extension_only_denies(): void {
		$ability = new AbilityDescriptor( 'xnetvn/get-post', RiskTier::Read, 'content', 'read' );
		$granted = $this->context( new Scope( RiskTier::Read, array( 'content' ) ) );
		$other   = $this->context( new Scope( RiskTier::Read, array( 'media' ) ) );
		$policy  = static fn( mixed $answer ): Policy => new Policy( new MemorySettings( array( 'enabled' => true ) ), static fn(): bool => true, static fn(): mixed => $answer );
		self::assertTrue( $policy( true )->evaluate( $ability, $granted, 'http' )->allowed );
		foreach ( array( false, null, 1, 'yes' ) as $answer ) {
			self::assertSame( 'extension_denied', $policy( $answer )->evaluate( $ability, $granted, 'http' )->reason );
		}
		foreach ( array( true, Decision::permit() ) as $answer ) {
			self::assertSame( 'toolset_denied', $policy( $answer )->evaluate( $ability, $other, 'http' )->reason );
		}
	}

	/** An ability with a foreign prefix is refused by the envelope even when every other term allows it. */
	public function test_foreign_prefix_is_refused_by_the_envelope(): void {
		$ability  = new AbilityDescriptor( 'other/get-data', RiskTier::Read, 'content', 'read' );
		$context  = $this->context( new Scope( RiskTier::Read, array( 'content' ) ) );
		$policy   = new Policy( new MemorySettings( array( 'enabled' => true ) ), static fn(): bool => true, static fn( Decision $decision ): Decision => $decision->allowed ? Decision::permit() : $decision );
		$decision = $policy->evaluate( $ability, $context, 'http' );
		self::assertFalse( $decision->allowed );
		self::assertSame( 'operation_outside_safe_envelope', $decision->reason );
	}
	/**
	 * Build a safe delegated actor.
	 *
	 * @param Scope $scope Scope.
	 * @return AuthContext
	 */
	private function context( Scope $scope ): AuthContext {
		return new AuthContext( new ApiKey( 1, new KeyId( 'abcdefghijkl' ), 42, 'Policy fixture', $scope, new DateTimeImmutable( '2026-10-04T00:00:00Z' ) ), '0123456789abcdef' );
	}
}
