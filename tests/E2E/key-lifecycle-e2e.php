<?php
/**
 * Key lifecycle HTTPS driver and its WP-CLI fixture mode (P11).
 *
 * Driver mode exercises create, one-time secret, scope narrowing, expiry,
 * rotation grace/denial, concurrent rotation, revocation, owner demotion,
 * deletion and promotion and cross-key MCP sessions over real HTTPS. The
 * WP-CLI mode owns every fixture row through a private ledger and cleans it
 * on exit. No token, cookie, nonce or password is printed or written into
 * reports.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.AlternativeFunctions -- Standalone owned HTTP and lab driver; no WordPress bootstrap or logged credentials.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Fixed owned lab commands without user-supplied arguments.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Standalone driver locals use the ticket function prefix; script locals are not plugin globals.
// phpcs:disable WordPress.NamingConventions.ValidFunctionName -- Fixed test helper names.
// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Script locals are not core globals.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Machine-readable JSON evidence only.
// phpcs:disable Universal.NamingConventions.NoReservedKeywordParameterNames -- Case vocabulary.

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	defined( 'ABSPATH' ) || exit;
	if ( '1' !== getenv( 'XNETVN_RTL' ) || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
		exit( 2 );
	}

	/**
	 * Validate and return the private fixture directory.
	 *
	 * @return string
	 * @throws RuntimeException For an unapproved path.
	 */
	function xnetvn_agent_hub_wp_key_lifecycle_private_dir(): string {
		$dir = (string) getenv( 'XNETVN_KEY_PRIVATE_DIR' );
		if ( 1 !== preg_match( '#\A/work/\.local/key-lifecycle/private/(wp69|wp71)/[a-z0-9-]{1,32}\z#', $dir ) || is_link( $dir ) ) {
			throw new RuntimeException( 'Key lifecycle fixture directory is unavailable.' );
		}
		$parent = dirname( $dir );
		if ( is_link( $parent ) || is_link( dirname( $parent ) ) ) {
			throw new RuntimeException( 'Key lifecycle fixture parent is unavailable.' );
		}
		return $dir;
	}

	/**
	 * Read the owned fixture state.
	 *
	 * @param string $file State path.
	 * @return array<string,mixed>
	 * @throws RuntimeException For a malformed state.
	 */
	function xnetvn_agent_hub_wp_key_lifecycle_read_state( string $file ): array {
		if ( is_link( $file ) || ! is_file( $file ) ) {
			throw new RuntimeException( 'Key lifecycle fixture state is unavailable.' );
		}
		$raw  = file_get_contents( $file );
		$data = is_string( $raw ) ? json_decode( $raw, true, 64 ) : null;
		if ( ! is_array( $data ) || 'key-lifecycle-fixture' !== ( $data['suite'] ?? '' ) ) {
			throw new RuntimeException( 'Key lifecycle fixture state is malformed.' );
		}
		return $data;
	}

	/**
	 * Persist the owned fixture state without following links.
	 *
	 * @param string              $file  State path.
	 * @param array<string,mixed> $state Fixture state.
	 * @throws RuntimeException For an unavailable write.
	 */
	function xnetvn_agent_hub_wp_key_lifecycle_write_state( string $file, array $state ): void {
		if ( is_link( $file ) ) {
			throw new RuntimeException( 'Key lifecycle fixture state ownership mismatch.' );
		}
		$encoded = wp_json_encode( $state );
		if ( ! is_string( $encoded ) || false === file_put_contents( $file, $encoded, LOCK_EX ) ) {
			throw new RuntimeException( 'Key lifecycle fixture state persistence failed.' );
		}
		chmod( $file, 0600 );
	}

	/**
	 * Build a cookie header pair for one owned user session.
	 *
	 * @param int $user_id Owned user id.
	 * @return array{cookie:string,nonce:string}
	 */
	function xnetvn_agent_hub_wp_key_lifecycle_cookie( int $user_id ): array {
		wp_set_current_user( $user_id );
		$session                     = WP_Session_Tokens::get_instance( $user_id )->create( time() + HOUR_IN_SECONDS );
		$cookie                      = wp_generate_auth_cookie( $user_id, time() + HOUR_IN_SECONDS, 'logged_in', $session );
		$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
		$nonce                       = wp_create_nonce( 'wp_rest' );
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		wp_set_current_user( 0 );
		return array(
			'cookie' => LOGGED_IN_COOKIE . '=' . $cookie,
			'nonce'  => $nonce,
		);
	}

	/**
	 * Snapshot the exact stored settings option.
	 *
	 * @return array{stored:bool,value:mixed}
	 */
	function xnetvn_agent_hub_wp_key_lifecycle_settings_snapshot(): array {
		$missing = new \stdClass();
		$stored  = get_option( \XNetVN\AgentHubWP\Persistence\WpSiteSettings::OPTION, $missing );
		return array(
			'stored' => $stored !== $missing,
			'value'  => $stored === $missing ? null : $stored,
		);
	}

	/**
	 * Restore one captured settings snapshot.
	 *
	 * @param array{stored:bool,value:mixed} $snapshot Snapshot.
	 * @return bool
	 */
	function xnetvn_agent_hub_wp_key_lifecycle_settings_restore( array $snapshot ): bool {
		if ( true === ( $snapshot['stored'] ?? false ) ) {
			update_option( \XNetVN\AgentHubWP\Persistence\WpSiteSettings::OPTION, $snapshot['value'] ?? null, false );
		} else {
			delete_option( \XNetVN\AgentHubWP\Persistence\WpSiteSettings::OPTION );
		}
		$after   = xnetvn_agent_hub_wp_key_lifecycle_settings_snapshot();
		$missing = new \stdClass();
		$value   = get_option( \XNetVN\AgentHubWP\Persistence\WpSiteSettings::OPTION, $missing );
		if ( true === ( $snapshot['stored'] ?? false ) ) {
			return $after['stored'] && $missing !== $value && ( $snapshot['value'] ?? null ) === $value;
		}
		return ! $after['stored'] && $value === $missing;
	}

	/**
	 * Count whole-site owned-safe rows and settings digest.
	 *
	 * @return array<string,mixed>
	 */
	function xnetvn_agent_hub_wp_key_lifecycle_counts(): array {
		global $wpdb;
		$missing = new \stdClass();
		$stored  = get_option( \XNetVN\AgentHubWP\Persistence\WpSiteSettings::OPTION, $missing );
		$value   = $stored === $missing ? null : $stored;
		$counts  = count_users();
		return array(
			'users'           => (int) ( $counts['total_users'] ?? 0 ),
			'keys'            => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys' ) ),
			'posts'           => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->posts ) ),
			'settings_digest' => hash( 'sha256', (string) wp_json_encode( $value ) ),
			'settings_stored' => $stored !== $missing,
		);
	}

	/**
	 * Dispatch one owned WP-CLI fixture action.
	 *
	 * @param array<int,string> $args Action arguments.
	 * @return void
	 * @throws RuntimeException For a refused or unavailable fixture action.
	 */
	function xnetvn_agent_hub_wp_key_lifecycle_wp_cli( array $args ): void {
		global $wpdb;
		$action = $args[0] ?? '';
		if ( ! in_array( $action, array( 'setup', 'role', 'expire-key', 'delete-owner', 'key-state', 'record-key', 'cleanup', 'counts' ), true ) ) {
			throw new RuntimeException( 'Unknown key lifecycle fixture action.' );
		}
		if ( 'counts' === $action ) {
			WP_CLI::line( (string) wp_json_encode( xnetvn_agent_hub_wp_key_lifecycle_counts() ) );
			return;
		}
		$site = (string) getenv( 'XNETVN_KEY_SITE' );
		$run  = (string) getenv( 'XNETVN_KEY_RUN' );
		if ( ! in_array( $site, array( 'wp69', 'wp71' ), true ) || 1 !== preg_match( '/\A[a-z0-9-]{1,32}\z/', $run ) ) {
			throw new RuntimeException( 'Key lifecycle fixture target is unavailable.' );
		}
		$dir        = xnetvn_agent_hub_wp_key_lifecycle_private_dir();
		$state_file = $dir . '/state.json';
		$repo       = new \XNetVN\AgentHubWP\Persistence\WpdbKeyRepository( $wpdb, new \XNetVN\AgentHubWP\Support\SystemClock() );

		if ( 'setup' === $action ) {
			if ( file_exists( $state_file ) || is_link( $state_file ) || is_link( $dir ) ) {
				throw new RuntimeException( 'Reconcile the existing key lifecycle fixture first.' );
			}
			wp_mkdir_p( $dir );
			chmod( $dir, 0700 );
			$control = bin2hex( random_bytes( 16 ) );
			$state   = array(
				'suite'         => 'key-lifecycle-fixture',
				'site'          => $site,
				'run'           => $run,
				'control'       => $control,
				'settings'      => xnetvn_agent_hub_wp_key_lifecycle_settings_snapshot(),
				'users'         => array(),
				'user_ids'      => array(),
				'logins'        => array(),
				'passwords'     => array(),
				'cookies'       => array(),
				'keys'          => array(),
				'posts'         => array(),
				'deleted_users' => array(),
			);
			xnetvn_agent_hub_wp_key_lifecycle_write_state( $state_file, $state );
			$roles = array(
				'owner'   => 'editor',
				'other'   => 'editor',
				'demote'  => 'editor',
				'promote' => 'author',
				'delete'  => 'author',
			);
			foreach ( $roles as $alias => $role ) {
				$login    = 'p11kl-' . substr( $control, 0, 12 ) . '-' . $alias;
				$password = wp_generate_password( 48, true, true );
				$user     = wp_insert_user(
					array(
						'user_login' => $login,
						'user_pass'  => $password,
						'user_email' => $alias . '-' . substr( $control, 0, 12 ) . '@example.test',
						'role'       => $role,
					)
				);
				if ( is_wp_error( $user ) ) {
					throw new RuntimeException( 'Key lifecycle fixture user creation failed.' );
				}
				$id                           = (int) $user;
				$state['users'][ $alias ]     = $id;
				$state['user_ids'][]          = $id;
				$state['logins'][ $alias ]    = $login;
				$state['passwords'][ $alias ] = $password;
				update_user_meta( $id, 'xnetvn_agent_hub_wp_notifications', '0' );
				xnetvn_agent_hub_wp_key_lifecycle_write_state( $state_file, $state );
			}
			foreach ( array_keys( $roles ) as $alias ) {
				$state['cookies'][ $alias ] = xnetvn_agent_hub_wp_key_lifecycle_cookie( (int) $state['users'][ $alias ] );
				xnetvn_agent_hub_wp_key_lifecycle_write_state( $state_file, $state );
			}
			( new \XNetVN\AgentHubWP\Persistence\WpSiteSettings() )->update(
				array(
					'enabled'                         => true,
					'tier_ceiling'                    => 'destructive',
					'rate_limit_key_per_min'          => 1000,
					'rate_limit_auth_fail_per_min_ip' => 1000,
				)
			);
			WP_CLI::line( (string) wp_json_encode( array( 'setup' => true ) ) );
			return;
		}

		$state = xnetvn_agent_hub_wp_key_lifecycle_read_state( $state_file );

		if ( 'record-key' === $action ) {
			$id     = (int) ( $args[1] ?? 0 );
			$alias  = (string) ( $args[2] ?? '' );
			$key_id = (string) ( $args[3] ?? '' );
			$owner  = (int) ( $state['users'][ $alias ] ?? 0 );
			if ( $id < 1 || $owner < 1 || 1 !== preg_match( '/\A[a-z2-7]{12}\z/', $key_id ) ) {
				throw new RuntimeException( 'Key lifecycle key ledger input is invalid.' );
			}
			$row = $repo->find_by_id( $id );
			if ( null === $row || $row->user_id !== $owner || $row->key_id->value !== $key_id ) {
				throw new RuntimeException( 'Key lifecycle key ownership mismatch.' );
			}
			foreach ( $state['keys'] as $entry ) {
				if ( (int) ( $entry['id'] ?? 0 ) === $id ) {
					WP_CLI::line( (string) wp_json_encode( array( 'recorded' => true ) ) );
					return;
				}
			}
			$state['keys'][] = array(
				'id'     => $id,
				'key_id' => $key_id,
				'owner'  => $owner,
				'alias'  => $alias,
			);
			xnetvn_agent_hub_wp_key_lifecycle_write_state( $state_file, $state );
			WP_CLI::line( (string) wp_json_encode( array( 'recorded' => true ) ) );
			return;
		}

		if ( 'key-state' === $action ) {
			$id  = (int) ( $args[1] ?? 0 );
			$row = $id > 0 ? $repo->find_by_id( $id ) : null;
			if ( null !== $row && ! in_array( $row->user_id, array_map( 'intval', (array) $state['user_ids'] ), true ) ) {
				throw new RuntimeException( 'Key lifecycle key-state ownership mismatch.' );
			}
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'found'       => null !== $row,
						'revoked'     => null !== $row && $row->is_revoked(),
						'user_exists' => null !== $row && false !== get_userdata( $row->user_id ),
						'user_id'     => null === $row ? 0 : $row->user_id,
					)
				)
			);
			return;
		}

		if ( 'role' === $action ) {
			$alias   = (string) ( $args[1] ?? '' );
			$role    = (string) ( $args[2] ?? '' );
			$id      = (int) ( $state['users'][ $alias ] ?? 0 );
			$allowed = array(
				'demote'  => array( 'subscriber' ),
				'promote' => array( 'editor' ),
			);
			if ( $id < 1 || ! isset( $allowed[ $alias ] ) || ! in_array( $role, $allowed[ $alias ], true ) ) {
				throw new RuntimeException( 'Key lifecycle role change is invalid.' );
			}
			$user = get_userdata( $id );
			if ( ! $user instanceof \WP_User || ! str_starts_with( (string) $user->user_login, 'p11kl-' . substr( (string) $state['control'], 0, 12 ) . '-' ) ) {
				throw new RuntimeException( 'Key lifecycle role owner unavailable.' );
			}
			$user->set_role( $role );
			clean_user_cache( $id );
			$fresh = get_userdata( $id );
			if ( ! $fresh instanceof \WP_User || ! in_array( $role, (array) $fresh->roles, true ) ) {
				throw new RuntimeException( 'Key lifecycle role change failed.' );
			}
			WP_CLI::line( (string) wp_json_encode( array( 'role' => $role ) ) );
			return;
		}

		if ( 'expire-key' === $action ) {
			$id   = (int) ( $args[1] ?? 0 );
			$row  = $id > 0 ? $repo->find_by_id( $id ) : null;
			$list = (array) $state['keys'];
			$seen = false;
			foreach ( $list as $entry ) {
				if ( (int) ( $entry['id'] ?? 0 ) === $id ) {
					$seen = true;
				}
			}
			if ( null === $row || ! $seen || ! in_array( $row->user_id, array_map( 'intval', (array) $state['user_ids'] ), true ) ) {
				throw new RuntimeException( 'Key lifecycle expiry target is invalid.' );
			}
			$scope = new \XNetVN\AgentHubWP\Domain\Scope(
				$row->scope->tier_max,
				$row->scope->toolsets,
				$row->scope->ability_allow,
				$row->scope->ability_deny,
				$row->scope->ip_allowlist,
				new DateTimeImmutable( '@' . ( time() - 120 ) )
			);
			if ( ! $repo->update_scope( $id, $scope ) ) {
				throw new RuntimeException( 'Key lifecycle expiry update failed.' );
			}
			WP_CLI::line( (string) wp_json_encode( array( 'expired' => true ) ) );
			return;
		}

		if ( 'delete-owner' === $action ) {
			$id    = (int) ( $state['users']['delete'] ?? 0 );
			$owner = (int) ( $state['users']['owner'] ?? 0 );
			if ( $id < 1 || $owner < 1 || $id === $owner ) {
				throw new RuntimeException( 'Key lifecycle delete-owner target is invalid.' );
			}
			$user = get_userdata( $id );
			if ( ! $user instanceof \WP_User || ! str_starts_with( (string) $user->user_login, 'p11kl-' . substr( (string) $state['control'], 0, 12 ) . '-' ) ) {
				throw new RuntimeException( 'Key lifecycle delete-owner account unavailable.' );
			}
			$post_id = wp_insert_post(
				array(
					'post_title'   => 'P11 Key Lifecycle ' . substr( (string) $state['control'], 0, 12 ) . ' owned content',
					'post_content' => 'Owned disposable post for the deleted-owner reassignment proof.',
					'post_status'  => 'draft',
					'post_author'  => $id,
					'post_type'    => 'post',
				),
				true
			);
			if ( is_wp_error( $post_id ) || (int) $post_id < 1 ) {
				throw new RuntimeException( 'Key lifecycle owned post creation failed.' );
			}
			$updated = wp_update_post(
				array(
					'ID'          => (int) $post_id,
					'post_author' => $owner,
				),
				true
			);
			if ( is_wp_error( $updated ) || (int) get_post_field( 'post_author', (int) $post_id ) !== $owner ) {
				throw new RuntimeException( 'Key lifecycle post reassignment failed.' );
			}
			require_once ABSPATH . 'wp-admin/includes/user.php';
			if ( ! wp_delete_user( $id ) || false !== get_userdata( $id ) ) {
				throw new RuntimeException( 'Key lifecycle owner deletion failed.' );
			}
			$state['posts'][]         = (int) $post_id;
			$state['deleted_users'][] = $id;
			xnetvn_agent_hub_wp_key_lifecycle_write_state( $state_file, $state );
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'deleted'         => true,
						'post_reassigned' => true,
						'post_id'         => (int) $post_id,
					)
				)
			);
			return;
		}

		if ( 'cleanup' === $action ) {
			$removed           = array(
				'keys'  => 0,
				'posts' => 0,
				'users' => 0,
			);
			$settings_restored = true;
			if ( isset( $state['settings'] ) && is_array( $state['settings'] ) ) {
				$settings_restored = xnetvn_agent_hub_wp_key_lifecycle_settings_restore( $state['settings'] );
				if ( ! $settings_restored ) {
					throw new RuntimeException( 'Key lifecycle settings restore mismatch.' );
				}
			}
			$user_ids = array_values( array_map( 'intval', (array) ( $state['user_ids'] ?? array() ) ) );
			$prefix   = 'P11 Key Lifecycle ' . substr( (string) ( $state['control'] ?? '' ), 0, 8 );
			$ledger   = array();
			foreach ( (array) ( $state['keys'] ?? array() ) as $entry ) {
				if ( is_array( $entry ) && isset( $entry['id'] ) ) {
					$ledger[ (int) $entry['id'] ] = (string) ( $entry['key_id'] ?? '' );
				}
			}
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id,key_id,user_id,name,revoked_at FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys' ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$id              = (int) ( $row['id'] ?? 0 );
				$owner           = (int) ( $row['user_id'] ?? 0 );
				$name            = (string) ( $row['name'] ?? '' );
				$owned_by_prefix = in_array( $owner, $user_ids, true ) && str_starts_with( $name, $prefix );
				$owned_by_ledger = isset( $ledger[ $id ] ) && (string) ( $row['key_id'] ?? '' ) === $ledger[ $id ];
				if ( ! $owned_by_prefix && ! $owned_by_ledger ) {
					continue;
				}
				if ( ! in_array( $owner, $user_ids, true ) || ( ! $owned_by_prefix && ! $owned_by_ledger ) ) {
					throw new RuntimeException( 'Key lifecycle cleanup ownership mismatch.' );
				}
				if ( null === ( $row['revoked_at'] ?? null ) ) {
					$actor = 1;
					foreach ( $user_ids as $candidate ) {
						if ( false !== get_userdata( $candidate ) ) {
							$actor = $candidate;
							break;
						}
					}
					$repo->revoke( $id, $actor, 'key_lifecycle_cleanup' );
				}
				$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d AND key_id = %s AND user_id = %d', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys', $id, (string) $row['key_id'], $owner ) );
				if ( 1 !== (int) $deleted || null !== $repo->find_by_id( $id ) ) {
					throw new RuntimeException( 'Key lifecycle key cleanup failed.' );
				}
				++$removed['keys'];
			}
			foreach ( (array) ( $state['posts'] ?? array() ) as $post_id ) {
				$post_id = (int) $post_id;
				$post    = $post_id > 0 ? get_post( $post_id ) : null;
				if ( null === $post ) {
					continue;
				}
				$author = (int) $post->post_author;
				if ( ! in_array( $author, $user_ids, true ) || ! str_contains( (string) $post->post_title, substr( (string) ( $state['control'] ?? '' ), 0, 12 ) ) ) {
					throw new RuntimeException( 'Key lifecycle post cleanup ownership mismatch.' );
				}
				if ( ! wp_delete_post( $post_id, true ) ) {
					throw new RuntimeException( 'Key lifecycle post cleanup failed.' );
				}
				++$removed['posts'];
			}
			require_once ABSPATH . 'wp-admin/includes/user.php';
			foreach ( $state['users'] ?? array() as $alias => $uid ) {
				$uid  = (int) $uid;
				$user = get_userdata( $uid );
				if ( false === $user ) {
					continue;
				}
				$expected_login = (string) ( $state['logins'][ $alias ] ?? '' );
				if ( '' === $expected_login || (string) $user->user_login !== $expected_login || ! str_starts_with( (string) $user->user_login, 'p11kl-' . substr( (string) $state['control'], 0, 12 ) . '-' ) || ! str_ends_with( (string) $user->user_email, '@example.test' ) ) {
					throw new RuntimeException( 'Key lifecycle user cleanup ownership mismatch.' );
				}
				if ( ! wp_delete_user( $uid ) || false !== get_userdata( $uid ) ) {
					throw new RuntimeException( 'Key lifecycle user cleanup failed.' );
				}
				++$removed['users'];
			}
			if ( is_link( $state_file ) ) {
				throw new RuntimeException( 'Key lifecycle state cleanup ownership mismatch.' );
			}
			if ( file_exists( $state_file ) && ! unlink( $state_file ) ) {
				throw new RuntimeException( 'Key lifecycle state cleanup failed.' );
			}
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Empty owned directory only.
			$state_gone = ! file_exists( $state_file ) && ! is_link( $state_file );
			if ( ! $state_gone ) {
				throw new RuntimeException( 'Key lifecycle state cleanup failed.' );
			}
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'cleanup'           => true,
						'state_gone'        => true,
						'settings_restored' => $settings_restored,
						'removed'           => $removed,
					)
				)
			);
			return;
		}
	}

	xnetvn_agent_hub_wp_key_lifecycle_wp_cli( $args ?? array() );
	return;
}

