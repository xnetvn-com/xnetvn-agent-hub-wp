<?php
/**
 * Accessible profile/admin rendering and asset scope tests.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Tests\Integration;

use WP_UnitTestCase;
use XNetVN\AgentHubWP\Admin\Pages;
use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Abilities\DefinitionFactory;
use XNetVN\AgentHubWP\Abilities\SchemaBuilder;
use XNetVN\AgentHubWP\Abilities\OutputPipeline;
use XNetVN\AgentHubWP\Abilities\Packs\System\SystemPack;
use XNetVN\AgentHubWP\Http\RequestScope;
use XNetVN\AgentHubWP\Persistence\StorageException;
use XNetVN\AgentHubWP\Persistence\WpSiteSettings;
use XNetVN\AgentHubWP\Policy\Policy;

/** Checks output boundaries before browser flow tests are introduced. */
final class AdminPagesTest extends WP_UnitTestCase {
	/** Text that names the cause in the shared read-only notice. */
	private const CORRUPT_NOTICE = 'Stored settings are unavailable, so this screen is read-only.';

	/** Script and style handle of the built React admin shell. */
	private const APP_HANDLE = Pages::APP_HANDLE;

	/**
	 * Construct an independent page provider.
	 *
	 * @return Pages
	 */
	private function pages(): Pages {
		$settings = new WpSiteSettings();
		$registry = new Registry( new Policy( $settings ), new RequestScope(), new OutputPipeline( $settings ) );
		$registry->add_pack( new SystemPack( new DefinitionFactory(), $registry, new RequestScope(), new SchemaBuilder() ) );
		$registry->load_packs();
		return new Pages( dirname( __DIR__, 2 ) . '/xnetvn-agent-hub-wp.php', $settings, $registry );
	}

