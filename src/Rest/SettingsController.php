<?php
/**
 * Site management settings, status and safe diagnostics.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use XNetVN\AgentHubWP\Audit\Retention;
use XNetVN\AgentHubWP\Auth\DelegationEligibility;
use XNetVN\AgentHubWP\Contracts\AbilityCatalog;
use XNetVN\AgentHubWP\Contracts\KeyRepository;
use XNetVN\AgentHubWP\Contracts\SiteSettings;
use XNetVN\AgentHubWP\Http\TransportGuard;
use XNetVN\AgentHubWP\Mcp\ServerGateway;
use XNetVN\AgentHubWP\Persistence\Migrator;
use XNetVN\AgentHubWP\Persistence\SettingsValidationException;
use XNetVN\AgentHubWP\Persistence\WpSiteSettings;

/** Sensitive configuration is accessible only through cookie-authenticated site management. */
final class SettingsController extends ManagementController {
	/**
	 * Protected-account eligibility for the site-level eligible account field.
	 *
	 * @var DelegationEligibility
	 */
	private DelegationEligibility $eligibility;
	/**
	 * Bind reviewed management services.
	 *
	 * @param ManagementGate             $gate Cookie boundary.
	 * @param SiteSettings               $settings Site options.
	 * @param AbilityCatalog             $catalog Reviewed metadata.
	 * @param KeyRepository              $keys Metadata counts.
	 * @param ServerGateway              $gateway Adapter diagnostics boundary.
	 * @param TransportGuard             $transport Transport policy.
	 * @param DelegationEligibility|null $eligibility Optional protected-account boundary.
	 */
	public function __construct( ManagementGate $gate, private SiteSettings $settings, private AbilityCatalog $catalog, private KeyRepository $keys, private ServerGateway $gateway, private TransportGuard $transport, ?DelegationEligibility $eligibility = null ) {
		parent::__construct( $gate );
		$this->eligibility = $eligibility ?? new DelegationEligibility();
	}