if ( '1' !== getenv( 'XNETVN_RTL' ) ) {
	exit( 2 );
}
if ( 1 !== preg_match( '/\A[0-9a-f]{40}\z/', (string) getenv( 'XNETVN_REVISION' ) ) ) {
	exit( 2 );
}
require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

use XNetVN\AgentHubWP\Tests\E2E\McpClient;

$xnetvn_kl_site = $argv[1] ?? 'wp69';
if ( ! is_string( $xnetvn_kl_site ) || ! in_array( $xnetvn_kl_site, array( 'wp69', 'wp71' ), true ) ) {
	exit( 2 );
}
$xnetvn_kl_host = getenv( 'wp69' === $xnetvn_kl_site ? 'RTL_ALIAS_WP69' : 'RTL_ALIAS_WP71' );
if ( ! is_string( $xnetvn_kl_host ) || '' === $xnetvn_kl_host ) {
	exit( 2 );
}
$xnetvn_kl_base = 'https://' . $xnetvn_kl_host;

/**
 * Run one owned WP-CLI fixture action and decode its JSON line.
 *
 * @param string            $site   Target site.
 * @param string            $base   Site base URL.
 * @param string            $action Fixture action.
 * @param array<int,string> $extra Extra arguments.
 * @return array<string,mixed>
 * @throws RuntimeException For a failed or malformed fixture action.
 */
