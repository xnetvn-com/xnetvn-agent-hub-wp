<?php
/**
 * Outbound request and safe shipped-default tests.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Integration;

use DateTimeImmutable;
use WP_UnitTestCase;
use XNetVN\AgentHubWP\Abilities\DefinitionFactory;
use XNetVN\AgentHubWP\Abilities\OutputPipeline;
use XNetVN\AgentHubWP\Abilities\Packs\Comments\CommentsPack;
use XNetVN\AgentHubWP\Abilities\Packs\Content\ContentPack;
use XNetVN\AgentHubWP\Abilities\Packs\Media\MediaPack;
use XNetVN\AgentHubWP\Abilities\Packs\System\SystemPack;
use XNetVN\AgentHubWP\Abilities\Packs\Taxonomy\TaxonomyPack;
use XNetVN\AgentHubWP\Abilities\Packs\Users\UsersPack;
use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Abilities\SchemaBuilder;
use XNetVN\AgentHubWP\Admin\Pages;
use XNetVN\AgentHubWP\Audit\Retention;
use XNetVN\AgentHubWP\Auth\KeyGenerator;
use XNetVN\AgentHubWP\Auth\KeyService;
use XNetVN\AgentHubWP\Auth\Notifications;
use XNetVN\AgentHubWP\Auth\PepperStore;
use XNetVN\AgentHubWP\Domain\ApiKey;
use XNetVN\AgentHubWP\Domain\AuthContext;
use XNetVN\AgentHubWP\Domain\KeyId;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Http\RequestScope;
use XNetVN\AgentHubWP\Persistence\Migrator;
use XNetVN\AgentHubWP\Persistence\WpdbKeyRepository;
use XNetVN\AgentHubWP\Persistence\WpOwnerLock;
use XNetVN\AgentHubWP\Persistence\WpSiteSettings;
use XNetVN\AgentHubWP\Policy\Policy;
use XNetVN\AgentHubWP\Policy\SafeMcpEnvelope;
use XNetVN\AgentHubWP\RateLimit\SlidingWindowLimiter;
use XNetVN\AgentHubWP\RateLimit\WpBucketStore;
use XNetVN\AgentHubWP\Support\SystemClock;
use XNetVN\AgentHubWP\Tests\Support\OutboundStackFrame;

/** Proves the plugin makes no outbound request and ships closed, bounded defaults. */
final class OutboundRequestTest extends WP_UnitTestCase {
	/** Reviewed tool list after removing the remote download tool. */
	private const TOOL_COUNT = 50;

	/** Fixed one-pixel PNG payload, never executable code. */
	private const PIXEL_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aF9sAAAAASUVORK5CYII=';

	/**
	 * Recorded HTTP attempts during the counting test.
	 *
	 * @var array<int,array{phase:string,tool:?string,plugin_any:bool,plugin_origin:bool}>
	 */
	private array $http_calls = array();

	/**
	 * Current test phase for recorded HTTP attempts.
	 *
	 * @var string
	 */
	private string $phase = 'setup';

	/**
	 * Current tool name for recorded HTTP attempts.
	 *
	 * @var string|null
	 */
	private ?string $tool = null;

	/**
	 * Booted plugin registry captured from the registration hook.
	 *
	 * @return Registry
	 */
	private function plugin_registry(): Registry {
		wp_get_abilities();
		$registry  = null;
		$callbacks = $GLOBALS['wp_filter']['wp_abilities_api_init']->callbacks ?? array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Read core hook state only.
		foreach ( $callbacks as $entries ) {
			foreach ( $entries as $entry ) {
				$callback = $entry['function'] ?? null;
				if ( is_array( $callback ) && $callback[0] instanceof Registry && 'register_abilities' === $callback[1] ) {
					$registry = $callback[0];
				}
			}
		}
		self::assertInstanceOf( Registry::class, $registry, 'The booted plugin registry must be discoverable.' );
		return $registry;
	}

	/**
	 * Read the booted request scope so a delegated context can be bound.
	 *
	 * @param Registry $registry Booted plugin registry.
	 * @return RequestScope
	 */
	private function booted_request( Registry $registry ): RequestScope {
		$property = new \ReflectionProperty( Registry::class, 'request' );
		$request  = $property->getValue( $registry );
		self::assertInstanceOf( RequestScope::class, $request );
		return $request;
	}

