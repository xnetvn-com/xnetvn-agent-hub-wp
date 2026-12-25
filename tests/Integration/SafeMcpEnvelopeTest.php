<?php
/**
 * Whole-catalog SafeMcpEnvelope matrix and every refusal path it protects.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Integration;

use DateTimeImmutable;
use WP_UnitTestCase;
use XNetVN\AgentHubWP\Abilities\DefinitionFactory;
use XNetVN\AgentHubWP\Abilities\OutputPipeline;
use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Contracts\RequestContext;
use XNetVN\AgentHubWP\Domain\AbilityDescriptor;
use XNetVN\AgentHubWP\Domain\ApiKey;
use XNetVN\AgentHubWP\Domain\AuthContext;
use XNetVN\AgentHubWP\Domain\Decision;
use XNetVN\AgentHubWP\Domain\KeyId;
use XNetVN\AgentHubWP\Domain\RateLimitResult;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Http\RequestScope;
use XNetVN\AgentHubWP\Mcp\ServerGateway;
use XNetVN\AgentHubWP\Policy\Policy;
use XNetVN\AgentHubWP\Policy\SafeMcpEnvelope;
use XNetVN\AgentHubWP\Tests\Support\MemorySettings;

/** The literal oracle below is independent of the static envelope it verifies. */
final class SafeMcpEnvelopeTest extends WP_UnitTestCase {

	/** Reviewed editorial and system operations. */
	private const REVIEWED_EDITORIAL_SYSTEM = array(
		'xnetvn/assign-post-terms',
		'xnetvn/bulk-assign-post-terms',
		'xnetvn/bulk-create-terms',
		'xnetvn/bulk-moderate-comments',
		'xnetvn/bulk-update-posts',
		'xnetvn/create-comment',
		'xnetvn/create-post',
		'xnetvn/create-term',
		'xnetvn/delete-comment',
		'xnetvn/delete-media',
		'xnetvn/delete-post',
		'xnetvn/delete-term',
		'xnetvn/discover-abilities',
		'xnetvn/duplicate-post',
		'xnetvn/execute-ability',
		'xnetvn/get-ability-info',
		'xnetvn/get-comment',
		'xnetvn/get-comment-counts',
		'xnetvn/get-media',
		'xnetvn/get-media-upload-limits',
		'xnetvn/get-post',
		'xnetvn/get-post-meta',
		'xnetvn/get-revision',
		'xnetvn/get-session-info',
		'xnetvn/get-site-info',
		'xnetvn/get-term',
		'xnetvn/list-comments',
		'xnetvn/list-media',
		'xnetvn/list-posts',
		'xnetvn/list-post-statuses',
		'xnetvn/list-post-types',
		'xnetvn/list-revisions',
		'xnetvn/list-taxonomies',
		'xnetvn/list-terms',
		'xnetvn/moderate-comment',
		'xnetvn/purge-comments',
		'xnetvn/reply-comment',
		'xnetvn/restore-post',
		'xnetvn/restore-revision',
		'xnetvn/search-content',
		'xnetvn/set-featured-media',
		'xnetvn/stick-post',
		'xnetvn/trash-post',
		'xnetvn/update-comment',
		'xnetvn/update-media',
		'xnetvn/update-post',
		'xnetvn/update-post-meta',
		'xnetvn/update-term',
		'xnetvn/upload-media-from-data',
		'xnetvn/upload-media-from-url',
	);

	/** Operations on the profile of the key owner. */
	private const OWN_PROFILE = array(
		'xnetvn/get-my-profile',
	);

	/** Removed user administration names that must never be registered. */
	private const REMOVED_NAMES = array(
		'xnetvn/create-user',
		'xnetvn/get-user',
		'xnetvn/get-user-capabilities',
		'xnetvn/list-roles',
		'xnetvn/list-users',
		'xnetvn/send-password-reset',
		'xnetvn/set-user-role',
		'xnetvn/set-user-status',
		'xnetvn/terminate-user-sessions',
		'xnetvn/update-my-profile',
		'xnetvn/update-user',
	);

	/** A canonical name that no pack registers. */
	private const UNKNOWN_OPERATION = 'xnetvn/unknown-operation';