function xnetvn_kl_wp( string $site, string $base, string $action, array $extra = array() ): array {
	$command = array_merge(
		array( 'bash', '/work/infra/remote/run-wp.sh', $site, '--url=' . $base, 'eval-file', '/work/tests/E2E/key-lifecycle-e2e.php', $action ),
		$extra,
		array( '--use-include' )
	);
	$pipes   = array();
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Fixed owned WP-CLI argv without user-supplied commands.
	$process = proc_open(
		$command,
		array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		),
		$pipes
	);
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'Key lifecycle fixture process unavailable.' );
	}
	fclose( $pipes[0] );
	$out = stream_get_contents( $pipes[1] );
	stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$code = proc_close( $process );
	if ( 0 !== $code || ! is_string( $out ) ) {
		throw new RuntimeException( 'Key lifecycle fixture action failed.' );
	}
	$lines = array_values( array_filter( array_map( 'trim', explode( "\n", $out ) ), static fn( string $line ): bool => '' !== $line ) );
	if ( array() === $lines ) {
		throw new RuntimeException( 'Key lifecycle fixture action returned no evidence.' );
	}
	$decoded = json_decode( (string) end( $lines ), true, 64 );
	if ( ! is_array( $decoded ) ) {
		throw new RuntimeException( 'Key lifecycle fixture action returned malformed evidence.' );
	}
	return $decoded;
}

/**
 * Perform one bounded HTTPS management request with a cookie and nonce.
 *
 * @param string                            $host       Lab host.
 * @param string                            $method     HTTP method.
 * @param string                            $path       Relative route.
 * @param array{cookie:string,nonce:string} $pair Cookie pair.
 * @param array<string,mixed>|null          $body   Optional JSON object.
 * @return array{status:int,headers:array<string,string>,body:mixed}
 * @throws RuntimeException For a transport or decode failure.
 */
function xnetvn_kl_management( string $host, string $method, string $path, array $pair, ?array $body = null ): array {
	if ( ! str_starts_with( $path, '/' ) || str_starts_with( $path, '//' ) ) {
		throw new RuntimeException( 'Invalid management route.' );
	}
	$headers = array(
		'Accept: application/json',
		'Cookie: ' . $pair['cookie'],
		'X-WP-Nonce: ' . $pair['nonce'],
	);
	if ( null !== $body ) {
		$encoded   = json_encode( $body, JSON_THROW_ON_ERROR );
		$headers[] = 'Content-Type: application/json';
	} else {
		$encoded = null;
	}
	$curl = curl_init();
	if ( false === $curl ) {
		throw new RuntimeException( 'Management transport unavailable.' );
	}
	$response_headers = array();
	$response_body    = '';
	try {
		$options = array(
			CURLOPT_URL            => 'https://' . $host . '/wp-json/xnetvn-agent-hub-wp/v1' . $path,
			CURLOPT_CUSTOMREQUEST  => strtoupper( $method ),
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT        => 20,
			CURLOPT_SSL_VERIFYPEER => false,
			CURLOPT_SSL_VERIFYHOST => 0,
			CURLOPT_HEADERFUNCTION => static function ( \CurlHandle $handle, string $line ) use ( &$response_headers ): int {
				if ( str_contains( $line, ':' ) ) {
					list( $name, $value ) = explode( ':', $line, 2 );
					$response_headers[ strtolower( trim( $name ) ) ] = trim( $value );
				}
				return strlen( $line );
			},
			CURLOPT_WRITEFUNCTION  => static function ( \CurlHandle $handle, string $chunk ) use ( &$response_body ): int {
				if ( strlen( $response_body ) + strlen( $chunk ) > 1048576 ) {
					return 0;
				}
				$response_body .= $chunk;
				return strlen( $chunk );
			},
		);
		if ( null !== $encoded ) {
			$options[ CURLOPT_POSTFIELDS ] = $encoded;
		}
		curl_setopt_array( $curl, $options );
		if ( false === curl_exec( $curl ) ) {
			throw new RuntimeException( 'Management request did not complete.' );
		}
		$status  = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
		$decoded = null;
		if ( '' !== trim( $response_body ) ) {
			try {
				$decoded = json_decode( $response_body, true, 64, JSON_THROW_ON_ERROR );
			} catch ( JsonException ) {
				throw new RuntimeException( 'Management response was malformed.' );
			}
		}
		return array(
			'status'  => $status,
			'headers' => $response_headers,
			'body'    => $decoded,
		);
	} finally {
		curl_close( $curl );
	}
}

/**
 * Perform two simultaneous pre-connected TLS management POST requests.
 *
 * @param string                            $host Lab host.
 * @param string                            $path Relative route.
 * @param array{cookie:string,nonce:string} $pair Cookie pair.
 * @param array<string,mixed>               $body JSON object.
 * @return array<int,array{status:int,body:mixed}>
 * @throws RuntimeException For a transport failure.
 */
function xnetvn_kl_management_concurrent( string $host, string $path, array $pair, array $body ): array {
	$encoded = json_encode( $body, JSON_THROW_ON_ERROR );
	$context = stream_context_create(
		array(
			'ssl' => array(
				'verify_peer'       => false,
				'verify_peer_name'  => false,
				'allow_self_signed' => true,
			),
		)
	);
	$sockets = array();
	$reads   = array();
	try {
		for ( $index = 0; $index < 2; ++$index ) {
			$errno  = 0;
			$errstr = '';
			$socket = stream_socket_client( 'ssl://' . $host . ':443', $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context );
			if ( false === $socket ) {
				throw new RuntimeException( 'Concurrent management connection unavailable.' );
			}
			stream_set_timeout( $socket, 20 );
			$sockets[ $index ] = $socket;
		}
		$request = 'POST /wp-json/xnetvn-agent-hub-wp/v1' . $path . " HTTP/1.1\r\n"
			. 'Host: ' . $host . "\r\n"
			. "Accept: application/json\r\n"
			. 'Cookie: ' . $pair['cookie'] . "\r\n"
			. 'X-WP-Nonce: ' . $pair['nonce'] . "\r\n"
			. "Content-Type: application/json\r\n"
			. 'Content-Length: ' . strlen( $encoded ) . "\r\n"
			. "Connection: close\r\n\r\n"
			. $encoded;
		for ( $index = 0; $index < 2; ++$index ) {
			if ( strlen( $request ) !== fwrite( $sockets[ $index ], $request ) ) {
				throw new RuntimeException( 'Concurrent management request write failed.' );
			}
		}
		for ( $index = 0; $index < 2; ++$index ) {
			$raw = stream_get_contents( $sockets[ $index ] );
			if ( ! is_string( $raw ) || ! str_contains( $raw, "\r\n\r\n" ) ) {
				throw new RuntimeException( 'Concurrent management response unavailable.' );
			}
			list( $head, $response_body ) = explode( "\r\n\r\n", $raw, 2 );
			$status                       = 0;
			if ( 1 === preg_match( '#\AHTTP/[0-9.]+ ([0-9]{3})#', $head, $status_match ) ) {
				$status = (int) $status_match[1];
			}
			if ( false !== stripos( $head, 'Transfer-Encoding: chunked' ) ) {
				$decoded = '';
				$offset  = 0;
				while ( preg_match( '/\G([0-9a-fA-F]+)[^\r\n]*\r\n/', $response_body, $chunk_match, 0, $offset ) ) {
					$size    = hexdec( $chunk_match[1] );
					$offset += strlen( $chunk_match[0] );
					if ( 0 === $size ) {
						break;
					}
					$decoded .= substr( $response_body, $offset, (int) $size );
					$offset  += (int) $size + 2;
				}
				$response_body = $decoded;
			}
			$decoded_body = null;
			if ( '' !== trim( $response_body ) ) {
				try {
					$decoded_body = json_decode( $response_body, true, 64, JSON_THROW_ON_ERROR );
				} catch ( JsonException ) {
					$decoded_body = null;
				}
			}
			$reads[ $index ] = array(
				'status' => $status,
				'body'   => $decoded_body,
			);
		}
		return $reads;
	} finally {
		foreach ( $sockets as $socket ) {
			if ( is_resource( $socket ) ) {
				fclose( $socket );
			}
		}
	}
}

