<?php
/**
 * Account keys on password-protected posts and special pages.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Integration;

use DateTimeImmutable;
use WP_UnitTestCase;
use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Domain\ApiKey;
use XNetVN\AgentHubWP\Domain\AuthContext;
use XNetVN\AgentHubWP\Domain\KeyId;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Http\RequestScope;
use XNetVN\AgentHubWP\Persistence\WpSiteSettings;

/**
 * A key may do what core lets its owner do, and no more.
 *
 * The expected results below come from the core REST permission checks and
 * capability mapping that the same user meets, not from observed results.
 */
final class ProtectedContentAccessTest extends WP_UnitTestCase {
	/** Fixed one-pixel PNG payload, never executable code. */
	private const PIXEL_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aF9sAAAAASUVORK5CYII=';

	/** Core itself rejects the request as invalid. */
	private const BAD = 'invalid';
	/** Allowed and the result names or changes the target. */
	private const OK = 'ok';
	/** Refused by a permission check. */
	private const NO = 'no';
	/** The tool does not apply to this post type. */
	private const NA = 'na';
	/** Permission passed, the object is in the wrong state for the tool. */
	private const ST = 'state';
	/** Allowed, and the target is not part of the result. */
	private const NONE = 'absent';

	/** Targets: a protected post, then the front page, the posts page and the privacy page. */
	private const TARGETS = array( 'protected', 'front', 'posts', 'privacy' );

