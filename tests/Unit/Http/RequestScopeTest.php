<?php
/**
 * Request identity state.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Http;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Auth\FailureReason;
use XNetVN\AgentHubWP\Contracts\RequestContext;
use XNetVN\AgentHubWP\Domain\ApiKey;
use XNetVN\AgentHubWP\Domain\AuthContext;
use XNetVN\AgentHubWP\Domain\KeyId;
use XNetVN\AgentHubWP\Domain\RateLimitResult;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Http\RequestScope;

/** No identity or budget of one request survives into the next one. */
final class RequestScopeTest extends TestCase {

	/** A new request has no identity. */
	public function test_new_request_has_no_identity(): void {
		$scope = new RequestScope();
		self::assertInstanceOf( RequestContext::class, $scope );
		self::assertNull( $scope->current() );
		self::assertNull( $scope->rate_budget() );
	}

	/** Reset removes the identity and every other request state. */
	public function test_reset_clears_the_identity_and_request_state(): void {
		$scope            = new RequestScope();
		$scope->attempted = true;
		$scope->has_token = true;
		$scope->context   = new AuthContext(
			new ApiKey( 1, new KeyId( 'abcdefghijkl' ), 7, 'Fixture', new Scope( RiskTier::Read ), new DateTimeImmutable( '2026-11-17T00:00:00Z' ) ),
			'0123456789abcdef'
		);
		$scope->failure   = FailureReason::Missing;
		$scope->budget    = new RateLimitResult( true, 0, 9, 1.0 );
		self::assertSame( 7, $scope->current()?->user_id );

		$scope->reset();

		self::assertFalse( $scope->attempted );
		self::assertFalse( $scope->has_token );
		self::assertNull( $scope->context );
		self::assertNull( $scope->current() );
		self::assertNull( $scope->failure );
		self::assertNull( $scope->budget );
	}
}