/**
 * Build a modern JSON-RPC request body.
 *
 * @param string               $method MCP method.
 * @param array<string,mixed>  $params Method parameters.
 * @param array<string,string> $headers Request headers.
 * @return array{body:string,headers:array<string,string>}
 */
function xnetvn_kl_envelope( string $method, array $params, array $headers = array() ): array {
	$params['_meta']                 = array(
		'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
		'io.modelcontextprotocol/clientCapabilities' => (object) array(),
		'io.modelcontextprotocol/clientInfo'         => array(
			'name'    => 'p11-key-lifecycle',
			'version' => '1',
		),
	);
	$headers['MCP-Protocol-Version'] = '2026-07-28';
	$headers['Mcp-Method']           = $method;
	if ( isset( $params['name'] ) && is_string( $params['name'] ) ) {
		$headers['Mcp-Name'] = $params['name'];
	}
	return array(
		'body'    => json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => $method,
				'params'  => $params,
			),
			JSON_THROW_ON_ERROR
		),
		'headers' => $headers,
	);
}

/**
 * Call one MCP tool over the modern protocol.
 *
 * @param McpClient           $client Transport.
 * @param string              $token Bearer token.
 * @param string              $tool  Wire tool name.
 * @param array<string,mixed> $args  Tool arguments.
 * @return array<string,mixed>
 */
function xnetvn_kl_call( McpClient $client, string $token, string $tool, array $args = array() ): array {
	$request = xnetvn_kl_envelope(
		'tools/call',
		array(
			'name'      => $tool,
			'arguments' => (object) $args,
		)
	);
	return $client->request( '/wp-json/xnetvn-agent-hub-wp/mcp', $request['body'], $token, $request['headers'] );
}

/**
 * Whether one modern response is a structured tool success.
 *
 * @param array<string,mixed> $response Decoded response.
 * @return bool
 */
function xnetvn_kl_allowed( array $response ): bool {
	$result = $response['body']['result'] ?? null;
	return 200 === (int) ( $response['status'] ?? 0 ) && is_array( $result ) && true !== ( $result['isError'] ?? false ) && is_array( $result['structuredContent'] ?? null );
}

/**
 * Whether one modern response is the uniform policy denial without structured content.
 *
 * @param array<string,mixed> $response Decoded response.
 * @return bool
 */
function xnetvn_kl_denied( array $response ): bool {
	$result = $response['body']['result'] ?? null;
	$text   = is_array( $result ) ? ( $result['content'][0]['text'] ?? null ) : null;
	return 200 === (int) ( $response['status'] ?? 0 ) && is_array( $result ) && true === ( $result['isError'] ?? false ) && is_string( $text ) && str_starts_with( $text, 'The tool is unavailable.' );
}

/**
 * Whether one response carries the authenticated actor id.
 *
 * @param array<string,mixed> $response Decoded response.
 * @param int                 $user_id  Expected actor.
 * @return bool
 */
function xnetvn_kl_actor( array $response, int $user_id ): bool {
	if ( 200 !== (int) ( $response['status'] ?? 0 ) ) {
		return false;
	}
	$result = $response['body']['result'] ?? null;
	if ( ! is_array( $result ) || true === ( $result['isError'] ?? false ) ) {
		return false;
	}
	$structured = $result['structuredContent'] ?? null;
	if ( ! is_array( $structured ) ) {
		$text = $result['content'][0]['text'] ?? '';
		if ( is_string( $text ) && '' !== $text ) {
			$decoded    = json_decode( $text, true, 32 );
			$structured = is_array( $decoded ) ? $decoded : null;
		}
	}
	return is_array( $structured ) && (int) ( $structured['user']['id'] ?? 0 ) === $user_id;
}

/**
 * Whether one cross-key session response refuses the foreign credential.
 *
 * @param array<string,mixed> $response Decoded response.
 * @return bool
 */
function xnetvn_kl_cross_key_refused( array $response ): bool {
	return 404 === (int) ( $response['status'] ?? 0 ) && is_array( $response['body'] ?? null ) && isset( $response['body']['error'] ) && ! isset( $response['body']['result'] );
}

/**
 * Perform one legacy 2025-11-25 initialize request.
 *
 * @param McpClient $client Transport.
 * @param string    $token  Bearer token.
 * @return array<string,mixed>
 */
function xnetvn_kl_initialize( McpClient $client, string $token ): array {
	$body = json_encode(
		array(
			'jsonrpc' => '2.0',
			'id'      => 1,
			'method'  => 'initialize',
			'params'  => array(
				'protocolVersion' => '2025-11-25',
				'capabilities'    => (object) array(),
				'clientInfo'      => array(
					'name'    => 'p11-key-lifecycle',
					'version' => '1',
				),
			),
		),
		JSON_THROW_ON_ERROR
	);
	return $client->request(
		'/wp-json/xnetvn-agent-hub-wp/mcp',
		$body,
		$token,
		array( 'MCP-Protocol-Version' => '2025-11-25' )
	);
}

/**
 * Call one tool with an established legacy session.
 *
 * @param McpClient           $client    Transport.
 * @param string              $token     Bearer token.
 * @param string              $session   Session identifier.
 * @param string              $tool      Wire tool name.
 * @param array<string,mixed> $args      Arguments.
 * @return array<string,mixed>
 */
function xnetvn_kl_call_session( McpClient $client, string $token, string $session, string $tool, array $args = array() ): array {
	$body = json_encode(
		array(
			'jsonrpc' => '2.0',
			'id'      => 2,
			'method'  => 'tools/call',
			'params'  => array(
				'name'      => $tool,
				'arguments' => (object) $args,
			),
		),
		JSON_THROW_ON_ERROR
	);
	return $client->request(
		'/wp-json/xnetvn-agent-hub-wp/mcp',
		$body,
		$token,
		array(
			'MCP-Protocol-Version' => '2025-11-25',
			'Mcp-Session-Id'       => $session,
		)
	);
}

/**
 * Create one key through the management API and record it in the fixture ledger.
 *
 * @param string                            $site       Target site.
 * @param string                            $base       Base URL.
 * @param string                            $host       Lab host.
 * @param string                            $alias      Owner alias.
 * @param array{cookie:string,nonce:string} $pair Cookie pair.
 * @param array<string,mixed>               $body Request body.
 * @param array<int,string>                 $secrets Secret list, by reference.
 * @return array{id:int,key_id:string,secret:string}
 * @throws RuntimeException For an unexpected response.
 */
function xnetvn_kl_create( string $site, string $base, string $host, string $alias, array $pair, array $body, array &$secrets ): array {
	$response = xnetvn_kl_management( $host, 'POST', '/keys', $pair, $body );
	if ( 201 !== (int) $response['status'] || ! is_array( $response['body'] ) ) {
		throw new RuntimeException( 'Key creation refused unexpectedly.' );
	}
	$key    = $response['body']['key'] ?? null;
	$secret = $response['body']['secret'] ?? null;
	if ( ! is_array( $key ) || ! is_string( $secret ) || ! is_int( $key['id'] ?? null ) || ! is_string( $key['key_id'] ?? null ) || 1 !== preg_match( '/\Axnv_([a-z2-7]{12})_([A-Za-z0-9_-]{43})\z/', $secret, $parts ) || $parts[1] !== $key['key_id'] ) {
		throw new RuntimeException( 'Key creation response shape mismatch.' );
	}
	$secrets[] = $secret;
	xnetvn_kl_wp( $site, $base, 'record-key', array( (string) $key['id'], $alias, (string) $key['key_id'] ) );
	return array(
		'id'     => (int) $key['id'],
		'key_id' => (string) $key['key_id'],
		'secret' => $secret,
	);
}

/**
 * List active keys of one owner through the management API.
 *
 * @param string                            $host Lab host.
 * @param array{cookie:string,nonce:string} $pair Cookie pair.
 * @return array<int,array<string,mixed>>
 * @throws RuntimeException For an unexpected response.
 */
function xnetvn_kl_list( string $host, array $pair ): array {
	$response = xnetvn_kl_management( $host, 'GET', '/keys?state=active&per_page=100', $pair );
	if ( 200 !== (int) $response['status'] || ! is_array( $response['body'] ) || ! array_is_list( $response['body'] ) ) {
		throw new RuntimeException( 'Key listing failed.' );
	}
	return $response['body'];
}

/**
 * Read one key through the management API.
 *
 * @param string                            $host Lab host.
 * @param array{cookie:string,nonce:string} $pair Cookie pair.
 * @param int                               $id   Key row id.
 * @return array<string,mixed>
 * @throws RuntimeException For an unexpected response.
 */
function xnetvn_kl_get( string $host, array $pair, int $id ): array {
	$response = xnetvn_kl_management( $host, 'GET', '/keys/' . $id, $pair );
	if ( 200 !== (int) $response['status'] || ! is_array( $response['body'] ) ) {
		throw new RuntimeException( 'Key read failed.' );
	}
	return $response['body'];
}