	/** Restore the anonymous request identity after an assertion fails mid-test. */
	public function tear_down(): void {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** Every registered catalog name is classified and decided. */
	public function test_every_catalog_ability_is_classified_and_decided(): void {
		$catalog  = $this->catalog_names();
		$reviewed = self::sorted( self::REVIEWED_EDITORIAL_SYSTEM );
		$profile  = self::sorted( self::OWN_PROFILE );

		self::assertSame( self::sorted( SafeMcpEnvelope::REVIEWED_EDITORIAL_SYSTEM_OPERATIONS ), $reviewed, 'The reviewed literal set must equal the static envelope reviewed operations.' );
		self::assertSame( self::sorted( SafeMcpEnvelope::OWN_PROFILE_OPERATIONS ), $profile, 'The own-profile literal set must equal the static envelope own-profile operations.' );

		self::assertCount( 51, $catalog, 'The plugin must register exactly 51 private catalog abilities.' );
		self::assertCount( 50, $reviewed, 'The reviewed literal set must keep its measured size.' );
		self::assertCount( 1, $profile, 'The own-profile literal set must keep its measured size.' );

		self::assertSame( array(), array_values( array_intersect( $reviewed, $profile ) ), 'The two literal sets must be disjoint.' );
		self::assertSame( $catalog, self::sorted( array_merge( $reviewed, $profile ) ), 'The literal union must equal the runtime catalog.' );

		$envelope = new SafeMcpEnvelope();
		$allowed  = 0;
		foreach ( $catalog as $name ) {
			$expected = in_array( $name, $reviewed, true ) || in_array( $name, $profile, true );
			$decision = $envelope->evaluate( $name );
			self::assertSame( $expected, $decision->allowed, 'The decision must follow the literal oracle for ' . $name . '.' );
			if ( $expected ) {
				++$allowed;
			} else {
				self::assertSame( 'operation_outside_safe_envelope', $decision->reason, 'A denied name must carry the envelope reason for ' . $name . '.' );
			}
		}
		self::assertSame( 51, $allowed, 'The envelope must permit exactly 51 of the 51 catalog names.' );

		$unknown = $envelope->evaluate( self::UNKNOWN_OPERATION );
		self::assertFalse( $unknown->allowed, 'An unregistered canonical name must be denied.' );
		self::assertSame( 'operation_outside_safe_envelope', $unknown->reason, 'An unregistered name must be denied by the envelope.' );
	}

	/** Registered tools equal the allowlist and removed tools are absent. */
	public function test_registered_tools_equal_allowlist(): void {
		$catalog   = $this->catalog_names();
		$allowlist = self::sorted( array_merge( SafeMcpEnvelope::REVIEWED_EDITORIAL_SYSTEM_OPERATIONS, SafeMcpEnvelope::OWN_PROFILE_OPERATIONS ) );
		self::assertCount( 50, SafeMcpEnvelope::REVIEWED_EDITORIAL_SYSTEM_OPERATIONS );
		self::assertCount( 1, SafeMcpEnvelope::OWN_PROFILE_OPERATIONS );
		self::assertCount( 51, $catalog );
		self::assertSame( $allowlist, $catalog );
		foreach ( self::REMOVED_NAMES as $removed ) {
			self::assertFalse( wp_has_ability( $removed ), $removed . ' must be absent from the WordPress ability registry.' );
			self::assertContains( $removed, $this->removed_local_names(), $removed );
		}
	}

	/**
	 * The eleven removed local names.
	 *
	 * @return array<string>
	 */
	private function removed_local_names(): array {
		$names = array();
		foreach ( self::REMOVED_NAMES as $name ) {
			$names[] = substr( $name, strlen( 'xnetvn/' ) );
		}
		return $names;
	}

	/** The envelope is deny-only: no seam widens it and no extension hook can grant access. */
	public function test_envelope_is_deny_only_and_cannot_be_widened(): void {
		$reflection = new \ReflectionClass( SafeMcpEnvelope::class );
		self::assertTrue( $reflection->isFinal(), 'The static envelope must stay final so it cannot be subclassed.' );
		self::assertNull( $reflection->getConstructor(), 'The static envelope must not accept injected state.' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local envelope source for the static seam scan.
		$source = file_get_contents( (string) $reflection->getFileName() );
		self::assertIsString( $source, 'The envelope source must be readable for the static seam scan.' );
		$seams = array( 'apply_filters', 'do_action', '$GLOBALS', 'get_option', 'getenv', '$_GET', '$_POST', '$_REQUEST', '$_SERVER' );
		foreach ( $seams as $seam ) {
			self::assertStringNotContainsString( $seam, $source, 'The static envelope must not contain ' . $seam . '.' );
		}

		$settings = new MemorySettings();
		$policy   = new Policy( $settings );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$permit_policy = static fn(): mixed => Decision::permit();
		add_filter( 'xnetvn_agent_hub_wp_policy_decision', $permit_policy, 10, 4 );
		try {
			foreach ( array( 'xnetvn/fixture-outside', 'xnetvn/create-user', 'other/get-data' ) as $name ) {
				$descriptor = new AbilityDescriptor( $name, RiskTier::Destructive, 'fixture', 'read' );
				$decision   = $policy->evaluate( $descriptor, null, 'stdio' );
				self::assertFalse( $decision->allowed, 'An outside name must stay denied while a permit extension is attached for ' . $name . '.' );
				self::assertSame( 'operation_outside_safe_envelope', $decision->reason, 'The denial must be the envelope reason for ' . $name . '.' );
			}
		} finally {
			remove_filter( 'xnetvn_agent_hub_wp_policy_decision', $permit_policy, 10 );
		}

		$reviewed = $this->descriptor( 'xnetvn/get-site-info' );
		self::assertTrue( $policy->evaluate( $reviewed, null, 'stdio' )->allowed, 'The base policy must permit the reviewed control before any deny hook.' );
		$deny_policy = static fn(): mixed => Decision::deny( 'extension_denied' );
		add_filter( 'xnetvn_agent_hub_wp_policy_decision', $deny_policy, 10, 4 );
		try {
			$denied = $policy->evaluate( $reviewed, null, 'stdio' );
			self::assertFalse( $denied->allowed, 'A deny hook must be able to refuse a reviewed name.' );
			self::assertSame( 'extension_denied', $denied->reason, 'The denial must be attributable to the extension hook.' );
		} finally {
			remove_filter( 'xnetvn_agent_hub_wp_policy_decision', $deny_policy, 10 );
		}
	}

	/** Gateway advertisement and the direct call filter refuse every name outside the envelope. */
	public function test_every_ability_outside_the_envelope_is_refused_at_the_mcp_gateway(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$settings    = new MemorySettings();
		$request     = $this->spy_request();
		$registry    = new Registry( new Policy( $settings ), $request, new OutputPipeline( $settings ) );
		$definitions = array();
		foreach ( $this->catalog_metadata() as $name => $meta ) {
			$definition           = ( new DefinitionFactory() )->create( $this->fixture_data( $name, $meta ) );
			$definitions[ $name ] = $definition;
			$registry->add( $definition );
		}

		$tools = array();
		foreach ( array_keys( $definitions ) as $name ) {
			$tools[] = $this->tool( str_replace( '/', '-', $name ) );
		}
		$gateway = new ServerGateway( $registry, $request, $settings, static fn(): ?string => '0.7.0' );
		$server  = $this->server();
		$listed  = $gateway->tools_list( $tools, $server, new \stdClass() );
		$wire    = array();
		foreach ( $listed as $tool ) {
			$wire[] = $tool->getName();
		}

		$expected = array();
		foreach ( $this->catalog_names() as $name ) {
			if ( in_array( $name, self::REVIEWED_EDITORIAL_SYSTEM, true ) || in_array( $name, self::OWN_PROFILE, true ) ) {
				$expected[] = str_replace( '/', '-', $name );
			}
		}
		self::assertCount( 51, $wire, 'The gateway must advertise exactly the 51 envelope names for an administrator.' );
		self::assertSame( self::sorted( $expected ), $wire, 'The advertised list must be exactly the sorted envelope wire names.' );

		$unknown = $this->tool( 'xnetvn-unknown' );
		$error   = $gateway->pre_call( array(), 'xnetvn-unknown', $unknown, $server );
		self::assertWPError( $error, 'An unknown wire name must be refused before the call.' );
		self::assertSame( 'xnetvn_agent_hub_wp_tool_unavailable', $error->get_error_code(), 'The unknown refusal code must match the gateway contract.' );
		self::assertSame( 'The tool is unavailable.', $error->get_error_message(), 'The unknown refusal message must stay uniform with the outside refusals.' );

		$arguments = array( 'id' => 7 );
		self::assertSame( $arguments, $gateway->pre_call( $arguments, 'xnetvn-get-post', $this->tool( 'xnetvn-get-post' ), $server ), 'An in-envelope representative must keep its arguments unchanged.' );

		$request->reset_counters();
		self::assertTrue( $registry->allowed( $definitions['xnetvn/get-site-info'] ), 'The reviewed control must be allowed.' );
		self::assertGreaterThanOrEqual( 1, $request->current_reads, 'The reviewed control must read the request identity.' );
		self::assertGreaterThanOrEqual( 1, $request->transport_reads, 'The reviewed control must read the transport.' );

		$fixture = ( new DefinitionFactory() )->create( $this->synthetic_outside_data() );
		$registry->add( $fixture );
		$request->reset_counters();
		self::assertFalse( $registry->allowed( $fixture ), 'A registered outside fixture must be denied.' );
		self::assertSame( 0, $request->current_reads, 'The envelope must reject an outside name before the identity term.' );
		self::assertSame( 0, $request->transport_reads, 'The envelope must reject an outside name before the transport term.' );
	}

	/** A registered tool outside the envelope stays registered, hidden and refused like an invented name. */
	public function test_registered_tool_outside_the_envelope_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$settings = new MemorySettings();
		$request  = $this->spy_request();
		$registry = new Registry( new Policy( $settings ), $request, new OutputPipeline( $settings ) );
		$fixture  = ( new DefinitionFactory() )->create( $this->synthetic_outside_data() );
		$registry->add( $fixture );
		$invented = 'xnetvn/invented-outside-operation';
		self::assertSame( $fixture, $registry->get( 'xnetvn/fixture-outside' ) );
		self::assertNull( $registry->get( $invented ) );
		$visible = array_map( static fn( $definition ): string => $definition->descriptor()->name, $registry->visible() );
		self::assertNotContains( 'xnetvn/fixture-outside', $visible );

		$policy = new Policy( $settings );
		$permit = static fn(): mixed => Decision::permit();
		add_filter( 'xnetvn_agent_hub_wp_policy_decision', $permit, 10, 4 );
		try {
			$denied  = $policy->evaluate( $fixture->descriptor(), null, 'stdio' );
			$unknown = $policy->evaluate( new AbilityDescriptor( $invented, RiskTier::Destructive, 'fixture', 'read' ), null, 'stdio' );
			self::assertFalse( $denied->allowed );
			self::assertFalse( $unknown->allowed );
			self::assertSame( $denied->reason, $unknown->reason );
			self::assertSame( 'operation_outside_safe_envelope', $denied->reason );
		} finally {
			remove_filter( 'xnetvn_agent_hub_wp_policy_decision', $permit, 10 );
		}

		$gateway   = new ServerGateway( $registry, $request, $settings, static fn(): ?string => '0.7.0' );
		$server    = $this->server();
		$fixture_t = $gateway->pre_call( array(), 'xnetvn-fixture-outside', $this->tool( 'xnetvn-fixture-outside' ), $server );
		$unknown_t = $gateway->pre_call( array(), 'xnetvn-invented-outside-operation', $this->tool( 'xnetvn-invented-outside-operation' ), $server );
		self::assertWPError( $fixture_t );
		self::assertWPError( $unknown_t );
		self::assertSame( $unknown_t->get_error_code(), $fixture_t->get_error_code() );
		self::assertSame( $unknown_t->get_error_message(), $fixture_t->get_error_message() );
		$listed = $gateway->tools_list(
			array( $this->tool( 'xnetvn-fixture-outside' ), $this->tool( 'xnetvn-get-post' ) ),
			$server,
			new \stdClass()
		);
		$names  = array();
		foreach ( $listed as $tool ) {
			$names[] = $tool->getName();
		}
		self::assertNotContains( 'xnetvn-fixture-outside', $names );
	}

	/**
	 * Synthetic definition data registered only by the test.
	 *
	 * @return array<string,mixed>
	 */
	private function synthetic_outside_data(): array {
		return array(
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
		);
	}

	/** A registered but unreviewed callback is refused by core before its handler runs. */
	public function test_registered_but_unreviewed_ability_is_denied_at_the_core_callback(): void {
		$settings     = new MemorySettings();
		$request      = new RequestScope();
		$local        = new Registry( new Policy( $settings ), $request, new OutputPipeline( $settings ) );
		$marker       = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array( 'marker' => array( 'type' => 'string' ) ),
			'required'             => array( 'marker' ),
		);
		$reviewed_ran = false;
		$outside_ran  = false;
		$local->add(
			( new DefinitionFactory() )->create(
				array(
					'name'          => 'xnetvn/get-site-info',
					'label'         => 'Reviewed core fixture',
					'description'   => 'Returns a safe reviewed marker. Use this only to verify the reviewed core execution path.',
					'inputSchema'   => array(
						'type'                 => 'object',
						'additionalProperties' => false,
					),
					'outputSchema'  => $marker,
					'tier'          => RiskTier::Read,
					'toolset'       => 'system',
					'annotations'   => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'visibilityCap' => 'read',
					'handler'       => static function () use ( &$reviewed_ran ): array {
						$reviewed_ran = true;
						return array( 'marker' => 'reviewed' );
					},
					'example'       => array( 'marker' => 'reviewed' ),
				)
			)
		);
		$local->add(
			( new DefinitionFactory() )->create(
				array(
					'name'          => 'xnetvn/test-outside-envelope',
					'label'         => 'Unreviewed core fixture',
					'description'   => 'Returns a safe outside marker. Use this only to verify that the envelope denies the callback.',
					'inputSchema'   => array(
						'type'                 => 'object',
						'additionalProperties' => false,
					),
					'outputSchema'  => $marker,
					'tier'          => RiskTier::Read,
					'toolset'       => 'system',
					'annotations'   => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'visibilityCap' => 'read',
					'handler'       => static function () use ( &$outside_ran ): array {
						$outside_ran = true;
						return array( 'marker' => 'outside' );
					},
					'example'       => array( 'marker' => 'outside' ),
				)
			)
		);

		wp_get_ability_categories();
		wp_get_abilities();
		$saved_categories = $GLOBALS['wp_filter']['wp_abilities_api_categories_init'] ?? null;
		$saved_abilities  = $GLOBALS['wp_filter']['wp_abilities_api_init'] ?? null;
		$plugin_callbacks = array();
		if ( $saved_abilities instanceof \WP_Hook ) {
			foreach ( $saved_abilities->callbacks as $callbacks ) {
				foreach ( $callbacks as $entry ) {
					$callback = $entry['function'] ?? null;
					if ( is_array( $callback ) && $callback[0] instanceof Registry && 'register_abilities' === $callback[1] ) {
						$plugin_callbacks[] = $callback;
					}
				}
			}
		}
		self::assertCount( 1, $plugin_callbacks, 'Exactly one plugin registry registration callback must be present.' );
		$plugin_callback = $plugin_callbacks[0];
		$plugin_registry = $plugin_callback[0];
		$original        = wp_get_ability( 'xnetvn/get-site-info' );
		self::assertInstanceOf( \WP_Ability::class, $original, 'The plugin must register the reviewed ability before this test.' );
		$original_label = $original->get_label();
		self::assertFalse( wp_has_ability( 'xnetvn/test-outside-envelope' ), 'The outside fixture name must be free before the isolated registration.' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		try {
			self::assertInstanceOf( \WP_Ability::class, wp_unregister_ability( 'xnetvn/get-site-info' ) );
			self::assertFalse( wp_has_ability( 'xnetvn/get-site-info' ), 'The reviewed name must be free before the fixture registers.' );
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate and restore core registration hooks in this test.
			$GLOBALS['wp_filter']['wp_abilities_api_categories_init'] = new \WP_Hook();
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate and restore core registration hooks in this test.
			$GLOBALS['wp_filter']['wp_abilities_api_init'] = new \WP_Hook();
			$local->register();
			do_action( 'wp_abilities_api_categories_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise core's registration lifecycle.
			do_action( 'wp_abilities_api_init', \WP_Abilities_Registry::get_instance() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise core's registration lifecycle.
			$reviewed_ability = wp_get_ability( 'xnetvn/get-site-info' );
			$outside_ability  = wp_get_ability( 'xnetvn/test-outside-envelope' );
			self::assertInstanceOf( \WP_Ability::class, $reviewed_ability, 'The isolated reviewed fixture must register.' );
			self::assertInstanceOf( \WP_Ability::class, $outside_ability, 'The isolated outside fixture must register.' );
			// The request scope reports HTTP under PHPUnit; bind the same actor shape RegistryTest uses.
			$request->context = $this->auth_context( get_current_user_id() );
			self::assertSame( array( 'marker' => 'reviewed' ), $reviewed_ability->execute( array() ), 'The reviewed callback must run and keep its schema-valid marker.' );
			self::assertTrue( $reviewed_ran, 'The reviewed handler must have run.' );
			$denied = $outside_ability->execute( array() );
			self::assertWPError( $denied, 'The unreviewed callback must be denied by core.' );
			self::assertSame( 'ability_invalid_permissions', $denied->get_error_code(), 'Core must deny the unreviewed callback on its permission check.' );
			self::assertFalse( $outside_ran, 'The unreviewed handler must never run.' );
		} finally {
			if ( wp_has_ability( 'xnetvn/test-outside-envelope' ) ) {
				wp_unregister_ability( 'xnetvn/test-outside-envelope' );
			}
			if ( wp_has_ability( 'xnetvn/get-site-info' ) ) {
				wp_unregister_ability( 'xnetvn/get-site-info' );
			}
			$local->unregister_hooks();
			try {
				$restore_hook = new \WP_Hook();
				$restore_hook->add_filter( 'wp_abilities_api_init', $plugin_callback, 10, 1 );
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate the plugin registration callback for the restore action.
				$GLOBALS['wp_filter']['wp_abilities_api_init'] = $restore_hook;
				do_action( 'wp_abilities_api_init', \WP_Abilities_Registry::get_instance() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise core's registration lifecycle.
			} finally {
				if ( null !== $saved_categories ) {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the exact saved hook object.
					$GLOBALS['wp_filter']['wp_abilities_api_categories_init'] = $saved_categories; }
				if ( null !== $saved_abilities ) {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the exact saved hook object.
					$GLOBALS['wp_filter']['wp_abilities_api_init'] = $saved_abilities; }
			}
		}
		$restored = wp_get_ability( 'xnetvn/get-site-info' );
		self::assertInstanceOf( \WP_Ability::class, $restored, 'The plugin ability must be restored after the test.' );
		self::assertSame( $original_label, $restored->get_label(), 'The restored ability must keep its reviewed label.' );
		self::assertFalse( $restored->get_meta()['show_in_rest'] ?? false, 'The restored ability must stay private.' );
		self::assertFalse( $restored->get_meta()['public'] ?? false, 'The restored ability must never be public.' );
		self::assertContains( 'xnetvn/get-site-info', $plugin_registry->names(), 'The restored ability must stay in the reviewed catalog.' );
		self::assertFalse( wp_has_ability( 'xnetvn/test-outside-envelope' ), 'The outside fixture must not survive the test.' );
	}

	/**
	 * Registered catalog names, sorted.
	 *
	 * @return array<string>
	 */
	private function catalog_names(): array {
		$names = array();
		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			if ( str_starts_with( $name, 'xnetvn/' ) ) {
				$names[] = $name;
			}
		}
		return self::sorted( $names );
	}

	/**
	 * Registered authorization metadata of the catalog, sorted by name.
	 *
	 * @return array<string,array{tier:RiskTier,toolset:string,visibility_cap:string,annotations:array<string,mixed>}>
	 */
	private function catalog_metadata(): array {
		$metadata = array();
		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			if ( ! str_starts_with( $name, 'xnetvn/' ) ) {
				continue;
			}
			$meta = $ability->get_meta();
			$data = isset( $meta['xnetvn'] ) && is_array( $meta['xnetvn'] ) ? $meta['xnetvn'] : array();
			$tier = isset( $data['tier'] ) && is_string( $data['tier'] ) ? RiskTier::tryFrom( $data['tier'] ) : null;
			if ( null === $tier || ! isset( $data['toolset'], $data['visibility_cap'] ) || ! is_string( $data['toolset'] ) || ! is_string( $data['visibility_cap'] ) ) {
				self::fail( 'The registered metadata of ' . $name . ' must carry a tier, toolset and visibility capability.' );
			}
			$metadata[ $name ] = array(
				'tier'           => $tier,
				'toolset'        => $data['toolset'],
				'visibility_cap' => $data['visibility_cap'],
				'annotations'    => isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : array(),
			);
		}
		ksort( $metadata, SORT_STRING );
		return $metadata;
	}

	/**
	 * Build one strict private fixture from registered metadata.
	 *
	 * @param string              $name Catalog name.
	 * @param array<string,mixed> $meta Registered metadata.
	 * @return array<string,mixed>
	 */
	private function fixture_data( string $name, array $meta ): array {
		$annotations = isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : array();
		return array(
			'name'          => $name,
			'label'         => 'Envelope fixture',
			'description'   => 'Returns a safe private fixture. Use this only to verify the reviewed envelope matrix.',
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
			'tier'          => $meta['tier'],
			'toolset'       => $meta['toolset'],
			'annotations'   => array(
				'readonly'    => (bool) ( $annotations['readonly'] ?? false ),
				'destructive' => (bool) ( $annotations['destructive'] ?? false ),
				'idempotent'  => (bool) ( $annotations['idempotent'] ?? false ),
			),
			'visibilityCap' => $meta['visibility_cap'],
			'handler'       => static fn(): array => array( 'id' => 7 ),
			'example'       => array( 'id' => 7 ),
		);
	}

	/**
	 * Descriptor of one registered catalog name.
	 *
	 * @param string $name Canonical name.
	 * @return AbilityDescriptor
	 */
	private function descriptor( string $name ): AbilityDescriptor {
		$metadata = $this->catalog_metadata();
		self::assertArrayHasKey( $name, $metadata, 'The catalog must register ' . $name . '.' );
		$meta = $metadata[ $name ];
		return new AbilityDescriptor( $name, $meta['tier'], $meta['toolset'], $meta['visibility_cap'] );
	}

	/**
	 * Build a delegated read identity for one actor.
	 *
	 * @param int $actor Actor identity.
	 * @return AuthContext
	 */
	private function auth_context( int $actor ): AuthContext {
		return new AuthContext(
			new ApiKey( 1, new KeyId( 'abcdefghijkl' ), $actor, 'Envelope fixture', new Scope( RiskTier::Read, array( 'system' ) ), new DateTimeImmutable( '@1791072000' ) ),
			str_repeat( 'a', 16 )
		);
	}

	/**
	 * A STDIO request fixture that counts identity and transport reads.
	 *
	 * @return object
	 */
	private function spy_request(): object {
		return new class() implements RequestContext {
			/** Counted current() reads.
			 *
			 * @var int
			 */
			public int $current_reads = 0;
			/** Counted transport() reads.
			 *
			 * @var int
			 */
			public int $transport_reads = 0;
			/** Reset both counters before one measured decision. */
			public function reset_counters(): void {
				$this->current_reads   = 0;
				$this->transport_reads = 0;
			}
			/**
			 * Count one identity read and stay anonymous.
			 *
			 * @return AuthContext|null
			 */
			public function current(): ?AuthContext {
				++$this->current_reads;
				return null;
			}
			/**
			 * Count one transport read and report STDIO.
			 *
			 * @return string
			 */
			public function transport(): string {
				++$this->transport_reads;
				return 'stdio';
			}
			/**
			 * No measured budget in this fixture.
			 *
			 * @return RateLimitResult|null
			 */
			public function rate_budget(): ?RateLimitResult {
				return null;
			}
		};
	}

	/**
	 * The facade server identity the gateway owns.
	 *
	 * @return object
	 */
	private function server(): object {
		return new class() {
			/**
			 * The reviewed server identity.
			 *
			 * @return string
			 */
			public function get_server_id(): string {
				return ServerGateway::SERVER_ID;
			}
		};
	}

	/**
	 * One advertised tool record of the adapter schema.
	 *
	 * @param string $name Wire name.
	 * @return object
	 */
	private function tool( string $name ): object {
		return new class( $name ) {
			/** Wire name.
			 *
			 * @var string
			 */
			private string $name;
			/**
			 * Bind the wire name.
			 *
			 * @param string $name Wire name.
			 */
			public function __construct( string $name ) {
				$this->name = $name;
			}
			/**
			 * The exact wire name.
			 *
			 * @return string
			 */
			public function getName(): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- The adapter tool record exposes this exact method name.
				return $this->name;
			}
		};
	}

	/**
	 * Return unique names in byte order.
	 *
	 * @param array<string> $names Names.
	 * @return array<string>
	 */
	private static function sorted( array $names ): array {
		$names = array_values( array_unique( $names ) );
		sort( $names, SORT_STRING );
		return $names;
	}
}