	/**
	 * Build a fresh pack registry with a fresh policy and request scope.
	 *
	 * @param RequestScope   $request  Request scope.
	 * @param WpSiteSettings $settings Settings.
	 * @return Registry
	 */
	private function fixture_registry( RequestScope $request, WpSiteSettings $settings ): Registry {
		$registry = new Registry( new Policy( $settings ), $request, new OutputPipeline( $settings ) );
		$registry->add_pack( new ContentPack( new DefinitionFactory() ) );
		$registry->add_pack( new MediaPack( new DefinitionFactory(), $settings ) );
		$registry->add_pack( new CommentsPack( new DefinitionFactory() ) );
		$registry->add_pack( new TaxonomyPack( new DefinitionFactory() ) );
		$registry->add_pack( new UsersPack( new DefinitionFactory() ) );
		$registry->add_pack( new SystemPack( new DefinitionFactory(), $registry, $request, new SchemaBuilder() ) );
		$registry->load_packs();
		return $registry;
	}

	/**
	 * Delegate a destructive key for an editor owner.
	 *
	 * @param int $owner Owner user id.
	 * @return AuthContext
	 */
	private function delegated_context( int $owner ): AuthContext {
		$scope = new Scope(
			RiskTier::Destructive,
			array( 'content', 'media', 'comments', 'taxonomy', 'users', 'system' ),
			array(),
			array(),
			array(),
			new DateTimeImmutable( '+1 day' )
		);
		$key   = new ApiKey( 1, new KeyId( 'abcdefghijkl' ), $owner, 'Outbound fixture', $scope, new DateTimeImmutable() );
		return new AuthContext( $key, str_repeat( 'a', 16 ) );
	}