	/** Eligible users see labeled controls and a one-time dialog without a stored secret. */
	public function test_profile_render_and_subscriber_exclusion(): void {
		$owner = self::factory()->user->create_and_get( array( 'role' => 'editor' ) );
		wp_set_current_user( $owner->ID );
		ob_start();
		$this->pages()->profile( $owner );
		$html = ob_get_clean();
		self::assertStringContainsString( 'Agent Hub API Keys', $html );
		self::assertStringContainsString( 'class="xnetvn-agent-hub" data-view="keys" data-all="0" data-user-id="' . $owner->ID . '" aria-busy="false"', $html );
		self::assertStringContainsString( '<noscript>', $html );
		self::assertStringContainsString( 'Enable JavaScript', $html );
		self::assertStringNotContainsString( '<dialog', $html );
		self::assertStringNotContainsString( 'type="password"', $html );
		self::assertStringNotContainsString( '<form', $html );
		self::assertStringNotContainsString( 'xnv_', $html );
		$subscriber = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber->ID );
		ob_start();
		$this->pages()->profile( $subscriber );
		self::assertSame( '', ob_get_clean() );
	}

	/** Scripts are absent from unrelated administration pages and profiles use the built bundle. */
	public function test_assets_are_scoped_and_use_wordpress_dependencies(): void {
		$pages = $this->pages();
		wp_dequeue_script( self::APP_HANDLE );
		wp_deregister_script( self::APP_HANDLE );
		wp_dequeue_style( self::APP_HANDLE );
		wp_deregister_style( self::APP_HANDLE );
		$pages->assets( 'edit.php' );
		self::assertFalse( wp_script_is( self::APP_HANDLE, 'enqueued' ) );
		$pages->assets( 'profile.php' );
		self::assertTrue( wp_script_is( self::APP_HANDLE, 'enqueued' ) );
		self::assertTrue( wp_style_is( self::APP_HANDLE, 'enqueued' ) );
		self::assertSame( array( 'wp-components' ), wp_styles()->registered[ self::APP_HANDLE ]->deps );
		self::assertStringEndsWith( '/assets/admin/index.js', wp_scripts()->registered[ self::APP_HANDLE ]->src );
		self::assertStringEndsWith( '/assets/admin/index.css', wp_styles()->registered[ self::APP_HANDLE ]->src );
		wp_dequeue_script( self::APP_HANDLE );
		wp_dequeue_style( self::APP_HANDLE );
	}

	/** The built React bundle is enqueued only on the React shell screens with its generated dependencies. */
	public function test_react_screen_assets_use_the_built_bundle(): void {
		$pages = $this->pages();
		wp_dequeue_script( self::APP_HANDLE );
		wp_deregister_script( self::APP_HANDLE );
		wp_dequeue_style( self::APP_HANDLE );
		wp_deregister_style( self::APP_HANDLE );
		$pages->assets( 'edit.php' );
		self::assertFalse( wp_script_is( self::APP_HANDLE, 'enqueued' ) );
		$pages->assets( 'toplevel_page_xnetvn-agent-hub-wp' );
		self::assertTrue( wp_script_is( self::APP_HANDLE, 'enqueued' ) );
		self::assertTrue( wp_style_is( self::APP_HANDLE, 'enqueued' ) );
		$asset = include dirname( __DIR__, 2 ) . '/assets/admin/index.asset.php';
		self::assertSame( $asset['dependencies'], wp_scripts()->registered[ self::APP_HANDLE ]->deps );
		self::assertSame( $asset['version'], wp_scripts()->registered[ self::APP_HANDLE ]->ver );
		self::assertStringEndsWith( '/assets/admin/index.js', wp_scripts()->registered[ self::APP_HANDLE ]->src );
		self::assertStringEndsWith( '/assets/admin/index.css', wp_styles()->registered[ self::APP_HANDLE ]->src );
		$localized = wp_scripts()->get_data( self::APP_HANDLE, 'data' );
		self::assertIsString( $localized );
		self::assertStringContainsString( 'xnetvnAgentHubConfig', $localized );
		self::assertStringContainsString( 'adminUrl', $localized );
		self::assertStringContainsString( 'endpoint', $localized );
		self::assertStringNotContainsString( 'xnv_', $localized );
		wp_dequeue_script( self::APP_HANDLE );
		wp_dequeue_style( self::APP_HANDLE );
	}

	/** Every generated dependency file lists only registered WordPress script handles. */
	public function test_generated_script_handles_are_registered(): void {
		$files = glob( dirname( __DIR__, 2 ) . '/assets/admin/*.asset.php' );
		self::assertIsArray( $files );
		self::assertNotEmpty( $files, 'at least one generated dependency file exists' );
		foreach ( $files as $file ) {
			$asset = include $file;
			self::assertIsArray( $asset, basename( $file ) . ' returns an array' );
			self::assertArrayHasKey( 'dependencies', $asset, basename( $file ) . ' lists dependencies' );
			self::assertIsArray( $asset['dependencies'], basename( $file ) . ' dependencies are a list' );
			foreach ( $asset['dependencies'] as $handle ) {
				self::assertIsString( $handle );
				self::assertTrue( wp_script_is( $handle, 'registered' ), "handle {$handle} from " . basename( $file ) . ' is registered' );
			}
		}
	}

	/** Built screens load the committed bundle from the plugin directory. */
	public function test_assets_use_readable_source_files(): void {
		$dir = sys_get_temp_dir() . '/xnv-admin-' . wp_generate_password( 8, false, false );
		wp_mkdir_p( $dir . '/assets/admin' );
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Temporary fixture outside the repository.
		file_put_contents( $dir . '/assets/admin/index.js', '' );
		file_put_contents( $dir . '/assets/admin/index.css', '' );
		file_put_contents( $dir . '/assets/admin/index.asset.php', "<?php return array( 'dependencies' => array(), 'version' => 'fixture-version' );" );
		file_put_contents( $dir . '/xnetvn-agent-hub-wp.php', '<?php' );
		try {
			$settings = new WpSiteSettings();
			$registry = new Registry( new Policy( $settings ), new RequestScope(), new OutputPipeline( $settings ) );
			$registry->add_pack( new SystemPack( new DefinitionFactory(), $registry, new RequestScope(), new SchemaBuilder() ) );
			$registry->load_packs();
			$pages = new Pages( $dir . '/xnetvn-agent-hub-wp.php', $settings, $registry );
			wp_dequeue_script( self::APP_HANDLE );
			wp_dequeue_style( self::APP_HANDLE );
			// Deregister both handles so WordPress registers the temp-directory URLs instead of a preceding URL.
			wp_deregister_script( self::APP_HANDLE );
			wp_deregister_style( self::APP_HANDLE );
			$pages->assets( 'agent-hub_page_xnetvn-agent-hub-wp-settings' );
			self::assertStringEndsWith( '/assets/admin/index.js', wp_scripts()->registered[ self::APP_HANDLE ]->src );
			self::assertStringEndsWith( '/assets/admin/index.css', wp_styles()->registered[ self::APP_HANDLE ]->src );
			self::assertSame( 'fixture-version', wp_scripts()->registered[ self::APP_HANDLE ]->ver );
		} finally {
			wp_delete_file( $dir . '/assets/admin/index.js' );
			wp_delete_file( $dir . '/assets/admin/index.css' );
			wp_delete_file( $dir . '/assets/admin/index.asset.php' );
			wp_delete_file( $dir . '/xnetvn-agent-hub-wp.php' );
			rmdir( $dir . '/assets/admin' );
			rmdir( $dir . '/assets' );
			rmdir( $dir );
			// Leave both handles dequeued and deregistered so the next test registers its own URL.
			wp_dequeue_script( self::APP_HANDLE );
			wp_dequeue_style( self::APP_HANDLE );
			wp_deregister_script( self::APP_HANDLE );
			wp_deregister_style( self::APP_HANDLE );
		}
		// phpcs:enable
	}

	/** A missing build file keeps the page readable and prints one clear notice without enqueueing. */
	public function test_missing_admin_build_shows_a_clear_notice_without_enqueue(): void {
		$admin = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin->ID );
		$dir = sys_get_temp_dir() . '/xnv-missing-build-' . wp_generate_password( 8, false, false );
		wp_mkdir_p( $dir );
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Temporary fixture outside the repository.
		file_put_contents( $dir . '/xnetvn-agent-hub-wp.php', '<?php' );
		try {
			$settings = new WpSiteSettings();
			$registry = new Registry( new Policy( $settings ), new RequestScope(), new OutputPipeline( $settings ) );
			$registry->add_pack( new SystemPack( new DefinitionFactory(), $registry, new RequestScope(), new SchemaBuilder() ) );
			$registry->load_packs();
			$pages   = new Pages( $dir . '/xnetvn-agent-hub-wp.php', $settings, $registry );
			$notices = $this->notices_for( $pages, 'toplevel_page_xnetvn-agent-hub-wp' );
			self::assertFalse( wp_script_is( self::APP_HANDLE, 'enqueued' ), 'no script without the build file' );
			self::assertFalse( wp_style_is( self::APP_HANDLE, 'enqueued' ), 'no stylesheet without the build file' );
			self::assertSame( 1, substr_count( $notices, 'admin interface build is missing' ), 'one missing-build notice' );
			self::assertStringContainsString( 'role="alert"', $notices, 'the notice is announced' );
			self::assertStringNotContainsString( $dir, $notices, 'the notice exposes no filesystem path' );
			$body = $this->capture( static fn() => $pages->render( 'overview' ) );
			self::assertStringContainsString( 'data-view="overview"', $body, 'the page still renders its mount root' );
			self::assertStringContainsString( 'Enable JavaScript', $body, 'the no-JavaScript message stays readable' );
		} finally {
			wp_delete_file( $dir . '/xnetvn-agent-hub-wp.php' );
			rmdir( $dir );
			wp_dequeue_script( self::APP_HANDLE );
			wp_dequeue_style( self::APP_HANDLE );
			wp_deregister_script( self::APP_HANDLE );
			wp_deregister_style( self::APP_HANDLE );
		}
		// phpcs:enable
	}

	/** The overview page mounts the React shell exactly once. */
	public function test_overview_menu_renders_only_once(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->pages()->menu();
		ob_start();
		do_action( 'toplevel_page_xnetvn-agent-hub-wp' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise the core-generated page hook with the frozen plugin slug.
		$html = ob_get_clean();
		self::assertSame( 1, substr_count( $html, 'data-view="overview"' ), 'one overview mount root' );
		self::assertStringContainsString( 'Enable JavaScript', $html, 'the no-JavaScript message is present' );
	}

	/** Unified navigation marks every React view through the shared shell. */
	public function test_render_includes_unified_navigation_with_current(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( 'overview', 'keys', 'activity', 'tools', 'settings', 'help' ) as $view ) {
			ob_start();
			$this->pages()->render( $view );
			$html = ob_get_clean();
			self::assertStringContainsString( 'class="xnetvn-agent-hub" data-view="' . $view . '"', $html, "mount root on {$view}" );
			self::assertStringNotContainsString( '<nav class="xnetvn-nav"', $html, "the React shell replaces the legacy navigation on {$view}" );
			self::assertStringNotContainsString( '<h1>', $html, "the shell title is rendered by the React bundle on {$view}" );
			self::assertStringContainsString( 'Enable JavaScript', $html, "no-JavaScript message on {$view}" );
		}
		$owner = self::factory()->user->create_and_get( array( 'role' => 'editor' ) );
		wp_set_current_user( $owner->ID );
		ob_start();
		$this->pages()->profile( $owner );
		$profile = ob_get_clean();
		self::assertStringNotContainsString( '<nav class="xnetvn-nav"', $profile );
		self::assertStringNotContainsString( '<form', $profile );
	}

	/** Async sections expose loading, error with retry, empty and live regions. */
	public function test_render_exposes_read_state_regions(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( 'overview', 'keys', 'activity', 'tools', 'settings', 'help' ) as $view ) {
			ob_start();
			$this->pages()->render( $view );
			$react = ob_get_clean();
			self::assertStringContainsString( 'data-view="' . $view . '"', $react, "mount root on {$view}" );
			self::assertStringContainsString( 'aria-busy="false"', $react, "settled busy flag on {$view}" );
			self::assertStringContainsString( 'Enable JavaScript', $react, "no-JavaScript message on {$view}" );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned built bundle.
		$bundle = file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin/index.js' );
		self::assertIsString( $bundle );
		foreach ( array( 'data-loading', 'data-error', 'data-retry', 'data-empty', 'data-timezone', 'data-activity', 'xnetvn-settings-group', 'data-field-error', 'data-save' ) as $marker ) {
			self::assertStringContainsString( $marker, $bundle, "the built bundle keeps {$marker}" );
		}
	}

	/** Result tables keep captions and named keyboard-focusable scroll regions. */
	public function test_tables_have_named_scroll_regions(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned built bundle.
		$bundle = file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin/index.js' );
		self::assertIsString( $bundle );
		foreach ( array( 'xnetvn-table-wrap', 'Agent Hub API keys', 'Agent Hub activity', 'caption', 'scope', 'role' ) as $marker ) {
			self::assertStringContainsString( $marker, $bundle, "the built bundle keeps {$marker}" );
		}
	}

	/** Plugin styles never target core markup or remote resources. */
	public function test_admin_css_is_scoped_to_plugin_selectors(): void {
		foreach ( array( 'resources/admin/index.css', 'assets/admin/index.css' ) as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned plugin stylesheet.
			$css = file_get_contents( dirname( __DIR__, 2 ) . '/' . $file );
			self::assertIsString( $css, $file . ' is readable' );
			self::assertStringNotContainsString( 'http', $css, $file . ' has no remote URL' );
			self::assertStringNotContainsString( '@import', $css, $file . ' has no import' );
			// Comments are prose, not selectors: strip them before reading each rule.
			$rules = preg_replace( '#/\*.*?\*/#s', '', $css );
			self::assertIsString( $rules, $file . ' keeps readable CSS rules' );
			foreach ( preg_split( '/}/', $rules ) as $block ) {
				$parts = preg_split( '/{/', $block, 2 );
				if ( ! isset( $parts[0] ) ) {
					continue;
				}
				$selectors = trim( $parts[0] );
				if ( '' === $selectors || str_starts_with( $selectors, '@' ) ) {
					continue;
				}
				foreach ( preg_split( '/,/', $selectors ) as $selector ) {
					$selector = trim( $selector );
					if ( '' === $selector ) {
						continue;
					}
					self::assertStringContainsString( '.xnetvn-', $selector, $file . " scoped selector: {$selector}" );
				}
			}
		}
	}

	/** Readonly copy helper exists and the built bundle keeps its copy and retry markers. */
	public function test_admin_js_exposes_readonly_copy_helper(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned React source file.
		$client = file_get_contents( dirname( __DIR__, 2 ) . '/resources/admin/client.js' );
		self::assertIsString( $client );
		self::assertStringContainsString( 'export function copyReadonlyValue', $client );
		self::assertStringContainsString( 'data-secret', $client );
		self::assertStringContainsString( 'navigator.clipboard', $client );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned built bundle.
		$bundle = file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin/index.js' );
		self::assertIsString( $bundle );
		self::assertStringContainsString( 'data-copy-endpoint', $bundle );
		self::assertStringContainsString( 'data-copy', $bundle );
		self::assertStringContainsString( 'aria-busy', $bundle );
		self::assertStringContainsString( 'data-retry', $bundle );
	}

	/** Settings API sanitization preserves unknown-policy boundaries and the React screen has no legacy form. */
	public function test_settings_form_validation_and_nonce(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$pages = $this->pages();
		$pages->settings_api();
		$valid = $pages->sanitize_settings(
			array(
				'max_keys_per_user' => '4',
				'tier_ceiling'      => 'read',
				'enabled'           => '1',
			)
		);
		self::assertSame( 4, $valid['max_keys_per_user'] );
		self::assertSame( 'read', $valid['tier_ceiling'] );
		self::assertTrue( $valid['enabled'] );
		self::assertSame( 10, get_option( WpSiteSettings::OPTION, WpSiteSettings::DEFAULTS )['max_keys_per_user'] );
		$invalid = $pages->sanitize_settings( array( 'unknown_policy' => '1' ) );
		self::assertArrayNotHasKey( 'unknown_policy', $invalid );
		$html = $this->capture( static fn() => $pages->render( 'settings' ) );
		self::assertStringContainsString( 'class="xnetvn-agent-hub" data-view="settings" aria-busy="false"', $html );
		self::assertStringContainsString( 'Enable JavaScript', $html );
		self::assertStringNotContainsString( '<form', $html, 'the React Settings screen never posts a native form' );
		self::assertStringNotContainsString( 'options.php', $html, 'no legacy Settings API action survives' );
		self::assertStringNotContainsString( 'name="_wpnonce"', $html, 'no hidden legacy nonce field' );
		self::assertSame( 0, substr_count( $html, '<h1>' ), 'the shell heading is rendered by the built bundle' );
	}

	/** Settings metadata ships open groups, every stored field once, labels, help and bounds. */
	public function test_settings_form_groups_every_stored_field_once_with_help_and_bounds(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$pages = $this->pages();
		$pages->settings_api();
		$settings = $this->localized_settings_config( $pages );
		self::assertCount( 6, $settings['groups'] );
		self::assertSame( array( 'access', 'network', 'limits', 'audit', 'notifications', 'media' ), array_column( $settings['groups'], 'id' ) );
		self::assertSame( array( 'Access', 'Network', 'Limits', 'Audit and data', 'Notifications', 'Media' ), array_column( $settings['groups'], 'title' ) );

		$fields = array();
		foreach ( $settings['groups'] as $group ) {
			self::assertNotSame( '', $group['help'], 'the group explains its purpose' );
			foreach ( $group['fields'] as $field ) {
				$fields[ $field['name'] ] = $field;
			}
		}
		$expected = array_keys( WpSiteSettings::DEFAULTS );
		$found    = array_keys( $fields );
		sort( $expected );
		sort( $found );
		self::assertSame( $expected, $found, 'every stored setting is grouped exactly once' );

		$warned = array( 'trusted_proxy_headers', 'trusted_proxy_cidrs', 'fallback_header_enabled', 'delete_data_on_uninstall' );
		foreach ( WpSiteSettings::DEFAULTS as $name => $default ) {
			$field = $fields[ $name ];
			self::assertNotSame( '', $field['label'], "field {$name} keeps a label" );
			self::assertNotSame( '', $field['help'], "field {$name} keeps help text" );
			if ( in_array( $name, $warned, true ) ) {
				self::assertNotSame( '', $field['warning'], "field {$name} explains its risk" );
			} else {
				self::assertSame( '', $field['warning'], "field {$name} has no extra warning" );
			}
			if ( is_bool( $default ) ) {
				self::assertSame( 'boolean', $field['type'] );
			} elseif ( is_int( $default ) ) {
				$range = WpSiteSettings::numeric_range( $name );
				self::assertSame( 'integer', $field['type'] );
				self::assertSame( $range[0], $field['min'], "field {$name} keeps its documented minimum" );
				self::assertSame( $range[1], $field['max'], "field {$name} keeps its documented maximum" );
			} elseif ( 'tier_ceiling' === $name ) {
				self::assertSame( 'select', $field['type'] );
				self::assertSame( array( 'read', 'write', 'destructive' ), $field['options'] );
			} else {
				self::assertSame( 'list', $field['type'] );
			}
		}
		self::assertSame( 'Data upload maximum bytes', $fields['media_data_max_bytes']['label'] );
		self::assertSame( 'Maximum image pixels', $fields['media_pixels_max']['label'] );
		self::assertStringContainsString( 'write level includes moving posts to the trash', strtolower( $settings['trashNote'] ) );
		self::assertStringContainsString( 'empty list denies every role', $settings['roleModeHelp'] );
		self::assertNotSame( '', $settings['roleModeLabel'] );
		self::assertNotSame( '', $settings['listNote'] );
		foreach ( $expected as $name ) {
			self::assertArrayHasKey( $name, $settings['fields'], "stored value for {$name}" );
		}

		$html = $this->capture( static fn() => $pages->render( 'settings' ) );
		self::assertStringContainsString( 'data-view="settings"', $html );
		self::assertStringNotContainsString( 'name="xnetvn_agent_hub_wp_settings[', $html, 'no legacy Settings API inputs' );
		self::assertStringNotContainsString( '<details', $html, 'no group hides behind a collapsed control' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned built bundle.
		$bundle = file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin/index.js' );
		self::assertIsString( $bundle );
		foreach ( array( 'xnetvn-settings-group', 'data-save', 'data-field-error', 'xnetvn-help-', 'xnetvn-warning-', 'beforeunload', 'allowed_roles_override_mode' ) as $marker ) {
			self::assertStringContainsString( $marker, $bundle, "the built bundle keeps {$marker}" );
		}
	}

	/** The role override control exposes three states without changing the stored policy. */
	public function test_settings_form_role_override_mode_exposes_three_states(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$pages = $this->pages();
		$pages->settings_api();
		$off = $this->localized_settings_config( $pages );
		self::assertNull( $off['fields']['allowed_roles_override'], 'the default keeps the custom role list off' );
		self::assertStringContainsString( 'Off keeps the default WordPress roles', $off['roleModeHelp'] );
		self::assertStringContainsString( 'denies every role', $off['roleModeHelp'] );

		update_option( WpSiteSettings::OPTION, array( 'allowed_roles_override' => array( 'editor' ) ), false );
		$list = $this->localized_settings_config( $pages );
		self::assertSame( array( 'editor' ), $list['fields']['allowed_roles_override'] );

		self::assertNull(
			$pages->sanitize_settings(
				array(
					'allowed_roles_override_mode' => '0',
					'allowed_roles_override'      => "editor\nauthor",
				)
			)['allowed_roles_override'],
			'mode off stores null'
		);
		self::assertSame(
			array( 'editor', 'author' ),
			$pages->sanitize_settings(
				array(
					'allowed_roles_override_mode' => '1',
					'allowed_roles_override'      => "editor\nauthor",
				)
			)['allowed_roles_override'],
			'mode on with a list stores that list'
		);
		self::assertSame(
			array(),
			$pages->sanitize_settings(
				array(
					'allowed_roles_override_mode' => '1',
					'allowed_roles_override'      => '',
				)
			)['allowed_roles_override'],
			'mode on with an empty list denies every role'
		);
	}

	/** Unreadable stored settings ask for an explicit repair and never overwrite the policy. */
	public function test_settings_form_repairs_corrupt_settings_without_overwriting(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$pages = $this->pages();
		$pages->settings_api();
		// Simulate an out-of-band write (a migration or a direct database edit):
		// the registered sanitizer is detached so the stored value can be invalid.
		$filter = 'sanitize_option_' . WpSiteSettings::OPTION;
		remove_filter( $filter, array( $pages, 'sanitize_settings' ) );
		update_option( WpSiteSettings::OPTION, array( 'max_keys_per_user' => 'not-a-number' ), false );
		add_filter( $filter, array( $pages, 'sanitize_settings' ) );
		self::assertSame( array( 'max_keys_per_user' => 'not-a-number' ), get_option( WpSiteSettings::OPTION ), 'the stored value is corrupt' );

		ob_start();
		$pages->render( 'settings' );
		$html = ob_get_clean();
		self::assertIsString( $html );
		self::assertStringContainsString( 'Stored settings are unavailable', $html, 'the repair guidance names the cause' );
		self::assertStringContainsString( 'Repair', $html, 'the repair guidance names the action' );
		self::assertStringContainsString( 'management API', $html, 'the repair guidance names the existing API' );
		self::assertStringNotContainsString( 'not-a-number', $html, 'the invalid stored value is never echoed' );
		self::assertStringNotContainsString( '<form', $html, 'no editable form appears over unreadable settings' );
		self::assertStringContainsString( 'role="alert"', $html, 'the repair guidance is announced' );
		self::assertStringContainsString( 'tabindex="0"', $html, 'the repair guidance is keyboard reachable' );

		// A save that does not explicitly replace the invalid field is refused and
		// the corrupt value is returned unchanged, exactly as the sanitizer documents.
		$rejected = $pages->sanitize_settings( array( 'enabled' => '1' ) );
		self::assertSame( array( 'max_keys_per_user' => 'not-a-number' ), $rejected, 'a save that does not replace the invalid field is refused' );
		self::assertSame( array( 'max_keys_per_user' => 'not-a-number' ), get_option( WpSiteSettings::OPTION ), 'a refused save never replaces the stored value' );
		$reported = array_filter(
			get_settings_errors(),
			static fn( array $error ): bool => WpSiteSettings::OPTION === $error['setting']
		);
		self::assertNotEmpty( $reported, 'the refused save reports an error to the administrator' );
	}

	/** Sensitive settings explain their impact inline without changing any default. */
	public function test_settings_form_warns_about_sensitive_choices(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$pages = $this->pages();
		$pages->settings_api();
		$settings = $this->localized_settings_config( $pages );
		$fields   = array();
		foreach ( $settings['groups'] as $group ) {
			foreach ( $group['fields'] as $field ) {
				$fields[ $field['name'] ] = $field;
			}
		}
		$warned = array( 'trusted_proxy_headers', 'trusted_proxy_cidrs', 'fallback_header_enabled', 'delete_data_on_uninstall' );
		foreach ( $fields as $name => $field ) {
			if ( in_array( $name, $warned, true ) ) {
				self::assertNotSame( '', $field['warning'], "field {$name} explains its risk" );
			} else {
				self::assertSame( '', $field['warning'], "field {$name} needs no warning" );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned built bundle.
		$bundle = file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin/index.js' );
		self::assertIsString( $bundle );
		self::assertStringContainsString( 'xnetvn-warning-', $bundle, 'warnings render beside the field' );
	}

	/** Tools is rendered by the React shell with the retained lookup markers in the bundle. */
	public function test_tools_view_is_rendered_by_the_react_shell(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		$this->pages()->render( 'tools' );
		$html = ob_get_clean();
		self::assertIsString( $html );
		self::assertStringContainsString( 'class="xnetvn-agent-hub" data-view="tools"', $html, 'tools mount root' );
		self::assertStringContainsString( 'Enable JavaScript', $html, 'no-JavaScript message' );
		self::assertStringNotContainsString( 'data-tools-count', $html, 'the legacy PHP filter markup is gone' );
		self::assertStringNotContainsString( '/mcp', $html );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned built bundle.
		$bundle = file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin/index.js' );
		self::assertIsString( $bundle );
		foreach ( array( 'xnetvn-tool-search', 'xnetvn-tool-toolset', 'xnetvn-tool-tier', 'data-tools-count', 'data-tools-no-results', 'data-tools', 'data-clear', 'Execution always rechecks' ) as $marker ) {
			self::assertStringContainsString( $marker, $bundle, "the built bundle keeps {$marker}" );
		}
		foreach ( array( 'keys', 'activity', 'settings', 'overview', 'help' ) as $view ) {
			ob_start();
			$this->pages()->render( $view );
			$other = ob_get_clean();
			self::assertStringNotContainsString( 'xnetvn-tool-search', $other, "no tool search on {$view}" );
			self::assertStringNotContainsString( 'data-tools-count', $other, "no tool count on {$view}" );
		}
	}

	/** React Tools helpers filter client-side and never call MCP. */
	public function test_react_tools_source_filters_without_new_requests(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned React source files.
		$helpers = file_get_contents( dirname( __DIR__, 2 ) . '/resources/admin/helpers.js' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned React source files.
		$tools = file_get_contents( dirname( __DIR__, 2 ) . '/resources/admin/tools.js' );
		self::assertIsString( $helpers );
		self::assertIsString( $tools );
		self::assertStringContainsString( 'toLowerCase', $helpers );
		self::assertStringContainsString( 'localeCompare', $helpers );
		self::assertStringContainsString( 'matchesQuery', $helpers );
		self::assertStringContainsString( 'Technical details', $tools );
		self::assertSame( 1, substr_count( $tools, "'/tools'" ), 'one catalog GET feeds the in-memory copy' );
		self::assertStringNotContainsString( '/mcp', $tools, 'filtering never calls MCP' );
		foreach ( array( 'read', 'write', 'destructive' ) as $tier ) {
			self::assertStringContainsString( "value: '{$tier}'", $tools, "tier option {$tier}" );
		}
		self::assertStringNotContainsString( "value: 'admin'", $tools, 'the removed admin tier option is absent' );
	}

	/** The React catalog source and built bundle filter in memory without a new request. */
	public function test_admin_js_filters_tools_without_new_requests(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned React source and bundle.
		$tools = file_get_contents( dirname( __DIR__, 2 ) . '/resources/admin/tools.js' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned React source and bundle.
		$bundle = file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin/index.js' );
		self::assertIsString( $tools );
		self::assertIsString( $bundle );
		foreach ( array( 'xnetvn-tool-search', 'xnetvn-tool-toolset', 'xnetvn-tool-tier', 'data-tools-count', 'data-tools-no-results', 'Technical details' ) as $marker ) {
			self::assertStringContainsString( $marker, $tools, "the Tools source keeps {$marker}" );
		}
		self::assertSame( 1, substr_count( $tools, "'/tools'" ), 'one catalog GET feeds the in-memory copy' );
		self::assertStringNotContainsString( '/mcp', $tools, 'filtering never calls MCP' );
		foreach ( array( 'data-tools-count', 'data-tools-no-results', 'xnetvn-tool-search', 'Technical details' ) as $marker ) {
			self::assertStringContainsString( $marker, $bundle, "the built bundle keeps {$marker}" );
		}
	}

	/** Overview swaps the legacy PHP markup for one React mount and the committed bundle. */
	public function test_overview_getting_started_is_rendered_by_the_react_shell(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		$this->pages()->render( 'overview' );
		$html = ob_get_clean();
		self::assertIsString( $html );
		self::assertSame( 1, substr_count( $html, 'data-view="overview"' ), 'one overview mount root' );
		self::assertStringContainsString( '<noscript>', $html, 'the no-JavaScript message is available' );
		self::assertStringContainsString( 'Enable JavaScript', $html );
		self::assertStringNotContainsString( 'data-getting-started', $html, 'the legacy PHP checklist is gone' );
		self::assertStringNotContainsString( 'xnv_', $html, 'no raw token in the markup' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned built bundle.
		$bundle = file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin/index.js' );
		self::assertIsString( $bundle );
		foreach ( array( 'data-getting-started', 'data-checklist-item', 'xnetvn-endpoint', 'data-copy-endpoint', 'data-status-connection', 'data-status-site', 'data-connection-help', 'data-check-header', 'data-header-result' ) as $marker ) {
			self::assertStringContainsString( $marker, $bundle, "the built bundle keeps {$marker}" );
		}
	}

	/** Overview status groups remain in the built bundle with a help fallback and header diagnostic. */
	public function test_overview_status_groups_are_in_the_built_bundle(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned built bundle.
		$bundle = file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin/index.js' );
		self::assertIsString( $bundle );
		foreach ( array( 'data-status', 'data-status-connection', 'data-status-site', 'data-connection-help', 'data-check-header', 'data-header-result', 'data-loading', 'data-error', 'data-retry', 'data-empty' ) as $marker ) {
			self::assertStringContainsString( $marker, $bundle, "the built bundle keeps {$marker}" );
		}
	}

	/** Help is rendered by the React shell with the four guided steps and safe links in the bundle. */
	public function test_help_screen_is_rendered_by_the_react_shell(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		$this->pages()->render( 'help' );
		$html = ob_get_clean();
		self::assertIsString( $html );
		self::assertStringContainsString( 'class="xnetvn-agent-hub" data-view="help"', $html, 'help mount root' );
		self::assertStringContainsString( 'Enable JavaScript', $html, 'no-JavaScript message' );
		self::assertStringNotContainsString( 'data-help-steps', $html, 'the legacy PHP guidance is gone' );
		self::assertStringNotContainsString( 'xnv_', $html, 'no raw token in the markup' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned built bundle.
		$bundle = file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin/index.js' );
		self::assertIsString( $bundle );
		foreach ( array( 'data-help-steps', 'data-help-issue', 'data-help-sample', 'data-help-status', 'xnetvn-help-endpoint', 'data-copy-endpoint', 'MCP_API_KEY', 'REDACTED', 'security@xnetvn.net', '/xnetvn-agent-hub-wp/mcp' ) as $marker ) {
			self::assertStringContainsString( $marker, $bundle, "the built bundle keeps {$marker}" );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned React source file.
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/resources/admin/help.js' );
		self::assertIsString( $source );
		self::assertSame( 4, preg_match_all( '/^\t\tissue\(/m', $source ), 'four troubleshooting cases are wired' );
		foreach ( array( '401', '403', '429', '503' ) as $code ) {
			self::assertStringContainsString( "'{$code}'", $source, "troubleshooting names {$code}" );
		}
		self::assertStringContainsString( 'Reload', $source, 'management sessions reload and log in again' );
		self::assertStringContainsString( 'untrusted', $source, 'site content stays untrusted data' );
		self::assertStringNotContainsString( '<form', $source, 'guidance never posts' );
		self::assertStringNotContainsString( 'type="password"', $source, 'no key field on help' );
		self::assertStringNotContainsString( 'download', $source, 'no config download' );
	}

	/** Help exposes the readonly endpoint, copy control and a credential-free sample in the bundle. */
	public function test_help_renders_readonly_endpoint_with_copy_and_clean_sample(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned built bundle.
		$bundle = file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin/index.js' );
		self::assertIsString( $bundle );
		self::assertStringContainsString( 'xnetvn-help-endpoint', $bundle );
		self::assertStringContainsString( 'data-copy-endpoint', $bundle );
		self::assertStringContainsString( 'Copy endpoint', $bundle );
		self::assertStringContainsString( 'data-help-status', $bundle );
		self::assertStringContainsString( 'data-help-sample', $bundle );
		self::assertStringContainsString( 'MCP_API_KEY', $bundle, 'the sample names the variable, never a value' );
		self::assertStringContainsString( 'REDACTED', $bundle, 'revoked values read as redacted' );
		self::assertStringContainsString( '/xnetvn-agent-hub-wp/mcp', $bundle, 'the sample targets the MCP route' );
		self::assertStringNotContainsString( 'xnv_', $bundle, 'no raw token in the bundle' );
		self::assertStringNotContainsString( '<form', $bundle, 'copy never posts' );
	}

	/** Help troubleshooting keeps management and MCP actions separate in the bundle. */
	public function test_help_troubleshooting_covers_common_failures(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned built bundle.
		$bundle = file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin/index.js' );
		self::assertIsString( $bundle );
		self::assertStringContainsString( 'Troubleshooting', $bundle );
		foreach ( array( '401', '403', '429', '503' ) as $code ) {
			self::assertStringContainsString( $code, $bundle, "troubleshooting names {$code}" );
		}
		self::assertStringContainsString( 'Reload', $bundle, 'management sessions reload and log in again' );
		self::assertStringContainsString( 'MCP', $bundle, 'failures separate management from MCP identity' );
		self::assertStringContainsString( 'security@xnetvn.net', $bundle, 'private reports stay off the page' );
		self::assertStringContainsString( 'untrusted', $bundle, 'site content stays untrusted data' );
		self::assertStringNotContainsString( 'xnv_', $bundle, 'no raw token in the guidance' );
	}

	/** Help copy reuses the readonly helper without a second clipboard path. */
	public function test_admin_js_wires_help_copy_through_readonly_helper(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned React source files.
		$help    = file_get_contents( dirname( __DIR__, 2 ) . '/resources/admin/help.js' );
		$sources = '';
		foreach ( (array) glob( dirname( __DIR__, 2 ) . '/resources/admin/*.js' ) as $file ) {
			if ( str_ends_with( (string) $file, '.test.js' ) ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only the owned React source files.
			$sources .= (string) file_get_contents( (string) $file );
		}
		self::assertIsString( $help );
		self::assertStringContainsString( 'xnetvn-help-endpoint', $help );
		self::assertStringContainsString( 'copyReadonlyValue( endpointInput.current', $help );
		self::assertSame( 1, substr_count( $sources, 'function copyReadonlyValue' ), 'one copy helper definition' );
		self::assertStringContainsString( "from './client.js'", $help );
	}

	/**
	 * Admin screen hooks of the six plugin pages, mapped to their view.
	 *
	 * @return array<string,string>
	 */
	private function plugin_hooks(): array {
		return array(
			'toplevel_page_xnetvn-agent-hub-wp'           => 'overview',
			'agent-hub_page_xnetvn-agent-hub-wp-keys'     => 'keys',
			'agent-hub_page_xnetvn-agent-hub-wp-activity' => 'activity',
			'agent-hub_page_xnetvn-agent-hub-wp-tools'    => 'tools',
			'agent-hub_page_xnetvn-agent-hub-wp-settings' => 'settings',
			'agent-hub_page_xnetvn-agent-hub-wp-help'     => 'help',
		);
	}

	/**
	 * Store a value the settings service rejects, as a direct database edit would.
	 *
	 * @param mixed $value Invalid stored value.
	 */
	private function store_corrupt_settings( mixed $value ): void {
		remove_all_filters( 'sanitize_option_' . WpSiteSettings::OPTION );
		update_option( WpSiteSettings::OPTION, $value, false );
		self::assertSame( $value, get_option( WpSiteSettings::OPTION ), 'the stored value is corrupt' );
	}

	/**
	 * Run a renderer and return its markup, closing the buffer even when it throws.
	 *
	 * @param callable $render Renderer under test.
	 * @return string
	 */
	private function capture( callable $render ): string {
		ob_start();
		try {
			$render();
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Read the Settings screen metadata from the localized script payload.
	 *
	 * @param Pages $pages Page provider.
	 * @return array<string,mixed> Settings configuration passed to the React bundle.
	 */
	private function localized_settings_config( Pages $pages ): array {
		foreach ( array( self::APP_HANDLE ) as $handle ) {
			wp_dequeue_script( $handle );
			wp_deregister_script( $handle );
			wp_dequeue_style( $handle );
			wp_deregister_style( $handle );
		}
		$pages->assets( 'agent-hub_page_xnetvn-agent-hub-wp-settings' );
		$data = wp_scripts()->get_data( self::APP_HANDLE, 'data' );
		self::assertIsString( $data );
		$prefix = 'var xnetvnAgentHubConfig = ';
		$start  = strpos( $data, $prefix );
		self::assertIsInt( $start, 'the settings config is localized' );
		$json = substr( $data, $start + strlen( $prefix ) );
		$json = preg_replace( '/;\s*$/', '', $json );
		self::assertIsString( $json );
		$config = json_decode( $json, true );
		self::assertIsArray( $config );
		self::assertArrayHasKey( 'settings', $config );
		return $config['settings'];
	}

	/**
	 * Enqueue the assets of one screen, then return what that screen prints as admin notices.
	 *
	 * @param Pages  $pages  Page provider.
	 * @param string $hook   Admin screen hook.
	 * @param string $action Notice hook that core fires on the screen.
	 * @return string
	 */
	private function notices_for( Pages $pages, string $hook, string $action = 'admin_notices' ): string {
		foreach ( array( self::APP_HANDLE ) as $handle ) {
			wp_dequeue_script( $handle );
			wp_deregister_script( $handle );
			wp_dequeue_style( $handle );
			wp_deregister_style( $handle );
		}
		remove_all_actions( $action );
		$pages->assets( $hook );
		return $this->capture( static fn() => do_action( $action ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Fires the core notice hook of the screen.
	}

	/** Corrupt settings replace the script with one notice on the profile and every plugin page. */
	public function test_corrupt_settings_replace_page_assets_with_a_notice(): void {
		$admin      = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		$editor     = self::factory()->user->create_and_get( array( 'role' => 'editor' ) );
		$subscriber = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$pages      = $this->pages();
		foreach ( array( 'broken', array( 'max_keys_per_user' => 'not-a-number' ) ) as $value ) {
			$this->store_corrupt_settings( $value );
			foreach ( array( $admin, $editor ) as $user ) {
				wp_set_current_user( $user->ID );
				foreach ( array( 'profile.php', 'user-edit.php' ) as $hook ) {
					foreach ( array( 'admin_notices', 'network_admin_notices' ) as $action ) {
						$notices = $this->notices_for( $pages, $hook, $action );
						self::assertSame( 1, substr_count( $notices, self::CORRUPT_NOTICE ), "one notice on {$hook} through {$action}" );
						self::assertStringContainsString( 'notice notice-error', $notices, 'core styles the notice' );
						self::assertStringContainsString( 'role="alert"', $notices, 'the notice is announced' );
						self::assertStringNotContainsString( 'broken', $notices, 'the stored value is never echoed' );
						self::assertStringNotContainsString( 'not-a-number', $notices, 'the stored value is never echoed' );
						self::assertStringNotContainsString( '<form', $notices, 'the notice is read-only' );
						self::assertFalse( wp_script_is( self::APP_HANDLE, 'enqueued' ), "no script on {$hook}" );
					}
				}
				self::assertSame( '', $this->capture( static fn() => $pages->profile( $user ) ), 'no key controls on the profile' );
			}

			wp_set_current_user( $admin->ID );
			foreach ( $this->plugin_hooks() as $hook => $view ) {
				$notices = $this->notices_for( $pages, $hook );
				$body    = $this->capture( static fn() => $pages->render( $view ) );
				self::assertFalse( wp_script_is( self::APP_HANDLE, 'enqueued' ), "no app script on {$view}" );
				self::assertFalse( wp_style_is( self::APP_HANDLE, 'enqueued' ), "no app style on {$view}" );
				self::assertSame( 'settings' === $view ? 0 : 1, substr_count( $notices, self::CORRUPT_NOTICE ), "admin notices of {$view}" );
				self::assertStringEndsWith( '</div>', $body, "{$view} renders to its end" );
				if ( 'settings' === $view ) {
					self::assertSame( 1, substr_count( $body, self::CORRUPT_NOTICE ), 'the Settings page keeps its own single notice' );
				}
			}

			self::assertSame( '', $this->notices_for( $pages, 'edit.php' ), 'unrelated screens stay unchanged' );
			wp_set_current_user( $subscriber->ID );
			self::assertSame( '', $this->notices_for( $pages, 'profile.php' ), 'a user without edit_posts sees no notice' );
		}
	}

	/** Corrupt settings leave a closed Keys page without any way to create a key. */
	public function test_corrupt_settings_leave_the_keys_page_without_key_creation(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->store_corrupt_settings( 'broken' );
		$pages = $this->pages();
		$html  = $this->capture( static fn() => $pages->render( 'keys' ) );
		self::assertStringEndsWith( '</div>', $html, 'the page is closed' );
		self::assertStringContainsString( 'data-view="keys"', $html );
		self::assertStringContainsString( 'Enable JavaScript', $html );
		self::assertSame( 0, substr_count( $html, self::CORRUPT_NOTICE ), 'the single notice is an admin notice' );
		self::assertStringNotContainsString( 'data-create', $html, 'no key can be created' );
		self::assertStringNotContainsString( 'broken', $html, 'the stored value is never echoed' );
	}

	/** Valid settings keep the script and print no notice on the profile and every plugin page. */
	public function test_healthy_settings_show_no_notice(): void {
		$admin  = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		$editor = self::factory()->user->create_and_get( array( 'role' => 'editor' ) );
		$pages  = $this->pages();
		foreach ( array( $admin, $editor ) as $user ) {
			wp_set_current_user( $user->ID );
			self::assertSame( '', $this->notices_for( $pages, 'profile.php' ), 'no notice on the profile' );
			self::assertTrue( wp_script_is( self::APP_HANDLE, 'enqueued' ), 'the profile keeps its built script' );
			$profile = $this->capture( static fn() => $pages->profile( $user ) );
			self::assertStringContainsString( 'Agent Hub API Keys', $profile );
			self::assertStringNotContainsString( self::CORRUPT_NOTICE, $profile );
		}
		wp_set_current_user( $admin->ID );
		foreach ( $this->plugin_hooks() as $hook => $view ) {
			self::assertSame( '', $this->notices_for( $pages, $hook ), "no notice on {$view}" );
			self::assertTrue( wp_script_is( self::APP_HANDLE, 'enqueued' ), "{$view} keeps its script" );
			self::assertStringNotContainsString( self::CORRUPT_NOTICE, $this->capture( static fn() => $pages->render( $view ) ), "no notice in {$view}" );
		}
	}

	/**
	 * Start from a request in which the option has no registered default and exactly this stored row.
	 *
	 * @param string|null $raw Raw stored value, or null for no row.
	 */
	private function store_raw_settings( ?string $raw ): void {
		global $wpdb;
		if ( isset( get_registered_settings()[ WpSiteSettings::OPTION ] ) ) {
			unregister_setting( 'xnetvn_agent_hub_wp', WpSiteSettings::OPTION );
		}
		delete_option( WpSiteSettings::OPTION );
		if ( null !== $raw ) {
			self::assertSame(
				1,
				$wpdb->insert(
					$wpdb->options,
					array(
						'option_name'  => WpSiteSettings::OPTION,
						'option_value' => $raw,
						'autoload'     => 'off',
					)
				)
			);
		}
		foreach ( array( WpSiteSettings::OPTION, 'alloptions', 'notoptions' ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}
		self::assertFalse( has_filter( 'default_option_' . WpSiteSettings::OPTION, 'filter_default_option' ), 'no default is registered yet' );
		self::assertSame( $raw, $this->stored_settings_column( 'option_value' ), 'the row is prepared' );
	}

	/**
	 * Read one column of the stored settings row without the option functions.
	 *
	 * @param string $column Column name.
	 * @return string|null
	 */
	private function stored_settings_column( string $column ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE option_name = %s', $column, $wpdb->options, WpSiteSettings::OPTION ) );
	}

	/**
	 * Stored values that the settings service cannot read.
	 *
	 * @return array<string,array{string}>
	 */
	public function unreadable_settings_rows(): array {
		return array(
			'wrong string length' => array( str_replace( 's:12:"tier_ceiling";s:5:"write"', 's:12:"tier_ceiling";s:6:"write"', serialize( WpSiteSettings::DEFAULTS ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Builds a raw stored row.
			'serialized false'    => array( 'b:0;' ),
			'plain string'        => array( 'broken' ),
		);
	}

	/**
	 * A stored row that cannot be read stays as it is and the settings stay unavailable.
	 *
	 * @dataProvider unreadable_settings_rows
	 * @param string $raw Raw stored value.
	 */
	public function test_unreadable_settings_row_is_kept( string $raw ): void {
		$this->store_raw_settings( $raw );
		$this->pages()->settings_api();
		self::assertSame( $raw, $this->stored_settings_column( 'option_value' ), 'the stored row is unchanged' );
		$this->expectException( StorageException::class );
		( new WpSiteSettings() )->all();
	}

	/** A site without a settings row receives the documented defaults, not autoloaded. */
	public function test_missing_settings_row_is_seeded(): void {
		$this->store_raw_settings( null );
		$this->pages()->settings_api();
		self::assertSame( WpSiteSettings::DEFAULTS, maybe_unserialize( (string) $this->stored_settings_column( 'option_value' ) ) );
		self::assertNotContains( $this->stored_settings_column( 'autoload' ), wp_autoload_values_to_autoload() );
	}
}
