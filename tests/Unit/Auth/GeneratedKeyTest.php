<?php
/**
 * Prevent accidental duplication or persistence of one-time credentials.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Auth\IssuedKey;
use XNetVN\AgentHubWP\Auth\KeyGenerator;
use XNetVN\AgentHubWP\Domain\ApiKey;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;

/** Checks credential lifetime boundaries. */
final class GeneratedKeyTest extends TestCase {

	/** Cloning cannot create a second disclosure budget. */
	public function test_generated_key_cannot_be_cloned(): void {
		$key = ( new KeyGenerator() )->generate();
		$this->expectException( \Error::class );
		clone $key;
	}

	/** Serializing a generated credential is forbidden. */
	public function test_generated_key_cannot_be_serialized(): void {
		$key = ( new KeyGenerator() )->generate();
		$this->expectException( \LogicException::class );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Verify that credential serialization is explicitly blocked.
		serialize( $key );
	}

	/** Debug and JSON output never contains the actual secret, also after the disclosure. */
	public function test_actual_secret_is_not_exposed(): void {
		$generated = ( new KeyGenerator() )->generate();
		$issued    = new IssuedKey( new ApiKey( 1, $generated->id, 7, 'Fixture', new Scope( RiskTier::Read ), new \DateTimeImmutable( '@1791072000' ) ), $generated );
		$surfaces  = static fn( object $value ): array => array( print_r( $value, true ), var_export( $value, true ), (string) json_encode( $value ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r, WordPress.PHP.DevelopmentFunctions.error_log_var_export, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Inspect the real PHP output surfaces.
		$outputs   = array_merge( $surfaces( $generated ), $surfaces( $issued ) );
		$secret    = substr( $issued->reveal(), -43 );
		foreach ( array_merge( $outputs, $surfaces( $generated ), $surfaces( $issued ) ) as $output ) {
			for ( $offset = 0; $offset + 8 <= 43; ++$offset ) {
				self::assertStringNotContainsString( substr( $secret, $offset, 8 ), $output );
			}
		}
	}
}
