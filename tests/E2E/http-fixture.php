<?php
/**
 * WP-CLI control for disposable HTTP evidence; credentials never reach stdout.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'XNETVN_RTL' ) || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
	exit( 2 );
}

use XNetVN\AgentHubWP\Abilities\DefinitionFactory;
use XNetVN\AgentHubWP\Abilities\OutputPipeline;
use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Abilities\SchemaBuilder;
use XNetVN\AgentHubWP\Abilities\SiteDispatcher;
use XNetVN\AgentHubWP\Auth\KeyGenerator;
use XNetVN\AgentHubWP\Auth\KeyService;
use XNetVN\AgentHubWP\Auth\PepperStore;
use XNetVN\AgentHubWP\Auth\SiteKeyService;
use XNetVN\AgentHubWP\Auth\SiteTokenCodec;
use XNetVN\AgentHubWP\Abilities\Packs\Users\BanSnapshot;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Http\RequestScope;
use XNetVN\AgentHubWP\Persistence\SiteKeyLock;
use XNetVN\AgentHubWP\Persistence\WpdbKeyRepository;
use XNetVN\AgentHubWP\Persistence\WpdbSiteKeyRepository;
use XNetVN\AgentHubWP\Persistence\WpOwnerLock;
use XNetVN\AgentHubWP\Persistence\WpSiteSettings;
use XNetVN\AgentHubWP\Policy\Policy;
use XNetVN\AgentHubWP\Policy\SitePolicy;
use XNetVN\AgentHubWP\RateLimit\SlidingWindowLimiter;
use XNetVN\AgentHubWP\RateLimit\WpBucketStore;
use XNetVN\AgentHubWP\RateLimit\WpExpensiveBudget;
use XNetVN\AgentHubWP\Support\SystemClock;
use XNetVN\AgentHubWP\Support\Json;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Root-only test fixture files require definite POSIX permissions, not an interactive filesystem transport.

$xnetvn_agent_hub_wp_action = $args[0] ?? 'setup';
$xnetvn_agent_hub_wp_dir    = '/work/.local/http-matrix';
$xnetvn_agent_hub_wp_file   = $xnetvn_agent_hub_wp_dir . '/state.json';
if ( is_link( $xnetvn_agent_hub_wp_dir ) || is_link( $xnetvn_agent_hub_wp_file ) ) {
	throw new RuntimeException( 'HTTP fixture state ownership mismatch.' );
}
if ( 'setup' === $xnetvn_agent_hub_wp_action && file_exists( $xnetvn_agent_hub_wp_file ) ) {
	throw new RuntimeException( 'Reconcile the existing HTTP fixture before setup.' );
}
$xnetvn_agent_hub_wp_state = is_file( $xnetvn_agent_hub_wp_file ) ? Json::array( file_get_contents( $xnetvn_agent_hub_wp_file ) ) : array();
global $wpdb;
$xnetvn_agent_hub_wp_keys = new WpdbKeyRepository( $wpdb, new SystemClock() );


/**
 * Persist progress before the next mutation for interruption reconciliation.
 *
 * @param string              $file Private destination.
 * @param array<string,mixed> $state Ephemeral owned state.
 * @throws RuntimeException For unavailable fixture persistence.
 */
function xnetvn_agent_hub_wp_http_save( string $file, #[SensitiveParameter] array $state ): void {
	if ( false === file_put_contents( $file, Json::encode( $state ), LOCK_EX ) ) {
		throw new RuntimeException( 'HTTP fixture persistence failed.' );
	}
	chmod( $file, 0600 );
}