/**
 * Revoke one key through the management API.
 *
 * @param string                            $host Lab host.
 * @param array{cookie:string,nonce:string} $pair Cookie pair.
 * @param int                               $id   Key row id.
 * @return bool
 */
function xnetvn_kl_revoke( string $host, array $pair, int $id ): bool {
	$response = xnetvn_kl_management( $host, 'DELETE', '/keys/' . $id, $pair );
	return 200 === (int) $response['status'] && is_array( $response['body'] );
}

/**
 * Scan artifacts for exact secret values without printing them.
 *
 * @param array<int,string>    $secrets Secret values held in memory.
 * @param array<string,string> $artifacts Artifact contents keyed by safe label.
 * @return bool True when zero exact occurrences exist in every artifact.
 */
function xnetvn_kl_secret_scan( array $secrets, array $artifacts ): bool {
	foreach ( $artifacts as $content ) {
		foreach ( $secrets as $secret ) {
			if ( '' !== $secret && str_contains( $content, $secret ) ) {
				return false;
			}
		}
	}
	return true;
}

/**
 * Write one secret-free JSON summary atomically with mode 0600.
 *
 * @param string              $path Destination.
 * @param array<string,mixed> $data Summary.
 * @return string Encoded summary content.
 * @throws RuntimeException For an unavailable write.
 */
function xnetvn_kl_write_summary( string $path, array $data ): string {
	$dir = dirname( $path );
	if ( is_link( $dir ) || is_link( $path ) ) {
		throw new RuntimeException( 'Key lifecycle summary ownership mismatch.' );
	}
	if ( ! is_dir( $dir ) && ! mkdir( $dir, 0700, true ) && ! is_dir( $dir ) ) {
		throw new RuntimeException( 'Key lifecycle summary directory unavailable.' );
	}
	$encoded = json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
	if ( ! is_string( $encoded ) ) {
		throw new RuntimeException( 'Key lifecycle summary encode failed.' );
	}
	$tmp = $path . '.tmp-' . bin2hex( random_bytes( 4 ) );
	if ( false === file_put_contents( $tmp, $encoded . "\n", LOCK_EX ) ) {
		throw new RuntimeException( 'Key lifecycle summary write failed.' );
	}
	chmod( $tmp, 0600 );
	if ( ! rename( $tmp, $path ) ) {
		unlink( $tmp );
		throw new RuntimeException( 'Key lifecycle summary replace failed.' );
	}
	chmod( $path, 0600 );
	return $encoded . "\n";
}

$xnetvn_kl_private_dir = (string) getenv( 'XNETVN_KEY_PRIVATE_DIR' );
if ( 1 !== preg_match( '#\A/work/\.local/key-lifecycle/private/(wp69|wp71)/[a-z0-9-]{1,32}\z#', $xnetvn_kl_private_dir ) ) {
	exit( 2 );
}
$xnetvn_kl_log_env      = getenv( 'XNETVN_KEY_LOG' );
$xnetvn_kl_log_file     = is_string( $xnetvn_kl_log_env ) && '' !== $xnetvn_kl_log_env ? $xnetvn_kl_log_env : '/work/.local/key-lifecycle/' . $xnetvn_kl_site . '.log';
$xnetvn_kl_summary_file = '/work/.local/key-lifecycle/' . $xnetvn_kl_site . '.json';
$xnetvn_kl_state_file   = $xnetvn_kl_private_dir . '/state.json';
$xnetvn_kl_client       = new McpClient( $xnetvn_kl_base, array( $xnetvn_kl_host ), true );
$xnetvn_kl_secrets      = array();
$xnetvn_kl_cases        = array(
	'secret_shown_once'               => false,
	'scope_narrowed'                  => false,
	'expiry_enforced'                 => false,
	'rotation_grace_ok'               => false,
	'rotation_new_secret_works'       => false,
	'rotation_old_denied_after_grace' => false,
	'revocation_immediate'            => false,
	'owner_demoted_refused'           => false,
	'owner_deleted_refused'           => false,
	'owner_promoted_narrowing'        => false,
	'rotation_two_concurrent_ok'      => false,
	'cross_key_session_refused'       => false,
);
$xnetvn_kl_extra        = array();
$xnetvn_kl_fatal        = false;
$xnetvn_kl_stage        = 'start';
$xnetvn_kl_baseline     = array();
$xnetvn_kl_state        = array();
$xnetvn_kl_cleanup      = array(
	'cleanup'    => false,
	'state_gone' => false,
);
$xnetvn_kl_after        = array();
$xnetvn_kl_cookie_pairs = array();

