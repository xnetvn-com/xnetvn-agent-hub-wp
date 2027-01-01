<?php
/**
 * Keys page and profile rendering.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Unit\Admin;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test-only WordPress doubles must live beside the test.

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use XNetVN\AgentHubWP\Admin\Pages;
use XNetVN\AgentHubWP\Auth\Capabilities;
use XNetVN\AgentHubWP\Contracts\AbilityCatalog;
use XNetVN\AgentHubWP\Persistence\WpSiteSettings;

/** Minimal user double for the standalone page render. */
final class KeysPageUser {
	/** User identity.
	 *
	 * @var int
	 */
	public int $ID;
	/** Role slugs.
	 *
	 * @var array<string>
	 */
	public array $roles;
	/** Direct capabilities.
	 *
	 * @var array<string,bool>
	 */
	public array $caps;

	/**
	 * Bind the fixture identity.
	 *
	 * @param int                $id Identity.
	 * @param array<string>      $roles Roles.
	 * @param array<string,bool> $caps Direct capabilities.
	 */
	public function __construct( int $id, array $roles, array $caps = array() ) {
		$this->ID    = $id;
		$this->roles = $roles;
		$this->caps  = $caps;
	}
}

/** Minimal role registry double. */
final class KeysPageRoles {
	/** Role definitions.
	 *
	 * @var array<string,mixed>
	 */
	public array $roles;

	/**
	 * Bind role definitions.
	 *
	 * @param array<string,mixed> $roles Roles.
	 */
	public function __construct( array $roles ) {
		$this->roles = $roles;
	}
}

/** Verifies the Keys page, the profile and the script payload without a live WordPress installation. */
final class KeysPageTest extends TestCase {

	/** Current user identity.
	 *
	 * @var int
	 */
	private int $current = 1;
	/** User fixtures keyed by identity.
	 *
	 * @var array<int,KeysPageUser>
	 */
	private array $users = array();
	/** Effective capabilities keyed by identity.
	 *
	 * @var array<int,array<string>>
	 */
	private array $effective = array();
	/** Role registry returned by wp_roles().
	 *
	 * @var KeysPageRoles
	 */
	private KeysPageRoles $roles;
	/** Stored option array returned by get_option().
	 *
	 * @var array<string,mixed>
	 */
	private array $settings = array();
	/** Localized script payloads keyed by object name.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $localized = array();
	/** Nonce action recorded by wp_create_nonce().
	 *
	 * @var string
	 */
	private string $nonce_action = '';
	/** Every nonce action requested during one test.
	 *
	 * @var array<string>
	 */
	private array $nonce_actions = array();
	/** Nonce field names emitted on the profile.
	 *
	 * @var array<string>
	 */
	private array $nonce_fields = array();

