<?php
/**
 * Accessible profile and administration pages.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Admin;

use WP_User;
use XNetVN\AgentHubWP\Auth\Capabilities;
use XNetVN\AgentHubWP\Auth\DelegationEligibility;
use XNetVN\AgentHubWP\Contracts\AbilityCatalog;
use XNetVN\AgentHubWP\Contracts\ServiceProvider;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Persistence\StorageException;
use XNetVN\AgentHubWP\Persistence\StoredOption;
use XNetVN\AgentHubWP\Persistence\WpSiteSettings;
use XNetVN\AgentHubWP\Rest\ManagementGate;

/** Server markup is escaped; dynamic data is rendered only with DOM textContent. */
final class Pages implements ServiceProvider {
	/** Settings API group. */
	private const SETTINGS_GROUP = 'xnetvn_agent_hub_wp';
	/** Built React admin bundle script and style handle. */
	public const APP_HANDLE = 'xnetvn-agent-hub-wp-admin-app';
	/**
	 * Protected-account eligibility for personal credentials.
	 *
	 * @var DelegationEligibility
	 */
	private DelegationEligibility $eligibility;
	/**
	 * Bind page data and asset identity.
	 *
	 * @param string                     $plugin_file Main file.
	 * @param WpSiteSettings             $settings Validated settings service.
	 * @param AbilityCatalog             $catalog Reviewed tool metadata.
	 * @param DelegationEligibility|null $eligibility Optional protected-account boundary.
	 */
	public function __construct( private string $plugin_file, private WpSiteSettings $settings, private AbilityCatalog $catalog, ?DelegationEligibility $eligibility = null ) {
		$this->eligibility = $eligibility ?? new DelegationEligibility();
	}

	/** Register only WordPress administration and profile hooks. */
	public function register(): void {
		add_action( 'show_user_profile', array( $this, 'profile' ) );
		add_action( 'edit_user_profile', array( $this, 'profile' ) );
		add_action( 'personal_options_update', array( $this, 'save_preferences' ) );
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'settings_api' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_filter( 'option_page_capability_' . self::SETTINGS_GROUP, static fn(): string => Capabilities::MANAGE );
	}

	/** Register the six management pages without adding persistent roles. */
	public function menu(): void {
		add_menu_page( __( 'Agent Hub', 'xnetvn-agent-hub-wp' ), __( 'Agent Hub', 'xnetvn-agent-hub-wp' ), Capabilities::MANAGE, 'xnetvn-agent-hub-wp', fn() => $this->render( 'overview' ), 'dashicons-admin-network' );
		foreach ( $this->titles() as $view => $title ) {
			if ( 'overview' === $view ) {
				add_submenu_page( 'xnetvn-agent-hub-wp', $title, $title, Capabilities::MANAGE, 'xnetvn-agent-hub-wp' );
			} else {
				add_submenu_page( 'xnetvn-agent-hub-wp', $title, $title, Capabilities::MANAGE, 'xnetvn-agent-hub-wp-' . $view, fn() => $this->render( $view ) );
			}
		}
	}