try {
	$xnetvn_kl_stage    = 'baseline';
	$xnetvn_kl_baseline = xnetvn_kl_wp( $xnetvn_kl_site, $xnetvn_kl_base, 'counts' );
	$xnetvn_kl_stage    = 'setup';
	xnetvn_kl_wp( $xnetvn_kl_site, $xnetvn_kl_base, 'setup' );
	if ( is_link( $xnetvn_kl_state_file ) || ! is_file( $xnetvn_kl_state_file ) ) {
		throw new RuntimeException( 'Key lifecycle fixture state unavailable.' );
	}
	$state = json_decode( (string) file_get_contents( $xnetvn_kl_state_file ), true, 64 );
	if ( ! is_array( $state ) || 'key-lifecycle-fixture' !== ( $state['suite'] ?? '' ) || ( $state['site'] ?? '' ) !== $xnetvn_kl_site ) {
		throw new RuntimeException( 'Key lifecycle fixture state mismatch.' );
	}
	$xnetvn_kl_state = $state;
	$owner_password  = (string) ( $state['passwords']['owner'] ?? '' );
	if ( '' === $owner_password ) {
		throw new RuntimeException( 'Key lifecycle owner password unavailable.' );
	}
	$xnetvn_kl_secrets[] = $owner_password;
	foreach ( (array) ( $state['cookies'] ?? array() ) as $alias => $pair ) {
		if ( ! is_array( $pair ) || ! is_string( $pair['cookie'] ?? null ) || ! is_string( $pair['nonce'] ?? null ) ) {
			throw new RuntimeException( 'Key lifecycle cookie pair unavailable.' );
		}
		$xnetvn_kl_cookie_pairs[ (string) $alias ] = array(
			'cookie' => (string) $pair['cookie'],
			'nonce'  => (string) $pair['nonce'],
		);
		$xnetvn_kl_secrets[]                       = (string) $pair['cookie'];
		$xnetvn_kl_secrets[]                       = (string) $pair['nonce'];
	}
	$owner_id   = (int) ( $state['users']['owner'] ?? 0 );
	$other_id   = (int) ( $state['users']['other'] ?? 0 );
	$demote_id  = (int) ( $state['users']['demote'] ?? 0 );
	$promote_id = (int) ( $state['users']['promote'] ?? 0 );
	$delete_id  = (int) ( $state['users']['delete'] ?? 0 );
	if ( min( $owner_id, $other_id, $demote_id, $promote_id, $delete_id ) < 1 ) {
		throw new RuntimeException( 'Key lifecycle fixture users unavailable.' );
	}
	$owner_cookie = $xnetvn_kl_cookie_pairs['owner'];
	$control8     = substr( (string) $state['control'], 0, 8 );

	$xnetvn_kl_stage = 'create-main';
	// Create key and prove the secret is shown once.
	$main_key                             = xnetvn_kl_create(
		$xnetvn_kl_site,
		$xnetvn_kl_base,
		$xnetvn_kl_host,
		'owner',
		$owner_cookie,
		array(
			'name'            => 'P11 Key Lifecycle ' . $control8 . ' main',
			'tier_max'        => 'write',
			'toolsets'        => array( 'system', 'content' ),
			'ability_allow'   => array(),
			'ability_deny'    => array(),
			'ip_allowlist'    => array(),
			'expires_in_days' => 30,
		),
		$xnetvn_kl_secrets
	);
	$single_read                          = xnetvn_kl_get( $xnetvn_kl_host, $owner_cookie, $main_key['id'] );
	$single_list                          = xnetvn_kl_list( $xnetvn_kl_host, $owner_cookie );
	$encoded_read                         = json_encode( $single_read, JSON_THROW_ON_ERROR );
	$encoded_list                         = json_encode( $single_list, JSON_THROW_ON_ERROR );
	$secret_once                          = ! array_key_exists( 'secret', $single_read )
		&& ! array_key_exists( 'token', $single_read )
		&& ! array_key_exists( 'secret_hash', $single_read )
		&& ! str_contains( $encoded_read, $main_key['secret'] )
		&& ! str_contains( $encoded_list, $main_key['secret'] )
		&& ! str_contains( $encoded_read, $owner_cookie['cookie'] )
		&& ! str_contains( $encoded_read, $owner_cookie['nonce'] );
	$xnetvn_kl_cases['secret_shown_once'] = $secret_once;

	$xnetvn_kl_stage = 'scope';
	// Scope narrowing: PATCH narrows; policy denies removed content; widening refused.
	$before_list                       = xnetvn_kl_call( $xnetvn_kl_client, $main_key['secret'], 'xnetvn-list-posts', array( 'per_page' => 1 ) );
	$narrow                            = xnetvn_kl_management(
		$xnetvn_kl_host,
		'PATCH',
		'/keys/' . $main_key['id'],
		$owner_cookie,
		array(
			'tier_max'      => 'read',
			'toolsets'      => array( 'system' ),
			'ability_allow' => array( 'xnetvn/get-site-info' ),
		)
	);
	$after_narrow                      = is_array( $narrow['body'] ) ? $narrow['body'] : array();
	$denied_tool                       = xnetvn_kl_call( $xnetvn_kl_client, $main_key['secret'], 'xnetvn-list-posts', array( 'per_page' => 1 ) );
	$allowed_tool                      = xnetvn_kl_call( $xnetvn_kl_client, $main_key['secret'], 'xnetvn-get-site-info', array() );
	$widen                             = xnetvn_kl_management(
		$xnetvn_kl_host,
		'PATCH',
		'/keys/' . $main_key['id'],
		$owner_cookie,
		array(
			'tier_max' => 'write',
			'toolsets' => array( 'system', 'content' ),
		)
	);
	$unchanged                         = xnetvn_kl_get( $xnetvn_kl_host, $owner_cookie, $main_key['id'] );
	$xnetvn_kl_cases['scope_narrowed'] = xnetvn_kl_allowed( $before_list )
		&& 200 === (int) $narrow['status']
		&& 'read' === ( $after_narrow['tier_max'] ?? null )
		&& array( 'system' ) === ( $after_narrow['toolsets'] ?? null )
		&& array( 'xnetvn/get-site-info' ) === ( $after_narrow['ability_allow'] ?? null )
		&& xnetvn_kl_denied( $denied_tool )
		&& xnetvn_kl_allowed( $allowed_tool )
		&& in_array( (int) $widen['status'], array( 403, 409 ), true )
		&& 'read' === ( $unchanged['tier_max'] ?? null )
		&& array( 'system' ) === ( $unchanged['toolsets'] ?? null );

	$xnetvn_kl_stage = 'expiry';
	// Expiry enforcement after a deterministic back-date of the run-owned row.
	$expiry_key    = xnetvn_kl_create(
		$xnetvn_kl_site,
		$xnetvn_kl_base,
		$xnetvn_kl_host,
		'owner',
		$owner_cookie,
		array(
			'name'            => 'P11 Key Lifecycle ' . $control8 . ' expiry',
			'tier_max'        => 'read',
			'toolsets'        => array( 'system' ),
			'ability_allow'   => array(),
			'ability_deny'    => array(),
			'ip_allowlist'    => array(),
			'expires_in_days' => 1,
		),
		$xnetvn_kl_secrets
	);
	$expiry_before = xnetvn_kl_call( $xnetvn_kl_client, $expiry_key['secret'], 'xnetvn-get-site-info', array() );
	xnetvn_kl_wp( $xnetvn_kl_site, $xnetvn_kl_base, 'expire-key', array( (string) $expiry_key['id'] ) );
	$expiry_after                       = xnetvn_kl_call( $xnetvn_kl_client, $expiry_key['secret'], 'xnetvn-get-site-info', array() );
	$xnetvn_kl_cases['expiry_enforced'] = xnetvn_kl_allowed( $expiry_before ) && 401 === (int) ( $expiry_after['status'] ?? 0 );

	$xnetvn_kl_stage = 'rotate';
	// Rotation grace, new secret and deterministic grace expiry denial.
	$rotate_key        = xnetvn_kl_create(
		$xnetvn_kl_site,
		$xnetvn_kl_base,
		$xnetvn_kl_host,
		'owner',
		$owner_cookie,
		array(
			'name'            => 'P11 Key Lifecycle ' . $control8 . ' rotate',
			'tier_max'        => 'write',
			'toolsets'        => array( 'system', 'content' ),
			'ability_allow'   => array(),
			'ability_deny'    => array(),
			'ip_allowlist'    => array(),
			'expires_in_days' => 30,
		),
		$xnetvn_kl_secrets
	);
	$rotate_old_before = xnetvn_kl_get( $xnetvn_kl_host, $owner_cookie, $rotate_key['id'] );
	$rotate_response   = xnetvn_kl_management( $xnetvn_kl_host, 'POST', '/keys/' . $rotate_key['id'] . '/rotate', $owner_cookie, array( 'grace_hours' => 1 ) );
	if ( 201 !== (int) $rotate_response['status'] || ! is_array( $rotate_response['body'] ) ) {
		throw new RuntimeException( 'Key rotation refused unexpectedly.' );
	}
	$rotated_key    = $rotate_response['body']['key'] ?? null;
	$rotated_secret = $rotate_response['body']['secret'] ?? null;
	if ( ! is_array( $rotated_key ) || ! is_string( $rotated_secret ) || ! is_int( $rotated_key['id'] ?? null ) || ! is_string( $rotated_key['key_id'] ?? null ) ) {
		throw new RuntimeException( 'Key rotation response shape mismatch.' );
	}
	$xnetvn_kl_secrets[] = $rotated_secret;
	xnetvn_kl_wp( $xnetvn_kl_site, $xnetvn_kl_base, 'record-key', array( (string) $rotated_key['id'], 'owner', (string) $rotated_key['key_id'] ) );
	$grace_call                                   = xnetvn_kl_call( $xnetvn_kl_client, $rotate_key['secret'], 'xnetvn-get-site-info', array() );
	$new_call                                     = xnetvn_kl_call( $xnetvn_kl_client, $rotated_secret, 'xnetvn-get-site-info', array() );
	$rotate_old_after                             = xnetvn_kl_get( $xnetvn_kl_host, $owner_cookie, $rotate_key['id'] );
	$xnetvn_kl_cases['rotation_grace_ok']         = xnetvn_kl_allowed( $grace_call ) && $rotate_old_before['key_id'] === $rotate_old_after['key_id'] && $rotate_old_before['tier_max'] === $rotate_old_after['tier_max'] && $rotate_old_before['toolsets'] === $rotate_old_after['toolsets'] && $rotate_old_after['expires_at'] !== $rotate_old_before['expires_at'];
	$xnetvn_kl_cases['rotation_new_secret_works'] = xnetvn_kl_allowed( $new_call ) && $rotated_key['key_id'] !== $rotate_old_before['key_id'];
	xnetvn_kl_wp( $xnetvn_kl_site, $xnetvn_kl_base, 'expire-key', array( (string) $rotate_key['id'] ) );
	$grace_expired                                      = xnetvn_kl_call( $xnetvn_kl_client, $rotate_key['secret'], 'xnetvn-get-site-info', array() );
	$new_still_ok                                       = xnetvn_kl_call( $xnetvn_kl_client, $rotated_secret, 'xnetvn-get-site-info', array() );
	$xnetvn_kl_cases['rotation_old_denied_after_grace'] = 401 === (int) ( $grace_expired['status'] ?? 0 ) && xnetvn_kl_allowed( $new_still_ok );

	$xnetvn_kl_stage = 'revoke';
	// Revocation immediate effect.
	$revoke_key                              = xnetvn_kl_create(
		$xnetvn_kl_site,
		$xnetvn_kl_base,
		$xnetvn_kl_host,
		'owner',
		$owner_cookie,
		array(
			'name'            => 'P11 Key Lifecycle ' . $control8 . ' revoke',
			'tier_max'        => 'read',
			'toolsets'        => array( 'system' ),
			'ability_allow'   => array(),
			'ability_deny'    => array(),
			'ip_allowlist'    => array(),
			'expires_in_days' => 30,
		),
		$xnetvn_kl_secrets
	);
	$revoke_before                           = xnetvn_kl_call( $xnetvn_kl_client, $revoke_key['secret'], 'xnetvn-get-site-info', array() );
	$revoked                                 = xnetvn_kl_revoke( $xnetvn_kl_host, $owner_cookie, $revoke_key['id'] );
	$revoke_after                            = xnetvn_kl_call( $xnetvn_kl_client, $revoke_key['secret'], 'xnetvn-get-site-info', array() );
	$revoked_view                            = xnetvn_kl_get( $xnetvn_kl_host, $owner_cookie, $revoke_key['id'] );
	$xnetvn_kl_cases['revocation_immediate'] = xnetvn_kl_allowed( $revoke_before ) && $revoked && 401 === (int) ( $revoke_after['status'] ?? 0 ) && 'revoked' === ( $revoked_view['status'] ?? null );

	$xnetvn_kl_stage = 'owner';
	// Owner demotion, deletion with owned post reassignment, and promotion narrowing.
	$demote_cookie = $xnetvn_kl_cookie_pairs['demote'];
	$demote_key    = xnetvn_kl_create(
		$xnetvn_kl_site,
		$xnetvn_kl_base,
		$xnetvn_kl_host,
		'demote',
		$demote_cookie,
		array(
			'name'            => 'P11 Key Lifecycle ' . $control8 . ' demote',
			'tier_max'        => 'write',
			'toolsets'        => array( 'system', 'content' ),
			'ability_allow'   => array(),
			'ability_deny'    => array(),
			'ip_allowlist'    => array(),
			'expires_in_days' => 30,
		),
		$xnetvn_kl_secrets
	);
	$demote_before = xnetvn_kl_call( $xnetvn_kl_client, $demote_key['secret'], 'xnetvn-list-posts', array( 'per_page' => 1 ) );
	xnetvn_kl_wp( $xnetvn_kl_site, $xnetvn_kl_base, 'role', array( 'demote', 'subscriber' ) );
	$demote_after                             = xnetvn_kl_call( $xnetvn_kl_client, $demote_key['secret'], 'xnetvn-list-posts', array( 'per_page' => 1 ) );
	$xnetvn_kl_cases['owner_demoted_refused'] = xnetvn_kl_allowed( $demote_before ) && 403 === (int) ( $demote_after['status'] ?? 0 );

	$delete_cookie                            = $xnetvn_kl_cookie_pairs['delete'];
	$delete_key                               = xnetvn_kl_create(
		$xnetvn_kl_site,
		$xnetvn_kl_base,
		$xnetvn_kl_host,
		'delete',
		$delete_cookie,
		array(
			'name'            => 'P11 Key Lifecycle ' . $control8 . ' delete',
			'tier_max'        => 'read',
			'toolsets'        => array( 'system' ),
			'ability_allow'   => array(),
			'ability_deny'    => array(),
			'ip_allowlist'    => array(),
			'expires_in_days' => 30,
		),
		$xnetvn_kl_secrets
	);
	$delete_before                            = xnetvn_kl_call( $xnetvn_kl_client, $delete_key['secret'], 'xnetvn-get-site-info', array() );
	$delete_action                            = xnetvn_kl_wp( $xnetvn_kl_site, $xnetvn_kl_base, 'delete-owner' );
	$delete_after                             = xnetvn_kl_call( $xnetvn_kl_client, $delete_key['secret'], 'xnetvn-get-site-info', array() );
	$delete_state                             = xnetvn_kl_wp( $xnetvn_kl_site, $xnetvn_kl_base, 'key-state', array( (string) $delete_key['id'] ) );
	$xnetvn_kl_cases['owner_deleted_refused'] = xnetvn_kl_allowed( $delete_before )
		&& true === ( $delete_action['deleted'] ?? false )
		&& true === ( $delete_action['post_reassigned'] ?? false )
		&& 401 === (int) ( $delete_after['status'] ?? 0 )
		&& true === ( $delete_state['found'] ?? false )
		&& true === ( $delete_state['revoked'] ?? false )
		&& false === ( $delete_state['user_exists'] ?? true );

	$promote_cookie = $xnetvn_kl_cookie_pairs['promote'];
	$promote_key    = xnetvn_kl_create(
		$xnetvn_kl_site,
		$xnetvn_kl_base,
		$xnetvn_kl_host,
		'promote',
		$promote_cookie,
		array(
			'name'            => 'P11 Key Lifecycle ' . $control8 . ' promote',
			'tier_max'        => 'read',
			'toolsets'        => array( 'system' ),
			'ability_allow'   => array( 'xnetvn/get-site-info' ),
			'ability_deny'    => array(),
			'ip_allowlist'    => array(),
			'expires_in_days' => 30,
		),
		$xnetvn_kl_secrets
	);
	$promote_before = xnetvn_kl_call( $xnetvn_kl_client, $promote_key['secret'], 'xnetvn-get-site-info', array() );
	$promote_denied = xnetvn_kl_call( $xnetvn_kl_client, $promote_key['secret'], 'xnetvn-list-posts', array( 'per_page' => 1 ) );
	xnetvn_kl_wp( $xnetvn_kl_site, $xnetvn_kl_base, 'role', array( 'promote', 'editor' ) );
	$promote_after                               = xnetvn_kl_call( $xnetvn_kl_client, $promote_key['secret'], 'xnetvn-get-site-info', array() );
	$promote_denied_after                        = xnetvn_kl_call( $xnetvn_kl_client, $promote_key['secret'], 'xnetvn-list-posts', array( 'per_page' => 1 ) );
	$xnetvn_kl_cases['owner_promoted_narrowing'] = xnetvn_kl_allowed( $promote_before ) && xnetvn_kl_denied( $promote_denied ) && xnetvn_kl_allowed( $promote_after ) && xnetvn_kl_denied( $promote_denied_after );

	$xnetvn_kl_stage = 'concurrent';
	// Two simultaneous rotations against the same key.
	$concurrent_key         = xnetvn_kl_create(
		$xnetvn_kl_site,
		$xnetvn_kl_base,
		$xnetvn_kl_host,
		'owner',
		$owner_cookie,
		array(
			'name'             => 'P11 Key Lifecycle ' . $control8 . ' concurrent',
			'tier_max'         => 'destructive',
			'toolsets'         => array( 'system', 'content' ),
			'ability_allow'    => array(),
			'ability_deny'     => array(),
			'ip_allowlist'     => array(),
			'expires_in_days'  => 30,
			'current_password' => $owner_password,
		),
		$xnetvn_kl_secrets
	);
	$concurrent_before      = xnetvn_kl_get( $xnetvn_kl_host, $owner_cookie, $concurrent_key['id'] );
	$concurrent_before_call = xnetvn_kl_call( $xnetvn_kl_client, $concurrent_key['secret'], 'xnetvn-get-site-info', array() );
	$concurrent_responses   = xnetvn_kl_management_concurrent(
		$xnetvn_kl_host,
		'/keys/' . $concurrent_key['id'] . '/rotate',
		$owner_cookie,
		array(
			'grace_hours'      => 1,
			'current_password' => $owner_password,
		)
	);
	$statuses               = array( (int) $concurrent_responses[0]['status'], (int) $concurrent_responses[1]['status'] );
	sort( $statuses );
	$success_index = null;
	foreach ( $concurrent_responses as $index => $response ) {
		if ( 201 === (int) $response['status'] ) {
			$success_index = $index;
		}
	}
	$concurrent_ok = false;
	if ( array( 201, 503 ) === $statuses && null !== $success_index ) {
		$success_body = $concurrent_responses[ $success_index ]['body'];
		$new_key      = is_array( $success_body ) ? ( $success_body['key'] ?? null ) : null;
		$new_secret   = is_array( $success_body ) ? ( $success_body['secret'] ?? null ) : null;
		if ( is_array( $new_key ) && is_string( $new_secret ) && is_int( $new_key['id'] ?? null ) && is_string( $new_key['key_id'] ?? null ) ) {
			$xnetvn_kl_secrets[] = $new_secret;
			xnetvn_kl_wp( $xnetvn_kl_site, $xnetvn_kl_base, 'record-key', array( (string) $new_key['id'], 'owner', (string) $new_key['key_id'] ) );
			$rows      = array_values(
				array_filter(
					xnetvn_kl_list( $xnetvn_kl_host, $owner_cookie ),
					static fn( array $row ): bool => (string) ( $row['name'] ?? '' ) === 'P11 Key Lifecycle ' . $control8 . ' concurrent'
				)
			);
			$old_after = null;
			foreach ( $rows as $row ) {
				if ( (int) ( $row['id'] ?? 0 ) === $concurrent_key['id'] ) {
					$old_after = $row;
				}
			}
			$new_row = null;
			foreach ( $rows as $row ) {
				if ( (int) ( $row['id'] ?? 0 ) === (int) $new_key['id'] ) {
					$new_row = $row;
				}
			}
			$grace_old                            = xnetvn_kl_call( $xnetvn_kl_client, $concurrent_key['secret'], 'xnetvn-get-site-info', array() );
			$grace_new                            = xnetvn_kl_call( $xnetvn_kl_client, $new_secret, 'xnetvn-get-site-info', array() );
			$old_expiry_ok                        = null !== $old_after && is_string( $old_after['expires_at'] ?? null ) && strtotime( (string) $old_after['expires_at'] ) > time() && strtotime( (string) $old_after['expires_at'] ) <= time() + 7200;
			$scope_same                           = null !== $old_after && null !== $new_row
				&& $old_after['key_id'] === $concurrent_before['key_id']
				&& $old_after['tier_max'] === $concurrent_before['tier_max']
				&& $old_after['toolsets'] === $concurrent_before['toolsets']
				&& $old_after['ability_allow'] === $concurrent_before['ability_allow']
				&& $old_after['ability_deny'] === $concurrent_before['ability_deny']
				&& $old_after['ip_allowlist'] === $concurrent_before['ip_allowlist']
				&& $new_row['tier_max'] === $concurrent_before['tier_max']
				&& $new_row['toolsets'] === $concurrent_before['toolsets']
				&& $new_row['key_id'] !== $old_after['key_id']
				&& 2 === count( $rows )
				&& 'active' === ( xnetvn_kl_get( $xnetvn_kl_host, $owner_cookie, (int) $new_key['id'] )['status'] ?? '' );
			$concurrent_ok                        = xnetvn_kl_allowed( $concurrent_before_call ) && $old_expiry_ok && $scope_same && xnetvn_kl_allowed( $grace_old ) && xnetvn_kl_allowed( $grace_new );
			$xnetvn_kl_extra['concurrent_detail'] = array(
				'before_call' => xnetvn_kl_allowed( $concurrent_before_call ),
				'old_expiry'  => $old_expiry_ok,
				'scope'       => $scope_same,
				'grace_old'   => xnetvn_kl_allowed( $grace_old ),
				'grace_new'   => xnetvn_kl_allowed( $grace_new ),
				'old_status'  => $grace_old['status'] ?? 0,
				'new_status'  => $grace_new['status'] ?? 0,
				'old_row'     => null !== $old_after ? 'present' : 'missing',
				'new_row'     => null !== $new_row ? 'present' : 'missing',
				'c_keyid'     => null !== $old_after && ( $old_after['key_id'] ?? '' ) === ( $concurrent_before['key_id'] ?? 'x' ),
				'c_tier'      => null !== $old_after && ( $old_after['tier_max'] ?? '' ) === ( $concurrent_before['tier_max'] ?? 'x' ),
				'c_toolsets'  => null !== $old_after && ( $old_after['toolsets'] ?? null ) === ( $concurrent_before['toolsets'] ?? 'x' ),
				'c_allow'     => null !== $old_after && ( $old_after['ability_allow'] ?? null ) === ( $concurrent_before['ability_allow'] ?? 'x' ),
				'c_deny'      => null !== $old_after && ( $old_after['ability_deny'] ?? null ) === ( $concurrent_before['ability_deny'] ?? 'x' ),
				'c_ip'        => null !== $old_after && ( $old_after['ip_allowlist'] ?? null ) === ( $concurrent_before['ip_allowlist'] ?? 'x' ),
				'c_newtier'   => null !== $new_row && ( $new_row['tier_max'] ?? '' ) === ( $concurrent_before['tier_max'] ?? 'x' ),
				'c_newtools'  => null !== $new_row && ( $new_row['toolsets'] ?? null ) === ( $concurrent_before['toolsets'] ?? 'x' ),
				'c_newkey'    => null !== $new_row && null !== $old_after && ( $new_row['key_id'] ?? '' ) !== ( $old_after['key_id'] ?? 'x' ),
				'c_count'     => 2 === count( $rows ),
				'c_read'      => 'active' === ( xnetvn_kl_get( $xnetvn_kl_host, $owner_cookie, (int) $new_key['id'] )['status'] ?? '' ),
			);
		}
	}
	$xnetvn_kl_cases['rotation_two_concurrent_ok']   = $concurrent_ok;
	$xnetvn_kl_extra['concurrent_rotation_statuses'] = $statuses;
	$xnetvn_kl_extra['concurrent_rotation_rows']     = count(
		array_filter(
			xnetvn_kl_list( $xnetvn_kl_host, $owner_cookie ),
			static fn( array $row ): bool => (string) ( $row['name'] ?? '' ) === 'P11 Key Lifecycle ' . $control8 . ' concurrent'
		)
	);

	$xnetvn_kl_stage = 'cross-key';
	// Cross-key session: session A created by owner key presented with other owner's key.
	$cross_a      = xnetvn_kl_create(
		$xnetvn_kl_site,
		$xnetvn_kl_base,
		$xnetvn_kl_host,
		'owner',
		$owner_cookie,
		array(
			'name'            => 'P11 Key Lifecycle ' . $control8 . ' cross-a',
			'tier_max'        => 'read',
			'toolsets'        => array( 'system' ),
			'ability_allow'   => array(),
			'ability_deny'    => array(),
			'ip_allowlist'    => array(),
			'expires_in_days' => 30,
		),
		$xnetvn_kl_secrets
	);
	$other_cookie = $xnetvn_kl_cookie_pairs['other'];
	$cross_b      = xnetvn_kl_create(
		$xnetvn_kl_site,
		$xnetvn_kl_base,
		$xnetvn_kl_host,
		'other',
		$other_cookie,
		array(
			'name'            => 'P11 Key Lifecycle ' . $control8 . ' cross-b',
			'tier_max'        => 'read',
			'toolsets'        => array( 'system' ),
			'ability_allow'   => array(),
			'ability_deny'    => array(),
			'ip_allowlist'    => array(),
			'expires_in_days' => 30,
		),
		$xnetvn_kl_secrets
	);
	$init_a       = xnetvn_kl_initialize( $xnetvn_kl_client, $cross_a['secret'] );
	$session_a    = (string) ( $init_a['headers']['mcp-session-id'] ?? '' );
	if ( '' !== $session_a ) {
		$xnetvn_kl_secrets[] = $session_a;
	}
	$init_b    = xnetvn_kl_initialize( $xnetvn_kl_client, $cross_b['secret'] );
	$session_b = (string) ( $init_b['headers']['mcp-session-id'] ?? '' );
	if ( '' !== $session_b ) {
		$xnetvn_kl_secrets[] = $session_b;
	}
	$positive_a                                     = '' === $session_a ? array( 'status' => 0 ) : xnetvn_kl_call_session( $xnetvn_kl_client, $cross_a['secret'], $session_a, 'xnetvn-get-session-info' );
	$positive_b                                     = '' === $session_b ? array( 'status' => 0 ) : xnetvn_kl_call_session( $xnetvn_kl_client, $cross_b['secret'], $session_b, 'xnetvn-get-session-info' );
	$cross_b_on_a                                   = '' === $session_a ? array( 'status' => 0 ) : xnetvn_kl_call_session( $xnetvn_kl_client, $cross_b['secret'], $session_a, 'xnetvn-get-session-info' );
	$cross_a_on_b                                   = '' === $session_b ? array( 'status' => 0 ) : xnetvn_kl_call_session( $xnetvn_kl_client, $cross_a['secret'], $session_b, 'xnetvn-get-session-info' );
	$xnetvn_kl_cases['cross_key_session_refused']   = 200 === (int) ( $init_a['status'] ?? 0 )
		&& 200 === (int) ( $init_b['status'] ?? 0 )
		&& '' !== $session_a
		&& '' !== $session_b
		&& $session_a !== $session_b
		&& xnetvn_kl_actor( $positive_a, $owner_id )
		&& xnetvn_kl_actor( $positive_b, $other_id )
		&& xnetvn_kl_cross_key_refused( $cross_b_on_a )
		&& xnetvn_kl_cross_key_refused( $cross_a_on_b );
	$xnetvn_kl_extra['cross_key_identity_switches'] = ( xnetvn_kl_actor( $cross_b_on_a, $other_id ) || xnetvn_kl_actor( $cross_a_on_b, $owner_id ) ) ? 1 : 0;
} catch ( Throwable $error ) {
	$xnetvn_kl_fatal                    = true;
	$xnetvn_kl_extra['failure']         = 'scenario_failed';
	$xnetvn_kl_extra['failure_stage']   = $xnetvn_kl_stage;
	$xnetvn_kl_extra['failure_message'] = $error->getMessage();
} finally {
	try {
		$xnetvn_kl_cleanup = xnetvn_kl_wp( $xnetvn_kl_site, $xnetvn_kl_base, 'cleanup' );
	} catch ( Throwable $error ) {
		$xnetvn_kl_extra['cleanup_failed'] = true;
		$xnetvn_kl_cleanup                 = array(
			'cleanup'    => false,
			'state_gone' => false,
		);
	}
	try {
		$xnetvn_kl_after = xnetvn_kl_wp( $xnetvn_kl_site, $xnetvn_kl_base, 'counts' );
	} catch ( Throwable $error ) {
		$xnetvn_kl_after = array();
	}
}