	/** Prepare the WordPress function doubles and the local class aliases. */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		if ( ! defined( 'XNETVN_AGENT_HUB_WP_VERSION' ) ) {
			define( 'XNETVN_AGENT_HUB_WP_VERSION', '1.0.0' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Plugin constant in a standalone render test.
		}
		if ( ! defined( 'DAY_IN_SECONDS' ) ) {
			define( 'DAY_IN_SECONDS', 86400 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core time constant in a standalone test.
			define( 'HOUR_IN_SECONDS', 3600 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core time constant in a standalone test.
		}
		if ( ! class_exists( 'WP_User', false ) ) {
			class_alias( KeysPageUser::class, 'WP_User' );
		}
		if ( ! class_exists( 'WP_Roles', false ) ) {
			class_alias( KeysPageRoles::class, 'WP_Roles' );
		}
		$this->localized     = array();
		$this->nonce_fields  = array();
		$this->nonce_action  = '';
		$this->nonce_actions = array();
		$this->settings      = WpSiteSettings::DEFAULTS;
		$this->roles         = new KeysPageRoles(
			array(
				'administrator' => array(
					'capabilities' => array(
						'manage_options' => true,
						'edit_posts'     => true,
					),
				),
				'editor'        => array(
					'capabilities' => array(
						'edit_posts'      => true,
						'delete_posts'    => true,
						'unfiltered_html' => true,
					),
				),
				'subscriber'    => array( 'capabilities' => array( 'read' => true ) ),
			)
		);
		$this->users         = array(
			1 => new KeysPageUser( 1, array( 'administrator' ), array( 'manage_options' => true ) ),
			9 => new KeysPageUser( 9, array( 'editor' ), array() ),
			5 => new KeysPageUser( 5, array( 'subscriber' ), array() ),
		);
		$this->effective     = array(
			1 => array( Capabilities::MANAGE, Capabilities::USE, 'create_users', 'delete_posts', 'edit_posts' ),
			9 => array( Capabilities::USE, 'delete_posts', 'edit_posts' ),
			5 => array(),
		);
		$this->stub_wordpress();
	}

	/** Remove every function substitute. */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * The Keys page keeps one heading, one navigation and unique element ids.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_keys_page_structure_and_protected_notice(): void {
		$html = $this->render_keys();
		self::assertSame( 1, substr_count( $html, 'data-view="keys"' ), 'one mount root' );
		self::assertStringContainsString( 'class="xnetvn-agent-hub" data-view="keys" data-all="1" data-user-id="1" aria-busy="false"', $html );
		self::assertStringContainsString( '<noscript>', $html );
		self::assertStringContainsString( 'Enable JavaScript', $html );
		self::assertSame( 0, substr_count( $html, '<h1>' ), 'the shell heading is rendered by the built bundle' );
		self::assertSame( 0, substr_count( $html, '<nav' ), 'the shell navigation is rendered by the built bundle' );
		self::assertSame( 0, substr_count( $html, '<dialog' ), 'the dialogs are rendered by the built bundle' );
		self::assertSame( 0, substr_count( $html, 'role="tab"' ), 'one kind of key needs no tabs' );
		self::assertStringEndsWith( '</div></div>', $html, 'the page and the mount root close' );
	}

	/**
	 * A denied profile shows only the notice while an eligible owner keeps the keys.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_profiles_fail_closed_for_protected_accounts_only(): void {
		$this->current = 1;
		ob_start();
		$this->pages()->profile( $this->users[1] );
		$admin = (string) ob_get_clean();
		self::assertSame( 1, substr_count( $admin, '<h2>' ), 'one protected heading' );
		self::assertSame( 1, substr_count( $admin, 'data-protected-personal-notice' ), 'one protected notice' );
		self::assertStringContainsString( 'Administrators cannot hold a key', $admin, 'the refusal reason stays' );
		self::assertStringContainsString( 'https://example.test/wp-admin/user-new.php', $admin, 'an account manager gets the account link' );
		self::assertSame( 1, substr_count( $admin, 'user-new.php' ), 'one account link' );
		self::assertSame( 0, substr_count( $admin, 'data-view="keys"' ), 'no personal key section' );
		self::assertSame( 0, substr_count( $admin, '<dialog' ), 'no personal dialogs' );
		self::assertSame( 0, substr_count( $admin, 'xnetvn_agent_hub_wp_notifications' ), 'no notification nonce or checkbox in the markup' );

		$this->current = 9;
		ob_start();
		$this->pages()->profile( $this->users[9] );
		$editor = (string) ob_get_clean();
		self::assertStringContainsString( 'class="xnetvn-agent-hub" data-view="keys" data-all="0" data-user-id="9" aria-busy="false"', $editor, 'an eligible editor keeps the personal keys' );
		self::assertStringContainsString( '<noscript>', $editor, 'the no-JavaScript message stays' );
		self::assertStringNotContainsString( '<dialog', $editor, 'the personal dialogs are rendered by the built bundle' );
		self::assertStringNotContainsString( 'xnetvn_agent_hub_wp_notifications', $editor, 'the notification preference comes from the localized config' );
		self::assertStringNotContainsString( 'user-new.php', $editor, 'no account link for an eligible editor' );
		self::assertSame( 0, substr_count( $editor, 'data-protected-personal-notice' ), 'no notice for an eligible owner' );

		$this->current = 5;
		ob_start();
		$this->pages()->profile( $this->users[5] );
		self::assertSame( '', (string) ob_get_clean(), 'a subscriber still renders nothing' );
	}

	/**
	 * WordPress builds the hook prefix from the translated menu title, so any prefix
	 * must still load the script of the view.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_translated_menu_hook_still_loads_the_view_script(): void {
		$this->current = 9;
		$this->pages()->assets( 'viet-agent-hub_page_xnetvn-agent-hub-wp-keys' );
		self::assertArrayHasKey( 'xnetvnAgentHubConfig', $this->localized );
	}

	/**
	 * The localized script payload carries no credential.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_localized_config_has_no_secrets(): void {
		$this->current = 9;
		$this->pages()->assets( 'profile.php' );
		self::assertArrayHasKey( 'xnetvnAgentHubConfig', $this->localized );
		$config = $this->localized['xnetvnAgentHubConfig'];
		self::assertContains( 'wp_rest', $this->nonce_actions, 'the script keeps the wp_rest nonce' );
		self::assertContains( 'xnetvn_agent_hub_wp_notifications', $this->nonce_actions, 'the preference keeps its own nonce' );
		self::assertSame( 'test-nonce', $config['nonce'] );
		self::assertSame( array( 'adminUrl', 'endpoint', 'keys', 'namespace', 'nonce', 'notifications', 'userId', 'usersUrl' ), $this->sorted_keys( $config ) );
		self::assertTrue( $config['keys']['eligible'] );
		self::assertSame( array( 'system' ), $config['keys']['allowedToolsets'] );
		self::assertSame( array(), $config['keys']['abilityNames'] );
		self::assertTrue( $config['notifications']['enabled'] );
		self::assertSame( 'xnetvn_agent_hub_wp_notifications', $config['notifications']['name'] );
		self::assertSame( 'xnetvn_agent_hub_wp_notifications_nonce', $config['notifications']['nonceName'] );
		self::assertSame( 'test-nonce', $config['notifications']['nonce'] );
		$flat = strtolower( (string) json_encode( $config ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Localized script payload under test.
		foreach ( array( 'bearer', 'secret', 'password', 'xnv_', 'xns_' ) as $needle ) {
			self::assertStringNotContainsString( $needle, $flat, "the localized config never carries {$needle}" );
		}
	}

	/**
	 * The address of the Users list reaches only a user who may open it.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_users_list_address_needs_the_list_users_capability(): void {
		$this->pages()->assets( 'toplevel_page_xnetvn-agent-hub-wp' );
		self::assertSame( '', $this->localized['xnetvnAgentHubConfig']['usersUrl'] );
		$this->effective[1][] = 'list_users';
		$this->pages()->assets( 'toplevel_page_xnetvn-agent-hub-wp' );
		self::assertSame( 'https://example.test/wp-admin/users.php', $this->localized['xnetvnAgentHubConfig']['usersUrl'] );
	}

	/**
	 * The React admin sources and bundle keep the reviewed guardrails.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_admin_script_keeps_single_copy_helper_and_no_mcp_route(): void {
		$sources = '';
		foreach ( (array) glob( dirname( __DIR__, 3 ) . '/resources/admin/*.js' ) as $file ) {
			if ( str_ends_with( (string) $file, '.test.js' ) ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned React sources.
			$sources .= (string) file_get_contents( (string) $file );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned built bundle.
		$bundle = file_get_contents( dirname( __DIR__, 3 ) . '/assets/admin/index.js' );
		self::assertIsString( $bundle );
		self::assertSame( 1, substr_count( $sources, 'function copyReadonlyValue' ), 'one copy helper definition' );
		self::assertSame( 0, preg_match( "/request\\(\\s*'\\/mcp/", $sources ), 'the admin screens never call the MCP route' );
		self::assertSame( 1, substr_count( $sources, "Authorization: 'Bearer redacted'" ), 'one diagnostics placeholder' );
		self::assertSame( 0, preg_match( '/localStorage|sessionStorage|indexedDB|document\.cookie/', $sources ), 'no browser storage' );
		self::assertSame( 1, substr_count( $bundle, 'Bearer redacted' ), 'one diagnostics placeholder in the bundle' );
		self::assertSame( 0, preg_match( '/localStorage|sessionStorage|indexedDB|document\.cookie/', $bundle ), 'no browser storage in the bundle' );
	}

	/**
	 * Render the Keys page for the current actor.
	 *
	 * @return string Rendered markup.
	 */
	private function render_keys(): string {
		ob_start();
		$this->pages()->render( 'keys' );
		return (string) ob_get_clean();
	}

	/**
	 * Build the page provider with the published three-argument constructor.
	 *
	 * @return Pages
	 */
	private function pages(): Pages {
		$catalog = $this->createMock( AbilityCatalog::class );
		$catalog->method( 'all' )->willReturn( array() );
		return new Pages( dirname( __DIR__, 3 ) . '/xnetvn-agent-hub-wp.php', new WpSiteSettings(), $catalog );
	}

	/**
	 * Sort associative keys for stable comparison.
	 *
	 * @param array<string,mixed> $value Associative array.
	 * @return array<string>
	 */
	private function sorted_keys( array $value ): array {
		$keys = array_keys( $value );
		sort( $keys );
		return $keys;
	}

	/** Install every WordPress function double the render paths need. */
	private function stub_wordpress(): void {
		Functions\when( 'get_option' )->alias( fn(): array => $this->settings );
		Functions\when( 'get_userdata' )->alias( fn( int $id ): mixed => $this->users[ $id ] ?? false );
		Functions\when( 'wp_roles' )->alias( fn(): KeysPageRoles => $this->roles );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'is_super_admin' )->justReturn( false );
		Functions\when( 'apply_filters' )->alias( static fn( string $tag, mixed $value ): mixed => $value );
		Functions\when( 'get_current_user_id' )->alias( fn(): int => $this->current );
		Functions\when( 'current_user_can' )->alias( fn( string $capability ): bool => in_array( $capability, $this->effective[ $this->current ] ?? array(), true ) );
		Functions\when( 'user_can' )->alias(
			function ( mixed $subject, string $capability ): bool {
				$id = is_object( $subject ) ? (int) $subject->ID : (int) $subject;
				return in_array( $capability, $this->effective[ $id ] ?? array(), true );
			}
		);
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'wp_create_nonce' )->alias(
			function ( string $action ): string {
				$this->nonce_action    = $action;
				$this->nonce_actions[] = $action;
				return 'test-nonce';
			}
		);
		Functions\when( 'wp_nonce_field' )->alias(
			function ( mixed $action = -1, string $name = '_wpnonce' ): void {
				$this->nonce_fields[] = $name;
				echo '<input type="hidden" name="' . htmlspecialchars( $name, ENT_QUOTES, 'UTF-8' ) . '" value="test-nonce">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test double emits escaped markup.
			}
		);
		Functions\when( 'checked' )->alias(
			static function ( mixed $checked, mixed $current = true ): string {
				return $checked === $current ? " checked='checked'" : '';
			}
		);
		Functions\when( 'selected' )->alias(
			static function ( mixed $selected, mixed $current = true ): string {
				return $selected === $current ? " selected='selected'" : '';
			}
		);
		Functions\when( 'disabled' )->alias(
			static function ( mixed $disabled, mixed $current = true ): string {
				return $disabled === $current ? " disabled='disabled'" : '';
			}
		);
		Functions\when( 'esc_html' )->alias( static fn( mixed $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ) );
		Functions\when( 'esc_attr' )->alias( static fn( mixed $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ) );
		Functions\when( 'esc_textarea' )->alias( static fn( mixed $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ) );
		Functions\when( 'esc_url' )->returnArg( 1 );
		Functions\when( 'esc_url_raw' )->returnArg( 1 );
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'esc_attr__' )->returnArg( 1 );
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'rest_url' )->alias( static fn( string $path = '' ): string => 'https://example.test/wp-json/' . $path );
		Functions\when( 'plugin_dir_path' )->alias( static fn( string $file ): string => dirname( $file ) . '/' );
		Functions\when( 'plugins_url' )->alias( static fn( string $path ): string => 'https://example.test/plugin/' . $path );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_set_script_translations' )->justReturn( null );
		Functions\when( 'wp_localize_script' )->alias(
			function ( string $handle, string $object_name, array $data ): void {
				$this->localized[ $object_name ] = $data;
			}
		);
	}
}
