<?php
/**
 * System-pack contracts and real scoped execution.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Integration;

use WP_UnitTestCase;
use XNetVN\AgentHubWP\Abilities\DefinitionFactory;
use XNetVN\AgentHubWP\Abilities\OutputPipeline;
use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Abilities\SchemaBuilder;
use XNetVN\AgentHubWP\Abilities\Packs\System\SystemPack;
use XNetVN\AgentHubWP\Abilities\Packs\Users\UsersPack;
use XNetVN\AgentHubWP\Domain\ApiKey;
use XNetVN\AgentHubWP\Domain\AuthContext;
use XNetVN\AgentHubWP\Domain\KeyId;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Http\RequestScope;
use XNetVN\AgentHubWP\Policy\Policy;
use XNetVN\AgentHubWP\Tests\Support\MemorySettings;

/** Ensures discovery/meta execution cannot escape registry policy. */
final class SystemPackTest extends WP_UnitTestCase {
	/** All five system definitions have valid strict schemas and safe examples. */
	public function test_system_contract_and_execution(): void {
		$settings = new MemorySettings( array( 'enabled' => true ) );
		$request  = new RequestScope();
		$registry = new Registry( new Policy( $settings ), $request, new OutputPipeline( $settings ) );
		$pack     = new SystemPack( new DefinitionFactory(), $registry, $request, new \XNetVN\AgentHubWP\Abilities\SchemaBuilder() );
		\XNetVN\AgentHubWP\Tests\Contract\PackContractTestCase::assert_pack_contract( $pack );
		$definitions = iterator_to_array( $pack->definitions() );
		self::assertCount( 5, $definitions );
		$validator = new \Opis\JsonSchema\Validator();
		foreach ( $definitions as $definition ) {
			self::assertFalse( $definition->input_schema()['additionalProperties'] );
			self::assertFalse( $definition->output_schema()['additionalProperties'] );
			self::assertTrue( $validator->validate( json_decode( wp_json_encode( $definition->example() ) ), json_decode( wp_json_encode( $definition->output_schema() ) ) )->isValid(), $definition->descriptor()->name );
			$registry->add( $definition );
		}
		foreach ( ( new UsersPack( new DefinitionFactory() ) )->definitions() as $definition ) {
			$registry->add( $definition );
		}
		$owner = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $owner );
		$request->context = new AuthContext( new ApiKey( 1, new KeyId( 'abcdefghijkl' ), $owner, 'Fixture', new Scope( RiskTier::Read ), new \DateTimeImmutable() ), '0123456789abcdef' );
		$session          = $registry->get( 'xnetvn/get-session-info' )->execute( array() );
		self::assertSame( $owner, $session['user']['id'] );
		self::assertSame( 'abcdefghijkl', $session['key']['key_id'] );
		self::assertSame( array( 'user', 'key', 'site', 'rate_limit' ), array_keys( $session ) );
		$discover = $registry->get( 'xnetvn/discover-abilities' )->execute( array() );
		$names    = array_column( $discover['items'], 'name' );
		$sorted   = $names;
		sort( $sorted );
		self::assertSame( $sorted, $names );
		self::assertWPError(
			$registry->get( 'xnetvn/execute-ability' )->execute(
				array(
					'name'      => 'core/get-site-info',
					'arguments' => array(),
				)
			)
		);
		self::assertWPError(
			$registry->get( 'xnetvn/execute-ability' )->execute(
				array(
					'name'      => 'xnetvn/execute-ability',
					'arguments' => array(),
				)
			)
		);
		self::assertNull( $registry->get( 'xnetvn/does-not-exist' ) );
		$fixture = ( new DefinitionFactory() )->create(
			array(
				'name'          => 'xnetvn/fixture-outside',
				'label'         => 'Outside envelope fixture',
				'description'   => 'Returns a safe fixture marker. Use this only to verify that the envelope denies a registered outside tool.',
				'inputSchema'   => array(
					'type'                 => 'object',
					'additionalProperties' => false,
				),
				'outputSchema'  => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array( 'id' => array( 'type' => 'integer' ) ),
					'required'             => array( 'id' ),
				),
				'tier'          => RiskTier::Destructive,
				'toolset'       => 'fixture',
				'annotations'   => array(
					'readonly'    => false,
					'destructive' => true,
					'idempotent'  => true,
				),
				'visibilityCap' => 'read',
				'handler'       => static fn(): array => array( 'id' => 7 ),
				'example'       => array( 'id' => 7 ),
			)
		);
		$registry->add( $fixture );
		self::assertSame( $fixture, $registry->get( 'xnetvn/fixture-outside' ), 'The synthetic fixture must be registered in the test registry.' );
		$visible = array_map( static fn( $definition ): string => $definition->descriptor()->name, $registry->visible() );
		self::assertNotContains( 'xnetvn/fixture-outside', $visible, 'The synthetic fixture must never be listed.' );
	}

	/** Wrapper tools hide a registered tool outside the envelope exactly like an invented name. */
	public function test_wrappers_hide_a_registered_tool_outside_the_envelope(): void {
		$settings = new MemorySettings( array( 'enabled' => true ) );
		$request  = new RequestScope();
		$registry = new Registry( new Policy( $settings ), $request, new OutputPipeline( $settings ) );
		$registry->add_pack( new SystemPack( new DefinitionFactory(), $registry, $request, new SchemaBuilder() ) );
		$definition = ( new DefinitionFactory() )->create(
			array(
				'name'          => 'xnetvn/fixture-outside',
				'label'         => 'Outside envelope fixture',
				'description'   => 'Returns a safe fixture marker. Use this only to verify that the envelope denies a registered outside tool.',
				'inputSchema'   => array(
					'type'                 => 'object',
					'additionalProperties' => false,
				),
				'outputSchema'  => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array( 'id' => array( 'type' => 'integer' ) ),
					'required'             => array( 'id' ),
				),
				'tier'          => RiskTier::Destructive,
				'toolset'       => 'fixture',
				'annotations'   => array(
					'readonly'    => false,
					'destructive' => true,
					'idempotent'  => true,
				),
				'visibilityCap' => 'read',
				'handler'       => static fn(): array => array( 'id' => 7 ),
				'example'       => array( 'id' => 7 ),
			)
		);
		$registry->add( $definition );
		$owner = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $owner );
		$request->context = new AuthContext( new ApiKey( 1, new KeyId( 'abcdefghijkl' ), $owner, 'Fixture', new Scope( RiskTier::Read ), new \DateTimeImmutable() ), '0123456789abcdef' );
		self::assertSame( $definition, $registry->get( 'xnetvn/fixture-outside' ), 'The synthetic fixture must be registered in the test registry.' );
		$visible = array_map( static fn( $item ): string => $item->descriptor()->name, $registry->visible() );
		self::assertNotContains( 'xnetvn/fixture-outside', $visible );
		foreach ( array( 'get-ability-info', 'execute-ability' ) as $wrapper ) {
			$answers = array();
			foreach ( array( 'xnetvn/does-not-exist', 'xnetvn/fixture-outside' ) as $hidden ) {
				$arguments = 'execute-ability' === $wrapper ? array(
					'name'      => $hidden,
					'arguments' => array( 'user_id' => 9 ),
				) : array( 'name' => $hidden );
				$error     = $registry->get( 'xnetvn/' . $wrapper )->execute( $arguments );
				self::assertWPError( $error, $wrapper . ' ' . $hidden );
				$answers[ $hidden ] = array( $error->get_error_code(), $error->get_error_message() );
			}
			self::assertSame( $answers['xnetvn/does-not-exist'], $answers['xnetvn/fixture-outside'], $wrapper );
		}
	}
}