$cleanup_ok   = true === ( $xnetvn_kl_cleanup['cleanup'] ?? false )
	&& true === ( $xnetvn_kl_cleanup['state_gone'] ?? false )
	&& true === ( $xnetvn_kl_cleanup['settings_restored'] ?? false )
	&& ! file_exists( $xnetvn_kl_state_file )
	&& ! is_link( $xnetvn_kl_state_file );
$counts_equal = array() !== $xnetvn_kl_baseline
	&& (int) ( $xnetvn_kl_baseline['users'] ?? -1 ) === (int) ( $xnetvn_kl_after['users'] ?? -2 )
	&& (int) ( $xnetvn_kl_baseline['keys'] ?? -1 ) === (int) ( $xnetvn_kl_after['keys'] ?? -2 )
	&& (int) ( $xnetvn_kl_baseline['posts'] ?? -1 ) === (int) ( $xnetvn_kl_after['posts'] ?? -2 )
	&& (string) ( $xnetvn_kl_baseline['settings_digest'] ?? '' ) === (string) ( $xnetvn_kl_after['settings_digest'] ?? 'x' );
$all_cleaned  = $cleanup_ok && $counts_equal;

$cache_result_file = (string) getenv( 'XNETVN_CACHE_FIXTURE_RESULT' );
$cache_result      = false;
if ( '' !== $cache_result_file && ! is_link( $cache_result_file ) && is_file( $cache_result_file ) ) {
	$cache_decoded = json_decode( (string) file_get_contents( $cache_result_file ), true, 16 );
	$cache_result  = is_array( $cache_decoded )
		&& 'cached-concurrency' === ( $cache_decoded['suite'] ?? '' )
		&& (string) ( $cache_decoded['site'] ?? '' ) === $xnetvn_kl_site
		// Only the wrapper run that this runner started may count.
		&& (string) getenv( 'XNETVN_KEY_RUN' ) === ( $cache_decoded['run_id'] ?? null )
		&& (string) getenv( 'XNETVN_REVISION' ) === ( $cache_decoded['revision'] ?? null )
		&& true === ( $cache_decoded['concurrency_ok'] ?? false )
		&& true === ( $cache_decoded['disable_ok'] ?? false )
		&& true === ( $cache_decoded['cache_fixture_restored'] ?? false );
}
$dropins_removed = true;
foreach ( array( 'wp69', 'wp71' ) as $cache_site ) {
	$dropin = '/sites/' . $cache_site . '/wp-content/object-cache.php';
	$state  = '/work/.local/cache-fixture/' . $cache_site . '/owned-dropin.sha256';
	if ( file_exists( $dropin ) || is_link( $dropin ) || file_exists( $state ) || is_link( $state ) ) {
		$dropins_removed = false;
	}
}
$cache_fixture_restored = $cache_result && $dropins_removed;

