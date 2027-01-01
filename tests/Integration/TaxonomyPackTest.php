<?php
/**
 * Taxonomy pack permissions, hierarchy and safe projections.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);
namespace XNetVN\AgentHubWP\Tests\Integration;

use WP_UnitTestCase;
use XNetVN\AgentHubWP\Abilities\DefinitionFactory;
use XNetVN\AgentHubWP\Abilities\OutputPipeline;
use XNetVN\AgentHubWP\Abilities\Packs\Taxonomy\TaxonomyPack;
use XNetVN\AgentHubWP\Abilities\ReasonMapper;
use XNetVN\AgentHubWP\Persistence\WpSiteSettings;

/** Uses real core taxonomies, term functions and the terms controller. */
final class TaxonomyPackTest extends WP_UnitTestCase {
	/** Tools.
	 *
	 * @var array<string,\XNetVN\AgentHubWP\Contracts\AbilitySpec>
	 */
	private array $tools = array();
	/** Settings.
	 *
	 * @var WpSiteSettings
	 */
	private WpSiteSettings $settings;
	/** Real core server and an editor actor. */
	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Reset the core REST fixture.
		$wp_rest_server = new \WP_REST_Server();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Register real core controller fixtures.
		do_action( 'rest_api_init', $wp_rest_server );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->settings = new WpSiteSettings();
		foreach ( ( new TaxonomyPack( new DefinitionFactory() ) )->definitions() as $tool ) {
			$this->tools[ $tool->descriptor()->name ] = $tool; }
	}
	/**
	 * Execute a schema-valid request through final output checks.
	 *
	 * @param string              $name Tool.
	 * @param array<string,mixed> $args Arguments.
	 * @return mixed
	 */
	private function call( string $name, array $args = array() ): mixed {
		$tool = $this->tools[ 'xnetvn/' . $name ];
		if ( true !== rest_validate_value_from_schema( $args, $tool->input_schema() ) ) {
			return ReasonMapper::error( 'invalid_params' ); }
		$result = $tool->execute( $args );

		return ( new OutputPipeline( $this->settings ) )->process( $result, $tool->output_schema() );
	}
	/** Nine strict contracts have schema-valid examples. */
	public function test_contract(): void {
		self::assertCount( 9, $this->tools );
		\XNetVN\AgentHubWP\Tests\Contract\PackContractTestCase::assert_pack_contract( new TaxonomyPack( new DefinitionFactory() ) );
	}
	/** Managed taxonomies list without internal taxonomies. */
	public function test_list_taxonomies_only_managed(): void {
		$res = $this->call( 'list-taxonomies', array() );
		self::assertIsArray( $res );
		$slugs = array_column( $res['items'], 'slug' );
		self::assertContains( 'category', $slugs );
		self::assertContains( 'post_tag', $slugs );
		self::assertNotContains( 'nav_menu', $slugs );
		self::assertNotContains( 'wp_pattern_category', $slugs );
	}
	/** Wrong-taxonomy IDs are not found without leaking. */
	public function test_get_term_wrong_taxonomy_is_not_found(): void {
		$tag = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'WrongTax ' . wp_rand(),
			)
		);
		$res = $this->call(
			'get-term',
			array(
				'taxonomy' => 'category',
				'id'       => $tag,
			)
		);
		self::assertWPError( $res );
		self::assertSame( 'xnetvn_agent_hub_wp_not_found', $res->get_error_code() );
	}
	/** Parent loops are rejected before any write. */
	public function test_create_hierarchical_parent_loop_is_rejected(): void {
		$parent = self::factory()->term->create(
			array(
				'taxonomy' => 'category',
				'name'     => 'ParentLoop ' . wp_rand(),
			)
		);
		$child  = $this->call(
			'create-term',
			array(
				'taxonomy' => 'category',
				'name'     => 'ChildLoop ' . wp_rand(),
				'parent'   => $parent,
			)
		);
		self::assertIsArray( $child );
		$bad = $this->call(
			'update-term',
			array(
				'taxonomy' => 'category',
				'id'       => $parent,
				'parent'   => (int) $child['id'],
			)
		);
		self::assertWPError( $bad );
		self::assertSame( 'xnetvn_agent_hub_wp_invalid_params', $bad->get_error_code() );
		// No term was reparented by the rejected call.
		self::assertSame( 0, (int) get_term( $parent, 'category' )->parent );
	}
	/** Unknown meta keys are rejected before any write. */
	public function test_meta_unknown_key_is_rejected_before_write(): void {
		$before = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'fields'     => 'count',
			)
		);
		$res    = $this->call(
			'create-term',
			array(
				'taxonomy' => 'category',
				'name'     => 'MetaGuard ' . wp_rand(),
				'meta'     => array( 'nope_not_registered' => 1 ),
			)
		);
		self::assertWPError( $res );
		self::assertSame( 'xnetvn_agent_hub_wp_invalid_params', $res->get_error_code() );
		$after = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'fields'     => 'count',
			)
		);
		self::assertSame( $before, $after );
	}
	/** Metadata that is registered without REST visibility is refused and never projected. */
	public function test_hidden_registered_meta_is_refused_and_not_projected(): void {
		$open   = 'agent_hub_open_meta';
		$hidden = 'agent_hub_hidden_meta';
		foreach ( array(
			$open   => true,
			$hidden => false,
		) as $key => $visible ) {
			register_term_meta(
				'category',
				$key,
				array(
					'type'         => 'string',
					'single'       => true,
					'show_in_rest' => $visible,
				)
			);
		}
		try {
			$created = $this->call(
				'create-term',
				array(
					'taxonomy' => 'category',
					'name'     => 'Meta visibility ' . wp_rand(),
					'meta'     => array( $open => 'shown' ),
				)
			);
			self::assertIsArray( $created, is_wp_error( $created ) ? $created->get_error_message() : '' );
			$id   = (int) $created['id'];
			$name = 'Hidden metadata ' . wp_rand();
			$new  = $this->call(
				'create-term',
				array(
					'taxonomy' => 'category',
					'name'     => $name,
					'meta'     => array( $hidden => 'submitted' ),
				)
			);
			self::assertWPError( $new );
			self::assertSame( 'xnetvn_agent_hub_wp_invalid_params', $new->get_error_code() );
			self::assertNull( term_exists( $name, 'category' ), 'A refused create stores no term.' );
			update_term_meta( $id, $hidden, 'CANARY' );
			$refused = $this->call(
				'update-term',
				array(
					'taxonomy' => 'category',
					'id'       => $id,
					'meta'     => array( $hidden => 'changed' ),
				)
			);
			self::assertWPError( $refused );
			self::assertSame( 'xnetvn_agent_hub_wp_invalid_params', $refused->get_error_code() );
			self::assertSame( 'CANARY', get_term_meta( $id, $hidden, true ) );
			$read = (string) wp_json_encode(
				$this->call(
					'get-term',
					array(
						'taxonomy' => 'category',
						'id'       => $id,
					)
				)
			);
			self::assertSame( 'shown', get_term_meta( $id, $open, true ) );
			self::assertStringNotContainsString( 'CANARY', $read );
		} finally {
			unregister_term_meta( 'category', $open );
			unregister_term_meta( 'category', $hidden );
		}
	}
	/** Unknown term IDs are not silently dropped. */
	public function test_assign_unknown_id_is_not_found_without_write(): void {
		$post   = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$before = wp_get_object_terms( $post, 'post_tag', array( 'fields' => 'ids' ) );
		$res    = $this->call(
			'assign-post-terms',
			array(
				'post_id'  => $post,
				'taxonomy' => 'post_tag',
				'term_ids' => array( 999999 ),
				'mode'     => 'append',
			)
		);
		self::assertWPError( $res );
		self::assertSame( 'xnetvn_agent_hub_wp_not_found', $res->get_error_code() );
		self::assertSame( $before, wp_get_object_terms( $post, 'post_tag', array( 'fields' => 'ids' ) ) );
	}
	/** Trashed posts refuse assignment. */
	public function test_assign_trash_is_invalid_state(): void {
		$post = self::factory()->post->create();
		wp_trash_post( $post );
		$tag = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'TrashGuard ' . wp_rand(),
			)
		);
		$res = $this->call(
			'assign-post-terms',
			array(
				'post_id'  => $post,
				'taxonomy' => 'post_tag',
				'term_ids' => array( $tag ),
				'mode'     => 'append',
			)
		);
		self::assertWPError( $res );
		self::assertSame( 'xnetvn_agent_hub_wp_invalid_state', $res->get_error_code() );
	}
	/** Bulk creation is idempotent across repeated names. */
	public function test_bulk_create_existing_is_idempotent(): void {
		$name   = 'BulkIdem ' . wp_rand();
		$first  = $this->call(
			'bulk-create-terms',
			array(
				'taxonomy' => 'post_tag',
				'items'    => array( array( 'name' => $name ) ),
			)
		);
		$second = $this->call(
			'bulk-create-terms',
			array(
				'taxonomy' => 'post_tag',
				'items'    => array( array( 'name' => $name ) ),
			)
		);
		self::assertCount( 1, $first['created'] );
		self::assertCount( 1, $second['existing'] );
		self::assertSame( $first['created'][0]['id'], $second['existing'][0]['id'] );
	}
	/** Default terms cannot be deleted even as a dry run. */
	public function test_delete_default_is_invalid_state_and_dry_run_writes_nothing(): void {
		$def = (int) get_option( 'default_category' );
		$dry = $this->call(
			'delete-term',
			array(
				'taxonomy' => 'category',
				'id'       => $def,
				'dry_run'  => true,
			)
		);
		self::assertWPError( $dry );
		self::assertSame( 'xnetvn_agent_hub_wp_invalid_state', $dry->get_error_code() );
		self::assertNotNull( get_term( $def, 'category' ) );
	}
	/** Contributors create flat tags but never hierarchical categories. */
	public function test_contributor_creates_tag_but_not_category(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$tag = $this->call(
			'create-term',
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'ContributorTag ' . wp_rand(),
			)
		);
		self::assertIsArray( $tag );
		self::assertGreaterThan( 0, $tag['id'] );
		$denied = $this->call(
			'create-term',
			array(
				'taxonomy' => 'category',
				'name'     => 'ContributorCat ' . wp_rand(),
			)
		);
		self::assertWPError( $denied );
		self::assertSame( 'xnetvn_agent_hub_wp_forbidden', $denied->get_error_code() );
	}
	/** Authors assign their own posts but never another owner's post. */
	public function test_author_assign_own_vs_others_post(): void {
		$owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $owner );
		$own    = self::factory()->post->create(
			array(
				'post_author' => $owner,
				'post_status' => 'publish',
			)
		);
		$theirs = self::factory()->post->create(
			array(
				'post_author' => $other,
				'post_status' => 'publish',
			)
		);
		$tag    = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'AuthorScope ' . wp_rand(),
			)
		);
		$ok     = $this->call(
			'assign-post-terms',
			array(
				'post_id'  => $own,
				'taxonomy' => 'post_tag',
				'term_ids' => array( $tag ),
				'mode'     => 'append',
			)
		);
		self::assertIsArray( $ok );
		self::assertSame( array( $tag ), $ok['added'] );
		$denied = $this->call(
			'assign-post-terms',
			array(
				'post_id'  => $theirs,
				'taxonomy' => 'post_tag',
				'term_ids' => array( $tag ),
				'mode'     => 'append',
			)
		);
		self::assertWPError( $denied );
		self::assertSame( 'xnetvn_agent_hub_wp_forbidden', $denied->get_error_code() );
		self::assertSame( array(), wp_get_object_terms( $theirs, 'post_tag', array( 'fields' => 'ids' ) ) );
	}
	/** Emptying categories refills the site default instead of leaving none. */
	public function test_assign_replace_empty_applies_default_category(): void {
		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$res  = $this->call(
			'assign-post-terms',
			array(
				'post_id'  => $post,
				'taxonomy' => 'category',
				'term_ids' => array(),
				'mode'     => 'replace',
			)
		);
		self::assertIsArray( $res );
		self::assertTrue( $res['default_term_applied'] );
		self::assertSame( array( (int) get_option( 'default_category' ) ), $res['term_ids'] );
	}
	/** String term IDs never reach core and create nothing. */
	public function test_assign_string_ids_rejected_without_side_effect(): void {
		$post   = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$count  = get_terms(
			array(
				'taxonomy'   => 'post_tag',
				'hide_empty' => false,
				'fields'     => 'count',
			)
		);
		$result = $this->call(
			'assign-post-terms',
			array(
				'post_id'  => $post,
				'taxonomy' => 'post_tag',
				'term_ids' => array( 'not-an-id' ),
				'mode'     => 'append',
			)
		);
		self::assertWPError( $result );
		self::assertSame( 'xnetvn_agent_hub_wp_invalid_params', $result->get_error_code() );
		self::assertSame(
			$count,
			get_terms(
				array(
					'taxonomy'   => 'post_tag',
					'hide_empty' => false,
					'fields'     => 'count',
				)
			)
		);
	}
	/** Pages beyond the total are refused instead of returning empty. */
	public function test_list_terms_page_overflow_is_invalid(): void {
		$res = $this->call(
			'list-terms',
			array(
				'taxonomy' => 'post_tag',
				'page'     => 9999,
				'per_page' => 1,
			)
		);
		self::assertWPError( $res );
		self::assertSame( 'xnetvn_agent_hub_wp_invalid_params', $res->get_error_code() );
	}
	/** Term writes store filtered HTML on create and on update, and leave the core filters unchanged. */
	public function test_term_writes_store_filtered_html(): void {
		global $wpdb;
		$kses_state = has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		$unsafe     = array(
			'taxonomy'    => 'post_tag',
			'name'        => '<b>Unsafe</b><script>alert(1)</script>',
			'description' => '<strong>Safe</strong><script>alert(1)</script><a href="javascript:alert(1)">x</a>',
		);
		$created    = $this->call( 'create-term', $unsafe );
		self::assertIsArray( $created, is_wp_error( $created ) ? $created->get_error_message() : '' );
		$id = (int) $created['id'];
		foreach ( array( 'create', 'update' ) as $step ) {
			if ( 'update' === $step ) {
				$wpdb->update( $wpdb->term_taxonomy, array( 'description' => 'before' ), array( 'term_id' => $id ) );
				clean_term_cache( $id, 'post_tag' );
				$unsafe['name'] = '<i>Changed</i><script>alert(2)</script>';
				$updated        = $this->call( 'update-term', array_merge( $unsafe, array( 'id' => $id ) ) );
				self::assertIsArray( $updated, is_wp_error( $updated ) ? $updated->get_error_message() : '' );
			}
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT t.name, tt.description FROM %i t INNER JOIN %i tt ON tt.term_id = t.term_id WHERE t.term_id = %d', $wpdb->terms, $wpdb->term_taxonomy, $id ) );
			self::assertInstanceOf( \stdClass::class, $row );
			self::assertStringNotContainsString( '<', (string) $row->name, $step );
			self::assertStringContainsString( '<strong>Safe</strong>', (string) $row->description, $step );
			self::assertStringNotContainsString( '<script', (string) $row->description, $step );
			self::assertStringNotContainsString( 'javascript:', (string) $row->description, $step );
		}
		self::assertSame( $kses_state, has_filter( 'content_save_pre', 'wp_filter_post_kses' ) );
	}

	/**
	 * One case per HTML filter layer of the plugin.
	 *
	 * @return array<string,array{string,string}>
	 */
	public static function term_filter_layers(): array {
		$cases = array();
		foreach ( array( 'create', 'update' ) as $step ) {
			foreach ( array( 'name', 'description', 'boundary' ) as $layer ) {
				$cases[ $step . ' ' . $layer ] = array( $step, $layer );
			}
		}
		return $cases;
	}

	/**
	 * Each layer acts on the inner core request, before core filters the values itself.
	 *
	 * @dataProvider term_filter_layers
	 * @param string $step Create or update.
	 * @param string $layer Name, description or run boundary.
	 */
	public function test_term_filter_layers( string $step, string $layer ): void {
		$id = 0;
		if ( 'update' === $step ) {
			$made = $this->call(
				'create-term',
				array(
					'taxonomy' => 'post_tag',
					'name'     => 'Layer before',
				)
			);
			self::assertIsArray( $made );
			$id = (int) $made['id'];
		}
		$kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		kses_remove_filters();
		$script = '<script>alert(9)</script>';
		// Outside the plugin boundary nothing removes the marker: the positive control.
		self::assertStringContainsString( '<script', (string) apply_filters( 'content_save_pre', $script ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The core filter under test.
		$seen    = array();
		$capture = static function ( mixed $result, \WP_REST_Server $server, \WP_REST_Request $request ) use ( &$seen, $script ): mixed {
			if ( 'POST' === $request->get_method() && str_starts_with( $request->get_route(), '/wp/v2/tags' ) ) {
				$seen[] = array(
					'name'        => (string) $request->get_param( 'name' ),
					'description' => (string) $request->get_param( 'description' ),
					'saved'       => (string) apply_filters( 'content_save_pre', $script ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The core filter under test.
				);
			}
			return $result;
		};
		add_filter( 'rest_pre_dispatch', $capture, 10, 3 );
		try {
			$args   = array(
				'taxonomy'    => 'post_tag',
				'name'        => '<b>Harmless</b><script>alert(1)</script>',
				'description' => '<strong>Safe</strong><script>alert(1)</script><a href="javascript:alert(1)">x</a>',
			);
			$result = $this->call( $step . '-term', 'update' === $step ? $args + array( 'id' => $id ) : $args );
			self::assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
			self::assertCount( 1, $seen );
			if ( 'name' === $layer ) {
				self::assertStringNotContainsString( '<', $seen[0]['name'] );
				self::assertStringNotContainsString( 'alert', $seen[0]['name'] );
				self::assertStringContainsString( 'Harmless', $seen[0]['name'] );
			} elseif ( 'description' === $layer ) {
				self::assertStringContainsString( '<strong>Safe</strong>', $seen[0]['description'] );
				self::assertStringNotContainsString( '<script', $seen[0]['description'] );
				self::assertStringNotContainsString( 'javascript:', $seen[0]['description'] );
			} else {
				self::assertStringNotContainsString( '<script', $seen[0]['saved'] );
				self::assertStringContainsString( '<script', (string) apply_filters( 'content_save_pre', $script ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The core filter under test.
			}
		} finally {
			remove_filter( 'rest_pre_dispatch', $capture, 10 );
			if ( $kses ) {
				kses_init_filters();
			}
		}
	}

	/** Stored scripts in descriptions are filtered even for administrators. */
	public function test_kses_strips_script_in_term_description(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$created = $this->call(
			'create-term',
			array(
				'taxonomy'    => 'post_tag',
				'name'        => 'KsesGuard ' . wp_rand(),
				'description' => 'Hello <script>alert(1)</script> <a href="https://example.test">kept</a>',
			)
		);
		self::assertIsArray( $created );
		self::assertStringNotContainsString( '<script>', (string) $created['description'] );
	}
	/** Bulk assignment isolates per-post failures. */
	public function test_bulk_assign_mixed_outcomes(): void {
		$owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $owner );
		$own    = self::factory()->post->create(
			array(
				'post_author' => $owner,
				'post_status' => 'publish',
			)
		);
		$theirs = self::factory()->post->create(
			array(
				'post_author' => $other,
				'post_status' => 'publish',
			)
		);
		$tag    = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'BulkScope ' . wp_rand(),
			)
		);
		$result = $this->call(
			'bulk-assign-post-terms',
			array(
				'taxonomy' => 'post_tag',
				'post_ids' => array( $own, $theirs ),
				'term_ids' => array( $tag ),
				'mode'     => 'append',
			)
		);
		self::assertSame( array( $own ), $result['updated'] );
		self::assertSame( $theirs, $result['failed'][0]['id'] );
		self::assertSame( 'forbidden', $result['failed'][0]['code'] );
	}
	/** Dry runs report impact without writing and still enforce permission. */
	public function test_dry_run_reports_impact_without_write(): void {
		$tag = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'DryRunGuard ' . wp_rand(),
			)
		);
		$dry = $this->call(
			'delete-term',
			array(
				'taxonomy' => 'post_tag',
				'id'       => $tag,
				'dry_run'  => true,
			)
		);
		self::assertFalse( $dry['deleted'] );
		self::assertTrue( $dry['dry_run'] );
		self::assertArrayHasKey( 'impact', $dry );
		self::assertNotNull( get_term( $tag, 'post_tag' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$denied = $this->call(
			'delete-term',
			array(
				'taxonomy' => 'post_tag',
				'id'       => $tag,
				'dry_run'  => true,
			)
		);
		self::assertWPError( $denied );
		self::assertSame( 'xnetvn_agent_hub_wp_forbidden', $denied->get_error_code() );
	}
	/** Term values never reach the audit trail. */
	public function test_canary_values_absent_from_audit(): void {
		global $wpdb;
		$canary = 'CANARY-' . wp_rand();
		$this->call(
			'create-term',
			array(
				'taxonomy' => 'post_tag',
				'name'     => $canary,
			)
		);
		$this->call(
			'list-terms',
			array(
				'taxonomy' => 'post_tag',
				'search'   => $canary,
			)
		);
		$table = $wpdb->prefix . 'xnetvn_agent_hub_wp_audit';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name via %i placeholder.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 20', $table ), ARRAY_A );
		self::assertStringNotContainsString( $canary, wp_json_encode( $rows ? $rows : array() ) );
	}
	/** Real deletion removes the term and repeats as not found. */
	public function test_delete_tag_lifecycle(): void {
		$tag     = self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'DeleteLifecycle ' . wp_rand(),
			)
		);
		$deleted = $this->call(
			'delete-term',
			array(
				'taxonomy' => 'post_tag',
				'id'       => $tag,
			)
		);
		self::assertTrue( $deleted['deleted'] );
		self::assertNull( get_term( $tag, 'post_tag' ) );
		$again = $this->call(
			'delete-term',
			array(
				'taxonomy' => 'post_tag',
				'id'       => $tag,
			)
		);
		self::assertWPError( $again );
		self::assertSame( 'xnetvn_agent_hub_wp_not_found', $again->get_error_code() );
	}
	/** The registry carries fifty tools after the taxonomy pack. */
	public function test_tool_inventory_is_fifty(): void {
		$factory = new DefinitionFactory();
		$count   = 0;
		$bytes   = 0;
		foreach ( ( new \XNetVN\AgentHubWP\Abilities\Packs\Content\ContentPack( $factory ) )->definitions() as $tool ) {
			++$count;
			$bytes += strlen( $tool->description() );
		}
		foreach ( ( new \XNetVN\AgentHubWP\Abilities\Packs\Media\MediaPack( $factory, $this->settings ) )->definitions() as $tool ) {
			++$count;
			$bytes += strlen( $tool->description() );
		}
		foreach ( ( new \XNetVN\AgentHubWP\Abilities\Packs\Comments\CommentsPack( $factory ) )->definitions() as $tool ) {
			++$count;
			$bytes += strlen( $tool->description() );
		}
		foreach ( ( new TaxonomyPack( $factory ) )->definitions() as $tool ) {
			++$count;
			$bytes += strlen( $tool->description() );
		}
		self::assertSame( 44, $count );
		self::assertGreaterThan( 0, $bytes );
		// Five system tools and the own-profile read tool bring the managed total to fifty.
		self::assertSame( 50, $count + 6 );
	}
	/** Terms without metadata carry an empty JSON object, which strict clients require. */
	public function test_empty_term_meta_is_a_json_object(): void {
		$this->unregister_all_meta_keys();
		$created = $this->call(
			'create-term',
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'Empty meta ' . wp_generate_uuid4(),
			)
		);
		self::assertIsArray( $created );
		$id      = $created['id'];
		$results = array(
			'create-term' => $created,
			'update-term' => $this->call(
				'update-term',
				array(
					'taxonomy'    => 'post_tag',
					'id'          => $id,
					'description' => 'Changed description',
				)
			),
			'get-term'    => $this->call(
				'get-term',
				array(
					'taxonomy' => 'post_tag',
					'id'       => $id,
					'fields'   => array( 'meta' ),
				)
			),
			'list-terms'  => $this->call(
				'list-terms',
				array(
					'taxonomy'   => 'post_tag',
					'include'    => array( $id ),
					'hide_empty' => false,
					'fields'     => array( 'meta' ),
				)
			),
		);
		$texts   = array();
		foreach ( $results as $tool => $result ) {
			self::assertIsArray( $result, $tool );
			$texts[ $tool ] = (string) wp_json_encode( $result );
		}
		self::assertSame( array(), array_keys( array_filter( $texts, static fn( string $text ): bool => ! str_contains( $text, '"meta":{}' ) ) ) );
		$validator = new \Opis\JsonSchema\Validator();
		foreach ( $texts as $tool => $text ) {
			$schema = json_decode( (string) wp_json_encode( $this->tools[ 'xnetvn/' . $tool ]->output_schema() ) );
			self::assertTrue( $validator->validate( json_decode( $text ), $schema )->isValid(), $tool );
		}
	}
	/** An empty collection is still a JSON list. */
	public function test_an_empty_term_list_stays_a_json_list(): void {
		$result = $this->call(
			'list-terms',
			array(
				'taxonomy' => 'post_tag',
				'search'   => 'absent-' . wp_generate_uuid4(),
			)
		);
		self::assertIsArray( $result );
		self::assertStringContainsString( '"items":[]', (string) wp_json_encode( $result ) );
	}
	/**
	 * Register a fresh taxonomy with string term meta, then restart the REST server.
	 *
	 * @param array<string,mixed> $keys Meta key to show_in_rest value.
	 */
	private function register_topic_meta( array $keys ): void {
		register_taxonomy( 'agent_hub_topic', 'post', array( 'show_in_rest' => true ) );
		foreach ( $keys as $key => $show ) {
			register_term_meta(
				'agent_hub_topic',
				$key,
				array(
					'type'         => 'string',
					'single'       => true,
					'show_in_rest' => $show,
				)
			);
		}
		global $wp_rest_server;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Reset the core REST fixture.
		$wp_rest_server = new \WP_REST_Server();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Register real core controller fixtures.
		do_action( 'rest_api_init', $wp_rest_server );
	}
	/**
	 * Create a term in the fixture taxonomy.
	 *
	 * @param array<string,string> $meta Meta to store.
	 */
	private function create_topic( array $meta = array() ): mixed {
		$args = array(
			'taxonomy' => 'agent_hub_topic',
			'name'     => 'Topic ' . wp_generate_uuid4(),
		);
		if ( array() !== $meta ) {
			$args['meta'] = $meta;
		}
		return $this->call( 'create-term', $args );
	}
	/**
	 * Read a fixture term with its metadata.
	 *
	 * @param int $id Term ID.
	 */
	private function read_topic_meta( int $id ): mixed {
		return $this->call(
			'get-term',
			array(
				'taxonomy' => 'agent_hub_topic',
				'id'       => $id,
				'fields'   => array( 'meta' ),
			)
		);
	}
	/** A create receipt carries the saved metadata. */
	public function test_create_term_returns_the_saved_metadata(): void {
		try {
			$this->register_topic_meta( array( 'agent_hub_open_meta' => true ) );
			$result = $this->create_topic( array( 'agent_hub_open_meta' => 'first' ) );
			self::assertIsArray( $result );
			self::assertSame( array( 'agent_hub_open_meta' => 'first' ), (array) $result['meta'] );
		} finally {
			unregister_taxonomy( 'agent_hub_topic' );
		}
	}
	/** An update receipt matches what get-term shows. */
	public function test_update_term_returns_the_stored_metadata(): void {
		try {
			$this->register_topic_meta( array( 'agent_hub_open_meta' => true ) );
			$created = $this->create_topic( array( 'agent_hub_open_meta' => 'first' ) );
			self::assertIsArray( $created );
			$changes = array(
				'first'  => array( 'name' => 'Renamed ' . wp_generate_uuid4() ),
				'second' => array( 'meta' => array( 'agent_hub_open_meta' => 'second' ) ),
			);
			foreach ( $changes as $value => $change ) {
				$updated = $this->call(
					'update-term',
					array(
						'taxonomy' => 'agent_hub_topic',
						'id'       => $created['id'],
					) + $change
				);
				self::assertIsArray( $updated );
				self::assertSame( array( 'agent_hub_open_meta' => $value ), (array) $updated['meta'] );
				$read = $this->read_topic_meta( $created['id'] );
				self::assertIsArray( $read );
				self::assertSame( (array) $read['meta'], (array) $updated['meta'] );
			}
		} finally {
			unregister_taxonomy( 'agent_hub_topic' );
		}
	}
	/** Writes never show keys that get-term hides. */
	public function test_term_writes_hide_the_metadata_that_get_term_hides(): void {
		try {
			$this->register_topic_meta(
				array(
					'agent_hub_open_meta'       => true,
					'agent_hub_hidden_meta'     => false,
					'_agent_hub_protected_meta' => true,
					'agent_hub_edit_meta'       => array(
						'schema' => array(
							'type'    => 'string',
							'context' => array( 'edit' ),
						),
					),
					'agent_hub_context_meta'    => array(
						'prepare_callback' => static fn( $value, $request ): string => 'edit' === $request['context'] ? 'CANARY' : (string) $value,
					),
				)
			);
			$created = $this->create_topic();
			self::assertIsArray( $created );
			foreach ( array( 'agent_hub_hidden_meta', '_agent_hub_protected_meta', 'agent_hub_edit_meta' ) as $key ) {
				update_term_meta( $created['id'], $key, 'CANARY' );
			}
			$updated = $this->call(
				'update-term',
				array(
					'taxonomy' => 'agent_hub_topic',
					'id'       => $created['id'],
					'name'     => 'Renamed ' . wp_generate_uuid4(),
				)
			);
			$results = array( $created, $updated, $this->read_topic_meta( $created['id'] ) );
			foreach ( $results as $result ) {
				self::assertIsArray( $result );
				$text = (string) wp_json_encode( $result );
				foreach ( array( 'CANARY', 'agent_hub_hidden_meta', '_agent_hub_protected_meta', 'agent_hub_edit_meta' ) as $hidden ) {
					self::assertStringNotContainsString( $hidden, $text );
				}
			}
		} finally {
			unregister_taxonomy( 'agent_hub_topic' );
		}
	}
	/** Too many keys never turn a saved write into a failure. */
	public function test_term_writes_leave_out_metadata_above_the_key_limit(): void {
		try {
			$keys = array();
			for ( $i = 1; $i <= 21; $i++ ) {
				$keys[ 'agent_hub_meta_' . $i ] = true;
			}
			$this->register_topic_meta( $keys );
			$created = $this->create_topic();
			self::assertIsArray( $created );
			$updated = $this->call(
				'update-term',
				array(
					'taxonomy' => 'agent_hub_topic',
					'id'       => $created['id'],
					'name'     => 'Renamed ' . wp_generate_uuid4(),
				)
			);
			foreach ( array( $created, $updated ) as $result ) {
				self::assertIsArray( $result );
				self::assertSame( $created['id'], $result['id'] );
				self::assertArrayNotHasKey( 'meta', $result );
				self::assertTrue( $result['truncated'] ?? false );
			}
		} finally {
			unregister_taxonomy( 'agent_hub_topic' );
		}
	}
	/** Reads stay without metadata unless asked. */
	public function test_term_reads_return_metadata_only_on_request(): void {
		try {
			$this->register_topic_meta( array( 'agent_hub_open_meta' => true ) );
			$created = $this->create_topic( array( 'agent_hub_open_meta' => 'first' ) );
			self::assertIsArray( $created );
			$read = $this->call(
				'get-term',
				array(
					'taxonomy' => 'agent_hub_topic',
					'id'       => $created['id'],
				)
			);
			self::assertIsArray( $read );
			self::assertArrayNotHasKey( 'meta', $read );
			$list = $this->call(
				'list-terms',
				array(
					'taxonomy'   => 'agent_hub_topic',
					'hide_empty' => false,
				)
			);
			self::assertIsArray( $list );
			self::assertNotEmpty( $list['items'] );
			foreach ( $list['items'] as $item ) {
				self::assertArrayNotHasKey( 'meta', (array) $item );
			}
		} finally {
			unregister_taxonomy( 'agent_hub_topic' );
		}
	}
}