	/**
	 * Render keys only for an eligible owner or their site manager.
	 *
	 * @param WP_User $user Profile owner.
	 */
	public function profile( WP_User $user ): void {
		if ( null === $this->readable_settings() ) {
			return;
		}
		if ( ! user_can( $user, Capabilities::USE ) || ( get_current_user_id() !== $user->ID && ! current_user_can( Capabilities::MANAGE ) ) ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Agent Hub API Keys', 'xnetvn-agent-hub-wp' ) . '</h2>';
		if ( ! $this->eligibility->check( $user->ID )->allowed ) {
			$this->protected_personal_notice();
			return;
		}
		echo '<div class="xnetvn-agent-hub" data-view="keys" data-all="0" data-user-id="' . esc_attr( (string) $user->ID ) . '" aria-busy="false"><noscript><p>' . esc_html__( 'Enable JavaScript to use the Agent Hub admin screens.', 'xnetvn-agent-hub-wp' ) . '</p></noscript></div>';
	}

	/**
	 * Save only the current owner's preference under its explicit profile nonce.
	 *
	 * @param int $user_id Profile owner.
	 */
	public function save_preferences( int $user_id ): void {
		if ( get_current_user_id() !== $user_id || ! isset( $_POST['xnetvn_agent_hub_wp_notifications_nonce'] ) || ! is_string( $_POST['xnetvn_agent_hub_wp_notifications_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['xnetvn_agent_hub_wp_notifications_nonce'] ) ), 'xnetvn_agent_hub_wp_notifications' ) ) {
			return;
		}
		update_user_meta( $user_id, 'xnetvn_agent_hub_wp_notifications', isset( $_POST['xnetvn_agent_hub_wp_notifications'] ) ? '1' : '0' );
	}

	/**
	 * Load assets only on profile or the plugin's own pages.
	 *
	 * Corrupt settings leave the script out, because its configuration comes from them, and
	 * print the read-only notice instead. The Settings page renders its own notice.
	 *
	 * @param string $hook Admin screen hook.
	 */
	public function assets( string $hook ): void {
		if ( ! in_array( $hook, array( 'profile.php', 'user-edit.php' ), true ) && ! str_contains( $hook, '_page_xnetvn-agent-hub-wp' ) ) {
			return;
		}
		if ( in_array( $hook, array( 'profile.php', 'user-edit.php' ), true ) ) {
			$this->react_assets( 'profile', $this->profile_owner_id( $hook ) );
			return;
		}
		$view = $this->hook_view( $hook );
		if ( null !== $view && in_array( $view, $this->react_views(), true ) ) {
			$this->react_assets( $view, get_current_user_id() );
		}
	}

	/**
	 * Resolve the profile owner id for the current profile screen request.
	 *
	 * @param string $hook Admin screen hook.
	 * @return int Viewed user id, or the current user for the own profile.
	 */
	private function profile_owner_id( string $hook ): int {
		if ( 'profile.php' === $hook ) {
			return get_current_user_id();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only core screen selection; no state changes.
		return isset( $_GET['user_id'] ) && is_scalar( $_GET['user_id'] ) ? (int) $_GET['user_id'] : 0;
	}

	/**
	 * Build the profile and keys configuration passed to the React bundle.
	 *
	 * @param int                 $user_id  Target owner.
	 * @param array<string,mixed> $settings Validated site settings.
	 * @return array<string,mixed>
	 */
	private function keys_config( int $user_id, array $settings ): array {
		$eligible = $this->eligibility->check( $user_id )->allowed;
		$max_days = (int) $settings['max_key_lifetime_days'];
		$config   = array(
			'eligible'        => $eligible,
			'canCreateUsers'  => current_user_can( 'create_users' ),
			'userNewUrl'      => admin_url( 'user-new.php' ),
			'maxDays'         => $max_days,
			'defaultDays'     => min( 90, $max_days ),
			'allowedTiers'    => array(),
			'allowedToolsets' => array(),
			'abilityNames'    => array(),
		);
		if ( ! $eligible ) {
			return $config;
		}
		$capabilities = array(
			'read'        => Capabilities::USE,
			'write'       => 'edit_posts',
			'destructive' => 'delete_posts',
		);
		$ceiling      = RiskTier::from( (string) $settings['tier_ceiling'] );
		foreach ( RiskTier::cases() as $tier ) {
			if ( $tier->atMost( $ceiling ) && user_can( $user_id, $capabilities[ $tier->value ] ) ) {
				$config['allowedTiers'][] = $tier->value;
			}
		}
		$toolsets = array( 'system' => true );
		foreach ( $this->catalog->all() as $definition ) {
			$descriptor               = $definition->descriptor();
			$config['abilityNames'][] = $descriptor->name;
			if ( user_can( $user_id, $descriptor->visibility_cap ) ) {
				$toolsets[ $descriptor->toolset ] = true;
			}
		}
		$config['allowedToolsets'] = array_keys( $toolsets );
		return $config;
	}

	/**
	 * Map a plugin screen hook to its view name.
	 *
	 * @param string $hook Admin screen hook.
	 * @return string|null View name, or null for profile screens.
	 */
	private function hook_view( string $hook ): ?string {
		if ( 'toplevel_page_xnetvn-agent-hub-wp' === $hook ) {
			return 'overview';
		}
		// The text before "_page_" is the menu title, which a translation changes.
		$marker = '_page_xnetvn-agent-hub-wp-';
		$at     = strpos( $hook, $marker );
		if ( false !== $at ) {
			$view = substr( $hook, $at + strlen( $marker ) );
			return isset( $this->titles()[ $view ] ) ? $view : null;
		}
		return null;
	}

	/**
	 * Views rendered by the built React admin shell.
	 *
	 * @return array<string>
	 */
	private function react_views(): array {
		return array( 'overview', 'keys', 'activity', 'tools', 'settings', 'help' );
	}

	/**
	 * Enqueue the built admin bundle for a React-rendered screen.
	 *
	 * Corrupt settings keep the shared read-only notice and enqueue nothing. A
	 * missing build file shows a clear notice and enqueues nothing, so the page
	 * stays readable.
	 *
	 * @param string $view        Screen name ('profile' for profile screens).
	 * @param int    $target_user Viewed user id; zero falls back to the current user.
	 */
	private function react_assets( string $view = 'overview', int $target_user = 0 ): void {
		$settings = $this->readable_settings();
		if ( null === $settings ) {
			if ( 'settings' !== $view ) {
				add_action( 'admin_notices', array( $this, 'corrupt_settings_notice' ) );
				add_action( 'network_admin_notices', array( $this, 'corrupt_settings_notice' ) );
			}
			return;
		}
		$assets     = plugin_dir_path( $this->plugin_file ) . 'assets/admin/';
		$asset_file = $assets . 'index.asset.php';
		$script     = $assets . 'index.js';
		$style      = $assets . 'index.css';
		if ( ! is_readable( $script ) || ! is_readable( $asset_file ) || ! is_readable( $style ) ) {
			add_action( 'admin_notices', array( $this, 'missing_build_notice' ) );
			add_action( 'network_admin_notices', array( $this, 'missing_build_notice' ) );
			return;
		}
		$asset = include $asset_file;
		$asset = is_array( $asset ) ? $asset : array();
		$deps  = array();
		if ( isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ) {
			foreach ( $asset['dependencies'] as $dependency ) {
				if ( is_string( $dependency ) && '' !== $dependency ) {
					$deps[] = $dependency;
				}
			}
		}
		$built  = isset( $asset['version'] ) && is_string( $asset['version'] ) && '' !== $asset['version'] ? $asset['version'] : XNETVN_AGENT_HUB_WP_VERSION;
		$config = array(
			'namespace' => '/' . ManagementGate::REST_NAMESPACE,
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'userId'    => get_current_user_id(),
			'adminUrl'  => admin_url(),
			'endpoint'  => rest_url( 'xnetvn-agent-hub-wp/mcp' ),
			'usersUrl'  => current_user_can( 'list_users' ) ? admin_url( 'users.php' ) : '',
		);
		if ( 'keys' === $view || 'profile' === $view ) {
			$owner          = $target_user > 0 ? $target_user : get_current_user_id();
			$keys           = $this->keys_config( $owner, $settings );
			$config['keys'] = $keys;
			if ( 'profile' === $view && get_current_user_id() === $owner && true === $keys['eligible'] ) {
				$config['notifications'] = array(
					'enabled'   => '0' !== get_user_meta( $owner, 'xnetvn_agent_hub_wp_notifications', true ),
					'nonce'     => wp_create_nonce( 'xnetvn_agent_hub_wp_notifications' ),
					'name'      => 'xnetvn_agent_hub_wp_notifications',
					'nonceName' => 'xnetvn_agent_hub_wp_notifications_nonce',
				);
			}
		}
		if ( 'settings' === $view ) {
			$config['settings'] = $this->settings_config( $settings );
		}
		wp_enqueue_style( self::APP_HANDLE, plugins_url( 'assets/admin/index.css', $this->plugin_file ), array( 'wp-components' ), $built );
		wp_enqueue_script( self::APP_HANDLE, plugins_url( 'assets/admin/index.js', $this->plugin_file ), $deps, $built, true );
		wp_set_script_translations( self::APP_HANDLE, 'xnetvn-agent-hub-wp', dirname( $this->plugin_file ) . '/languages' );
		wp_localize_script( self::APP_HANDLE, 'xnetvnAgentHubConfig', $config );
	}

	/** Print the read-only notice when the committed admin build is missing. */
	public function missing_build_notice(): void {
		if ( current_user_can( Capabilities::MANAGE ) ) {
			$this->build_unavailable();
		}
	}

	/** Print the missing-build notice without exposing any filesystem path. */
	private function build_unavailable(): void {
		echo '<div class="notice notice-error xnetvn-build-missing" role="alert" tabindex="0"><p>' . esc_html__( 'The Agent Hub admin interface build is missing, so this screen cannot load. Rebuild the committed interface and reload this page.', 'xnetvn-agent-hub-wp' ) . '</p></div>';
	}

	/** Print the read-only notice at the top of a screen for users who can edit posts. */
	public function corrupt_settings_notice(): void {
		if ( current_user_can( 'edit_posts' ) ) {
			$this->settings_unavailable( 'notice notice-error xnetvn-settings-errors' );
		}
	}

	/** Register non-autoloaded settings with a server-side sanitizer. */
	public function settings_api(): void {
		// Seed the defaults only when the database confirms no row exists; a stored row that cannot be read is kept.
		$missing = new \stdClass();
		try {
			if ( StoredOption::read( WpSiteSettings::OPTION, $missing ) === $missing ) {
				add_option( WpSiteSettings::OPTION, WpSiteSettings::DEFAULTS, '', false );
			}
		} catch ( StorageException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- An unconfirmed stored row is kept; register the settings without writing defaults.
		}
		register_setting(
			self::SETTINGS_GROUP,
			WpSiteSettings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => WpSiteSettings::DEFAULTS,
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Convert HTML field representations then validate through the same settings service.
	 *
	 * @param mixed $input Submitted settings, never trusted.
	 * @return mixed Valid merged settings or the unchanged previous value.
	 * @throws \InvalidArgumentException Caught and reported as a settings error for invalid fields.
	 */
	public function sanitize_settings( mixed $input ): mixed {
		try {
			if ( ! is_array( $input ) ) {
				throw new \InvalidArgumentException( 'Invalid settings.' );
			}
			$mode = $input['allowed_roles_override_mode'] ?? null;
			unset( $input['allowed_roles_override_mode'] );
			$changes = array();
			foreach ( $input as $name => $value ) {
				if ( ! is_string( $name ) || ! array_key_exists( $name, WpSiteSettings::DEFAULTS ) ) {
					throw new \InvalidArgumentException( 'Unknown settings.' );
				}
				$default = WpSiteSettings::DEFAULTS[ $name ];
				if ( is_bool( $default ) && in_array( $value, array( '0', '1' ), true ) ) {
					$value = '1' === $value;
				} elseif ( is_int( $default ) && is_string( $value ) && ctype_digit( $value ) ) {
					$value = (int) $value;
				} elseif ( ( is_array( $default ) || null === $default ) && is_string( $value ) ) {
					$lines = preg_split( '/[\r\n,]+/', $value );
					$value = array_values( array_filter( false === $lines ? array() : $lines, static fn( string $line ): bool => '' !== trim( $line ) ) );
					$value = array_map( 'trim', $value );
				}
				$changes[ $name ] = $value;
			}
			if ( null !== $mode ) {
				if ( ! in_array( $mode, array( '0', '1' ), true ) ) {
					throw new \InvalidArgumentException( 'Invalid role selection.' );
				}
				$changes['allowed_roles_override'] = '0' === $mode ? null : ( $changes['allowed_roles_override'] ?? array() );
			}
			return $this->settings->prepare_update( $changes );
		} catch ( \Throwable ) {
			add_settings_error( WpSiteSettings::OPTION, 'xnetvn_agent_hub_wp_invalid_settings', __( 'Settings were not saved. Check the field types, roles, origins and CIDR ranges.', 'xnetvn-agent-hub-wp' ) );
			try {
				return StoredOption::read( WpSiteSettings::OPTION, WpSiteSettings::DEFAULTS );
			} catch ( StorageException ) {
				wp_die(
					esc_html__( 'Agent Hub settings could not be read, so nothing was saved. Go back and try again.', 'xnetvn-agent-hub-wp' ),
					'',
					array(
						'response'  => 503,
						'back_link' => true,
					)
				);
			}
		}
	}

	/**
	 * Render an authorized management page with late escaping.
	 *
	 * @param string $view Reviewed view name.
	 */
	public function render( string $view ): void {
		if ( ! current_user_can( Capabilities::MANAGE ) || ! isset( $this->titles()[ $view ] ) ) {
			wp_die( esc_html__( 'You cannot manage Agent Hub.', 'xnetvn-agent-hub-wp' ) );
		}
		if ( in_array( $view, $this->react_views(), true ) ) {
			if ( 'settings' === $view && null === $this->readable_settings() ) {
				echo '<div class="wrap"><h1>' . esc_html( $this->titles()['settings'] ) . '</h1>';
				$this->settings_unavailable();
				echo '</div>';
				return;
			}
			echo '<div class="wrap"><div class="xnetvn-agent-hub" data-view="' . esc_attr( $view ) . '"';
			if ( 'keys' === $view ) {
				echo ' data-all="1" data-user-id="' . esc_attr( (string) get_current_user_id() ) . '"';
			}
			echo ' aria-busy="false"><noscript><p>' . esc_html__( 'Enable JavaScript to use the Agent Hub admin screens.', 'xnetvn-agent-hub-wp' ) . '</p></noscript></div></div>';
		}
	}

	/**
	 * State the fail-closed personal-key boundary without leaking role state.
	 */
	private function protected_personal_notice(): void {
		echo '<div class="notice notice-info inline" data-protected-personal-notice><p>' . esc_html__( 'MCP keys are not available for this account. Administrators cannot hold a key: sign in with an account that has a role with fewer permissions, and create the key there.', 'xnetvn-agent-hub-wp' );
		if ( current_user_can( 'create_users' ) ) {
			echo ' <a href="' . esc_url( admin_url( 'user-new.php' ) ) . '">' . esc_html__( 'Create a new account', 'xnetvn-agent-hub-wp' ) . '</a>';
		}
		echo '</p></div>';
	}

	/**
	 * Read the validated settings once, or null when the stored value is corrupt.
	 *
	 * Only the storage failure is handled, so any other error still surfaces.
	 *
	 * @return array<string,mixed>|null
	 */
	private function readable_settings(): ?array {
		try {
			return $this->settings->all();
		} catch ( StorageException ) {
			return null;
		}
	}

	/**
	 * Render the read-only repair notice without naming any stored value.
	 *
	 * WordPress hoists every div.notice to the top of the screen, so a notice inside the page
	 * keeps the default class and only the admin notice hooks pass the core classes.
	 *
	 * @param string $css_class Container classes.
	 */
	private function settings_unavailable( string $css_class = 'xnetvn-settings-errors' ): void {
		echo '<div class="' . esc_attr( $css_class ) . '" role="alert" tabindex="0"><p>' . esc_html__( 'Stored settings are unavailable, so this screen is read-only. Repair requires an explicit replacement of the invalid fields through the management API. No default value is written and no policy is changed for you.', 'xnetvn-agent-hub-wp' ) . '</p></div>';
	}

	/**
	 * Canonical translated menu titles.
	 *
	 * @return array<string,string>
	 */
	private function titles(): array {
		return array(
			'overview' => __( 'Overview', 'xnetvn-agent-hub-wp' ),
			'keys'     => __( 'Keys', 'xnetvn-agent-hub-wp' ),
			'activity' => __( 'Activity', 'xnetvn-agent-hub-wp' ),
			'tools'    => __( 'Tools', 'xnetvn-agent-hub-wp' ),
			'settings' => __( 'Settings', 'xnetvn-agent-hub-wp' ),
			'help'     => __( 'Help', 'xnetvn-agent-hub-wp' ),
		);
	}

	/**
	 * Build the Settings screen metadata passed to the React bundle.
	 *
	 * Values, labels, help, warnings, numeric bounds and group order come from
	 * the same maps the sanitizer and WpSiteSettings define. No value is
	 * formatted or echoed into markup here.
	 *
	 * @param array<string,mixed> $settings Validated site settings.
	 * @return array<string,mixed>
	 */
	private function settings_config( array $settings ): array {
		$labels   = $this->setting_labels();
		$help     = $this->setting_help();
		$warnings = $this->setting_warnings();
		$groups   = array();
		foreach ( $this->setting_groups() as $group => $spec ) {
			$fields = array();
			foreach ( $spec['fields'] as $name ) {
				$default = WpSiteSettings::DEFAULTS[ $name ];
				$type    = is_bool( $default ) ? 'boolean' : ( is_int( $default ) ? 'integer' : ( 'tier_ceiling' === $name ? 'select' : 'list' ) );
				$field   = array(
					'name'    => $name,
					'type'    => $type,
					'label'   => $labels[ $name ],
					'help'    => $help[ $name ],
					'warning' => $warnings[ $name ] ?? '',
				);
				if ( is_int( $default ) ) {
					$range        = WpSiteSettings::numeric_range( $name );
					$field['min'] = $range[0];
					$field['max'] = $range[1];
				}
				if ( 'tier_ceiling' === $name ) {
					$field['options'] = array( 'read', 'write', 'destructive' );
				}
				$fields[] = $field;
			}
			$groups[] = array(
				'id'     => $group,
				'title'  => $spec['title'],
				'help'   => $spec['help'],
				'fields' => $fields,
			);
		}
		return array(
			'groups'        => $groups,
			'fields'        => $settings,
			'roleModeLabel' => __( 'Use this custom role list (empty denies all roles)', 'xnetvn-agent-hub-wp' ),
			'roleModeHelp'  => __( 'Off keeps the default WordPress roles. On with an empty list denies every role. On with a list allows only those roles.', 'xnetvn-agent-hub-wp' ),
			'listNote'      => __( 'List fields accept one value per line. Trusted proxy headers only work with an explicitly trusted proxy CIDR. A higher ceiling increases permitted risk but never bypasses WordPress permissions.', 'xnetvn-agent-hub-wp' ),
			'trashNote'     => __( 'The write level includes moving posts to the trash.', 'xnetvn-agent-hub-wp' ),
		);
	}

	/**
	 * Ordered settings groups for the management screen.
	 *
	 * Every stored setting appears exactly once, in the same wording the
	 * sanitizer and WpSiteSettings define. The map only adds structure and
	 * guidance: it never adds, renames or drops a field.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function setting_groups(): array {
		return array(
			'access'        => array(
				'title'  => __( 'Access', 'xnetvn-agent-hub-wp' ),
				'help'   => __( 'Decide who may call the MCP endpoint and the highest risk a key can request.', 'xnetvn-agent-hub-wp' ),
				'fields' => array( 'enabled', 'allowed_roles_override', 'tier_ceiling', 'disable_adapter_default_server' ),
			),
			'network'       => array(
				'title'  => __( 'Network', 'xnetvn-agent-hub-wp' ),
				'help'   => __( 'Restrict where requests may come from and which proxy headers are believed.', 'xnetvn-agent-hub-wp' ),
				'fields' => array( 'allowed_origins', 'site_ip_allowlist', 'trusted_proxy_headers', 'trusted_proxy_cidrs', 'fallback_header_enabled' ),
			),
			'limits'        => array(
				'title'  => __( 'Limits', 'xnetvn-agent-hub-wp' ),
				'help'   => __( 'Bound key use and response size so one key cannot exhaust the site.', 'xnetvn-agent-hub-wp' ),
				'fields' => array( 'max_keys_per_user', 'max_key_lifetime_days', 'rate_limit_key_per_min', 'rate_limit_auth_fail_per_min_ip', 'output_max_bytes' ),
			),
			'audit'         => array(
				'title'  => __( 'Audit and data', 'xnetvn-agent-hub-wp' ),
				'help'   => __( 'Choose how long activity is kept and what happens to stored plugin data.', 'xnetvn-agent-hub-wp' ),
				'fields' => array( 'audit_retention_days', 'anonymize_ip', 'delete_data_on_uninstall' ),
			),
			'notifications' => array(
				'title'  => __( 'Notifications', 'xnetvn-agent-hub-wp' ),
				'help'   => __( 'Choose the key events that email owners.', 'xnetvn-agent-hub-wp' ),
				'fields' => array( 'notify_key_created', 'notify_key_revoked', 'notify_key_expiring', 'notify_unusual_ip' ),
			),
			'media'         => array(
				'title'  => __( 'Media', 'xnetvn-agent-hub-wp' ),
				'help'   => __( 'Bound uploads and image size for media tools.', 'xnetvn-agent-hub-wp' ),
				'fields' => array( 'media_data_max_bytes', 'media_pixels_max', 'media_mime_denylist' ),
			),
		);
	}

	/**
	 * Plain-language help for every stored setting, keyed by field name.
	 *
	 * @return array<string,string>
	 */
	private function setting_help(): array {
		return array(
			'enabled'                         => __( 'Turn the MCP endpoint off to stop every key without deleting keys or settings.', 'xnetvn-agent-hub-wp' ),
			'allowed_roles_override'          => __( 'One WordPress role per line. Used only when the custom role list control above is switched on.', 'xnetvn-agent-hub-wp' ),
			'tier_ceiling'                    => __( 'The highest risk tier any key on this site may request. Existing higher-tier keys stop working.', 'xnetvn-agent-hub-wp' ),
			'disable_adapter_default_server'  => __( 'Stop the MCP adapter from registering its own default server. This plugin endpoint keeps working.', 'xnetvn-agent-hub-wp' ),
			'allowed_origins'                 => __( 'One browser origin per line, for example https://app.example.com. Empty allows only this site.', 'xnetvn-agent-hub-wp' ),
			'site_ip_allowlist'               => __( 'One CIDR range per line, for example 203.0.113.0/24. Empty allows every IP address.', 'xnetvn-agent-hub-wp' ),
			'trusted_proxy_headers'           => __( 'Only X-Forwarded-Proto is accepted, and only from a trusted proxy network.', 'xnetvn-agent-hub-wp' ),
			'trusted_proxy_cidrs'             => __( 'One CIDR range per line. Proxy headers are read only for these networks.', 'xnetvn-agent-hub-wp' ),
			'fallback_header_enabled'         => __( 'Accept the X-XNETVN-API-KEY header when the Authorization header is missing.', 'xnetvn-agent-hub-wp' ),
			'max_keys_per_user'               => __( 'Active keys one user may hold. Creating one more is refused.', 'xnetvn-agent-hub-wp' ),
			'max_key_lifetime_days'           => __( 'The longest expiry a key can request.', 'xnetvn-agent-hub-wp' ),
			'rate_limit_key_per_min'          => __( 'Requests one key may send per minute.', 'xnetvn-agent-hub-wp' ),
			'rate_limit_auth_fail_per_min_ip' => __( 'Failed authentication attempts one IP address may make per minute before it is throttled.', 'xnetvn-agent-hub-wp' ),
			'output_max_bytes'                => __( 'The largest tool response returned before it is truncated.', 'xnetvn-agent-hub-wp' ),
			'audit_retention_days'            => __( 'Days audit records are kept before the scheduled cleanup removes them.', 'xnetvn-agent-hub-wp' ),
			'anonymize_ip'                    => __( 'Store masked IP addresses in audit records and key metadata.', 'xnetvn-agent-hub-wp' ),
			'delete_data_on_uninstall'        => __( 'Remove keys, audit records and settings when the plugin is deleted.', 'xnetvn-agent-hub-wp' ),
			'notify_key_created'              => __( 'Email the owner when a key is created.', 'xnetvn-agent-hub-wp' ),
			'notify_key_revoked'              => __( 'Email the owner when an administrator revokes a key.', 'xnetvn-agent-hub-wp' ),
			'notify_key_expiring'             => __( 'Email the owner before a key expires.', 'xnetvn-agent-hub-wp' ),
			'notify_unusual_ip'               => __( 'Email the owner when a key is used from an unusual IP address.', 'xnetvn-agent-hub-wp' ),
			'media_data_max_bytes'            => __( 'The largest uploaded media payload accepted.', 'xnetvn-agent-hub-wp' ),
			'media_pixels_max'                => __( 'The largest image accepted, measured in pixels.', 'xnetvn-agent-hub-wp' ),
			'media_mime_denylist'             => __( 'One MIME type per line, for example image/svg+xml, refused in addition to the built-in list.', 'xnetvn-agent-hub-wp' ),
		);
	}

	/**
	 * Inline risk notes for the choices that widen access or destroy data.
	 *
	 * Notes never change a default; they explain the consequence before saving.
	 *
	 * @return array<string,string>
	 */
	private function setting_warnings(): array {
		return array(
			'trusted_proxy_headers'    => __( 'Trusting this header without a matching proxy network lets any client forge the client IP address.', 'xnetvn-agent-hub-wp' ),
			'trusted_proxy_cidrs'      => __( 'Add only networks you control. A wrong entry hides the real client IP address from rate limits and audit records.', 'xnetvn-agent-hub-wp' ),
			'fallback_header_enabled'  => __( 'The fallback header is a second way to send a key. Some hosts forward or log it differently from Authorization.', 'xnetvn-agent-hub-wp' ),
			'delete_data_on_uninstall' => __( 'Deleting the plugin removes every key and audit record. Export what you need first.', 'xnetvn-agent-hub-wp' ),
		);
	}

	/**
	 * User-facing settings labels avoid displaying raw internal option names.
	 *
	 * @return array<string,string>
	 */
	private function setting_labels(): array {
		return array(
			'enabled'                         => __( 'Enable the MCP server', 'xnetvn-agent-hub-wp' ),
			'allowed_roles_override'          => __( 'Custom allowed roles', 'xnetvn-agent-hub-wp' ),
			'tier_ceiling'                    => __( 'Maximum risk tier for this site', 'xnetvn-agent-hub-wp' ),
			'max_keys_per_user'               => __( 'Maximum active keys per user', 'xnetvn-agent-hub-wp' ),
			'max_key_lifetime_days'           => __( 'Maximum key lifetime in days', 'xnetvn-agent-hub-wp' ),
			'allowed_origins'                 => __( 'Additional allowed browser origins', 'xnetvn-agent-hub-wp' ),
			'site_ip_allowlist'               => __( 'Allowed IP networks for this site', 'xnetvn-agent-hub-wp' ),
			'trusted_proxy_headers'           => __( 'Trusted TLS proxy header names', 'xnetvn-agent-hub-wp' ),
			'trusted_proxy_cidrs'             => __( 'Trusted proxy IP networks', 'xnetvn-agent-hub-wp' ),
			'fallback_header_enabled'         => __( 'Accept the fallback API key header', 'xnetvn-agent-hub-wp' ),
			'rate_limit_key_per_min'          => __( 'Requests per key per minute', 'xnetvn-agent-hub-wp' ),
			'rate_limit_auth_fail_per_min_ip' => __( 'Failed authentication attempts per IP per minute', 'xnetvn-agent-hub-wp' ),
			'output_max_bytes'                => __( 'Maximum tool output in bytes', 'xnetvn-agent-hub-wp' ),
			'audit_retention_days'            => __( 'Audit retention in days', 'xnetvn-agent-hub-wp' ),
			'anonymize_ip'                    => __( 'Mask IP addresses in audit and key metadata', 'xnetvn-agent-hub-wp' ),
			'disable_adapter_default_server'  => __( 'Disable the adapter default server', 'xnetvn-agent-hub-wp' ),
			'notify_key_created'              => __( 'Notify owners when keys are created', 'xnetvn-agent-hub-wp' ),
			'notify_key_revoked'              => __( 'Notify owners when an administrator revokes a key', 'xnetvn-agent-hub-wp' ),
			'notify_key_expiring'             => __( 'Notify owners before keys expire', 'xnetvn-agent-hub-wp' ),
			'notify_unusual_ip'               => __( 'Notify owners about unusual IP use', 'xnetvn-agent-hub-wp' ),
			'media_data_max_bytes'            => __( 'Data upload maximum bytes', 'xnetvn-agent-hub-wp' ),
			'media_pixels_max'                => __( 'Maximum image pixels', 'xnetvn-agent-hub-wp' ),
			'media_mime_denylist'             => __( 'Additional denied media MIME types', 'xnetvn-agent-hub-wp' ),
			'delete_data_on_uninstall'        => __( 'Delete plugin data when uninstalled', 'xnetvn-agent-hub-wp' ),
		);
	}
}