	/** Register settings and diagnostics routes with explicit permission callbacks. */
	public function register_routes(): void {
		register_rest_route(
			ManagementGate::REST_NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'put_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => self::setting_args(),
				),
			)
		);
		register_rest_route(
			ManagementGate::REST_NAMESPACE,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'status' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		register_rest_route(
			ManagementGate::REST_NAMESPACE,
			'/diagnostics/auth-header',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'auth_header' ),
				'permission_callback' => array( $this, 'can_login' ),
			)
		);
		register_rest_route(
			ManagementGate::REST_NAMESPACE,
			'/tools',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'tools' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
	}

	/**
	 * Return validated site configuration, never the separate pepper.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_settings( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			return $this->response( $this->settings->all() );
		} catch ( \Throwable ) {
			return $this->failure( 503 );
		}
	}

	/**
	 * Validate explicit partial settings updates without silently repairing policy.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function put_settings( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = $this->body( $request, array_keys( self::setting_args() ) );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		try {
			return $this->response( $this->settings->update( $body ) );
		} catch ( SettingsValidationException $error ) {
			return new WP_Error(
				'xnetvn_agent_hub_wp_invalid_settings',
				'One or more settings are invalid.',
				array(
					'status' => 400,
					'params' => $error->params(),
				)
			);
		} catch ( \InvalidArgumentException ) {
			return $this->failure( 400 );
		} catch ( \Throwable ) {
			return $this->failure( 503 );
		}
	}

	/**
	 * Return useful operational facts without credentials or server configuration dumps.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function status( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$version  = get_option( Migrator::VERSION_OPTION, null );
			$next     = wp_next_scheduled( Retention::HOOK );
			$settings = $this->settings->all();
			return $this->response(
				array_merge(
					array(
						'endpoint'          => rest_url( 'xnetvn-agent-hub-wp/mcp' ),
						'https'             => is_ssl(),
						'transport_allowed' => $this->transport->is_secure(),
						'adapter'           => $this->gateway->diagnostics(),
						'ability_count'     => count( $this->catalog->all() ),
						'key_count'         => $this->keys->count_all(),
						'db_version'        => is_numeric( $version ) ? (int) $version : null,
						'audit_cron_next'   => false === $next ? null : gmdate( DATE_ATOM, $next ),
					),
					$this->overview_fields( $settings )
				)
			);
		} catch ( \Throwable ) {
			return $this->failure( 503 );
		}
	}

	/**
	 * Compute the four Overview checklist fields as booleans and counts only.
	 *
	 * `has_eligible_account` is site-level: true when at least one bounded
	 * candidate account passes DelegationEligibility::check(). The ticket wording
	 * "current user's delegation eligibility" cannot be true for any /status
	 * caller because every caller holds site management, which
	 * DelegationEligibility always denies as a protected account.
	 *
	 * @param array<string,mixed> $settings Validated site settings.
	 * @return array{enabled:bool,has_eligible_account:bool,active_key_count:int,has_used_key:bool}
	 */
	private function overview_fields( array $settings ): array {
		return array(
			'enabled'              => true === ( $settings['enabled'] ?? false ),
			'has_eligible_account' => $this->has_eligible_account( $settings ),
			'active_key_count'     => $this->keys->count_all( array( 'state' => 'active' ) ),
			'has_used_key'         => $this->has_used_key(),
		);
	}

	/**
	 * Whether one bounded candidate account on this site may hold a personal key.
	 *
	 * The candidate window is bounded to 100 accounts on purpose: the field is a
	 * boolean status hint, not an exhaustive account audit.
	 *
	 * @param array<string,mixed> $settings Validated site settings.
	 * @return bool
	 */
	private function has_eligible_account( array $settings ): bool {
		$override   = $settings['allowed_roles_override'] ?? null;
		$candidates = array();
		if ( is_array( $override ) ) {
			foreach ( $override as $role ) {
				if ( ! is_string( $role ) || '' === $role ) {
					continue;
				}
				$ids = get_users(
					array(
						'role'    => $role,
						'fields'  => 'ID',
						'number'  => 100,
						'orderby' => 'ID',
						'order'   => 'ASC',
					)
				);
				foreach ( is_array( $ids ) ? $ids : array() as $id ) {
					$candidates[ (int) $id ] = true;
				}
				if ( count( $candidates ) >= 100 ) {
					break;
				}
			}
		} else {
			$ids = get_users(
				array(
					'capability' => 'edit_posts',
					'fields'     => 'ID',
					'number'     => 100,
					'orderby'    => 'ID',
					'order'      => 'ASC',
				)
			);
			foreach ( is_array( $ids ) ? $ids : array() as $id ) {
				$candidates[ (int) $id ] = true;
			}
		}
		foreach ( array_keys( $candidates ) as $id ) {
			if ( $id > 0 && $this->eligibility->check( $id )->allowed ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether any active key has a recorded last use.
	 *
	 * Reads active keys in bounded pages of 100 (up to 100 pages) so a used key
	 * beyond the repository's default page size is never missed.
	 *
	 * @return bool
	 */
	private function has_used_key(): bool {
		$page = 1;
		do {
			$batch = $this->keys->list_all(
				array(
					'state'    => 'active',
					'page'     => $page,
					'per_page' => 100,
				)
			);
			foreach ( $batch as $key ) {
				if ( $key->last_used_at instanceof \DateTimeImmutable ) {
					return true;
				}
			}
			++$page;
			$count = count( $batch );
		} while ( 100 === $count && $page <= 100 );
		return false;
	}

	/**
	 * Report header presence only; never return, hash or log any value.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function auth_header( WP_REST_Request $request ): WP_REST_Response {
		return $this->response(
			array(
				'authorization_present'          => isset( $_SERVER['HTTP_AUTHORIZATION'] ),
				'redirect_authorization_present' => isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ),
				'fallback_header_present'        => isset( $_SERVER['HTTP_X_XNETVN_API_KEY'] ),
			)
		);
	}

	/**
	 * Return reviewed tool metadata for the management catalog.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function tools( WP_REST_Request $request ): WP_REST_Response {
		$items = array();
		foreach ( $this->catalog->all() as $definition ) {
			$descriptor = $definition->descriptor();
			$items[]    = array(
				'name'           => $descriptor->name,
				'tool_name'      => $definition->tool_name(),
				'label'          => $definition->label(),
				'description'    => $definition->description(),
				'tier'           => $descriptor->tier->value,
				'toolset'        => $descriptor->toolset,
				'visibility_cap' => $descriptor->visibility_cap,
			);
		}
		return $this->response( $items );
	}

	/**
	 * Generate known-field schemas from security defaults; values are also service-validated.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function setting_args(): array {
		$args = array();
		foreach ( WpSiteSettings::DEFAULTS as $name => $default ) {
			if ( is_bool( $default ) ) {
				$args[ $name ] = array( 'type' => 'boolean' );
			} elseif ( is_int( $default ) ) {
				$args[ $name ] = array(
					'type'    => 'integer',
					'minimum' => WpSiteSettings::numeric_range( $name )[0],
					'maximum' => WpSiteSettings::numeric_range( $name )[1],
				);
			} elseif ( 'tier_ceiling' === $name ) {
				$args[ $name ] = array(
					'type' => 'string',
					'enum' => array( 'read', 'write', 'destructive' ),
				);
			} else {
				$args[ $name ] = array(
					'type'     => null === $default ? array( 'array', 'null' ) : 'array',
					'maxItems' => 100,
					'items'    => array(
						'type'      => 'string',
						'maxLength' => 191,
					),
				);
			}
		}
		return $args;
	}
}