$summary                           = array(
	'suite'                           => 'key-lifecycle-e2e',
	'site'                            => $xnetvn_kl_site,
	'run_id'                          => (string) getenv( 'XNETVN_KEY_RUN' ),
	'revision'                        => (string) getenv( 'XNETVN_REVISION' ),
	'cases'                           => $xnetvn_kl_cases,
	'secret_shown_once'               => $xnetvn_kl_cases['secret_shown_once'],
	'scope_narrowed'                  => $xnetvn_kl_cases['scope_narrowed'],
	'expiry_enforced'                 => $xnetvn_kl_cases['expiry_enforced'],
	'rotation_grace_ok'               => $xnetvn_kl_cases['rotation_grace_ok'],
	'rotation_new_secret_works'       => $xnetvn_kl_cases['rotation_new_secret_works'],
	'rotation_old_denied_after_grace' => $xnetvn_kl_cases['rotation_old_denied_after_grace'],
	'revocation_immediate'            => $xnetvn_kl_cases['revocation_immediate'],
	'owner_demoted_refused'           => $xnetvn_kl_cases['owner_demoted_refused'],
	'owner_deleted_refused'           => $xnetvn_kl_cases['owner_deleted_refused'],
	'owner_promoted_narrowing'        => $xnetvn_kl_cases['owner_promoted_narrowing'],
	'rotation_two_concurrent_ok'      => $xnetvn_kl_cases['rotation_two_concurrent_ok'],
	'cross_key_session_refused'       => $xnetvn_kl_cases['cross_key_session_refused'],
	'cross_key_identity_switches'     => (int) ( $xnetvn_kl_extra['cross_key_identity_switches'] ?? 0 ),
	'cache_fixture_restored'          => $cache_fixture_restored,
	'all_cleaned'                     => $all_cleaned,
	'cleanup'                         => $xnetvn_kl_cleanup,
	'counts_equal'                    => $counts_equal,
	'concurrent_rotation_statuses'    => $xnetvn_kl_extra['concurrent_rotation_statuses'] ?? array(),
	'concurrent_rotation_rows'        => (int) ( $xnetvn_kl_extra['concurrent_rotation_rows'] ?? 0 ),
	'concurrent_detail'               => $xnetvn_kl_extra['concurrent_detail'] ?? array(),
	'no_secret_in_artifacts'          => false,
	'failure_stage'                   => (string) ( $xnetvn_kl_extra['failure_stage'] ?? '' ),
	'failure_message'                 => (string) ( $xnetvn_kl_extra['failure_message'] ?? '' ),
	'fatal'                           => $xnetvn_kl_fatal,
);
$log_readable                      = is_file( $xnetvn_kl_log_file ) && ! is_link( $xnetvn_kl_log_file );
$log_content                       = $log_readable ? (string) file_get_contents( $xnetvn_kl_log_file ) : '';
$summary_encoded                   = json_encode( $summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
$no_secret                         = $log_readable && is_string( $summary_encoded ) && xnetvn_kl_secret_scan(
	$xnetvn_kl_secrets,
	array(
		'log'     => $log_content,
		'summary' => $summary_encoded,
	)
);
$summary['no_secret_in_artifacts'] = $no_secret;
$required                          = array(
	'secret_shown_once',
	'scope_narrowed',
	'expiry_enforced',
	'rotation_grace_ok',
	'rotation_new_secret_works',
	'rotation_old_denied_after_grace',
	'revocation_immediate',
	'owner_demoted_refused',
	'owner_deleted_refused',
	'owner_promoted_narrowing',
	'rotation_two_concurrent_ok',
	'cross_key_session_refused',
	'cache_fixture_restored',
	'all_cleaned',
	'no_secret_in_artifacts',
);
$ok                                = ! $xnetvn_kl_fatal;
foreach ( $required as $key ) {
	$ok = $ok && true === $summary[ $key ];
}
$summary['ok'] = $ok;
try {
	xnetvn_kl_write_summary( $xnetvn_kl_summary_file, $summary );
} catch ( Throwable $error ) {
	exit( 2 );
}
exit( $ok ? 0 : 1 );