	/**
	 * Create one real attachment from the fixed one-pixel PNG.
	 *
	 * @param int    $author   Owner.
	 * @param string $filename Unique filename.
	 * @return int
	 */
	private function attachment( int $author, string $filename ): int {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Fixed one-pixel fixture, never executable code.
		$bytes  = base64_decode( self::PIXEL_BASE64, true );
		$upload = wp_upload_bits( $filename, null, $bytes );
		self::assertFalse( $upload['error'], 'Fixture upload failed.' );
		$id = wp_insert_attachment(
			array(
				'post_title'     => $filename,
				'post_mime_type' => 'image/png',
				'post_status'    => 'inherit',
				'post_author'    => $author,
			),
			$upload['file']
		);
		self::assertIsInt( $id, 'Fixture attachment creation failed.' );
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $upload['file'] ) );
		return $id;
	}

	/**
	 * Create one fixture comment.
	 *
	 * @param int        $post   Post id.
	 * @param int        $author Author id.
	 * @param string     $text   Comment body.
	 * @param string|int $status Approval state.
	 * @param int        $parent_id Parent comment id.
	 * @return int
	 */
	private function comment( int $post, int $author, string $text, string|int $status, int $parent_id = 0 ): int {
		$id = wp_insert_comment(
			array(
				'comment_post_ID'      => $post,
				'comment_content'      => $text,
				'comment_approved'     => $status,
				'comment_parent'       => $parent_id,
				'user_id'              => $author,
				'comment_author'       => 'Fixture commenter',
				'comment_author_email' => 'fixture-commenter@example.test',
			)
		);
		self::assertIsInt( $id, 'Fixture comment creation failed.' );
		return $id;
	}

	/**
	 * Build schema-valid arguments for all fifty reviewed tools.
	 *
	 * @param array<string,mixed> $targets Fixture ids.
	 * @param string              $suffix  Unique suffix.
	 * @return array<string,array<string,mixed>>
	 */
	private function tool_arguments( array $targets, string $suffix ): array {
		return array(
			'xnetvn/get-session-info'        => array(),
			'xnetvn/get-site-info'           => array(),
			'xnetvn/discover-abilities'      => array( 'per_page' => 100 ),
			'xnetvn/get-ability-info'        => array( 'name' => 'xnetvn/get-site-info' ),
			'xnetvn/execute-ability'         => array(
				'name'      => 'xnetvn/get-site-info',
				'arguments' => array(),
			),
			'xnetvn/list-post-types'         => array(),
			'xnetvn/list-post-statuses'      => array(),
			'xnetvn/list-posts'              => array( 'per_page' => 5 ),
			'xnetvn/get-post'                => array(
				'id'             => $targets['embed_post'],
				'content_format' => 'rendered',
			),
			'xnetvn/create-post'             => array(
				'title'   => 'Outbound fixture ' . $suffix,
				'content' => 'Fixture body ' . $suffix,
				'status'  => 'draft',
			),
			'xnetvn/update-post'             => array(
				'id'    => $targets['draft_a'],
				'title' => 'Updated fixture ' . $suffix,
			),
			'xnetvn/trash-post'              => array( 'id' => $targets['trash_candidate'] ),
			'xnetvn/restore-post'            => array(
				'id'     => $targets['restore_post'],
				'status' => 'draft',
			),
			'xnetvn/delete-post'             => array( 'id' => $targets['delete_post'] ),
			'xnetvn/duplicate-post'          => array(
				'id'     => $targets['duplicate_post'],
				'status' => 'draft',
			),
			'xnetvn/bulk-update-posts'       => array(
				'ids'     => array( $targets['bulk_a'], $targets['bulk_b'] ),
				'changes' => array( 'sticky' => false ),
			),
			'xnetvn/list-revisions'          => array(
				'id'       => $targets['revision_post'],
				'per_page' => 5,
			),
			'xnetvn/get-revision'            => array(
				'id'          => $targets['revision_post'],
				'revision_id' => $targets['revision'],
			),
			'xnetvn/restore-revision'        => array(
				'id'          => $targets['revision_post'],
				'revision_id' => $targets['revision'],
			),
			'xnetvn/set-featured-media'      => array(
				'id'       => $targets['draft_b'],
				'media_id' => $targets['attachment'],
			),
			'xnetvn/stick-post'              => array(
				'id'     => $targets['sticky_post'],
				'sticky' => true,
			),
			'xnetvn/get-post-meta'           => array(
				'id'   => $targets['draft_a'],
				'keys' => array( 'fixture_note' ),
			),
			'xnetvn/update-post-meta'        => array(
				'id'     => $targets['draft_a'],
				'values' => array( 'fixture_note' => 'fixture' ),
			),
			'xnetvn/search-content'          => array(
				'search'  => 'Embed fixture',
				'subtype' => 'post',
			),
			'xnetvn/list-media'              => array( 'per_page' => 5 ),
			'xnetvn/get-media'               => array( 'id' => $targets['attachment'] ),
			'xnetvn/get-media-upload-limits' => array(),
			'xnetvn/update-media'            => array(
				'id'    => $targets['attachment'],
				'title' => 'Updated media ' . $suffix,
			),
			'xnetvn/upload-media-from-data'  => array(
				'filename'    => 'outbound-' . $suffix . '.png',
				'mime_type'   => 'image/png',
				'data_base64' => self::PIXEL_BASE64,
			),
			'xnetvn/delete-media'            => array( 'id' => $targets['delete_attachment'] ),
			'xnetvn/list-taxonomies'         => array( 'post_type' => 'post' ),
			'xnetvn/list-terms'              => array(
				'taxonomy' => 'category',
				'per_page' => 5,
			),
			'xnetvn/get-term'                => array(
				'taxonomy' => 'category',
				'id'       => $targets['term'],
			),
			'xnetvn/create-term'             => array(
				'taxonomy' => 'category',
				'name'     => 'Outbound Category ' . $suffix,
				'slug'     => 'outbound-category-' . $suffix,
			),
			'xnetvn/update-term'             => array(
				'taxonomy'    => 'category',
				'id'          => $targets['term_update'],
				'description' => 'Updated description ' . $suffix,
			),
			'xnetvn/assign-post-terms'       => array(
				'post_id'  => $targets['draft_a'],
				'taxonomy' => 'category',
				'term_ids' => array( $targets['term'] ),
				'mode'     => 'append',
			),
			'xnetvn/bulk-create-terms'       => array(
				'taxonomy' => 'category',
				'items'    => array(
					array(
						'name' => 'Outbound Bulk A ' . $suffix,
						'slug' => 'outbound-bulk-a-' . $suffix,
					),
					array(
						'name' => 'Outbound Bulk B ' . $suffix,
						'slug' => 'outbound-bulk-b-' . $suffix,
					),
				),
			),
			'xnetvn/bulk-assign-post-terms'  => array(
				'taxonomy' => 'post_tag',
				'post_ids' => array( $targets['draft_a'] ),
				'term_ids' => array( $targets['tag'] ),
				'mode'     => 'append',
			),
			'xnetvn/delete-term'             => array(
				'taxonomy' => 'category',
				'id'       => $targets['term_delete'],
				'dry_run'  => true,
			),
			'xnetvn/list-comments'           => array(
				'post'     => array( $targets['comment_post'] ),
				'per_page' => 5,
			),
			'xnetvn/get-comment'             => array( 'id' => $targets['comment'] ),
			'xnetvn/get-comment-counts'      => array( 'post' => $targets['comment_post'] ),
			'xnetvn/create-comment'          => array(
				'post'    => $targets['comment_post'],
				'content' => 'Outbound fixture comment ' . $suffix,
				'status'  => 'approved',
			),
			'xnetvn/reply-comment'           => array(
				'parent_id' => $targets['comment'],
				'content'   => 'Outbound fixture reply ' . $suffix,
				'status'    => 'approved',
			),
			'xnetvn/update-comment'          => array(
				'id'      => $targets['comment'],
				'content' => 'Updated fixture comment ' . $suffix,
			),
			'xnetvn/moderate-comment'        => array(
				'id'     => $targets['pending_comment'],
				'action' => 'approve',
			),
			'xnetvn/bulk-moderate-comments'  => array(
				'ids'    => array( $targets['bulk_comment_a'], $targets['bulk_comment_b'] ),
				'action' => 'approve',
			),
			'xnetvn/delete-comment'          => array( 'id' => $targets['spam_comment'] ),
			'xnetvn/purge-comments'          => array(
				'status' => 'spam',
				'limit'  => 1,
			),
			'xnetvn/get-my-profile'          => array(),
		);
	}

	/**
	 * All tools, admin pages and cron initiate no HTTP call; the embed case reports the core oEmbed call.
	 */
	public function test_plugin_makes_no_outbound_request(): void {
		$plugin_root = dirname( __DIR__, 2 );
		$abspath     = rtrim( ABSPATH, '/' ) . '/';
		$production  = static function ( string $file ) use ( $plugin_root ): bool {
			if ( '' === $file || str_starts_with( $file, $plugin_root . '/tests/' ) || str_starts_with( $file, $plugin_root . '/vendor/' ) ) {
				return false;
			}
			return $file === $plugin_root . '/xnetvn-agent-hub-wp.php'
				|| $file === $plugin_root . '/uninstall.php'
				|| str_starts_with( $file, $plugin_root . '/src/' )
				|| str_starts_with( $file, $plugin_root . '/assets/' );
		};
		$http_api    = static function ( string $file ) use ( $abspath ): bool {
			if ( '' === $file ) {
				return false;
			}
			if ( str_starts_with( $file, $abspath . 'wp-includes/Requests/' ) ) {
				return true;
			}
			return str_starts_with( $file, $abspath . 'wp-includes/' ) && 1 === preg_match( '~/(?:http|class-wp-http[^/]*)\.php$~', $file );
		};
		$counter     = function () use ( $production, $http_api, $plugin_root, $abspath ): \WP_Error {
			$plugin_any    = false;
			$plugin_origin = false;
			$seen_api      = false;
			$origin_frame  = '';
			$origin_file   = '';
			$plugin_frames = array();
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- The counter must attribute each HTTP attempt to the call stack that caused it.
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
				$file = isset( $frame['file'] ) && is_string( $frame['file'] ) ? $frame['file'] : '';
				if ( $production( $file ) ) {
					$plugin_any      = true;
					$plugin_frames[] = ltrim( substr( $file, strlen( $plugin_root ) ), '/' ) . ':' . (int) ( $frame['line'] ?? 0 ) . ':' . OutboundStackFrame::function_token( $frame );
				}
				if ( ! $seen_api ) {
					if ( $http_api( $file ) ) {
						$seen_api = true;
					}
					continue;
				}
				if ( $http_api( $file ) ) {
					continue;
				}
				if ( '' === $origin_frame ) {
					$origin_frame  = (string) ( $frame['function'] ?? '' );
					$origin_file   = $file;
					$plugin_origin = $production( $file );
				}
			}
			$origin_relative    = '' === $origin_file ? '' : ( str_starts_with( $origin_file, $abspath ) ? ltrim( substr( $origin_file, strlen( $abspath ) ), '/' ) : $origin_file );
			$this->http_calls[] = array(
				'phase'            => $this->phase,
				'tool'             => $this->tool,
				'plugin_any'       => $plugin_any,
				'plugin_origin'    => $plugin_origin,
				'origin_frame'     => '' === $origin_frame ? 'wp-http-callback' : $origin_frame,
				'origin_file'      => $origin_relative,
				'origin_from_core' => '' !== $origin_file && str_starts_with( $origin_file, $abspath . 'wp-includes/' ),
				'plugin_frames'    => array_values( array_unique( $plugin_frames ) ),
			);
			return new \WP_Error( 'xnetvn_outbound_blocked', 'Outbound HTTP is blocked in this test.' );
		};
		add_filter( 'pre_http_request', $counter, 10, 1 );
		$request_scope = null;
		try {
			( new WpSiteSettings() )->update(
				array(
					'enabled'      => true,
					'tier_ceiling' => 'destructive',
				)
			);
			$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
			$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
			wp_set_current_user( $editor );
			$context = $this->delegated_context( $editor );
			$suffix  = wp_generate_password( 6, false, false );
			$term    = wp_insert_term( 'Outbound Term ' . $suffix, 'category' );
			$tag     = wp_insert_term( 'Outbound Tag ' . $suffix, 'post_tag' );
			self::assertIsArray( $term );
			self::assertIsArray( $tag );
			$term_update = wp_insert_term( 'Outbound Update ' . $suffix, 'category' );
			$term_delete = wp_insert_term( 'Outbound Delete ' . $suffix, 'category' );
			self::assertIsArray( $term_update );
			self::assertIsArray( $term_delete );
			$embed_post = wp_insert_post(
				array(
					'post_title'   => 'Embed fixture ' . $suffix,
					'post_content' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
					'post_status'  => 'publish',
					'post_author'  => $editor,
				),
				true
			);
			self::assertIsInt( $embed_post );
			$comment_post = wp_insert_post(
				array(
					'post_title'     => 'Comment fixture ' . $suffix,
					'post_status'    => 'publish',
					'post_author'    => $editor,
					'comment_status' => 'open',
				),
				true
			);
			$sticky_post  = wp_insert_post(
				array(
					'post_title'  => 'Sticky fixture ' . $suffix,
					'post_status' => 'publish',
					'post_author' => $editor,
				),
				true
			);
			$draft_a      = wp_insert_post(
				array(
					'post_title'  => 'Draft fixture A ' . $suffix,
					'post_status' => 'draft',
					'post_author' => $editor,
				),
				true
			);
			$draft_b      = wp_insert_post(
				array(
					'post_title'  => 'Draft fixture B ' . $suffix,
					'post_status' => 'draft',
					'post_author' => $editor,
				),
				true
			);
			$bulk_a       = wp_insert_post(
				array(
					'post_title'  => 'Bulk fixture A ' . $suffix,
					'post_status' => 'draft',
					'post_author' => $editor,
				),
				true
			);
			$bulk_b       = wp_insert_post(
				array(
					'post_title'  => 'Bulk fixture B ' . $suffix,
					'post_status' => 'draft',
					'post_author' => $editor,
				),
				true
			);
			$delete_post  = wp_insert_post(
				array(
					'post_title'  => 'Delete fixture ' . $suffix,
					'post_status' => 'draft',
					'post_author' => $editor,
				),
				true
			);
			$trash_post   = wp_insert_post(
				array(
					'post_title'  => 'Trash fixture ' . $suffix,
					'post_status' => 'draft',
					'post_author' => $editor,
				),
				true
			);
			$restore_post = wp_insert_post(
				array(
					'post_title'  => 'Restore fixture ' . $suffix,
					'post_status' => 'draft',
					'post_author' => $editor,
				),
				true
			);
			wp_trash_post( $restore_post );
			$duplicate_post = wp_insert_post(
				array(
					'post_title'  => 'Duplicate fixture ' . $suffix,
					'post_status' => 'draft',
					'post_author' => $editor,
				),
				true
			);
			$revision_post  = wp_insert_post(
				array(
					'post_title'   => 'Revision fixture ' . $suffix,
					'post_content' => 'Revision one ' . $suffix,
					'post_status'  => 'draft',
					'post_author'  => $editor,
				),
				true
			);
			wp_update_post(
				array(
					'ID'           => $revision_post,
					'post_content' => 'Revision two ' . $suffix,
				)
			);
			$revisions = wp_get_post_revisions( $revision_post );
			if ( array() === $revisions ) {
				wp_save_post_revision( $revision_post );
				$revisions = wp_get_post_revisions( $revision_post );
			}
			self::assertNotSame( array(), $revisions, 'Revision fixture must exist.' );
			$revision = (int) array_key_first( $revisions );
			foreach ( array( $embed_post, $comment_post, $sticky_post, $draft_a, $draft_b, $bulk_a, $bulk_b, $delete_post, $trash_post, $restore_post, $duplicate_post, $revision_post ) as $post_id ) {
				self::assertIsInt( $post_id, 'Fixture post creation failed.' );
			}
			$attachment             = $this->attachment( $editor, 'outbound-main-' . $suffix . '.png' );
			$delete_attachment      = $this->attachment( $editor, 'outbound-delete-' . $suffix . '.png' );
			$parent_comment         = $this->comment( $comment_post, $editor, 'Approved fixture comment', 1 );
			$pending_comment        = $this->comment( $comment_post, $editor, 'Pending fixture comment', 0 );
			$bulk_comment_a         = $this->comment( $comment_post, $editor, 'Bulk fixture comment A', 0 );
			$bulk_comment_b         = $this->comment( $comment_post, $editor, 'Bulk fixture comment B', 0 );
			$spam_comment           = $this->comment( $comment_post, $editor, 'Spam fixture comment', 'spam' );
			$targets                = array(
				'embed_post'        => $embed_post,
				'comment_post'      => $comment_post,
				'sticky_post'       => $sticky_post,
				'draft_a'           => $draft_a,
				'draft_b'           => $draft_b,
				'bulk_a'            => $bulk_a,
				'bulk_b'            => $bulk_b,
				'delete_post'       => $delete_post,
				'trash_candidate'   => $trash_post,
				'restore_post'      => $restore_post,
				'duplicate_post'    => $duplicate_post,
				'revision_post'     => $revision_post,
				'revision'          => $revision,
				'attachment'        => $attachment,
				'delete_attachment' => $delete_attachment,
				'term'              => (int) $term['term_id'],
				'term_update'       => (int) $term_update['term_id'],
				'term_delete'       => (int) $term_delete['term_id'],
				'tag'               => (int) $tag['term_id'],
				'comment'           => $parent_comment,
				'pending_comment'   => $pending_comment,
				'bulk_comment_a'    => $bulk_comment_a,
				'bulk_comment_b'    => $bulk_comment_b,
				'spam_comment'      => $spam_comment,
			);
			$arguments              = $this->tool_arguments( $targets, $suffix );
			$registry               = $this->plugin_registry();
			$request_scope          = $this->booted_request( $registry );
			$request_scope->context = $context;
			$names                  = $registry->names();
			self::assertCount( self::TOOL_COUNT, $names, 'The reviewed catalog must contain exactly fifty tools.' );
			$envelope_names = array_merge( SafeMcpEnvelope::REVIEWED_EDITORIAL_SYSTEM_OPERATIONS, SafeMcpEnvelope::OWN_PROFILE_OPERATIONS );
			sort( $envelope_names, SORT_STRING );
			sort( $names, SORT_STRING );
			self::assertSame( $envelope_names, $names, 'The registered tools must match the reviewed envelope.' );
			self::assertSame( array(), array_diff( $names, array_keys( $arguments ) ), 'Every registered tool needs fixture arguments.' );
			foreach ( $registry->all() as $definition ) {
				self::assertTrue( $registry->allowed( $definition ), $definition->descriptor()->name . ' must be permitted for the fixture context.' );
			}
			$this->http_calls = array();
			$started          = array();
			$listener         = static function ( string $name ) use ( &$started ): void {
				$started[] = $name;
			};
			add_action( 'xnetvn_agent_hub_wp_tool_started', $listener, 10, 1 );
			try {
				$this->phase = 'tools';
				foreach ( $names as $name ) {
					$this->tool = $name;
					$definition = $registry->get( $name );
					self::assertNotNull( $definition, $name . ' must have a definition.' );
					$valid = rest_validate_value_from_schema( $arguments[ $name ], $definition->input_schema() );
					self::assertTrue( true === $valid, $name . ' fixture arguments must be schema-valid: ' . ( is_wp_error( $valid ) ? $valid->get_error_message() : '' ) );
					$result = $registry->execute( $name, $arguments[ $name ] );
					if ( is_wp_error( $result ) ) {
						self::assertNotSame( 'ability_invalid_input', $result->get_error_code(), $name . ' must pass core schema validation.' );
						self::assertNotSame( 'xnetvn_agent_hub_wp_tool_unavailable', $result->get_error_code(), $name . ' must be permitted by policy.' );
					}
				}
				$this->phase = 'admin';
				$this->tool  = null;
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
				$pages = new Pages( XNETVN_AGENT_HUB_WP_FILE, new WpSiteSettings(), $registry );
				wp_set_current_user( $admin );
				foreach ( array( 'overview', 'keys', 'activity', 'tools', 'settings', 'help' ) as $view ) {
					ob_start();
					try {
						$pages->render( $view );
					} finally {
						ob_end_clean();
					}
				}
				$owner = get_userdata( $editor );
				self::assertInstanceOf( \WP_User::class, $owner );
				wp_set_current_user( $editor );
				ob_start();
				try {
					$pages->profile( $owner );
				} finally {
					ob_end_clean();
				}
				$this->phase = 'cron';
				foreach ( array( Retention::HOOK, Retention::CONTINUE_HOOK, Notifications::HOOK, Notifications::BATCH_HOOK ) as $hook ) {
					self::assertNotFalse( has_action( $hook ), $hook . ' must be registered by the booted plugin.' );
				}
				do_action( Retention::HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Exercise the plugin-owned cron hook.
				do_action( Retention::CONTINUE_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Exercise the plugin-owned cron hook.
				do_action( Notifications::HOOK, 1 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Exercise the plugin-owned cron hook.
				do_action( Notifications::BATCH_HOOK, 1 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Exercise the plugin-owned cron hook.
			} finally {
				remove_action( 'xnetvn_agent_hub_wp_tool_started', $listener, 10 );
			}
			self::assertSame( array(), array_values( array_diff( $names, array_unique( $started ) ) ), 'Every reviewed tool must reach dispatch.' );
			$embed_attempts = array_filter(
				$this->http_calls,
				static function ( array $call ): bool {
					return 'tools' === $call['phase'] && 'xnetvn/get-post' === $call['tool'];
				}
			);
			self::assertNotEmpty( $embed_attempts, 'The published post with an embed URL must attempt an oEmbed HTTP request during get-post.' );
			$allowed_dispatch = array(
				'src/Abilities/RestBackedAbility.php:rest_do_request',
				'src/Abilities/RestBackedAbility.php:send',
				'src/Abilities/Packs/Content/ContentOperations.php:dispatch',
				'src/Abilities/Packs/Content/ContentPack.php:execute',
				'src/Abilities/AbilityDefinition.php:XNetVN\AgentHubWP\Abilities\Packs\Content\ContentPack::{closure}',
				'src/Abilities/Registry.php:execute',
				'src/Abilities/Registry.php:XNetVN\AgentHubWP\Abilities\Registry::{closure}',
				'src/Abilities/Registry.php:invoke',
			);
			$plugin_any       = 0;
			$plugin_origin    = 0;
			$allowed_embed    = 0;
			$unexpected       = array();
			$stacks           = array();
			foreach ( $this->http_calls as $call ) {
				if ( $call['plugin_origin'] ) {
					++$plugin_origin;
				}
				if ( ! $call['plugin_any'] ) {
					continue;
				}
				++$plugin_any;
				$pairs = array();
				foreach ( $call['plugin_frames'] as $frame ) {
					$parts   = explode( ':', $frame, 3 );
					$pairs[] = ( $parts[0] ?? '' ) . ':' . ( $parts[2] ?? '' );
				}
				$unknown  = array_values( array_diff( $pairs, $allowed_dispatch ) );
				$entry    = $call['phase'] . ':' . ( $call['tool'] ?? '-' ) . ' origin=' . $call['origin_frame'] . '@' . $call['origin_file'] . ' plugin=' . implode( '|', $call['plugin_frames'] );
				$stacks[] = $entry;
				$allowed  = 'tools' === $call['phase']
					&& 'xnetvn/get-post' === $call['tool']
					&& 'wp_safe_remote_get' === $call['origin_frame']
					&& true === $call['origin_from_core']
					&& in_array( 'src/Abilities/RestBackedAbility.php:rest_do_request', $pairs, true )
					&& array() === $unknown;
				if ( $allowed ) {
					++$allowed_embed;
				} else {
					$unexpected[] = $entry;
				}
			}
			self::assertSame(
				0,
				$plugin_origin,
				sprintf(
					'HTTP calls initiated by plugin production code must be 0 (plugin_origin=%d plugin_any=%d total=%d stacks=%s).',
					$plugin_origin,
					$plugin_any,
					count( $this->http_calls ),
					implode( ';', $stacks )
				)
			);
			self::assertSame(
				array(),
				$unexpected,
				sprintf(
					'Only the WordPress core oEmbed call in the get-post embed case may contain plugin code in the stack (plugin_any=%d allowed_embed=%d total=%d unexpected=%s stacks=%s).',
					$plugin_any,
					$allowed_embed,
					count( $this->http_calls ),
					implode( ';', $unexpected ),
					implode( ';', $stacks )
				)
			);
		} finally {
			remove_filter( 'pre_http_request', $counter, 10 );
			if ( null !== $request_scope ) {
				$request_scope->reset();
			}
			wp_set_current_user( 0 );
		}
	}

	/**
	 * A fresh install refuses a valid key until an administrator enables the server.
	 */
	public function test_new_install_refuses_until_enabled(): void {
		global $wpdb;
		delete_option( WpSiteSettings::OPTION );
		$missing = new \stdClass();
		self::assertSame( $missing, get_option( WpSiteSettings::OPTION, $missing ), 'A fresh install must not store settings.' );
		$clock = new SystemClock();
		( new Migrator( $wpdb, $clock ) )->migrate();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys' ) );
		$editor = self::factory()->user->create(
			array(
				'role'      => 'editor',
				'user_pass' => 'Fixture-only-password-93',
			)
		);
		wp_set_current_user( $editor );
		$settings = new WpSiteSettings();
		self::assertFalse( $settings->get( 'enabled' ), 'A fresh install ships disabled.' );
		$request = new RequestScope();
		$catalog = $this->fixture_registry( $request, $settings );
		$keys    = new WpdbKeyRepository( $wpdb, $clock );
		$service = new KeyService( $keys, new PepperStore(), new KeyGenerator(), $settings, $catalog, new SlidingWindowLimiter( new WpBucketStore( $wpdb ), $clock ), new WpOwnerLock( $wpdb ), $clock );
		$issued  = $service->create(
			$editor,
			array(
				'name'            => 'Fresh install key',
				'tier_max'        => 'read',
				'toolsets'        => array( 'content' ),
				'expires_in_days' => 30,
			)
		);
		self::assertNotWPError( $issued, 'A valid key must be creatable before the server is enabled.' );
		$context          = new AuthContext( $issued->key, str_repeat( 'a', 16 ) );
		$request->context = $context;
		$definition       = $catalog->get( 'xnetvn/get-site-info' );
		self::assertNotNull( $definition );
		$refusal = ( new Policy( new WpSiteSettings() ) )->evaluate( $definition->descriptor(), $context, 'http' );
		self::assertFalse( $refusal->allowed, 'A fresh install must refuse the key.' );
		self::assertSame( 'site_disabled', $refusal->reason, 'The fresh-install refusal must come from the disabled server.' );
		self::assertWPError( $catalog->execute( 'xnetvn/get-site-info', array() ), 'The MCP call must be refused before enabling.' );
		( new WpSiteSettings() )->update( array( 'enabled' => true ) );
		$enabled_request          = new RequestScope();
		$enabled_request->context = $context;
		$enabled_catalog          = $this->fixture_registry( $enabled_request, new WpSiteSettings() );
		$enabled_definition       = $enabled_catalog->get( 'xnetvn/get-site-info' );
		self::assertNotNull( $enabled_definition );
		self::assertTrue( ( new Policy( new WpSiteSettings() ) )->evaluate( $enabled_definition->descriptor(), $context, 'http' )->allowed, 'Enabling the server must permit the valid key.' );
		$answer = $enabled_definition->execute( array() );
		self::assertIsArray( $answer, 'The MCP call must be answered after enabling.' );
		self::assertArrayHasKey( 'wp_version', $answer );
	}

	/**
	 * The shipped write ceiling refuses a key requesting permanent deletion.
	 */
	public function test_default_ceiling_refuses_destructive_key(): void {
		global $wpdb;
		delete_option( WpSiteSettings::OPTION );
		$settings = new WpSiteSettings();
		self::assertSame( 'write', $settings->get( 'tier_ceiling' ), 'A fresh install ships the write ceiling.' );
		$clock = new SystemClock();
		( new Migrator( $wpdb, $clock ) )->migrate();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys' ) );
		$editor = self::factory()->user->create(
			array(
				'role'      => 'editor',
				'user_pass' => 'Fixture-only-password-93',
			)
		);
		wp_set_current_user( $editor );
		$request = new RequestScope();
		$catalog = $this->fixture_registry( $request, $settings );
		$service = new KeyService( new WpdbKeyRepository( $wpdb, $clock ), new PepperStore(), new KeyGenerator(), $settings, $catalog, new SlidingWindowLimiter( new WpBucketStore( $wpdb ), $clock ), new WpOwnerLock( $wpdb ), $clock );
		$result  = $service->create(
			$editor,
			array(
				'name'             => 'Destructive key',
				'tier_max'         => 'destructive',
				'toolsets'         => array( 'content' ),
				'expires_in_days'  => 30,
				'current_password' => 'Fixture-only-password-93',
			)
		);
		self::assertWPError( $result, 'The default ceiling must refuse a destructive key.' );
		self::assertSame( 'xnetvn_agent_hub_wp_forbidden', $result->get_error_code() );
		$repository = new WpdbKeyRepository( $wpdb, $clock );
		self::assertSame( array(), $repository->list_all() );
	}
}