if ( 'setup' === $xnetvn_agent_hub_wp_action ) {
	if ( $xnetvn_agent_hub_wp_state || file_exists( ABSPATH . 'wp-content/mu-plugins/xnetvn-http-matrix.php' ) || is_link( ABSPATH . 'wp-content/mu-plugins/xnetvn-http-matrix.php' ) ) {
		throw new RuntimeException( 'Reconcile the existing HTTP fixture before setup.' );
	}
	wp_mkdir_p( $xnetvn_agent_hub_wp_dir );
	chmod( $xnetvn_agent_hub_wp_dir, 0700 );
	$xnetvn_agent_hub_wp_state = array(
		'control'         => bin2hex( random_bytes( 24 ) ),
		'marker'          => 'XNETVN-HTTPMATRIX-' . strtoupper( bin2hex( random_bytes( 16 ) ) ),
		'settings'        => ( new WpSiteSettings() )->all(),
		'banned_role_new' => null === get_role( 'banned' ),
		'started_at'      => gmdate( 'Y-m-d H:i:s' ),
		'users'           => array(),
		'keys'            => array(),
		'site_keys'       => array(),
		'probes'          => array(),
	);
	xnetvn_agent_hub_wp_http_save( $xnetvn_agent_hub_wp_file, $xnetvn_agent_hub_wp_state );
	foreach ( array(
		'owner'   => 'editor',
		'cookie'  => 'administrator',
		'deleted' => 'editor',
		'target'  => 'editor',
	) as $xnetvn_agent_hub_wp_kind => $xnetvn_agent_hub_wp_role ) {
		$xnetvn_agent_hub_wp_user = wp_insert_user(
			array(
				'user_login' => 'http-' . $xnetvn_agent_hub_wp_kind . '-' . substr( $xnetvn_agent_hub_wp_state['control'], 0, 12 ),
				'user_pass'  => wp_generate_password( 48, true, true ),
				'user_email' => $xnetvn_agent_hub_wp_kind . '-' . substr( $xnetvn_agent_hub_wp_state['control'], 0, 12 ) . '@example.test',
				'role'       => $xnetvn_agent_hub_wp_role,
			)
		);
		if ( is_wp_error( $xnetvn_agent_hub_wp_user ) ) {
			throw new RuntimeException( 'HTTP fixture user creation failed.' );
		}
		$xnetvn_agent_hub_wp_state['users'][ $xnetvn_agent_hub_wp_kind ] = $xnetvn_agent_hub_wp_user;
		xnetvn_agent_hub_wp_http_save( $xnetvn_agent_hub_wp_file, $xnetvn_agent_hub_wp_state );
	}
	if ( ! is_array( get_option( PepperStore::OPTION, null ) ) ) {
		throw new RuntimeException( 'HTTP fixture requires a pre-existing credential pepper.' );
	}
	$xnetvn_agent_hub_wp_pepper = ( new PepperStore() )->current();
	foreach ( array( 'read', 'system', 'write', 'revoked', 'expired', 'ip', 'deleted' ) as $xnetvn_agent_hub_wp_kind ) {
		$xnetvn_agent_hub_wp_owner                                      = $xnetvn_agent_hub_wp_state['users'][ 'deleted' === $xnetvn_agent_hub_wp_kind ? 'deleted' : 'owner' ];
		$xnetvn_agent_hub_wp_tier                                       = RiskTier::tryFrom( $xnetvn_agent_hub_wp_kind ) ?? RiskTier::Read;
		$xnetvn_agent_hub_wp_scope                                      = new Scope( $xnetvn_agent_hub_wp_tier, 'system' === $xnetvn_agent_hub_wp_kind ? array() : array( 'fixture', 'content' ), array(), array(), 'ip' === $xnetvn_agent_hub_wp_kind ? array( '198.51.100.0/24' ) : array(), new DateTimeImmutable( 'expired' === $xnetvn_agent_hub_wp_kind ? '-1 hour' : '+1 day' ) );
		$xnetvn_agent_hub_wp_key                                        = ( new KeyGenerator() )->generate();
		$xnetvn_agent_hub_wp_row                                        = $xnetvn_agent_hub_wp_keys->insert( $xnetvn_agent_hub_wp_key->id, $xnetvn_agent_hub_wp_owner, 'HTTP matrix ' . $xnetvn_agent_hub_wp_kind, $xnetvn_agent_hub_wp_scope, $xnetvn_agent_hub_wp_key->hash_with( $xnetvn_agent_hub_wp_pepper ), $xnetvn_agent_hub_wp_pepper->id );
		$xnetvn_agent_hub_wp_state['keys'][ $xnetvn_agent_hub_wp_kind ] = array(
			'id'     => $xnetvn_agent_hub_wp_row->id,
			'key_id' => $xnetvn_agent_hub_wp_key->id->value,
			'token'  => $xnetvn_agent_hub_wp_key->reveal(),
		);
		xnetvn_agent_hub_wp_http_save( $xnetvn_agent_hub_wp_file, $xnetvn_agent_hub_wp_state );
		if ( 'revoked' === $xnetvn_agent_hub_wp_kind ) {
			$xnetvn_agent_hub_wp_keys->revoke( $xnetvn_agent_hub_wp_row->id, $xnetvn_agent_hub_wp_owner, 'http_fixture' );
		}
	}
	$xnetvn_agent_hub_wp_clock       = new SystemClock();
	$xnetvn_agent_hub_wp_settings    = new WpSiteSettings();
	$xnetvn_agent_hub_wp_request     = new RequestScope();
	$xnetvn_agent_hub_wp_limits      = new SlidingWindowLimiter( new WpBucketStore( $wpdb ), $xnetvn_agent_hub_wp_clock );
	$xnetvn_agent_hub_wp_output      = new OutputPipeline( $xnetvn_agent_hub_wp_settings );
	$xnetvn_agent_hub_wp_expensive   = new WpExpensiveBudget( $wpdb );
	$xnetvn_agent_hub_wp_site_policy = new SitePolicy( $xnetvn_agent_hub_wp_settings );
	$xnetvn_agent_hub_wp_dispatcher  = new SiteDispatcher( $xnetvn_agent_hub_wp_site_policy, $xnetvn_agent_hub_wp_output, $xnetvn_agent_hub_wp_expensive );
	$xnetvn_agent_hub_wp_catalog     = new Registry( new Policy( $xnetvn_agent_hub_wp_settings ), $xnetvn_agent_hub_wp_request, $xnetvn_agent_hub_wp_output, $xnetvn_agent_hub_wp_expensive, null, $xnetvn_agent_hub_wp_site_policy, $xnetvn_agent_hub_wp_dispatcher );
	// Mirror Plugin::providers() without hooks: the reviewed catalog decides the mintable site scope.
	$xnetvn_agent_hub_wp_catalog->add_pack( new \XNetVN\AgentHubWP\Abilities\Packs\Content\ContentPack( new DefinitionFactory() ) );
	$xnetvn_agent_hub_wp_catalog->add_pack( new \XNetVN\AgentHubWP\Abilities\Packs\Media\MediaPack( new DefinitionFactory(), $xnetvn_agent_hub_wp_settings ) );
	$xnetvn_agent_hub_wp_catalog->add_pack( new \XNetVN\AgentHubWP\Abilities\Packs\Comments\CommentsPack( new DefinitionFactory() ) );
	$xnetvn_agent_hub_wp_catalog->add_pack( new \XNetVN\AgentHubWP\Abilities\Packs\Taxonomy\TaxonomyPack( new DefinitionFactory() ) );
	$xnetvn_agent_hub_wp_catalog->add_pack( new \XNetVN\AgentHubWP\Abilities\Packs\Users\UsersPack( new DefinitionFactory(), $xnetvn_agent_hub_wp_limits ) );
	$xnetvn_agent_hub_wp_catalog->add_pack( new \XNetVN\AgentHubWP\Abilities\Packs\System\SystemPack( new DefinitionFactory(), $xnetvn_agent_hub_wp_catalog, $xnetvn_agent_hub_wp_request, new SchemaBuilder() ) );
	// Negative verification: a protected administrator must never mint a personal credential.
	wp_set_current_user( $xnetvn_agent_hub_wp_state['users']['cookie'] );
	$xnetvn_agent_hub_wp_probe                             = ( new KeyService( $xnetvn_agent_hub_wp_keys, new PepperStore(), new KeyGenerator(), $xnetvn_agent_hub_wp_settings, $xnetvn_agent_hub_wp_catalog, $xnetvn_agent_hub_wp_limits, new WpOwnerLock( $wpdb ), $xnetvn_agent_hub_wp_clock ) )->create( $xnetvn_agent_hub_wp_state['users']['cookie'], array() );
	$xnetvn_agent_hub_wp_probe_data                        = is_wp_error( $xnetvn_agent_hub_wp_probe ) ? $xnetvn_agent_hub_wp_probe->get_error_data() : null;
	$xnetvn_agent_hub_wp_state['probes']['admin_personal'] = is_array( $xnetvn_agent_hub_wp_probe_data ) && 403 === (int) ( $xnetvn_agent_hub_wp_probe_data['status'] ?? 0 ) ? 'forbidden' : 'unexpected';
	xnetvn_agent_hub_wp_http_save( $xnetvn_agent_hub_wp_file, $xnetvn_agent_hub_wp_state );
	if ( 'forbidden' !== $xnetvn_agent_hub_wp_state['probes']['admin_personal'] ) {
		throw new RuntimeException( 'HTTP fixture administrator eligibility gate is not enforced.' );
	}
	// Moderation mints need the reviewed Admin ceiling; cleanup restores the captured snapshot.
	$xnetvn_agent_hub_wp_settings->update(
		array(
			'tier_ceiling'     => 'admin',
			'allow_admin_tier' => true,
		)
	);
	$xnetvn_agent_hub_wp_password = wp_generate_password( 48, true, true );
	wp_set_password( $xnetvn_agent_hub_wp_password, $xnetvn_agent_hub_wp_state['users']['cookie'] );
	$xnetvn_agent_hub_wp_site_repository = new WpdbSiteKeyRepository( $wpdb, $xnetvn_agent_hub_wp_clock, get_current_blog_id() );
	$xnetvn_agent_hub_wp_site_service    = new SiteKeyService( $xnetvn_agent_hub_wp_site_repository, new SiteKeyLock( $wpdb ), new SiteTokenCodec(), new PepperStore(), $xnetvn_agent_hub_wp_settings, $xnetvn_agent_hub_wp_catalog, $xnetvn_agent_hub_wp_limits, $xnetvn_agent_hub_wp_clock );
	foreach ( array(
		'moderation' => array(
			'name'        => 'HTTP matrix moderation ' . substr( $xnetvn_agent_hub_wp_state['control'], 0, 12 ),
			'permissions' => array( 'ban-users', 'unban-users' ),
			'toolsets'    => array( 'users' ),
		),
		'client'     => array(
			'name'        => 'HTTP matrix client ' . substr( $xnetvn_agent_hub_wp_state['control'], 0, 12 ),
			'permissions' => array(),
			'toolsets'    => array( 'content', 'system' ),
		),
	) as $xnetvn_agent_hub_wp_slot => $xnetvn_agent_hub_wp_spec ) {
		// Journal before the mint: identity exists only after the insert returns.
		$xnetvn_agent_hub_wp_state['site_keys'][ $xnetvn_agent_hub_wp_slot ] = array(
			'blog_id' => get_current_blog_id(),
			'marker'  => $xnetvn_agent_hub_wp_state['marker'],
			'name'    => $xnetvn_agent_hub_wp_spec['name'],
			'id'      => 0,
			'ref'     => '',
		);
		xnetvn_agent_hub_wp_http_save( $xnetvn_agent_hub_wp_file, $xnetvn_agent_hub_wp_state );
		$xnetvn_agent_hub_wp_issued = $xnetvn_agent_hub_wp_site_service->create(
			array(
				'name'             => $xnetvn_agent_hub_wp_spec['name'],
				'permissions'      => $xnetvn_agent_hub_wp_spec['permissions'],
				'toolsets'         => $xnetvn_agent_hub_wp_spec['toolsets'],
				'current_password' => $xnetvn_agent_hub_wp_password,
			)
		);
		if ( ! $xnetvn_agent_hub_wp_issued instanceof \XNetVN\AgentHubWP\Auth\IssuedSiteKey ) {
			throw new RuntimeException( 'HTTP fixture site key creation failed.' );
		}
		$xnetvn_agent_hub_wp_state['site_keys'][ $xnetvn_agent_hub_wp_slot ]['id']    = $xnetvn_agent_hub_wp_issued->key->id;
		$xnetvn_agent_hub_wp_state['site_keys'][ $xnetvn_agent_hub_wp_slot ]['ref']   = 'xns:' . $xnetvn_agent_hub_wp_issued->key->key_id->value;
		$xnetvn_agent_hub_wp_state['site_keys'][ $xnetvn_agent_hub_wp_slot ]['token'] = $xnetvn_agent_hub_wp_issued->reveal();
		xnetvn_agent_hub_wp_http_save( $xnetvn_agent_hub_wp_file, $xnetvn_agent_hub_wp_state );
	}
	unset( $xnetvn_agent_hub_wp_password );
	wp_set_current_user( $xnetvn_agent_hub_wp_state['users']['cookie'] );
	$xnetvn_agent_hub_wp_session         = WP_Session_Tokens::get_instance( get_current_user_id() )->create( time() + HOUR_IN_SECONDS );
	$xnetvn_agent_hub_wp_cookie          = wp_generate_auth_cookie( get_current_user_id(), time() + HOUR_IN_SECONDS, 'logged_in', $xnetvn_agent_hub_wp_session );
	$_COOKIE[ LOGGED_IN_COOKIE ]         = $xnetvn_agent_hub_wp_cookie;
	$xnetvn_agent_hub_wp_state['cookie'] = LOGGED_IN_COOKIE . '=' . $xnetvn_agent_hub_wp_cookie;
	$xnetvn_agent_hub_wp_state['nonce']  = wp_create_nonce( 'wp_rest' );
	// Persist only inside the root-only toolbox directory; no raw token is returned to a caller.
	xnetvn_agent_hub_wp_http_save( $xnetvn_agent_hub_wp_file, $xnetvn_agent_hub_wp_state );
	( new WpSiteSettings() )->update( array( 'rate_limit_key_per_min' => 1000 ) );
	update_option( 'xnetvn_agent_hub_wp_http_fixture', array( 'control' => $xnetvn_agent_hub_wp_state['control'] ), false );
	update_option( 'xnetvn_agent_hub_wp_http_execution_counts', array(), false );
	update_option( 'xnetvn_agent_hub_wp_http_client_denials', array(), false );
	if ( ! copy( '/work/tests/E2E/http-mu-plugin.php', ABSPATH . 'wp-content/mu-plugins/xnetvn-http-matrix.php' ) ) {
		throw new RuntimeException( 'HTTP fixture instrumentation could not be installed.' );
	}
} elseif ( 'cleanup' === $xnetvn_agent_hub_wp_action && $xnetvn_agent_hub_wp_state ) {
	$xnetvn_agent_hub_wp_mu_file = ABSPATH . 'wp-content/mu-plugins/xnetvn-http-matrix.php';
	if ( is_link( $xnetvn_agent_hub_wp_mu_file ) ) {
		throw new RuntimeException( 'HTTP fixture instrumentation ownership mismatch.' );
	}
	if ( file_exists( $xnetvn_agent_hub_wp_mu_file ) ) {
		$xnetvn_agent_hub_wp_actual_digest   = hash_file( 'sha256', $xnetvn_agent_hub_wp_mu_file );
		$xnetvn_agent_hub_wp_expected_digest = hash_file( 'sha256', '/work/tests/E2E/http-mu-plugin.php' );
		if ( ! is_string( $xnetvn_agent_hub_wp_actual_digest ) || ! is_string( $xnetvn_agent_hub_wp_expected_digest ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $xnetvn_agent_hub_wp_actual_digest ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $xnetvn_agent_hub_wp_expected_digest ) || ! hash_equals( $xnetvn_agent_hub_wp_expected_digest, $xnetvn_agent_hub_wp_actual_digest ) ) {
			throw new RuntimeException( 'HTTP fixture instrumentation ownership mismatch.' );
		}
	}
	( new WpSiteSettings() )->update( $xnetvn_agent_hub_wp_state['settings'] );
	delete_option( 'xnetvn_agent_hub_wp_http_fixture' );
	delete_option( 'xnetvn_agent_hub_wp_http_execution_counts' );
	delete_option( 'xnetvn_agent_hub_wp_http_client_denials' );
	$xnetvn_agent_hub_wp_denied_id = (int) ( $xnetvn_agent_hub_wp_state['denied_post_id'] ?? 0 );
	if ( $xnetvn_agent_hub_wp_denied_id > 0 ) {
		if ( null !== get_post( $xnetvn_agent_hub_wp_denied_id ) ) {
			wp_delete_post( $xnetvn_agent_hub_wp_denied_id, true );
		}
		if ( null !== get_post( $xnetvn_agent_hub_wp_denied_id ) ) {
			throw new RuntimeException( 'HTTP fixture denied post cleanup failed.' );
		}
	}
	$xnetvn_agent_hub_wp_site_table      = $wpdb->prefix . 'xnetvn_agent_hub_wp_site_keys';
	$xnetvn_agent_hub_wp_audit_table     = $wpdb->prefix . 'xnetvn_agent_hub_wp_audit';
	$xnetvn_agent_hub_wp_machine_deleted = 0;
	$xnetvn_agent_hub_wp_audit_refs      = array();
	foreach ( ( isset( $xnetvn_agent_hub_wp_state['site_keys'] ) && is_array( $xnetvn_agent_hub_wp_state['site_keys'] ) ? $xnetvn_agent_hub_wp_state['site_keys'] : array() ) as $xnetvn_agent_hub_wp_site ) {
		$xnetvn_agent_hub_wp_site_id = (int) ( $xnetvn_agent_hub_wp_site['id'] ?? 0 );
		if ( $xnetvn_agent_hub_wp_site_id < 1 ) {
			// The insert may have completed before the journal append; resolve the single exact identity only.
			$xnetvn_agent_hub_wp_found = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE blog_id = %d AND name = %s', $xnetvn_agent_hub_wp_site_table, (int) $xnetvn_agent_hub_wp_site['blog_id'], (string) $xnetvn_agent_hub_wp_site['name'] ) );
			if ( ! is_array( $xnetvn_agent_hub_wp_found ) || count( $xnetvn_agent_hub_wp_found ) > 1 ) {
				throw new RuntimeException( 'HTTP fixture site key reconciliation failed.' );
			}
			$xnetvn_agent_hub_wp_site_id = array() === $xnetvn_agent_hub_wp_found ? 0 : (int) $xnetvn_agent_hub_wp_found[0];
		}
		if ( $xnetvn_agent_hub_wp_site_id < 1 ) {
			continue;
		}
		$xnetvn_agent_hub_wp_public = $wpdb->get_var( $wpdb->prepare( 'SELECT key_id FROM %i WHERE id = %d AND blog_id = %d AND name = %s', $xnetvn_agent_hub_wp_site_table, $xnetvn_agent_hub_wp_site_id, (int) $xnetvn_agent_hub_wp_site['blog_id'], (string) $xnetvn_agent_hub_wp_site['name'] ) );
		if ( ! is_string( $xnetvn_agent_hub_wp_public ) || 1 !== preg_match( '/\A[a-z2-7]{12}\z/', $xnetvn_agent_hub_wp_public ) ) {
			throw new RuntimeException( 'HTTP fixture site key cleanup binding mismatch.' );
		}
		if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d AND key_id = %s AND blog_id = %d', $xnetvn_agent_hub_wp_site_table, $xnetvn_agent_hub_wp_site_id, $xnetvn_agent_hub_wp_public, (int) $xnetvn_agent_hub_wp_site['blog_id'] ) ) ) {
			throw new RuntimeException( 'HTTP fixture site key cleanup failed.' );
		}
		$xnetvn_agent_hub_wp_audit_refs[] = 'xns:' . $xnetvn_agent_hub_wp_public;
	}
	$xnetvn_agent_hub_wp_marker = isset( $xnetvn_agent_hub_wp_state['marker'] ) && is_string( $xnetvn_agent_hub_wp_state['marker'] ) ? $xnetvn_agent_hub_wp_state['marker'] : '';
	// A run whose marker is unusable deletes no audit row at all; the residue report exposes it instead.
	if ( 1 === preg_match( '/\A[A-Z0-9-]{16,50}\z/', $xnetvn_agent_hub_wp_marker ) ) {
		$xnetvn_agent_hub_wp_machine_deleted += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ua_short = %s', $xnetvn_agent_hub_wp_audit_table, $xnetvn_agent_hub_wp_marker ) );
		foreach ( $xnetvn_agent_hub_wp_state['keys'] as $xnetvn_agent_hub_wp_key ) {
			if ( isset( $xnetvn_agent_hub_wp_key['key_id'] ) && 1 === preg_match( '/\A[a-z2-7]{12}\z/', (string) $xnetvn_agent_hub_wp_key['key_id'] ) ) {
				$xnetvn_agent_hub_wp_machine_deleted += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE key_id = %s', $xnetvn_agent_hub_wp_audit_table, (string) $xnetvn_agent_hub_wp_key['key_id'] ) );
			}
		}
		foreach ( $xnetvn_agent_hub_wp_audit_refs as $xnetvn_agent_hub_wp_audit_ref ) {
			$xnetvn_agent_hub_wp_machine_deleted += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE credential_ref = %s', $xnetvn_agent_hub_wp_audit_table, $xnetvn_agent_hub_wp_audit_ref ) );
		}
	}
	$xnetvn_agent_hub_wp_target = (int) ( $xnetvn_agent_hub_wp_state['users']['target'] ?? 0 );
	if ( $xnetvn_agent_hub_wp_target > 0 ) {
		$xnetvn_agent_hub_wp_target_user = get_userdata( $xnetvn_agent_hub_wp_target );
		if ( false !== $xnetvn_agent_hub_wp_target_user && in_array( 'banned', (array) $xnetvn_agent_hub_wp_target_user->roles, true ) ) {
			$xnetvn_agent_hub_wp_target_user->set_role( 'editor' );
		}
		BanSnapshot::clear( $xnetvn_agent_hub_wp_target );
	}
	foreach ( $xnetvn_agent_hub_wp_state['keys'] as $xnetvn_agent_hub_wp_key ) {
		$xnetvn_agent_hub_wp_row = $xnetvn_agent_hub_wp_keys->find_by_id( $xnetvn_agent_hub_wp_key['id'] );
		if ( null !== $xnetvn_agent_hub_wp_row ) {
			if ( ! in_array( $xnetvn_agent_hub_wp_row->user_id, $xnetvn_agent_hub_wp_state['users'], true ) || ! str_starts_with( $xnetvn_agent_hub_wp_row->name, 'HTTP matrix ' ) ) {
				throw new RuntimeException( 'HTTP fixture cleanup binding mismatch.' );
			}
			if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d AND key_id = %s AND user_id = %d', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys', $xnetvn_agent_hub_wp_row->id, $xnetvn_agent_hub_wp_row->key_id->value, $xnetvn_agent_hub_wp_row->user_id ) ) || null !== $xnetvn_agent_hub_wp_keys->find_by_id( $xnetvn_agent_hub_wp_row->id ) ) {
				throw new RuntimeException( 'HTTP fixture key cleanup failed.' );
			}
		}
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $xnetvn_agent_hub_wp_state['users'] as $xnetvn_agent_hub_wp_kind => $xnetvn_agent_hub_wp_user ) {
		$xnetvn_agent_hub_wp_profile = get_userdata( $xnetvn_agent_hub_wp_user );
		if ( false !== $xnetvn_agent_hub_wp_profile && 'http-' . $xnetvn_agent_hub_wp_kind . '-' . substr( $xnetvn_agent_hub_wp_state['control'], 0, 12 ) !== $xnetvn_agent_hub_wp_profile->user_login ) {
			throw new RuntimeException( 'HTTP fixture user cleanup binding mismatch.' );
		}
		if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE user_id = %d', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit', $xnetvn_agent_hub_wp_user ) ) ) {
			throw new RuntimeException( 'HTTP fixture audit cleanup failed.' );
		}
		if ( false !== $xnetvn_agent_hub_wp_profile && ! wp_delete_user( $xnetvn_agent_hub_wp_user ) ) {
			throw new RuntimeException( 'HTTP fixture user cleanup failed.' );
		}
	}
	if ( ! empty( $xnetvn_agent_hub_wp_state['banned_role_new'] ) && null !== get_role( 'banned' ) && array() === get_users(
		array(
			'role'   => 'banned',
			'number' => 1,
			'fields' => 'ID',
		)
	) ) {
		remove_role( 'banned' );
	}
	// Unattributable rows (for example a failed-authentication row with neither key nor reference) stay untouched and are reported only.
	$xnetvn_agent_hub_wp_residue = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE occurred_at >= %s AND user_id IS NULL', $xnetvn_agent_hub_wp_audit_table, (string) ( $xnetvn_agent_hub_wp_state['started_at'] ?? '' ) ) );
	WP_CLI::line(
		Json::encode(
			array(
				'machine_audit_deleted' => $xnetvn_agent_hub_wp_machine_deleted,
				'residue'               => $xnetvn_agent_hub_wp_residue,
			)
		)
	);
	wp_delete_file( $xnetvn_agent_hub_wp_mu_file );
	if ( file_exists( $xnetvn_agent_hub_wp_mu_file ) || is_link( $xnetvn_agent_hub_wp_mu_file ) || ! unlink( $xnetvn_agent_hub_wp_file ) ) {
		throw new RuntimeException( 'HTTP fixture file cleanup failed.' );
	}
} elseif ( 'reset-rate' === $xnetvn_agent_hub_wp_action && $xnetvn_agent_hub_wp_state ) {
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'xnetvn_agent_hub_wp_rl_' ) . '%' ) );
	if ( wp_using_ext_object_cache() ) {
		// This provider returns false for an empty group. An owned sentinel proves a real deletion;
		// supports() prevents WordPress's compatibility fallback from flushing unrelated groups.
		if ( ! wp_cache_supports( 'flush_group' ) || ! wp_cache_set( 'fixture-reset-probe', 1, 'xnetvn_agent_hub_wp_rate', 60 ) || ! wp_cache_flush_group( 'xnetvn_agent_hub_wp_rate' ) ) {
			throw new RuntimeException( 'Scoped fixture rate reset is unavailable.' );
		}
		wp_cache_get( 'fixture-reset-probe', 'xnetvn_agent_hub_wp_rate', true, $xnetvn_agent_hub_wp_found );
		if ( $xnetvn_agent_hub_wp_found ) {
			throw new RuntimeException( 'Scoped fixture rate reset did not remove its sentinel.' );
		}
	}
} elseif ( in_array( $xnetvn_agent_hub_wp_action, array( 'demote', 'restore-role' ), true ) && $xnetvn_agent_hub_wp_state ) {
	( new WP_User( $xnetvn_agent_hub_wp_state['users']['owner'] ) )->set_role( 'demote' === $xnetvn_agent_hub_wp_action ? 'subscriber' : 'editor' );
} elseif ( 'delete-owner' === $xnetvn_agent_hub_wp_action && $xnetvn_agent_hub_wp_state ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $xnetvn_agent_hub_wp_state['users']['deleted'] );
} elseif ( 'admin-disabled' === $xnetvn_agent_hub_wp_action && $xnetvn_agent_hub_wp_state ) {
	( new WpSiteSettings() )->update(
		array(
			'tier_ceiling'     => 'admin',
			'allow_admin_tier' => false,
		)
	);
} elseif ( 'key-rate' === $xnetvn_agent_hub_wp_action && $xnetvn_agent_hub_wp_state ) {
	( new WpSiteSettings() )->update( array( 'rate_limit_key_per_min' => 1 ) );
} elseif ( 'restore-rate' === $xnetvn_agent_hub_wp_action && $xnetvn_agent_hub_wp_state ) {
	( new WpSiteSettings() )->update( array( 'rate_limit_key_per_min' => 1000 ) );
} elseif ( 'revoke-read' === $xnetvn_agent_hub_wp_action && $xnetvn_agent_hub_wp_state ) {
	$xnetvn_agent_hub_wp_read_row = $xnetvn_agent_hub_wp_keys->find_by_id( $xnetvn_agent_hub_wp_state['keys']['read']['id'] );
	if ( null === $xnetvn_agent_hub_wp_read_row || $xnetvn_agent_hub_wp_read_row->user_id !== $xnetvn_agent_hub_wp_state['users']['owner'] || 'HTTP matrix read' !== $xnetvn_agent_hub_wp_read_row->name ) {
		throw new RuntimeException( 'Client revocation fixture binding mismatch.' );
	}
	if ( ! $xnetvn_agent_hub_wp_keys->revoke( $xnetvn_agent_hub_wp_read_row->id, $xnetvn_agent_hub_wp_read_row->user_id, 'client_fixture' ) ) {
		throw new RuntimeException( 'Client revocation failed.' );
	}
} elseif ( 'revoke-site' === $xnetvn_agent_hub_wp_action && $xnetvn_agent_hub_wp_state ) {
	$xnetvn_agent_hub_wp_client_site = $xnetvn_agent_hub_wp_state['site_keys']['client'] ?? null;
	if ( ! is_array( $xnetvn_agent_hub_wp_client_site ) || (int) ( $xnetvn_agent_hub_wp_client_site['id'] ?? 0 ) < 1 ) {
		throw new RuntimeException( 'Client site revocation fixture binding mismatch.' );
	}
	$xnetvn_agent_hub_wp_site_store = new WpdbSiteKeyRepository( $wpdb, new SystemClock(), (int) $xnetvn_agent_hub_wp_client_site['blog_id'] );
	$xnetvn_agent_hub_wp_site_row   = $xnetvn_agent_hub_wp_site_store->find_by_id( (int) $xnetvn_agent_hub_wp_client_site['id'] );
	if ( null === $xnetvn_agent_hub_wp_site_row || $xnetvn_agent_hub_wp_site_row->name !== $xnetvn_agent_hub_wp_client_site['name'] || 'xns:' . $xnetvn_agent_hub_wp_site_row->key_id->value !== $xnetvn_agent_hub_wp_client_site['ref'] || null !== $xnetvn_agent_hub_wp_site_row->revoked_at ) {
		throw new RuntimeException( 'Client site revocation fixture binding mismatch.' );
	}
	if ( ! $xnetvn_agent_hub_wp_site_store->revoke( $xnetvn_agent_hub_wp_site_row->id, (int) $xnetvn_agent_hub_wp_state['users']['cookie'], 'client_fixture' ) ) {
		throw new RuntimeException( 'Client site revocation failed.' );
	}
	WP_CLI::line( Json::encode( array( 'id' => $xnetvn_agent_hub_wp_site_row->id ) ) );
} elseif ( 'journal-post' === $xnetvn_agent_hub_wp_action && $xnetvn_agent_hub_wp_state ) {
	// A regression that executed a denied create is cleaned by exact id only, never by title or prefix.
	$xnetvn_agent_hub_wp_denied_id = isset( $args[1] ) && 1 === preg_match( '/\A[1-9][0-9]{0,18}\z/', (string) $args[1] ) ? (int) $args[1] : 0;
	if ( $xnetvn_agent_hub_wp_denied_id < 1 || null === get_post( $xnetvn_agent_hub_wp_denied_id ) ) {
		throw new RuntimeException( 'HTTP fixture denied post binding mismatch.' );
	}
	$xnetvn_agent_hub_wp_state['denied_post_id'] = $xnetvn_agent_hub_wp_denied_id;
	xnetvn_agent_hub_wp_http_save( $xnetvn_agent_hub_wp_file, $xnetvn_agent_hub_wp_state );
} elseif ( 'client-denials' === $xnetvn_agent_hub_wp_action && $xnetvn_agent_hub_wp_state ) {
	WP_CLI::line( Json::encode( get_option( 'xnetvn_agent_hub_wp_http_client_denials', array() ) ) );
} elseif ( 'refresh-cookie' === $xnetvn_agent_hub_wp_action && $xnetvn_agent_hub_wp_state ) {
	wp_set_current_user( $xnetvn_agent_hub_wp_state['users']['cookie'] );
	$xnetvn_agent_hub_wp_session         = WP_Session_Tokens::get_instance( get_current_user_id() )->create( time() + HOUR_IN_SECONDS );
	$xnetvn_agent_hub_wp_cookie          = wp_generate_auth_cookie( get_current_user_id(), time() + HOUR_IN_SECONDS, 'logged_in', $xnetvn_agent_hub_wp_session );
	$_COOKIE[ LOGGED_IN_COOKIE ]         = $xnetvn_agent_hub_wp_cookie;
	$xnetvn_agent_hub_wp_state['cookie'] = LOGGED_IN_COOKIE . '=' . $xnetvn_agent_hub_wp_cookie;
	$xnetvn_agent_hub_wp_state['nonce']  = wp_create_nonce( 'wp_rest' );
	xnetvn_agent_hub_wp_http_save( $xnetvn_agent_hub_wp_file, $xnetvn_agent_hub_wp_state );
} elseif ( 'status' === $xnetvn_agent_hub_wp_action && $xnetvn_agent_hub_wp_state ) {
	$xnetvn_agent_hub_wp_forbidden = false;
	foreach ( ( new ReflectionClass( \XNetVN\AgentHubWP\Policy\HardDeny::class ) )->getConstant( 'FORBIDDEN' ) as $xnetvn_agent_hub_wp_name ) {
		$xnetvn_agent_hub_wp_forbidden = wp_has_ability( 'xnetvn/' . $xnetvn_agent_hub_wp_name ) || $xnetvn_agent_hub_wp_forbidden;
	}
	$xnetvn_agent_hub_wp_canary = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE arg_keys LIKE %s OR ua_short LIKE %s', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit', '%HTTP-MATRIX-CANARY%', '%HTTP-MATRIX-CANARY%' ) );
	$xnetvn_agent_hub_wp_target = (int) ( $xnetvn_agent_hub_wp_state['users']['target'] ?? 0 );
	$xnetvn_agent_hub_wp_user   = $xnetvn_agent_hub_wp_target > 0 ? get_userdata( $xnetvn_agent_hub_wp_target ) : false;
	// A hash proves byte equality of the target's role set and ban snapshot without recording either value.
	$xnetvn_agent_hub_wp_target_state = hash(
		'sha256',
		Json::encode(
			array(
				'roles'    => false === $xnetvn_agent_hub_wp_user ? array() : array_values( (array) $xnetvn_agent_hub_wp_user->roles ),
				'snapshot' => $xnetvn_agent_hub_wp_target > 0 ? (string) get_user_option( BanSnapshot::KEY, $xnetvn_agent_hub_wp_target ) : '',
			)
		)
	);
	WP_CLI::line(
		Json::encode(
			array(
				'canary_found'         => (int) $xnetvn_agent_hub_wp_canary > 0,
				'executions'           => get_option( 'xnetvn_agent_hub_wp_http_execution_counts', array() ),
				'forbidden_registered' => $xnetvn_agent_hub_wp_forbidden,
				'synthetic_registered' => wp_has_ability( 'xnetvn/delete-user' ),
				'target_state'         => $xnetvn_agent_hub_wp_target_state,
			)
		)
	);
} else {
	throw new RuntimeException( 'Unknown HTTP fixture action.' );
}