	/**
	 * Expected result per tool: for each target the editor, then the non-owning author.
	 * A string instead of a list is the reason why the tool takes no existing post.
	 *
	 * @var array<string,string|array<int,array<int,string>>>
	 */
	private const CASES = array(
		'list-post-types'        => 'Lists post types; takes no post.',
		'list-post-statuses'     => 'Lists statuses; takes no post.',
		'create-post'            => 'Creates a new post; takes no existing post and cannot set a password.',
		'list-posts'             => array( array( self::OK, self::OK ), array( self::OK, self::OK ), array( self::OK, self::OK ), array( self::OK, self::OK ) ),
		'get-post'               => array( array( self::OK, self::OK ), array( self::OK, self::OK ), array( self::OK, self::OK ), array( self::OK, self::OK ) ),
		'update-post'            => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
		// Core maps delete_post on the front and posts page to manage_options.
		'trash-post'             => array( array( self::OK, self::NO ), array( self::NO, self::NO ), array( self::NO, self::NO ), array( self::NO, self::NO ) ),
		'delete-post'            => array( array( self::OK, self::NO ), array( self::NO, self::NO ), array( self::NO, self::NO ), array( self::NO, self::NO ) ),
		'restore-post'           => array( array( self::ST, self::NO ), array( self::ST, self::NO ), array( self::ST, self::NO ), array( self::NO, self::NO ) ),
		'duplicate-post'         => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
		'bulk-update-posts'      => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
		'list-revisions'         => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
		'get-revision'           => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
		'restore-revision'       => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
		'set-featured-media'     => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
		// Core refuses a sticky protected post; only the post type "post" can be sticky.
		'stick-post'             => array( array( self::BAD, self::NO ), array( self::NA, self::NA ), array( self::NA, self::NA ), array( self::NA, self::NA ) ),
		'get-post-meta'          => array( array( self::OK, self::OK ), array( self::OK, self::OK ), array( self::OK, self::OK ), array( self::OK, self::OK ) ),
		'update-post-meta'       => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
		// Search covers only post types the user can edit, so an author does not find pages.
		'search-content'         => array( array( self::OK, self::OK ), array( self::OK, self::NONE ), array( self::OK, self::NONE ), array( self::OK, self::NONE ) ),
		// An author has no moderate_comments capability.
		'list-comments'          => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ) ),
		'get-comment'            => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ) ),
		'get-comment-counts'     => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
		'create-comment'         => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ) ),
		'reply-comment'          => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
		'update-comment'         => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
		'moderate-comment'       => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
		'bulk-moderate-comments' => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
		'delete-comment'         => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
		// Without the destructive opt-in every call must be refused; see purge_expectation().
		'purge-comments'         => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
		// Pages have no category taxonomy.
		'assign-post-terms'      => array( array( self::OK, self::NO ), array( self::NA, self::NA ), array( self::NA, self::NA ), array( self::NA, self::NA ) ),
		'bulk-assign-post-terms' => array( array( self::OK, self::NO ), array( self::NA, self::NA ), array( self::NA, self::NA ), array( self::NA, self::NA ) ),
		'upload-media-from-data' => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
		'update-media'           => array( array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::OK, self::NO ), array( self::NO, self::NO ) ),
	);

	/** Tools that only read. */
	private const READS = array( 'list-posts', 'get-post', 'list-revisions', 'get-revision', 'get-post-meta', 'search-content', 'list-comments', 'get-comment', 'get-comment-counts' );

	/** Media and term tools that take the target as their post. */
	private const OTHER_TOOLS = array( 'assign-post-terms', 'bulk-assign-post-terms', 'upload-media-from-data', 'update-media' );

	/**
	 * Fixture accounts.
	 *
	 * @var array{editor:int,author:int,owner:int}
	 */
	private array $users;

	/** Enable the site and register one public meta key. */
	public function set_up(): void {
		parent::set_up();
		( new WpSiteSettings() )->update(
			array(
				'enabled'      => true,
				'tier_ceiling' => 'destructive',
			)
		);
		foreach ( array( 'post', 'page' ) as $type ) {
			register_post_meta(
				$type,
				'p12_note',
				array(
					'type'         => 'string',
					'single'       => true,
					'show_in_rest' => true,
				)
			);
		}
		$this->users = array(
			'editor' => self::factory()->user->create( array( 'role' => 'editor' ) ),
			'author' => self::factory()->user->create( array( 'role' => 'author' ) ),
			'owner'  => self::factory()->user->create( array( 'role' => 'editor' ) ),
		);
	}

	/** Remove the meta keys and leave no current user. */
	public function tear_down(): void {
		foreach ( array( 'post', 'page' ) as $type ) {
			unregister_post_meta( $type, 'p12_note' );
		}
		$uploads = get_posts(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		foreach ( $uploads as $upload ) {
			if ( str_contains( (string) get_post_meta( $upload, '_wp_attached_file', true ), 'p12-upload' ) ) {
				wp_delete_attachment( $upload, true );
			}
		}
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** Reads of a protected post never return the password, and follow the table. */
	public function test_protected_post_reads(): void {
		$this->assert_cases( self::READS, array( 'protected' ) );
		foreach ( array( 'editor', 'author' ) as $key ) {
			$fixture = $this->fixture( 'protected', $key );
			$outcome = $this->run_tool( 'get-post', $fixture, $key, array( 'content_format' => 'raw' ) );
			// The editor may edit the post, so the raw body proves that the search for it works.
			self::assertSame( 'editor' === $key ? self::OK : self::NO, $outcome['result'], $key . ' ' . $outcome['detail'] );
			self::assertSame( 'editor' === $key, str_contains( $outcome['raw'], $fixture['canary'] ), $key );
		}
	}

	/** Writes on a protected post follow the table; a refused write changes nothing. */
	public function test_protected_post_writes(): void {
		$this->assert_cases( array_diff( $this->tools_with_cases(), self::READS ), array( 'protected' ) );
	}

	/** Front page, posts page and privacy page follow the core rules for the owner. */
	public function test_special_page_guards(): void {
		$this->assert_cases( $this->tools_with_cases(), array( 'front', 'posts', 'privacy' ) );
	}

	/** A new content or comment tool must get a row before this suite passes. */
	public function test_case_table_covers_every_tool(): void {
		$registry = $this->plugin_registry();
		$required = self::OTHER_TOOLS;
		foreach ( $registry->names() as $name ) {
			$definition = $registry->get( $name );
			self::assertNotNull( $definition );
			if ( in_array( $definition->descriptor()->toolset, array( 'content', 'comments' ), true ) ) {
				$required[] = substr( $name, strlen( 'xnetvn/' ) );
			}
		}
		sort( $required );
		$listed = array_keys( self::CASES );
		sort( $listed );
		self::assertSame( $required, $listed );
	}

	/**
	 * Tools that act on an existing post.
	 *
	 * @return array<int,string>
	 */
	private function tools_with_cases(): array {
		return array_keys( array_filter( self::CASES, 'is_array' ) );
	}

	/**
	 * Run every cell of the table for the given tools and targets.
	 *
	 * @param array<int|string,string> $tools Tools.
	 * @param array<int,string>        $targets Targets.
	 */
	private function assert_cases( array $tools, array $targets ): void {
		$wrong = array();
		$cells = 0;
		foreach ( $tools as $tool ) {
			foreach ( $targets as $target ) {
				foreach ( array( 'editor', 'author' ) as $column => $key ) {
					$expected = self::CASES[ $tool ][ (int) array_search( $target, self::TARGETS, true ) ][ $column ];
					if ( 'purge-comments' === $tool ) {
						$expected = $this->purge_expectation( $expected );
					}
					$label   = $tool . ' / ' . $target . ' / ' . $key;
					$fixture = $this->fixture( $target, $key );
					$before  = $this->snapshot( $fixture );
					$outcome = $this->run_tool( $tool, $fixture, $key );
					++$cells;
					if ( $outcome['result'] !== $expected ) {
						$wrong[] = $label . ': expected ' . $expected . ', got ' . $outcome['result'] . ' (' . $outcome['detail'] . ')';
					}
					if ( str_contains( $outcome['raw'], $fixture['password'] ) ) {
						$wrong[] = $label . ': the password is in the result';
					}
					// Core withholds a protected body from everybody in the view context.
					if ( 'protected' === $target && ( 'author' === $key || in_array( $tool, array( 'list-posts', 'get-post', 'search-content' ), true ) ) && str_contains( $outcome['raw'], $fixture['canary'] ) ) {
						$wrong[] = $label . ': the protected body is in the result';
					}
					if ( ! in_array( $tool, self::READS, true ) ) {
						$changed = $this->snapshot( $fixture ) !== $before;
						if ( self::OK !== $outcome['result'] && $changed ) {
							$wrong[] = $label . ': a refused call changed the target';
						}
						// A duplicate creates another post and leaves the target alone.
						if ( self::OK === $outcome['result'] && ! $changed && 'duplicate-post' !== $tool ) {
							$wrong[] = $label . ': an accepted write changed nothing';
						}
					}
					if ( self::NO === $expected || self::BAD === $expected ) {
						// The same call on an ordinary object proves that the tool works.
						$control = $this->control( $tool, $target, $key );
						if ( self::OK !== $control['result'] ) {
							$wrong[] = $label . ': control failed, ' . $control['result'] . ' (' . $control['detail'] . ')';
						}
					}
				}
			}
		}
		self::assertGreaterThan( 0, $cells );
		self::assertSame( array(), $wrong );
	}

	/**
	 * A permitted purge needs the explicit destructive opt-in of the suite.
	 *
	 * @param string $expected Table value.
	 * @return string
	 */
	private function purge_expectation( string $expected ): string {
		return XNETVN_AGENT_HUB_WP_TESTS_ALLOW_DESTRUCTIVE ? $expected : self::NO;
	}

	/**
	 * The positive control of a refused call. The author has no rights on pages or
	 * comments at all, so where an author cannot succeed the editor key makes it.
	 *
	 * @param string $tool Tool.
	 * @param string $target Refused target.
	 * @param string $key Key name.
	 * @return array{result:string,raw:string,detail:string}
	 */
	private function control( string $tool, string $target, string $key ): array {
		$object = 'protected' === $target ? 'post' : 'page';
		if ( 'author' === $key && ( 'page' === $object || self::NO === $this->expected_of_own_post( $tool ) ) ) {
			$key = 'editor';
		}
		if ( 'stick-post' === $tool ) {
			$object = 'post';
		}
		$fixture = $this->fixture( 'ordinary-' . $object, $key );
		if ( 'restore-post' === $tool ) {
			wp_trash_post( $fixture['post'] );
		}
		if ( 'purge-comments' === $tool && ! XNETVN_AGENT_HUB_WP_TESTS_ALLOW_DESTRUCTIVE ) {
			return array(
				'result' => self::OK,
				'raw'    => '',
				'detail' => 'no permitted purge without the opt-in',
			);
		}
		return $this->run_tool( $tool, $fixture, $key );
	}

	/**
	 * Whether an author can make this call at all on an own post.
	 *
	 * @param string $tool Tool.
	 * @return string
	 */
	private function expected_of_own_post( string $tool ): string {
		$row = self::CASES[ $tool ];
		// Comment tools need moderate_comments, which no author has; an author cannot make a post sticky.
		return is_array( $row ) && ( str_contains( $tool, 'comment' ) || 'stick-post' === $tool ) ? self::NO : self::OK;
	}

	/**
	 * Fresh objects for one cell.
	 *
	 * @param string $target Target kind.
	 * @param string $key Key name; an ordinary object belongs to this user.
	 * @return array{kind:string,post:int,type:string,password:string,title:string,comment:int,spam:int,media:int,revision:int,term:int,canary:string}
	 */
	private function fixture( string $target, string $key ): array {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$type     = in_array( $target, array( 'protected', 'ordinary-post' ), true ) ? 'post' : 'page';
		$password = 'p12pw-' . bin2hex( random_bytes( 8 ) );
		$title    = 'P12 target ' . bin2hex( random_bytes( 6 ) );
		$author   = str_starts_with( $target, 'ordinary-' ) ? $this->users[ $key ] : $this->users['owner'];
		$post     = self::factory()->post->create(
			array(
				'post_type'      => $type,
				'post_title'     => $title,
				'post_content'   => 'First body',
				'post_status'    => 'publish',
				'post_author'    => $author,
				'post_password'  => 'protected' === $target ? $password : '',
				'comment_status' => 'open',
			)
		);
		$canary   = 'p12body-' . bin2hex( random_bytes( 8 ) );
		foreach ( array( 'Second body', 'Current body ' . $canary ) as $body ) {
			wp_update_post(
				array(
					'ID'           => $post,
					'post_content' => $body,
				)
			);
		}
		$revisions = wp_get_post_revisions( $post );
		if ( 'front' === $target || 'posts' === $target ) {
			update_option( 'show_on_front', 'page' );
			update_option( 'front' === $target ? 'page_on_front' : 'page_for_posts', $post );
		}
		if ( 'privacy' === $target ) {
			update_option( 'wp_page_for_privacy_policy', $post );
		}
		$comment = array(
			'comment_post_ID'      => $post,
			'comment_content'      => 'P12 comment',
			'comment_author'       => 'Fixture commenter',
			'comment_author_email' => 'fixture-commenter@example.test',
		);
		$spam    = (int) wp_insert_comment( array( 'comment_approved' => 'spam' ) + $comment );
		$id      = (int) wp_insert_comment( array( 'comment_approved' => '1' ) + $comment );
		// An attachment of the calling user, so that only the parent decides an update.
		$media = self::factory()->attachment->create_object(
			'p12-pixel.png',
			0,
			array(
				'post_mime_type' => 'image/png',
				'post_author'    => $this->users[ $key ],
			)
		);
		$term  = self::factory()->category->create();
		wp_set_current_user( 0 );
		return array(
			'kind'     => $target,
			'post'     => $post,
			'type'     => $type,
			'password' => $password,
			'title'    => $title,
			'comment'  => $id,
			'spam'     => $spam,
			'media'    => $media,
			'revision' => (int) ( array_key_last( $revisions ) ?? 0 ),
			'canary'   => $canary,
			'term'     => $term,
		);
	}

	/**
	 * Everything a refused write must leave alone.
	 *
	 * @param array<string,mixed> $fixture Fixture.
	 * @return string
	 */
	private function snapshot( array $fixture ): string {
		clean_post_cache( $fixture['post'] );
		clean_comment_cache( array( $fixture['comment'], $fixture['spam'] ) );
		$post = get_post( $fixture['post'] );
		$rows = get_comments(
			array(
				'post_id' => $fixture['post'],
				'status'  => 'any',
				// A stable order: the purge cells move a comment date.
				'orderby' => 'comment_ID',
			)
		);
		$spam = get_comment( $fixture['spam'] );
		return (string) wp_json_encode(
			array(
				$post ? array( $post->post_title, $post->post_content, $post->post_status, $post->post_password ) : null,
				get_post_meta( $fixture['post'] ),
				get_option( 'sticky_posts' ),
				wp_get_object_terms( $fixture['post'], 'category', array( 'fields' => 'ids' ) ),
				array_map( static fn( object $row ): array => array( $row->comment_ID, $row->comment_content, $row->comment_approved ), $rows ),
				$spam ? $spam->comment_approved : null,
				get_post( $fixture['media'] )?->post_title,
				get_post( $fixture['media'] )?->post_parent,
				count(
					get_children(
						array(
							'post_parent' => $fixture['post'],
							'post_type'   => 'attachment',
						)
					)
				),
			)
		);
	}

	/**
	 * Arguments of one call.
	 *
	 * @param string              $tool Tool.
	 * @param array<string,mixed> $fixture Fixture.
	 * @return array<string,mixed>
	 */
	private function arguments( string $tool, array $fixture ): array {
		$id   = $fixture['post'];
		$type = array( 'post_type' => $fixture['type'] );
		return match ( $tool ) {
			'list-posts'             => $type + array(
				'search'   => $fixture['title'],
				'per_page' => 5,
			),
			'get-post', 'list-revisions', 'get-post-meta', 'trash-post', 'delete-post', 'restore-post', 'duplicate-post' => $type + array( 'id' => $id ),
			'update-post'            => $type + array(
				'id'    => $id,
				'title' => 'P12 changed',
			),
			'bulk-update-posts'      => $type + array(
				'ids'     => array( $id ),
				'changes' => array( 'status' => 'pending' ),
			),
			'get-revision', 'restore-revision' => $type + array(
				'id'          => $id,
				'revision_id' => $fixture['revision'],
			),
			'set-featured-media'     => $type + array(
				'id'       => $id,
				'media_id' => $fixture['media'],
			),
			'stick-post'             => $type + array(
				'id'     => $id,
				'sticky' => true,
			),
			'update-post-meta'       => $type + array(
				'id'     => $id,
				'values' => array( 'p12_note' => 'changed' ),
			),
			'search-content'         => array(
				'search'  => $fixture['title'],
				'subtype' => $fixture['type'],
			),
			'list-comments'          => array( 'post' => $id ),
			'get-comment'            => array( 'id' => $fixture['comment'] ),
			// Only a spam or trashed comment can be deleted for good.
			'delete-comment'         => array( 'id' => $fixture['spam'] ),
			'get-comment-counts'     => array( 'post' => $id ),
			'create-comment'         => array(
				'post'    => $id,
				'content' => 'P12 new comment',
			),
			'reply-comment'          => array(
				'parent_id' => $fixture['comment'],
				'content'   => 'P12 reply',
			),
			'update-comment'         => array(
				'id'      => $fixture['comment'],
				'content' => 'P12 changed comment',
			),
			'moderate-comment'       => array(
				'id'     => $fixture['comment'],
				'action' => 'hold',
			),
			'bulk-moderate-comments' => array(
				'ids'    => array( $fixture['comment'] ),
				'action' => 'hold',
			),
			'purge-comments'         => array(
				'status' => 'spam',
				'limit'  => 100,
				'before' => gmdate( 'Y-m-d\TH:i:s\Z', time() - HOUR_IN_SECONDS ),
			),
			'assign-post-terms'      => array(
				'post_id'  => $id,
				'taxonomy' => 'category',
				'term_ids' => array( $fixture['term'] ),
				'mode'     => 'append',
			),
			'bulk-assign-post-terms' => array(
				'post_ids' => array( $id ),
				'taxonomy' => 'category',
				'term_ids' => array( $fixture['term'] ),
				'mode'     => 'append',
			),
			'upload-media-from-data' => array(
				'post'        => $id,
				'filename'    => 'p12-upload.png',
				'mime_type'   => 'image/png',
				'data_base64' => self::PIXEL_BASE64,
			),
			'update-media'           => array(
				'id'    => $fixture['media'],
				'post'  => $id,
				'title' => 'P12 media',
			),
		};
	}

	/**
	 * Call one tool as the key of one user and classify the answer.
	 *
	 * @param string              $tool Tool.
	 * @param array<string,mixed> $fixture Fixture.
	 * @param string              $key Key name.
	 * @param array<string,mixed> $extra Arguments that replace the default ones.
	 * @return array{result:string,raw:string,detail:string}
	 */
	private function run_tool( string $tool, array $fixture, string $key, array $extra = array() ): array {
		if ( 'purge-comments' === $tool ) {
			// Only a caller that cannot purge runs it without the opt-in: another key would delete comments.
			if ( ! XNETVN_AGENT_HUB_WP_TESTS_ALLOW_DESTRUCTIVE && 'editor' === $key ) {
				return array(
					'result' => self::NO,
					'raw'    => '',
					'detail' => 'not executed without the opt-in',
				);
			}
			// The cutoff is exclusive and never in the future, so the comment must be older than it.
			wp_update_comment(
				array(
					'comment_ID'       => $fixture['spam'],
					'comment_date'     => wp_date( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
					'comment_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
				)
			);
		}
		$registry = $this->plugin_registry();
		$property = new \ReflectionProperty( Registry::class, 'request' );
		$request  = $property->getValue( $registry );
		self::assertInstanceOf( RequestScope::class, $request );
		wp_set_current_user( $this->users[ $key ] );
		$previous         = $request->context;
		$request->context = $this->context( $this->users[ $key ] );
		try {
			$result = $registry->execute( 'xnetvn/' . $tool, $extra + $this->arguments( $tool, $fixture ) );
		} finally {
			$request->context = $previous;
			wp_set_current_user( 0 );
		}
		if ( is_wp_error( $result ) ) {
			$code = (string) $result->get_error_code();
			self::assertNotSame( 'ability_invalid_input', $code, $tool . ' arguments must be schema-valid.' );
			$kind = match ( true ) {
				str_contains( $code, 'invalid_state' )         => self::ST,
				str_contains( $code, 'unsupported_operation' ) => self::NA,
				str_contains( $code, 'invalid_params' )        => self::BAD,
				$this->is_refusal( $code )                     => self::NO,
				default                                        => 'error',
			};
			return array(
				'result' => $kind,
				'raw'    => (string) wp_json_encode( array( $result->get_error_messages(), $result->get_error_data() ) ),
				'detail' => $code,
			);
		}
		$raw    = (string) wp_json_encode( $result );
		$data   = (array) json_decode( $raw, true );
		$answer = array(
			'result' => self::OK,
			'raw'    => $raw,
			'detail' => 'success',
		);
		if ( ! empty( $data['failed'] ) ) {
			$code             = (string) ( $data['failed'][0]['code'] ?? '' );
			$answer['result'] = match ( true ) {
				str_contains( $code, 'unsupported_operation' ) => self::NA,
				$this->is_refusal( $code )                     => self::NO,
				default                                        => 'error',
			};
			$answer['detail'] = $code;
		} elseif ( 'purge-comments' === $tool ) {
			// A purge that skipped the spam comment of the target was refused for it.
			clean_comment_cache( $fixture['spam'] );
			if ( null !== get_comment( $fixture['spam'] ) ) {
				$answer['result'] = (int) ( $data['skipped'] ?? 0 ) > 0 ? self::NO : 'kept';
				$answer['detail'] = 'skipped';
			}
		} elseif ( in_array( $tool, array( 'list-posts', 'search-content', 'list-comments' ), true ) ) {
			$wanted = 'list-comments' === $tool ? $fixture['comment'] : $fixture['post'];
			if ( ! in_array( $wanted, array_column( (array) ( $data['items'] ?? array() ), 'id' ), true ) ) {
				$answer['result'] = self::NONE;
				$answer['detail'] = 'target not listed';
			}
		}
		return $answer;
	}

	/**
	 * Only a permission refusal counts; any other failure is a wrong answer.
	 *
	 * @param string $code Error code.
	 * @return bool
	 */
	private function is_refusal( string $code ): bool {
		return str_ends_with( $code, 'forbidden' ) || str_ends_with( $code, 'tool_unavailable' );
	}

	/**
	 * A key with every toolset at the highest level, so only the owner limits it.
	 *
	 * @param int $owner Owner.
	 * @return AuthContext
	 */
	private function context( int $owner ): AuthContext {
		$scope = new Scope( RiskTier::Destructive, array( 'content', 'media', 'comments', 'taxonomy', 'users', 'system' ), array(), array(), array(), new DateTimeImmutable( '+1 day' ) );
		$key   = new ApiKey( 1, new KeyId( 'abcdefghijkl' ), $owner, 'Protected content fixture', $scope, new DateTimeImmutable() );
		return new AuthContext( $key, str_repeat( 'a', 16 ) );
	}

	/**
	 * The registry that the booted plugin registered with core.
	 *
	 * @return Registry
	 */
	private function plugin_registry(): Registry {
		wp_get_abilities();
		$callbacks = $GLOBALS['wp_filter']['wp_abilities_api_init']->callbacks ?? array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Read core hook state only.
		foreach ( $callbacks as $entries ) {
			foreach ( $entries as $entry ) {
				$callback = $entry['function'] ?? null;
				if ( is_array( $callback ) && $callback[0] instanceof Registry && 'register_abilities' === $callback[1] ) {
					return $callback[0];
				}
			}
		}
		self::fail( 'The booted plugin registry must be discoverable.' );
	}
}
