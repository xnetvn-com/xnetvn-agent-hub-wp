<?php
/**
 * Settings, audit, privacy, notification and isolated retention E2E driver (P11).
 *
 * Driver mode exercises all WpSiteSettings fields over HTTPS management and MCP
 * routes and observes audit/privacy/notification behavior. Destructive retention
 * and cron-expiry checks run ONLY inside an isolated disposable p11audit_<8hex>_
 * WordPress table-prefix install created and dropped by this run. The WP-CLI
 * fixture mode owns every row it writes and cleans it on exit.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.AlternativeFunctions -- Standalone owned HTTP driver and fixed lab commands; no WordPress bootstrap or logged credentials.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Fixed owned lab commands without user-supplied commands.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Fixed owned lab commands without user-supplied commands.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Standalone driver locals and fixtures use the ticket function prefix; file-scope locals are not plugin globals.
// phpcs:disable WordPress.NamingConventions.ValidFunctionName -- Fixed fixture and driver helper names.
// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Script locals are not core globals.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Machine-readable JSON evidence only.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe internal messages only.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table names come from validated owned prefixes and %i placeholders.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Owned WP-CLI fixture and isolated disposable prefix queries.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- Owned WP-CLI fixture and isolated disposable prefix queries.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- Owned WP-CLI fixture and isolated disposable prefix queries.
// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- Empty owned directory cleanup only.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test media payload encoding only.
// phpcs:disable Universal.NamingConventions.NoReservedKeywordParameterNames -- Case vocabulary.

const XNETVN_SP_MAIL_OPTION = 'xnetvn_agent_hub_wp_p11_mail_sink';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	defined( 'ABSPATH' ) || exit;
	// The corruption actions run with this plugin skipped, so load its classes here.
	if ( ! class_exists( \XNetVN\AgentHubWP\Persistence\WpSiteSettings::class ) ) {
		require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
	}
	if ( '1' !== getenv( 'XNETVN_RTL' ) || ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
		exit( 2 );
	}

	/**
	 * Validate a disposable audit prefix shape.
	 *
	 * @param string $prefix Candidate prefix.
	 * @return bool
	 */
	function xnetvn_sp_valid_prefix( string $prefix ): bool {
		return 1 === preg_match( '/\Ap11audit_[0-9a-f]{8}_\z/', $prefix );
	}

	/**
	 * Validate and return the private fixture directory.
	 *
	 * @return string
	 * @throws RuntimeException For an unapproved path.
	 */
	function xnetvn_sp_private_dir(): string {
		$dir = (string) getenv( 'XNETVN_SP_PRIVATE_DIR' );
		if ( 1 !== preg_match( '#\A/work/\.local/settings-privacy/private/(wp69|wp71)/[a-z0-9-]{1,32}\z#', $dir ) || is_link( $dir ) ) {
			throw new RuntimeException( 'Settings fixture directory is unavailable.' );
		}
		$parent = dirname( $dir );
		if ( is_link( $parent ) || is_link( dirname( $parent ) ) ) {
			throw new RuntimeException( 'Settings fixture parent is unavailable.' );
		}
		return $dir;
	}

	/**
	 * Read the owned shared fixture state.
	 *
	 * @param string $file State path.
	 * @return array<string,mixed>
	 * @throws RuntimeException For a malformed state.
	 */
	function xnetvn_sp_read_state( string $file ): array {
		if ( is_link( $file ) || ! is_file( $file ) ) {
			throw new RuntimeException( 'Settings fixture state is unavailable.' );
		}
		$raw  = file_get_contents( $file );
		$data = is_string( $raw ) ? json_decode( $raw, true, 64 ) : null;
		if ( ! is_array( $data ) || 'settings-privacy-fixture' !== ( $data['suite'] ?? '' ) ) {
			throw new RuntimeException( 'Settings fixture state is malformed.' );
		}
		return $data;
	}

	/**
	 * Persist the owned shared fixture state without following links.
	 *
	 * @param string              $file  State path.
	 * @param array<string,mixed> $state State.
	 * @throws RuntimeException For an unavailable write.
	 */
	function xnetvn_sp_write_state( string $file, array $state ): void {
		if ( is_link( $file ) ) {
			throw new RuntimeException( 'Settings fixture state ownership mismatch.' );
		}
		$encoded = wp_json_encode( $state );
		if ( ! is_string( $encoded ) || false === file_put_contents( $file, $encoded, LOCK_EX ) ) {
			throw new RuntimeException( 'Settings fixture state persistence failed.' );
		}
		chmod( $file, 0600 );
	}

	/**
	 * Snapshot the exact stored settings option.
	 *
	 * @return array{stored:bool,value:mixed,digest:string}
	 */
	function xnetvn_sp_settings_snapshot(): array {
		$missing = new \stdClass();
		$stored  = get_option( \XNetVN\AgentHubWP\Persistence\WpSiteSettings::OPTION, $missing );
		$value   = $stored === $missing ? null : $stored;
		return array(
			'stored' => $stored !== $missing,
			'value'  => $value,
			'digest' => hash( 'sha256', (string) wp_json_encode( $value ) ),
		);
	}

	/**
	 * Restore one captured settings snapshot and confirm exact equality.
	 *
	 * @param array{stored:bool,value:mixed,digest?:string} $snapshot Snapshot.
	 * @return bool
	 */
	function xnetvn_sp_settings_restore( array $snapshot ): bool {
		if ( true === ( $snapshot['stored'] ?? false ) ) {
			update_option( \XNetVN\AgentHubWP\Persistence\WpSiteSettings::OPTION, $snapshot['value'] ?? null, false );
		} else {
			delete_option( \XNetVN\AgentHubWP\Persistence\WpSiteSettings::OPTION );
		}
		$after = xnetvn_sp_settings_snapshot();
		if ( true === ( $snapshot['stored'] ?? false ) ) {
			return $after['stored'] && ( $snapshot['value'] ?? null ) === $after['value'];
		}
		return ! $after['stored'];
	}

	/**
	 * Build a cookie header pair for one user session.
	 *
	 * @param int $user_id Owned or administrative user id.
	 * @return array{cookie:string,nonce:string}
	 */
	function xnetvn_sp_cookie( int $user_id ): array {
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
	 * Return the first site administrator id.
	 *
	 * @return int
	 */
	function xnetvn_sp_admin_id(): int {
		$users = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'fields'  => 'ID',
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);
		return is_array( $users ) && isset( $users[0] ) ? (int) $users[0] : 0;
	}

	/**
	 * Return the mail sink path on one target site.
	 *
	 * @param string $site Target.
	 * @return string
	 */
	function xnetvn_sp_mail_sink_path( string $site ): string {
		return '/sites/' . $site . '/wp-content/mu-plugins/xnetvn-p11-settings-mail-sink.php';
	}

	/**
	 * Remove only the mail sink that this run installed, with its capture option.
	 *
	 * @param string $site   Target.
	 * @param string $digest SHA-256 recorded at install, or empty when nothing was installed.
	 * @return bool
	 */
	function xnetvn_sp_remove_mail_sink( string $site, string $digest ): bool {
		if ( '' === $digest ) {
			return true;
		}
		$path = xnetvn_sp_mail_sink_path( $site );
		if ( is_link( $path ) || ( file_exists( $path ) && ! hash_equals( $digest, (string) hash_file( 'sha256', $path ) ) ) ) {
			return false;
		}
		delete_option( XNETVN_SP_MAIL_OPTION );
		if ( is_file( $path ) && ! unlink( $path ) ) {
			return false;
		}
		return ! file_exists( $path ) && ! is_link( $path );
	}

	/**
	 * Return the web error log path of one target site.
	 *
	 * @param string $site Target.
	 * @return string
	 */
	function xnetvn_sp_web_log_path( string $site ): string {
		return '/sites/' . $site . '/wp-content/debug.log';
	}

	/**
	 * Put the web error log back to its state before the mail sink was installed.
	 *
	 * @param string                               $site   Target.
	 * @param array{existed?:bool,size?:int}|array $before State recorded at install.
	 * @return bool
	 */
	function xnetvn_sp_restore_web_log( string $site, array $before ): bool {
		if ( array() === $before ) {
			return true;
		}
		$path = xnetvn_sp_web_log_path( $site );
		clearstatcache( true, $path );
		if ( is_link( $path ) ) {
			return false;
		}
		if ( ! file_exists( $path ) ) {
			return true !== $before['existed'];
		}
		if ( true !== $before['existed'] ) {
			return unlink( $path );
		}
		$handle = filesize( $path ) >= (int) $before['size'] ? fopen( $path, 'r+' ) : false;
		return false !== $handle && ftruncate( $handle, (int) $before['size'] ) && fclose( $handle );
	}

	/**
	 * Count owned-safe whole-site rows and settings digest.
	 *
	 * @return array<string,mixed>
	 */
	function xnetvn_sp_counts(): array {
		global $wpdb;
		$snapshot = xnetvn_sp_settings_snapshot();
		$users    = count_users();
		return array(
			'users'           => (int) ( $users['total_users'] ?? 0 ),
			'keys'            => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys' ) ),
			'posts'           => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->posts ) ),
			'tool_rows'       => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ability IS NOT NULL', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit' ) ),
			'settings_digest' => $snapshot['digest'],
			'settings_stored' => $snapshot['stored'],
		);
	}

	/**
	 * Drop every table with one exact validated disposable audit prefix.
	 *
	 * @param string $prefix Exact p11audit_<8hex>_ prefix.
	 * @return array{dropped:int,remaining:int}
	 * @throws RuntimeException For a guard failure.
	 */
	function xnetvn_sp_drop_prefix( string $prefix ): array {
		global $wpdb;
		if ( ! xnetvn_sp_valid_prefix( $prefix ) ) {
			throw new RuntimeException( 'Disposable audit prefix is invalid.' );
		}
		$like = $wpdb->esc_like( $prefix ) . '%';
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s', $like ) );
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			throw new RuntimeException( 'Disposable audit table discovery failed.' );
		}
		$dropped = 0;
		foreach ( $rows as $name ) {
			if ( ! is_string( $name ) || 1 !== preg_match( '/\Ap11audit_[0-9a-f]{8}_[a-z0-9_]+\z/', $name ) || ! str_starts_with( $name, $prefix ) ) {
				throw new RuntimeException( 'Disposable audit table ownership mismatch.' );
			}
		}
		foreach ( $rows as $name ) {
			if ( false === $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $name ) ) ) {
				throw new RuntimeException( 'Disposable audit table drop failed.' );
			}
			++$dropped;
		}
		$left = $wpdb->get_col( $wpdb->prepare( 'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s', $like ) );
		if ( ! is_array( $left ) || '' !== $wpdb->last_error ) {
			throw new RuntimeException( 'Disposable audit cleanup verification failed.' );
		}
		return array(
			'dropped'   => $dropped,
			'remaining' => count( $left ),
		);
	}

	/**
	 * Verify and return the isolated WP table prefix.
	 *
	 * @param string $expected Expected prefix from env or argument.
	 * @return string
	 * @throws RuntimeException For a mismatched or invalid prefix.
	 */
	function xnetvn_sp_isolated_prefix( string $expected ): string {
		global $wpdb;
		if ( ! xnetvn_sp_valid_prefix( $expected ) || $wpdb->prefix !== $expected ) {
			throw new RuntimeException( 'Isolated audit prefix verification failed.' );
		}
		return $wpdb->prefix;
	}

	/**
	 * Dispatch isolated WP-CLI fixture actions.
	 *
	 * @param array<int,string> $args Action arguments.
	 * @return void
	 * @throws RuntimeException For a refused or unavailable fixture action.
	 */
	function xnetvn_sp_isolated_cli( array $args ): void {
		global $wpdb;
		$action   = $args[0] ?? '';
		$expected = (string) getenv( 'XNETVN_SP_ISOLATED_PREFIX' );
		$allowed  = array( 'isolated-probe', 'isolated-seed', 'isolated-guard', 'isolated-delete-audit', 'isolated-verify', 'isolated-set-setting', 'isolated-seed-expiry', 'isolated-read-mail', 'isolated-clear-mail' );
		if ( ! in_array( $action, $allowed, true ) ) {
			throw new RuntimeException( 'Unknown isolated fixture action.' );
		}
		$prefix = xnetvn_sp_isolated_prefix( $expected );
		$keys   = $prefix . 'xnetvn_agent_hub_wp_keys';
		$audit  = $prefix . 'xnetvn_agent_hub_wp_audit';

		if ( 'isolated-probe' === $action ) {
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'prefix' => $prefix,
						'match'  => true,
					)
				)
			);
			return;
		}

		if ( 'isolated-seed' === $action ) {
			$tag = (string) ( $args[1] ?? '' );
			if ( 1 !== preg_match( '/\A[0-9a-f]{12}\z/', $tag ) ) {
				throw new RuntimeException( 'Isolated audit seed tag is invalid.' );
			}
			$settings = new \XNetVN\AgentHubWP\Persistence\WpSiteSettings();
			$settings->update(
				array(
					'audit_retention_days'     => 1,
					'enabled'                  => false,
					'notify_key_expiring'      => true,
					'delete_data_on_uninstall' => true,
					'notify_key_created'       => false,
					'notify_key_revoked'       => false,
					'notify_unusual_ip'        => false,
				)
			);
			$admin = xnetvn_sp_admin_id();
			if ( $admin < 1 ) {
				throw new RuntimeException( 'Isolated audit administrator is unavailable.' );
			}
			$now     = time();
			$old     = gmdate( 'Y-m-d H:i:s', $now - 3 * DAY_IN_SECONDS );
			$fresh   = gmdate( 'Y-m-d H:i:s', $now - HOUR_IN_SECONDS );
			$owned   = array();
			$foreign = 'f' . substr( hash( 'sha256', 'foreign:' . $tag ), 0, 15 );
			$seeds   = array(
				array( $tag . '0001', $old, 'success' ),
				array( $tag . '0002', $old, 'denied' ),
				array( $tag . '0003', $fresh, 'success' ),
				array( $tag . '0004', $fresh, 'success' ),
				array( $foreign, $old, 'success' ),
			);
			foreach ( $seeds as $seed ) {
				$ok = $wpdb->insert(
					$audit,
					array(
						'occurred_at'      => $seed[1],
						'request_id'       => $seed[0],
						'key_id'           => null,
						'user_id'          => $admin,
						'transport'        => 'http',
						'protocol_version' => '2026-07-28',
						'mcp_method'       => 'tools/call',
						'ability'          => 'xnetvn/get-site-info',
						'outcome'          => $seed[2],
						'error_code'       => null,
						'duration_ms'      => 1,
						'ip'               => null,
						'ua_short'         => null,
						'arg_keys'         => '[]',
					),
					array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
				);
				if ( 1 !== (int) $ok ) {
					throw new RuntimeException( 'Isolated audit row seed failed.' );
				}
				if ( $seed[0] !== $foreign ) {
					$owned[] = $seed[0];
				}
			}
			$control = $prefix . 'foreign_sentinel';
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $control ) );
			$made = $wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (id int unsigned NOT NULL AUTO_INCREMENT, payload varchar(191) NOT NULL, PRIMARY KEY (id))', $control ) );
			if ( false === $made ) {
				throw new RuntimeException( 'Isolated control table creation failed.' );
			}
			$control_rows = array( 'p11audit-sentinel:' . $tag . ':1', 'p11audit-sentinel:' . $tag . ':2' );
			foreach ( $control_rows as $payload ) {
				if ( 1 !== (int) $wpdb->insert( $control, array( 'payload' => $payload ), array( '%s' ) ) ) {
					throw new RuntimeException( 'Isolated control sentinel seed failed.' );
				}
			}
			$control_digest = hash( 'sha256', (string) wp_json_encode( $wpdb->get_col( $wpdb->prepare( 'SELECT payload FROM %i ORDER BY id ASC', $control ) ) ) );
			wp_clear_scheduled_hook( \XNetVN\AgentHubWP\Audit\Retention::HOOK );
			wp_schedule_event( time() - 60, 'daily', \XNetVN\AgentHubWP\Audit\Retention::HOOK );
			wp_clear_scheduled_hook( \XNetVN\AgentHubWP\Audit\Retention::CONTINUE_HOOK );
			wp_schedule_single_event( time() - 60, \XNetVN\AgentHubWP\Audit\Retention::CONTINUE_HOOK );
			wp_clear_scheduled_hook( \XNetVN\AgentHubWP\Auth\Notifications::HOOK );
			wp_schedule_event( time() - 60, 'daily', \XNetVN\AgentHubWP\Auth\Notifications::HOOK );
			wp_clear_scheduled_hook( \XNetVN\AgentHubWP\Auth\Notifications::BATCH_HOOK );
			wp_schedule_single_event( time() - 60, \XNetVN\AgentHubWP\Auth\Notifications::BATCH_HOOK, array( 1 ) );
			$admin_user = get_userdata( $admin );
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'expired'        => array( $owned[0], $owned[1] ),
						'fresh'          => array( $owned[2], $owned[3] ),
						'owned'          => $owned,
						'foreign'        => $foreign,
						'control_table'  => $control,
						'control_digest' => $control_digest,
						'admin_id'       => $admin,
						'admin_email'    => $admin_user instanceof \WP_User ? $admin_user->user_email : '',
					)
				)
			);
			return;
		}

		if ( 'isolated-guard' === $action ) {
			$allowed_csv = (string) ( $args[1] ?? '' );
			$allow       = array_values( array_filter( explode( ',', $allowed_csv ), static fn( string $v ): bool => '' !== $v ) );
			$days        = (int) ( new \XNetVN\AgentHubWP\Persistence\WpSiteSettings() )->get( 'audit_retention_days' );
			$cutoff      = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
			$found       = $wpdb->get_col( $wpdb->prepare( 'SELECT request_id FROM %i WHERE occurred_at < %s ORDER BY id ASC', $audit, $cutoff ) );
			if ( ! is_array( $found ) ) {
				throw new RuntimeException( 'Isolated audit guard query failed.' );
			}
			$sorted_found = $found;
			$sorted_allow = $allow;
			sort( $sorted_found, SORT_STRING );
			sort( $sorted_allow, SORT_STRING );
			$ok = $sorted_found === $sorted_allow;
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'ok'         => $ok,
						'candidates' => count( $found ),
					)
				)
			);
			if ( ! $ok ) {
				exit( 3 );
			}
			return;
		}

		if ( 'isolated-delete-audit' === $action ) {
			$request_id = (string) ( $args[1] ?? '' );
			if ( 1 !== preg_match( '/\A[0-9a-f]{16}\z/', $request_id ) ) {
				throw new RuntimeException( 'Isolated audit row identity is invalid.' );
			}
			$deleted = $wpdb->delete( $audit, array( 'request_id' => $request_id ), array( '%s' ) );
			if ( 1 !== (int) $deleted ) {
				throw new RuntimeException( 'Isolated audit row cleanup failed.' );
			}
			WP_CLI::line( (string) wp_json_encode( array( 'deleted' => true ) ) );
			return;
		}

		if ( 'isolated-verify' === $action ) {
			$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT request_id FROM %i ORDER BY id ASC', $audit ) );
			if ( ! is_array( $rows ) ) {
				throw new RuntimeException( 'Isolated audit verification failed.' );
			}
			$control = $prefix . 'foreign_sentinel';
			$exists  = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s', $control ) );
			$payload = '1' === (string) $exists ? $wpdb->get_col( $wpdb->prepare( 'SELECT payload FROM %i ORDER BY id ASC', $control ) ) : null;
			if ( ! is_array( $payload ) ) {
				throw new RuntimeException( 'Isolated control verification failed.' );
			}
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'request_ids'    => array_values( $rows ),
						'control_count'  => count( $payload ),
						'control_digest' => hash( 'sha256', (string) wp_json_encode( $payload ) ),
					)
				)
			);
			return;
		}

		if ( 'isolated-set-setting' === $action ) {
			$name         = (string) ( $args[1] ?? '' );
			$value        = json_decode( (string) ( $args[2] ?? '' ), true );
			$allow_fields = array( 'delete_data_on_uninstall', 'notify_key_expiring', 'audit_retention_days' );
			if ( ! in_array( $name, $allow_fields, true ) ) {
				throw new RuntimeException( 'Isolated setting change is not allowed.' );
			}
			$stored = ( new \XNetVN\AgentHubWP\Persistence\WpSiteSettings() )->update( array( $name => $value ) );
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'stored' => $stored[ $name ] ?? null,
						'name'   => $name,
					)
				)
			);
			return;
		}

		if ( 'isolated-seed-expiry' === $action ) {
			$tag    = (string) ( $args[1] ?? '' );
			$offset = (int) ( $args[2] ?? 0 );
			if ( 1 !== preg_match( '/\A[0-9a-f]{12}\z/', $tag ) || $offset < 1 || $offset > 120 ) {
				throw new RuntimeException( 'Isolated expiry seed input is invalid.' );
			}
			$admin = xnetvn_sp_admin_id();
			if ( $admin < 1 ) {
				throw new RuntimeException( 'Isolated expiry owner is unavailable.' );
			}
			$alphabet = 'abcdefghijklmnopqrstuvwxyz234567';
			$key_id   = '';
			foreach ( str_split( random_bytes( 12 ) ) as $byte ) {
				$key_id .= $alphabet[ ord( $byte ) & 31 ];
			}
			$now = time();
			$ok  = $wpdb->insert(
				$keys,
				array(
					'key_id'        => $key_id,
					'user_id'       => $admin,
					'name'          => 'P11 expiry ' . $tag,
					'secret_hash'   => str_repeat( '0', 64 ),
					'pepper_id'     => 1,
					'tier_max'      => 'read',
					'toolsets'      => '["system"]',
					'ability_allow' => null,
					'ability_deny'  => null,
					'ip_allowlist'  => null,
					'expires_at'    => gmdate( 'Y-m-d H:i:s', $now + $offset * HOUR_IN_SECONDS ),
					'created_at'    => gmdate( 'Y-m-d H:i:s', $now ),
				),
				array( '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
			if ( 1 !== (int) $ok ) {
				throw new RuntimeException( 'Isolated expiry key seed failed.' );
			}
			wp_clear_scheduled_hook( \XNetVN\AgentHubWP\Auth\Notifications::HOOK );
			wp_schedule_event( time() - 60, 'daily', \XNetVN\AgentHubWP\Auth\Notifications::HOOK );
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'key_id'  => $key_id,
						'user_id' => $admin,
					)
				)
			);
			return;
		}

		if ( 'isolated-read-mail' === $action ) {
			$events = get_option( XNETVN_SP_MAIL_OPTION, array() );
			WP_CLI::line( (string) wp_json_encode( array( 'events' => is_array( $events ) ? array_values( $events ) : array() ) ) );
			return;
		}

		if ( 'isolated-clear-mail' === $action ) {
			delete_option( XNETVN_SP_MAIL_OPTION );
			WP_CLI::line( (string) wp_json_encode( array( 'cleared' => true ) ) );
			return;
		}
	}

	/**
	 * Dispatch shared WP-CLI fixture actions.
	 *
	 * @param array<int,string> $args Action arguments.
	 * @return void
	 * @throws RuntimeException For a refused or unavailable fixture action.
	 */
	function xnetvn_sp_cli( array $args ): void {
		global $wpdb;
		$action = $args[0] ?? '';
		$shared = array( 'setup', 'record-key', 'key-ips', 'key-ip-set', 'install-mail', 'clear-mail', 'read-mail', 'remove-mail', 'privacy-export', 'privacy-count', 'privacy-erase', 'audit-query', 'audit-raw-ip', 'default-server-filter', 'drop-sessions', 'cron-hooks', 'counts', 'record-isolated-prefix', 'drop-isolated', 'corrupt-setting', 'restore-controlled', 'restore-settings', 'cleanup' );
		if ( ! in_array( $action, $shared, true ) ) {
			throw new RuntimeException( 'Unknown settings fixture action.' );
		}
		$site = (string) getenv( 'XNETVN_SP_SITE' );
		$run  = (string) getenv( 'XNETVN_SP_RUN' );
		if ( ! in_array( $site, array( 'wp69', 'wp71' ), true ) || 1 !== preg_match( '/\A[a-z0-9-]{1,32}\z/', $run ) ) {
			throw new RuntimeException( 'Settings fixture target is unavailable.' );
		}
		$dir        = xnetvn_sp_private_dir();
		$state_file = $dir . '/state.json';
		$repo       = new \XNetVN\AgentHubWP\Persistence\WpdbKeyRepository( $wpdb, new \XNetVN\AgentHubWP\Support\SystemClock() );

		if ( 'counts' === $action ) {
			WP_CLI::line( (string) wp_json_encode( xnetvn_sp_counts() ) );
			return;
		}

		if ( 'setup' === $action ) {
			if ( file_exists( $state_file ) || is_link( $state_file ) || is_link( $dir ) ) {
				throw new RuntimeException( 'Reconcile the existing settings fixture first.' );
			}
			wp_mkdir_p( $dir );
			chmod( $dir, 0700 );
			$admin_id = xnetvn_sp_admin_id();
			if ( $admin_id < 1 ) {
				throw new RuntimeException( 'Settings fixture administrator is unavailable.' );
			}
			$control                   = bin2hex( random_bytes( 16 ) );
			$state                     = array(
				'suite'           => 'settings-privacy-fixture',
				'site'            => $site,
				'run'             => $run,
				'control'         => $control,
				'settings'        => xnetvn_sp_settings_snapshot(),
				'admin_id'        => $admin_id,
				'users'           => array(),
				'user_ids'        => array(),
				'logins'          => array(),
				'cookies'         => array(),
				'keys'            => array(),
				'isolated_prefix' => '',
				'mail_sink'       => '',
				'web_log'         => array(),
			);
			$state['cookies']['admin'] = xnetvn_sp_cookie( $admin_id );
			xnetvn_sp_write_state( $state_file, $state );
			foreach ( array( 'target', 'other' ) as $alias ) {
				$login = 'p11sp-' . substr( $control, 0, 12 ) . '-' . $alias;
				$user  = wp_insert_user(
					array(
						'user_login' => $login,
						'user_pass'  => wp_generate_password( 48, true, true ),
						'user_email' => $alias . '-' . substr( $control, 0, 12 ) . '@example.test',
						'role'       => 'editor',
					)
				);
				if ( is_wp_error( $user ) ) {
					throw new RuntimeException( 'Settings fixture user creation failed.' );
				}
				$id                        = (int) $user;
				$state['users'][ $alias ]  = $id;
				$state['user_ids'][]       = $id;
				$state['logins'][ $alias ] = $login;
				if ( 'target' === $alias ) {
					update_user_meta( $id, 'xnetvn_agent_hub_wp_notifications', '1' );
				}
				$state['cookies'][ $alias ] = xnetvn_sp_cookie( $id );
				xnetvn_sp_write_state( $state_file, $state );
			}
			WP_CLI::line( (string) wp_json_encode( array( 'setup' => true ) ) );
			return;
		}

		$state = xnetvn_sp_read_state( $state_file );

		if ( 'record-key' === $action ) {
			$id     = (int) ( $args[1] ?? 0 );
			$alias  = (string) ( $args[2] ?? '' );
			$key_id = (string) ( $args[3] ?? '' );
			$owner  = (int) ( $state['users'][ $alias ] ?? 0 );
			if ( $id < 1 || $owner < 1 || 1 !== preg_match( '/\A[a-z2-7]{12}\z/', $key_id ) ) {
				throw new RuntimeException( 'Settings key ledger input is invalid.' );
			}
			$row = $repo->find_by_id( $id );
			if ( null === $row || $row->user_id !== $owner || $row->key_id->value !== $key_id ) {
				throw new RuntimeException( 'Settings key ownership mismatch.' );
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
			xnetvn_sp_write_state( $state_file, $state );
			WP_CLI::line( (string) wp_json_encode( array( 'recorded' => true ) ) );
			return;
		}

		if ( 'key-ips' === $action ) {
			$id        = (int) ( $args[1] ?? 0 );
			$row       = $id > 0 ? $repo->find_by_id( $id ) : null;
			$owned_ids = array_map( 'intval', (array) $state['user_ids'] );
			if ( null === $row || ! in_array( $row->user_id, $owned_ids, true ) ) {
				throw new RuntimeException( 'Settings key lookup is unavailable.' );
			}
			$ips = $wpdb->get_row( $wpdb->prepare( 'SELECT created_ip,last_used_ip,key_id,user_id FROM %i WHERE id = %d', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys', $id ), ARRAY_A );
			if ( ! is_array( $ips ) ) {
				throw new RuntimeException( 'Settings key metadata is unavailable.' );
			}
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'created_ip'   => $ips['created_ip'],
						'last_used_ip' => $ips['last_used_ip'],
						'key_id'       => $ips['key_id'],
						'user_id'      => (int) $ips['user_id'],
					)
				)
			);
			return;
		}

		if ( 'key-ip-set' === $action ) {
			$id        = (int) ( $args[1] ?? 0 );
			$ip        = (string) ( $args[2] ?? '' );
			$row       = $id > 0 ? $repo->find_by_id( $id ) : null;
			$owned_ids = array_map( 'intval', (array) $state['user_ids'] );
			if ( null === $row || ! in_array( $row->user_id, $owned_ids, true ) || false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				throw new RuntimeException( 'Settings key IP update is invalid.' );
			}
			$updated = $wpdb->update(
				$wpdb->prefix . 'xnetvn_agent_hub_wp_keys',
				array( 'last_used_ip' => $ip ),
				array(
					'id'      => $id,
					'user_id' => $row->user_id,
				),
				array( '%s' ),
				array( '%d', '%d' )
			);
			if ( 1 !== (int) $updated ) {
				throw new RuntimeException( 'Settings key IP update failed.' );
			}
			WP_CLI::line( (string) wp_json_encode( array( 'updated' => true ) ) );
			return;
		}

		if ( 'install-mail' === $action ) {
			$path = xnetvn_sp_mail_sink_path( $site );
			if ( file_exists( $path ) || is_link( $path ) ) {
				throw new RuntimeException( 'Reconcile the existing settings mail sink first.' );
			}
			delete_option( XNETVN_SP_MAIL_OPTION );
			$code    = <<<'PHP'
<?php
/**
 * Plugin Name: P11 settings mail sink
 */
// The lab sites run with WP_DEBUG off, so web errors reach no readable file.
// Log them for this run, with one line per request that proves the log is live.
if ( 'cli' !== PHP_SAPI ) {
	ini_set( 'log_errors', '1' );
	ini_set( 'error_log', WP_CONTENT_DIR . '/debug.log' );
	error_log( 'P11-SETTINGS-LOG-LIVE' );
}
add_filter(
	'pre_wp_mail',
	static function ( $return, $atts ) {
		if ( null !== $return ) {
			return $return;
		}
		$to   = is_array( $atts['to'] ?? null ) ? ( $atts['to'][0] ?? '' ) : ( $atts['to'] ?? '' );
		$user = is_string( $to ) ? get_user_by( 'email', $to ) : false;
		$events = get_option( 'xnetvn_agent_hub_wp_p11_mail_sink', array() );
		$events = is_array( $events ) ? $events : array();
		if ( count( $events ) < 100 ) {
			$events[] = array(
				'user_id' => $user instanceof WP_User ? (int) $user->ID : 0,
				'subject' => (string) ( $atts['subject'] ?? '' ),
			);
			update_option( 'xnetvn_agent_hub_wp_p11_mail_sink', $events, false );
		}
		return true;
	},
	10,
	2
);
PHP;
			$web_log = xnetvn_sp_web_log_path( $site );
			if ( is_link( $web_log ) ) {
				throw new RuntimeException( 'The site error log must not be a link.' );
			}
			// Record the ownership proof first, so an interrupted install is still cleaned.
			$state['mail_sink'] = hash( 'sha256', $code );
			$state['web_log']   = array(
				'existed' => file_exists( $web_log ),
				'size'    => file_exists( $web_log ) ? (int) filesize( $web_log ) : 0,
			);
			xnetvn_sp_write_state( $state_file, $state );
			if ( false === file_put_contents( $path, $code, LOCK_EX ) ) {
				throw new RuntimeException( 'Settings mail sink write failed.' );
			}
			chmod( $path, 0644 );
			WP_CLI::line( (string) wp_json_encode( array( 'installed' => true ) ) );
			return;
		}

		if ( 'clear-mail' === $action ) {
			delete_option( XNETVN_SP_MAIL_OPTION );
			WP_CLI::line( (string) wp_json_encode( array( 'cleared' => true ) ) );
			return;
		}

		if ( 'read-mail' === $action ) {
			$events = get_option( XNETVN_SP_MAIL_OPTION, array() );
			WP_CLI::line( (string) wp_json_encode( array( 'events' => is_array( $events ) ? array_values( $events ) : array() ) ) );
			return;
		}

		if ( 'remove-mail' === $action ) {
			$ok = xnetvn_sp_remove_mail_sink( $site, (string) $state['mail_sink'] );
			if ( ! $ok ) {
				throw new RuntimeException( 'Settings mail sink ownership mismatch.' );
			}
			$state['mail_sink'] = '';
			xnetvn_sp_write_state( $state_file, $state );
			WP_CLI::line( (string) wp_json_encode( array( 'removed' => $ok ) ) );
			return;
		}

		if ( 'privacy-export' === $action ) {
			$email = (string) ( $args[1] ?? '' );
			$user  = get_user_by( 'email', $email );
			if ( ! $user instanceof \WP_User ) {
				throw new RuntimeException( 'Privacy export user is unavailable.' );
			}
			$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
			$callback  = is_array( $exporters ) && isset( $exporters['xnetvn-agent-hub-wp']['callback'] ) ? $exporters['xnetvn-agent-hub-wp']['callback'] : null;
			if ( ! is_callable( $callback ) ) {
				throw new RuntimeException( 'Privacy exporter callback is unavailable.' );
			}
			$items         = array();
			$done          = false;
			$page          = 1;
			$sensitive     = array( 'password', 'secret', 'token', 'hash', 'salt', 'api_key', 'secret_hash', 'user_pass', 'application_passwords', 'user_activation_key', 'session_tokens' );
			$has_sensitive = false;
			while ( ! $done && $page <= 20 ) {
				$result = $callback( $email, $page );
				if ( ! is_array( $result ) ) {
					throw new RuntimeException( 'Privacy export failed.' );
				}
				foreach ( (array) ( $result['data'] ?? array() ) as $item ) {
					if ( is_array( $item ) ) {
						$items[] = $item;
						foreach ( (array) ( $item['data'] ?? array() ) as $field ) {
							if ( is_array( $field ) && is_string( $field['name'] ?? null ) && in_array( strtolower( $field['name'] ), $sensitive, true ) ) {
								$has_sensitive = true;
							}
						}
					}
				}
				$done = true === ( $result['done'] ?? false );
				++$page;
			}
			$groups         = array();
			$key_ids        = array();
			$audit_ips      = array();
			$audit_user_ids = array();
			foreach ( $items as $item ) {
				$group            = (string) ( $item['group_id'] ?? '' );
				$groups[ $group ] = (int) ( $groups[ $group ] ?? 0 ) + 1;
				foreach ( (array) ( $item['data'] ?? array() ) as $field ) {
					if ( ! is_array( $field ) ) {
						continue;
					}
					$name  = (string) ( $field['name'] ?? '' );
					$value = (string) ( $field['value'] ?? '' );
					if ( str_ends_with( $group, '-keys' ) && 'key_id' === $name ) {
						$key_ids[] = $value;
					}
					if ( str_ends_with( $group, '-audit' ) && 'ip' === $name ) {
						$audit_ips[] = $value;
					}
					if ( str_ends_with( $group, '-audit' ) && 'user_id' === $name ) {
						$audit_user_ids[] = $value;
					}
				}
			}
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'user_id'        => (int) $user->ID,
						'total_items'    => count( $items ),
						'groups'         => $groups,
						'done'           => $done,
						'has_sensitive'  => $has_sensitive,
						'key_ids'        => array_values( array_unique( $key_ids ) ),
						'audit_ips'      => array_values( array_unique( $audit_ips ) ),
						'audit_user_ids' => array_values( array_unique( $audit_user_ids ) ),
					)
				)
			);
			return;
		}

		if ( 'privacy-count' === $action ) {
			$email = (string) ( $args[1] ?? '' );
			$user  = get_user_by( 'email', $email );
			if ( ! $user instanceof \WP_User ) {
				throw new RuntimeException( 'Privacy count user is unavailable.' );
			}
			$keys  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys', $user->ID ) );
			$audit = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit', $user->ID ) );
			$pref  = get_user_meta( (int) $user->ID, 'xnetvn_agent_hub_wp_notifications', true );
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'user_id'    => (int) $user->ID,
						'keys'       => $keys,
						'audit'      => $audit,
						'preference' => $pref,
					)
				)
			);
			return;
		}

		if ( 'privacy-erase' === $action ) {
			$email = (string) ( $args[1] ?? '' );
			$user  = get_user_by( 'email', $email );
			if ( ! $user instanceof \WP_User ) {
				throw new RuntimeException( 'Privacy eraser user is unavailable.' );
			}
			$erasers  = apply_filters( 'wp_privacy_personal_data_erasers', array() );
			$callback = is_array( $erasers ) && isset( $erasers['xnetvn-agent-hub-wp']['callback'] ) ? $erasers['xnetvn-agent-hub-wp']['callback'] : null;
			if ( ! is_callable( $callback ) ) {
				throw new RuntimeException( 'Privacy eraser callback is unavailable.' );
			}
			$removed  = false;
			$done     = false;
			$pages    = 0;
			$messages = 0;
			while ( ! $done && $pages < 20 ) {
				$result = $callback( $email, 1 );
				if ( ! is_array( $result ) ) {
					throw new RuntimeException( 'Privacy erasure failed.' );
				}
				$removed   = $removed || true === ( $result['items_removed'] ?? false );
				$messages += count( (array) ( $result['messages'] ?? array() ) );
				$done      = true === ( $result['done'] ?? false );
				++$pages;
			}
			$keys  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys', $user->ID ) );
			$audit = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit', $user->ID ) );
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'user_id'         => (int) $user->ID,
						'removed'         => $removed,
						'done'            => $done,
						'pages'           => $pages,
						'messages'        => $messages,
						'remaining_keys'  => $keys,
						'remaining_audit' => $audit,
					)
				)
			);
			return;
		}

		if ( 'audit-query' === $action ) {
			$raw    = (string) ( $args[1] ?? '{}' );
			$filter = json_decode( $raw, true );
			if ( ! is_array( $filter ) || array_diff( array_keys( $filter ), array( 'key_id', 'user_id', 'ability', 'outcome', 'after', 'before', 'per_page', 'page' ) ) ) {
				throw new RuntimeException( 'Audit query filter is invalid.' );
			}
			$page = (int) ( $filter['page'] ?? 1 );
			unset( $filter['page'] );
			$result = ( new \XNetVN\AgentHubWP\Persistence\WpdbAuditRepository( $wpdb ) )->query( $filter, $page );
			$rows   = array();
			foreach ( $result['items'] as $row ) {
				$rows[] = array(
					'occurred_at' => (string) ( $row['occurred_at'] ?? '' ),
					'user_id'     => null === ( $row['user_id'] ?? null ) ? null : (int) $row['user_id'],
					'ability'     => $row['ability'] ?? null,
					'outcome'     => (string) ( $row['outcome'] ?? '' ),
					'transport'   => (string) ( $row['transport'] ?? '' ),
				);
			}
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'total' => (int) $result['total'],
						'items' => $rows,
					)
				)
			);
			return;
		}

		if ( 'audit-raw-ip' === $action ) {
			$key_id = (string) ( $args[1] ?? '' );
			if ( 1 !== preg_match( '/\A[a-z2-7]{12}\z/', $key_id ) ) {
				throw new RuntimeException( 'Audit key identity is invalid.' );
			}
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT request_id,user_id,key_id,ability,outcome,ip,arg_keys,mcp_method FROM %i WHERE key_id = %s ORDER BY id DESC LIMIT 5', $wpdb->prefix . 'xnetvn_agent_hub_wp_audit', $key_id ), ARRAY_A );
			if ( ! is_array( $rows ) ) {
				throw new RuntimeException( 'Audit IP query failed.' );
			}
			$safe = array();
			foreach ( $rows as $row ) {
				$safe[] = array(
					'request_id' => (string) ( $row['request_id'] ?? '' ),
					'user_id'    => null === ( $row['user_id'] ?? null ) ? null : (int) $row['user_id'],
					'key_id'     => (string) ( $row['key_id'] ?? '' ),
					'ability'    => $row['ability'] ?? null,
					'outcome'    => (string) ( $row['outcome'] ?? '' ),
					'ip'         => $row['ip'] ?? null,
					'arg_keys'   => $row['arg_keys'] ?? null,
					'mcp_method' => $row['mcp_method'] ?? null,
				);
			}
			WP_CLI::line( (string) wp_json_encode( array( 'rows' => $safe ) ) );
			return;
		}

		if ( 'default-server-filter' === $action ) {
			$enabled = (bool) apply_filters( 'mcp_adapter_create_default_server', true );
			WP_CLI::line( (string) wp_json_encode( array( 'enabled' => $enabled ) ) );
			return;
		}

		if ( 'drop-sessions' === $action ) {
			// Remove only the adapter sessions that this run opened.
			$opened  = array_slice( $args, 1 );
			$dropped = 0;
			foreach ( get_users(
				array(
					'meta_key' => 'mcp_adapter_sessions', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One-off lab cleanup.
					'fields'   => 'ID',
					'blog_id'  => 0,
				)
			) as $user ) {
				$sessions = (array) get_user_meta( (int) $user, 'mcp_adapter_sessions', true );
				$kept     = array_diff_key( $sessions, array_flip( $opened ) );
				if ( count( $kept ) === count( $sessions ) ) {
					continue;
				}
				$dropped += count( $sessions ) - count( $kept );
				if ( $kept ) {
					update_user_meta( (int) $user, 'mcp_adapter_sessions', $kept );
				} else {
					delete_user_meta( (int) $user, 'mcp_adapter_sessions' );
				}
			}
			WP_CLI::line( (string) wp_json_encode( array( 'dropped' => $dropped ) ) );
			return;
		}

		if ( 'cron-hooks' === $action ) {
			$hooks = array(
				\XNetVN\AgentHubWP\Audit\Retention::HOOK,
				\XNetVN\AgentHubWP\Audit\Retention::CONTINUE_HOOK,
				\XNetVN\AgentHubWP\Auth\Notifications::HOOK,
				\XNetVN\AgentHubWP\Auth\Notifications::BATCH_HOOK,
			);
			$out   = array();
			foreach ( $hooks as $hook ) {
				$next         = wp_next_scheduled( $hook );
				$out[ $hook ] = array(
					'scheduled'  => false !== $next,
					'has_action' => false !== has_action( $hook ),
				);
			}
			WP_CLI::line( (string) wp_json_encode( array( 'hooks' => $out ) ) );
			return;
		}

		if ( 'counts' === $action ) {
			WP_CLI::line( (string) wp_json_encode( xnetvn_sp_counts() ) );
			return;
		}

		if ( 'record-isolated-prefix' === $action ) {
			$prefix = (string) ( $args[1] ?? '' );
			if ( ! xnetvn_sp_valid_prefix( $prefix ) ) {
				throw new RuntimeException( 'Isolated audit prefix shape is invalid.' );
			}
			$state['isolated_prefix'] = $prefix;
			xnetvn_sp_write_state( $state_file, $state );
			WP_CLI::line( (string) wp_json_encode( array( 'recorded' => true ) ) );
			return;
		}

		if ( 'drop-isolated' === $action ) {
			$prefix = (string) ( $args[1] ?? '' );
			$result = xnetvn_sp_drop_prefix( $prefix );
			WP_CLI::line( (string) wp_json_encode( $result ) );
			return;
		}

		if ( 'corrupt-setting' === $action ) {
			$field    = (string) ( $args[1] ?? '' );
			$expected = (string) ( $args[2] ?? '' );
			$snapshot = xnetvn_sp_settings_snapshot();
			if ( ! array_key_exists( $field, \XNetVN\AgentHubWP\Persistence\WpSiteSettings::DEFAULTS ) || ! is_array( $snapshot['value'] ) || ! hash_equals( $snapshot['digest'], $expected ) ) {
				throw new RuntimeException( 'Controlled settings changed before corruption.' );
			}
			// Kept apart from the pre-run snapshot, which only cleanup may restore.
			$state['controlled'] = $snapshot;
			xnetvn_sp_write_state( $state_file, $state );
			$corrupt           = $snapshot['value'];
			$corrupt[ $field ] = 'p11-corrupt';
			update_option( \XNetVN\AgentHubWP\Persistence\WpSiteSettings::OPTION, $corrupt, false );
			$refused = false;
			try {
				( new \XNetVN\AgentHubWP\Persistence\WpSiteSettings() )->all();
			} catch ( \XNetVN\AgentHubWP\Persistence\StorageException ) {
				$refused = true;
			}
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'corrupt' => $refused && xnetvn_sp_settings_snapshot()['value'] === $corrupt,
						'counts'  => xnetvn_sp_counts(),
					)
				)
			);
			return;
		}

		if ( 'restore-controlled' === $action ) {
			$ok = is_array( $state['controlled'] ?? null ) && xnetvn_sp_settings_restore( $state['controlled'] );
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'restored' => $ok,
						'digest'   => xnetvn_sp_settings_snapshot()['digest'],
					)
				)
			);
			return;
		}

		if ( 'restore-settings' === $action ) {
			$ok = xnetvn_sp_settings_restore( (array) ( $state['settings'] ?? array() ) );
			if ( ! $ok ) {
				throw new RuntimeException( 'The settings from before this run were not restored.' );
			}
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'restored' => $ok,
						'digest'   => xnetvn_sp_settings_snapshot()['digest'],
					)
				)
			);
			return;
		}

		if ( 'cleanup' === $action ) {
			$removed           = array(
				'keys'    => 0,
				'users'   => 0,
				'options' => 0,
			);
			$settings_restored = xnetvn_sp_settings_restore( (array) ( $state['settings'] ?? array() ) );
			$mail_removed      = xnetvn_sp_remove_mail_sink( $site, (string) ( $state['mail_sink'] ?? '' ) );
			$log_restored      = $mail_removed && xnetvn_sp_restore_web_log( $site, (array) ( $state['web_log'] ?? array() ) );
			$user_ids          = array_values( array_map( 'intval', (array) ( $state['user_ids'] ?? array() ) ) );
			$ledger            = array();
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
				$owned_by_prefix = in_array( $owner, $user_ids, true ) && str_starts_with( $name, 'P11 Settings ' );
				$owned_by_ledger = isset( $ledger[ $id ] ) && (string) ( $row['key_id'] ?? '' ) === $ledger[ $id ];
				if ( ! $owned_by_prefix && ! $owned_by_ledger ) {
					continue;
				}
				if ( ! in_array( $owner, $user_ids, true ) || ( ! $owned_by_prefix && ! $owned_by_ledger ) ) {
					throw new RuntimeException( 'Settings key cleanup ownership mismatch.' );
				}
				if ( null === ( $row['revoked_at'] ?? null ) ) {
					$actor = false !== get_userdata( $owner ) ? $owner : (int) ( $state['admin_id'] ?? 1 );
					$repo->revoke( $id, $actor, 'settings_privacy_cleanup' );
				}
				$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d AND key_id = %s AND user_id = %d', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys', $id, (string) $row['key_id'], $owner ) );
				if ( 1 !== (int) $deleted ) {
					throw new RuntimeException( 'Settings key cleanup failed.' );
				}
				++$removed['keys'];
			}
			foreach ( $ledger as $key_id ) {
				if ( 1 !== preg_match( '/\A[a-z2-7]{12}\z/', $key_id ) ) {
					continue;
				}
				$names = $wpdb->get_col(
					$wpdb->prepare(
						'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
						$wpdb->options,
						$wpdb->esc_like( 'xnetvn_agent_hub_wp_notice_expiry_' . $key_id . '_' ) . '%',
						$wpdb->esc_like( 'xnetvn_agent_hub_wp_notice_ip_' . $key_id . '_' ) . '%'
					)
				);
				foreach ( (array) $names as $option_name ) {
					if ( is_string( $option_name ) && delete_option( $option_name ) ) {
						++$removed['options'];
					}
				}
			}
			require_once ABSPATH . 'wp-admin/includes/user.php';
			foreach ( $state['users'] ?? array() as $alias => $uid ) {
				$uid  = (int) $uid;
				$user = get_userdata( $uid );
				if ( false === $user ) {
					continue;
				}
				$expected_login = (string) ( $state['logins'][ $alias ] ?? '' );
				if ( '' === $expected_login || (string) $user->user_login !== $expected_login || ! str_starts_with( (string) $user->user_login, 'p11sp-' . substr( (string) $state['control'], 0, 12 ) . '-' ) || ! str_ends_with( (string) $user->user_email, '@example.test' ) ) {
					throw new RuntimeException( 'Settings user cleanup ownership mismatch.' );
				}
				if ( ! wp_delete_user( $uid ) || false !== get_userdata( $uid ) ) {
					throw new RuntimeException( 'Settings user cleanup failed.' );
				}
				++$removed['users'];
			}
			$prefix           = (string) ( $state['isolated_prefix'] ?? '' );
			$isolated_cleanup = array(
				'dropped'   => 0,
				'remaining' => 0,
			);
			if ( '' !== $prefix ) {
				$isolated_cleanup = xnetvn_sp_drop_prefix( $prefix );
				if ( 0 !== $isolated_cleanup['remaining'] ) {
					throw new RuntimeException( 'Isolated audit cleanup incomplete.' );
				}
			}
			// The administrator belongs to the site, so end only the session of this run.
			$admin_pair    = explode( '=', (string) ( $state['cookies']['admin']['cookie'] ?? '' ), 2 );
			$admin_session = wp_parse_auth_cookie( $admin_pair[1] ?? '', 'logged_in' );
			if ( is_array( $admin_session ) ) {
				$sessions = WP_Session_Tokens::get_instance( (int) $state['admin_id'] );
				$sessions->destroy( $admin_session['token'] );
				if ( $sessions->verify( $admin_session['token'] ) ) {
					throw new RuntimeException( 'Settings administrator session cleanup failed.' );
				}
			}
			$counts_after = xnetvn_sp_counts();
			// Keep the state, which holds the only settings snapshot, until everything is back.
			if ( ! $settings_restored || ! $mail_removed || ! $log_restored ) {
				throw new RuntimeException( 'Settings cleanup is incomplete; the state file was kept.' );
			}
			if ( is_link( $state_file ) ) {
				throw new RuntimeException( 'Settings state cleanup ownership mismatch.' );
			}
			if ( file_exists( $state_file ) && ! unlink( $state_file ) ) {
				throw new RuntimeException( 'Settings state cleanup failed.' );
			}
			@rmdir( $dir );
			$state_gone = ! file_exists( $state_file ) && ! is_link( $state_file );
			if ( ! $state_gone ) {
				throw new RuntimeException( 'Settings state cleanup failed.' );
			}
			WP_CLI::line(
				(string) wp_json_encode(
					array(
						'cleanup'           => true,
						'state_gone'        => true,
						'settings_restored' => $settings_restored,
						'mail_removed'      => $mail_removed,
						'log_restored'      => $log_restored,
						'isolated_cleanup'  => $isolated_cleanup,
						'removed'           => $removed,
						'counts_after'      => $counts_after,
					)
				)
			);
			return;
		}
	}

	$xnetvn_sp_args = $args ?? array();
	if ( str_starts_with( (string) ( $xnetvn_sp_args[0] ?? '' ), 'isolated-' ) ) {
		xnetvn_sp_isolated_cli( $xnetvn_sp_args );
		return;
	}
	if ( in_array( (string) ( $xnetvn_sp_args[0] ?? '' ), array( 'isolated-probe', 'isolated-seed', 'isolated-guard', 'isolated-delete-audit', 'isolated-verify', 'isolated-set-setting', 'isolated-seed-expiry', 'isolated-read-mail', 'isolated-clear-mail' ), true ) ) {
		xnetvn_sp_isolated_cli( $xnetvn_sp_args );
		return;
	}
	xnetvn_sp_cli( $xnetvn_sp_args );
	return;
}

if ( '1' !== getenv( 'XNETVN_RTL' ) ) {
	exit( 2 );
}
if ( 1 !== preg_match( '/\A[0-9a-f]{40}\z/', (string) getenv( 'XNETVN_REVISION' ) ) ) {
	exit( 2 );
}
require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

use XNetVN\AgentHubWP\Persistence\WpSiteSettings;
use XNetVN\AgentHubWP\Tests\E2E\McpClient;

$xnetvn_sp_site = $argv[1] ?? 'wp69';
if ( ! is_string( $xnetvn_sp_site ) || ! in_array( $xnetvn_sp_site, array( 'wp69', 'wp71' ), true ) ) {
	exit( 2 );
}
$xnetvn_sp_host = getenv( 'wp69' === $xnetvn_sp_site ? 'RTL_ALIAS_WP69' : 'RTL_ALIAS_WP71' );
if ( ! is_string( $xnetvn_sp_host ) || '' === $xnetvn_sp_host ) {
	exit( 2 );
}
$xnetvn_sp_base        = 'https://' . $xnetvn_sp_host;
$xnetvn_sp_private_dir = (string) getenv( 'XNETVN_SP_PRIVATE_DIR' );
$xnetvn_sp_run_match   = preg_match( '#\A/work/\.local/settings-privacy/private/(wp69|wp71)/[a-z0-9-]{1,32}\z#', $xnetvn_sp_private_dir );
if ( 1 !== $xnetvn_sp_run_match ) {
	exit( 2 );
}
$xnetvn_sp_run          = (string) getenv( 'XNETVN_SP_RUN' );
$xnetvn_sp_log_env      = getenv( 'XNETVN_SP_LOG' );
$xnetvn_sp_log_file     = is_string( $xnetvn_sp_log_env ) && '' !== $xnetvn_sp_log_env ? $xnetvn_sp_log_env : '/work/.local/settings-privacy/' . $xnetvn_sp_site . '.log';
$xnetvn_sp_summary_file = '/work/.local/settings-privacy/' . $xnetvn_sp_site . '.json';
$xnetvn_sp_state_file   = $xnetvn_sp_private_dir . '/state.json';
$xnetvn_sp_client       = new McpClient( $xnetvn_sp_base, array( $xnetvn_sp_host ), true );

/**
 * Execute one fixed command with an explicit environment.
 *
 * @param array<int,string>    $command Command argv.
 * @param array<string,string> $env     Environment.
 * @return array{code:int,out:string,err:string}
 * @throws RuntimeException For unavailable owned lab process.
 */
function xnetvn_sp_exec( array $command, array $env ): array {
	$pipes   = array();
	$process = proc_open(
		$command,
		array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		),
		$pipes,
		null,
		$env
	);
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'Owned lab process is unavailable.' );
	}
	fclose( $pipes[0] );
	$out = stream_get_contents( $pipes[1] );
	$err = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$code = proc_close( $process );
	return array(
		'code' => (int) $code,
		'out'  => is_string( $out ) ? $out : '',
		'err'  => is_string( $err ) ? $err : '',
	);
}

/**
 * Build the inherited environment for one fixture call.
 *
 * @param string      $site   Target.
 * @param string|null $prefix Optional isolated prefix.
 * @return array<string,string>
 */
function xnetvn_sp_env( string $site, ?string $prefix = null ): array {
	$env = getenv();
	if ( ! is_array( $env ) ) {
		$env = array();
	}
	foreach ( $env as $key => $value ) {
		if ( ! is_string( $value ) ) {
			unset( $env[ $key ] );
		}
	}
	$env['XNETVN_SP_SITE']        = $site;
	$env['XNETVN_SP_RUN']         = (string) getenv( 'XNETVN_SP_RUN' );
	$env['XNETVN_SP_PRIVATE_DIR'] = (string) getenv( 'XNETVN_SP_PRIVATE_DIR' );
	$env['XNETVN_RTL_DOMAIN']     = (string) getenv( 'wp69' === $site ? 'RTL_DOMAIN_WP69' : 'RTL_DOMAIN_WP71' );
	$env['XNETVN_RTL_ALIAS']      = (string) getenv( 'wp69' === $site ? 'RTL_ALIAS_WP69' : 'RTL_ALIAS_WP71' );
	if ( null !== $prefix ) {
		$env['XNETVN_SP_ISOLATED_PREFIX'] = $prefix;
	} else {
		unset( $env['XNETVN_SP_ISOLATED_PREFIX'] );
	}
	return $env;
}

/**
 * Parse the last JSON object line of a fixture output.
 *
 * @param string $out Raw stdout.
 * @return array<string,mixed>
 * @throws RuntimeException For a malformed result.
 */
function xnetvn_sp_decode_last( string $out ): array {
	$lines = array_values( array_filter( array_map( 'trim', explode( "\n", $out ) ), static fn( string $line ): bool => '' !== $line ) );
	if ( array() === $lines ) {
		throw new RuntimeException( 'Fixture returned no evidence.' );
	}
	$decoded = json_decode( (string) end( $lines ), true, 80 );
	if ( ! is_array( $decoded ) ) {
		throw new RuntimeException( 'Fixture returned malformed evidence.' );
	}
	return $decoded;
}

/**
 * Run one fixture action in shared or isolated WordPress context.
 *
 * @param string            $site   Target.
 * @param string            $base   Base URL.
 * @param string            $action Action.
 * @param array<int,string> $extra  Extra arguments.
 * @param string|null       $prefix Isolated prefix override.
 * @return array{code:int,out:string,err:string}
 */
function xnetvn_sp_wp_try( string $site, string $base, string $action, array $extra = array(), ?string $prefix = null ): array {
	$env = xnetvn_sp_env( $site, $prefix );
	if ( null === $prefix ) {
		$command = array_merge(
			array( 'bash', '/work/infra/remote/run-wp.sh', $site, '--url=' . $base, 'eval-file', '/work/tests/E2E/settings-privacy-e2e.php', $action ),
			$extra,
			array( '--use-include' ),
			// Corrupting and restoring must not depend on the plugin under test.
			in_array( $action, array( 'corrupt-setting', 'restore-controlled' ), true ) ? array( '--skip-plugins=xnetvn-agent-hub-wp' ) : array()
		);
	} else {
		$command = array_merge(
			array( 'env', 'WORDPRESS_TABLE_PREFIX=' . $prefix, 'wp', '--allow-root', '--path=/sites/' . $site, '--url=' . $base, 'eval-file', '/work/tests/E2E/settings-privacy-e2e.php', $action ),
			$extra,
			array( '--use-include' )
		);
	}
	return xnetvn_sp_exec( $command, $env );
}

/**
 * Run one fixture action and require a successful JSON result.
 *
 * @param string            $site   Target.
 * @param string            $base   Base URL.
 * @param string            $action Action.
 * @param array<int,string> $extra  Extra arguments.
 * @param string|null       $prefix Isolated prefix override.
 * @return array<string,mixed>
 * @throws RuntimeException For a failed or malformed action.
 */
function xnetvn_sp_wp( string $site, string $base, string $action, array $extra = array(), ?string $prefix = null ): array {
	$result = xnetvn_sp_wp_try( $site, $base, $action, $extra, $prefix );
	if ( 0 !== $result['code'] ) {
		throw new RuntimeException( 'Fixture action failed: ' . $action );
	}
	return xnetvn_sp_decode_last( $result['out'] );
}

/**
 * Run one raw WP-CLI command against an explicit table prefix.
 *
 * @param string            $site   Target.
 * @param string            $base   Base URL.
 * @param string            $prefix Exact table prefix.
 * @param array<int,string> $args   WP-CLI arguments.
 * @return array{code:int,out:string,err:string}
 */
function xnetvn_sp_raw_wp( string $site, string $base, string $prefix, array $args ): array {
	$command = array_merge(
		array( 'env', 'WORDPRESS_TABLE_PREFIX=' . $prefix, 'wp', '--allow-root', '--path=/sites/' . $site, '--url=' . $base ),
		$args
	);
	return xnetvn_sp_exec( $command, xnetvn_sp_env( $site, null ) );
}

/**
 * Perform one bounded HTTPS management request with a cookie and nonce.
 *
 * @param string                            $host   Lab host.
 * @param string                            $method HTTP method.
 * @param string                            $path   Relative route.
 * @param array{cookie:string,nonce:string} $pair   Cookie pair.
 * @param array<string,mixed>|null          $body   Optional JSON object.
 * @return array{status:int,headers:array<string,string>,body:mixed}
 * @throws RuntimeException For an invalid route or failed transport.
 */
function xnetvn_sp_management( string $host, string $method, string $path, array $pair, ?array $body = null ): array {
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
				$decoded = json_decode( $response_body, true, 80, JSON_THROW_ON_ERROR );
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
 * Build one modern 2026-07-28 JSON-RPC request.
 *
 * @param string               $method  MCP method.
 * @param array<string,mixed>  $params  Parameters.
 * @param array<string,string> $headers Extra headers.
 * @return array{body:string,headers:array<string,string>}
 */
function xnetvn_sp_envelope( string $method, array $params, array $headers = array() ): array {
	$params['_meta']                 = array(
		'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
		'io.modelcontextprotocol/clientCapabilities' => (object) array(),
		'io.modelcontextprotocol/clientInfo'         => array(
			'name'    => 'p11-settings-privacy',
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
 * Call one tool over HTTPS MCP with an optional bearer or fallback header.
 *
 * @param McpClient            $client  Transport.
 * @param string|null          $token   Bearer token, or null for fallback header tests.
 * @param string               $tool    Wire tool name.
 * @param array<string,mixed>  $args    Tool arguments.
 * @param array<string,string> $headers Extra headers.
 * @return array<string,mixed>
 */
function xnetvn_sp_call( McpClient $client, ?string $token, string $tool, array $args = array(), array $headers = array() ): array {
	$request = xnetvn_sp_envelope(
		'tools/call',
		array(
			'name'      => $tool,
			'arguments' => (object) $args,
		),
		$headers
	);
	return $client->request( '/wp-json/xnetvn-agent-hub-wp/mcp', $request['body'], $token, $request['headers'] );
}

/**
 * Call one read tool over plain HTTP, straight at the site container.
 *
 * The lab bootstrap turns the exact header value "https" from this network into
 * native TLS. The plugin compares without case, so the value "HTTPS" reaches
 * its own trusted-proxy settings instead.
 *
 * @param string      $site  Target, which is also the container host name.
 * @param string      $token Bearer token.
 * @param string|null $proto Forwarded protocol value, or null to send no header.
 * @return array{status:int,code:string,success:bool}
 * @throws RuntimeException For a failed transport.
 */
function xnetvn_sp_plain_http_call( string $site, #[\SensitiveParameter] string $token, ?string $proto ): array {
	$request = xnetvn_sp_envelope(
		'tools/call',
		array(
			'name'      => 'xnetvn-get-site-info',
			'arguments' => (object) array(),
		)
	);
	$headers = array( 'Accept: application/json, text/event-stream', 'Content-Type: application/json', 'Authorization: Bearer ' . $token );
	foreach ( $request['headers'] as $name => $value ) {
		$headers[] = $name . ': ' . $value;
	}
	if ( null !== $proto ) {
		$headers[] = 'X-Forwarded-Proto: ' . $proto;
	}
	$curl = curl_init( 'http://' . $site . '/wp-json/xnetvn-agent-hub-wp/mcp' );
	if ( false === $curl ) {
		throw new RuntimeException( 'Plain HTTP transport unavailable.' );
	}
	curl_setopt_array(
		$curl,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_POSTFIELDS     => $request['body'],
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT        => 20,
		)
	);
	$body = curl_exec( $curl );
	if ( ! is_string( $body ) ) {
		throw new RuntimeException( 'Plain HTTP request did not complete.' );
	}
	$status  = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
	$decoded = json_decode( $body, true, 64 );
	return array(
		'status'  => $status,
		'code'    => is_string( $decoded['code'] ?? null ) ? $decoded['code'] : '',
		'success' => xnetvn_sp_allowed(
			array(
				'status' => $status,
				'body'   => $decoded,
			)
		),
	);
}

/**
 * Whether one modern response is a structured tool success.
 *
 * @param array<string,mixed> $response Response.
 * @return bool
 */
function xnetvn_sp_allowed( array $response ): bool {
	$result = $response['body']['result'] ?? null;
	return 200 === (int) ( $response['status'] ?? 0 ) && is_array( $result ) && true !== ( $result['isError'] ?? false ) && is_array( $result['structuredContent'] ?? null );
}

/**
 * Return the first tool content text, or empty string.
 *
 * @param array<string,mixed> $response Response.
 * @return string
 */
function xnetvn_sp_text( array $response ): string {
	$text = $response['body']['result']['content'][0]['text'] ?? '';
	return is_string( $text ) ? $text : '';
}

/**
 * Whether one response is the uniform tool denial.
 *
 * @param array<string,mixed> $response Response.
 * @return bool
 */
function xnetvn_sp_denied( array $response ): bool {
	$result = $response['body']['result'] ?? null;
	return 200 === (int) ( $response['status'] ?? 0 ) && is_array( $result ) && true === ( $result['isError'] ?? false ) && str_starts_with( xnetvn_sp_text( $response ), 'The tool is unavailable.' );
}

/**
 * Whether one response is a fixed tool error reason.
 *
 * @param array<string,mixed> $response Response.
 * @param string              $reason   Safe reason code.
 * @return bool
 */
function xnetvn_sp_reason_error( array $response, string $reason ): bool {
	$result = $response['body']['result'] ?? null;
	return 200 === (int) ( $response['status'] ?? 0 ) && is_array( $result ) && true === ( $result['isError'] ?? false ) && str_starts_with( xnetvn_sp_text( $response ), $reason . ': ' );
}

/**
 * Mask one IP exactly as the plugin privacy helper does.
 *
 * @param string $ip Raw IP.
 * @return string
 */
function xnetvn_sp_mask_ip( string $ip ): string {
	$packed = inet_pton( $ip );
	if ( false === $packed ) {
		return '';
	}
	$keep   = 4 === strlen( $packed ) ? 3 : 6;
	$packed = substr( $packed, 0, $keep ) . str_repeat( "\0", strlen( $packed ) - $keep );
	$result = inet_ntop( $packed );
	return false === $result ? '' : $result;
}

/**
 * Build one valid solid-colour PNG of exact dimensions for upload policy checks.
 *
 * @param int $width  Width.
 * @param int $height Height.
 * @return string Binary PNG.
 */
function xnetvn_sp_png( int $width, int $height ): string {
	$raw = '';
	$row = "\x00" . str_repeat( "\x00\x00\x00", $width );
	for ( $y = 0; $y < $height; ++$y ) {
		$raw .= $row;
	}
	$chunk = static function ( string $type, string $data ): string {
		return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
	};
	return "\x89PNG\r\n\x1a\n"
		. $chunk( 'IHDR', pack( 'NNCCCCC', $width, $height, 8, 2, 0, 0, 0 ) )
		. $chunk( 'IDAT', gzcompress( $raw, 9 ) )
		. $chunk( 'IEND', '' );
}

/**
 * Read captured mails for the shared or isolated context.
 *
 * @param string      $site   Target.
 * @param string      $base   Base URL.
 * @param string|null $prefix Isolated prefix.
 * @return array<int,array<string,mixed>>
 */
function xnetvn_sp_read_mail( string $site, string $base, ?string $prefix = null ): array {
	$result = xnetvn_sp_wp( $site, $base, null === $prefix ? 'read-mail' : 'isolated-read-mail', array(), $prefix );
	$events = $result['events'] ?? array();
	return is_array( $events ) ? array_values( $events ) : array();
}

/**
 * Poll captured mails until at least the requested count arrives or timeout.
 *
 * @param string      $site       Target.
 * @param string      $base       Base URL.
 * @param string|null $prefix     Isolated prefix.
 * @param int         $minimum    Minimum count.
 * @param int         $timeout_ms Timeout.
 * @return array<int,array<string,mixed>>
 */
function xnetvn_sp_poll_mail( string $site, string $base, ?string $prefix, int $minimum, int $timeout_ms = 4000 ): array {
	$deadline = microtime( true ) + ( $timeout_ms / 1000 );
	do {
		$events = xnetvn_sp_read_mail( $site, $base, $prefix );
		if ( count( $events ) >= $minimum ) {
			return $events;
		}
		usleep( 100000 );
	} while ( microtime( true ) < $deadline );
	return xnetvn_sp_read_mail( $site, $base, $prefix );
}

/**
 * Clear captured mails for the shared context.
 *
 * @param string $site Target.
 * @param string $base Base URL.
 * @return void
 */
function xnetvn_sp_clear_mail( string $site, string $base ): void {
	xnetvn_sp_wp( $site, $base, 'clear-mail' );
}

/**
 * Create one key through the management API and record it in the fixture ledger.
 *
 * @param string                            $site    Target.
 * @param string                            $base    Base URL.
 * @param string                            $host    Lab host.
 * @param string                            $alias   Owner alias.
 * @param array{cookie:string,nonce:string} $pair    Cookie pair.
 * @param array<string,mixed>               $extra   Key fields.
 * @param array<int,string>                 $secrets Secret list by reference.
 * @return array{id:int,key_id:string,secret:string}
 * @throws RuntimeException For an unexpected creation response.
 */
function xnetvn_sp_create_key( string $site, string $base, string $host, string $alias, array $pair, array $extra, array &$secrets ): array {
	$body = array_merge(
		array(
			'tier_max'        => 'read',
			'toolsets'        => array( 'system' ),
			'ability_allow'   => array(),
			'ability_deny'    => array(),
			'ip_allowlist'    => array(),
			'expires_in_days' => 30,
		),
		$extra
	);
	if ( ! isset( $body['name'] ) || ! is_string( $body['name'] ) ) {
		throw new RuntimeException( 'Key creation name is missing.' );
	}
	$response = xnetvn_sp_management( $host, 'POST', '/keys', $pair, $body );
	if ( 201 !== (int) $response['status'] || ! is_array( $response['body'] ) ) {
		throw new RuntimeException( 'Settings key creation refused unexpectedly.' );
	}
	$key    = $response['body']['key'] ?? null;
	$secret = $response['body']['secret'] ?? null;
	if ( ! is_array( $key ) || ! is_string( $secret ) || ! is_int( $key['id'] ?? null ) || ! is_string( $key['key_id'] ?? null ) || 1 !== preg_match( '/\Axnv_([a-z2-7]{12})_([A-Za-z0-9_-]{43})\z/', $secret, $parts ) || $parts[1] !== $key['key_id'] ) {
		throw new RuntimeException( 'Settings key creation response shape mismatch.' );
	}
	$secrets[] = $secret;
	xnetvn_sp_wp( $site, $base, 'record-key', array( (string) $key['id'], $alias, (string) $key['key_id'] ) );
	return array(
		'id'     => (int) $key['id'],
		'key_id' => (string) $key['key_id'],
		'secret' => $secret,
	);
}

/**
 * Read validated settings through the management API.
 *
 * @param string                            $host Lab host.
 * @param array{cookie:string,nonce:string} $pair Admin cookie.
 * @return array<string,mixed>
 * @throws RuntimeException For a failed settings read.
 */
function xnetvn_sp_get_settings( string $host, array $pair ): array {
	$response = xnetvn_sp_management( $host, 'GET', '/settings', $pair );
	if ( 200 !== (int) $response['status'] || ! is_array( $response['body'] ) ) {
		throw new RuntimeException( 'Settings read failed.' );
	}
	return $response['body'];
}

/**
 * Update one or more settings through the management API.
 *
 * @param string                            $host  Lab host.
 * @param array{cookie:string,nonce:string} $pair  Admin cookie.
 * @param array<string,mixed>               $body  Changes.
 * @return array{status:int,headers:array<string,string>,body:mixed}
 */
function xnetvn_sp_put_settings( string $host, array $pair, array $body ): array {
	return xnetvn_sp_management( $host, 'PUT', '/settings', $pair, $body );
}

/**
 * Compare two setting values ignoring list order only when both are lists.
 *
 * @param mixed $actual   Observed.
 * @param mixed $expected Expected.
 * @return bool
 */
function xnetvn_sp_same_value( mixed $actual, mixed $expected ): bool {
	return json_encode( $actual ) === json_encode( $expected );
}

/**
 * Request one public page without credentials and return its status.
 *
 * @param string $host Lab host.
 * @param string $path Absolute path.
 * @return int
 * @throws RuntimeException For a failed transport.
 */
function xnetvn_sp_public_status( string $host, string $path ): int {
	$curl = curl_init( 'https://' . $host . $path );
	if ( false === $curl ) {
		throw new RuntimeException( 'Public transport unavailable.' );
	}
	curl_setopt_array(
		$curl,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT        => 20,
			CURLOPT_SSL_VERIFYPEER => false,
			CURLOPT_SSL_VERIFYHOST => 0,
		)
	);
	if ( false === curl_exec( $curl ) ) {
		throw new RuntimeException( 'Public request did not complete.' );
	}
	return (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
}

/**
 * Return the current size of the site PHP error log.
 *
 * @param string $file Log path.
 * @return int
 */
function xnetvn_sp_log_size( string $file ): int {
	clearstatcache( true, $file );
	return is_file( $file ) ? (int) filesize( $file ) : 0;
}

/**
 * Count logged requests and PHP fatal or parse errors after one offset.
 *
 * @param string $file   Log path.
 * @param int    $offset Size before the window.
 * @return array{requests:int,fatals:int}
 * @throws RuntimeException For a truncated or unreadable log.
 */
function xnetvn_sp_log_since( string $file, int $offset ): array {
	$size = xnetvn_sp_log_size( $file );
	if ( $size < $offset ) {
		throw new RuntimeException( 'The site error log was truncated.' );
	}
	$new = $size === $offset ? '' : file_get_contents( $file, false, null, $offset );
	if ( ! is_string( $new ) ) {
		throw new RuntimeException( 'The site error log is unreadable.' );
	}
	return array(
		'requests' => substr_count( $new, 'P11-SETTINGS-LOG-LIVE' ),
		'fatals'   => (int) preg_match_all( '/PHP (?:Fatal|Parse) error/', $new ),
	);
}

/**
 * Prove that one corrupt stored setting fails closed, then restore it.
 *
 * The MCP route alone answers 503 with the fixed configuration code; public
 * pages and an ordinary WP-CLI process keep working and no tool runs.
 *
 * @param string    $site   Target.
 * @param string    $base   Base URL.
 * @param string    $host   Lab host.
 * @param McpClient $client Transport.
 * @param string    $token  Valid key that may create posts.
 * @param string    $field  Setting to corrupt.
 * @param string    $digest Digest of the controlled settings.
 * @return array<string,mixed>
 * @throws RuntimeException When the controlled settings are not restored.
 */
function xnetvn_sp_corrupt_case( string $site, string $base, string $host, McpClient $client, #[\SensitiveParameter] string $token, string $field, string $digest ): array {
	$log      = '/sites/' . $site . '/wp-content/debug.log';
	$offset   = xnetvn_sp_log_size( $log );
	$restored = array();
	$result   = array( 'ok' => false );
	try {
		$window               = xnetvn_sp_wp( $site, $base, 'corrupt-setting', array( $field, $digest ) );
		$mcp                  = xnetvn_sp_call(
			$client,
			$token,
			'xnetvn-create-post',
			array(
				'title'  => 'P11 corrupt settings probe',
				'status' => 'draft',
			)
		);
		$result['corrupt']    = true === ( $window['corrupt'] ?? false );
		$result['mcp_status'] = (int) ( $mcp['status'] ?? 0 );
		$result['mcp_code']   = is_string( $mcp['body']['code'] ?? null ) ? $mcp['body']['code'] : '';
		$result['front']      = xnetvn_sp_public_status( $host, '/' );
		$result['rest_index'] = xnetvn_sp_public_status( $host, '/wp-json/' );
		// This process loads the plugin, so it also proves that WP-CLI still starts.
		$after               = xnetvn_sp_wp_try( $site, $base, 'counts' );
		$result['wp_cli']    = $after['code'];
		$result['unchanged'] = 0 === $after['code'] && xnetvn_sp_decode_last( $after['out'] ) === $window['counts'];
	} catch ( Throwable $error ) {
		$result['error'] = $error->getMessage();
	} finally {
		$restored = xnetvn_sp_wp( $site, $base, 'restore-controlled' );
	}
	if ( true !== ( $restored['restored'] ?? false ) || ! hash_equals( $digest, (string) ( $restored['digest'] ?? '' ) ) ) {
		throw new RuntimeException( 'Controlled settings were not restored after corrupting: ' . $field );
	}
	$logged              = xnetvn_sp_log_since( $log, $offset );
	$result['restored']  = true;
	$result['fatals']    = $logged['fatals'];
	$result['logged']    = $logged['requests'];
	$result['key_works'] = xnetvn_sp_allowed( xnetvn_sp_call( $client, $token, 'xnetvn-list-posts', array( 'per_page' => 1 ) ) );
	$result['ok']        = true === ( $result['corrupt'] ?? false )
		&& 503 === ( $result['mcp_status'] ?? 0 )
		&& 'xnetvn_agent_hub_wp_configuration_unavailable' === ( $result['mcp_code'] ?? '' )
		&& 200 === ( $result['front'] ?? 0 )
		&& 200 === ( $result['rest_index'] ?? 0 )
		&& true === ( $result['unchanged'] ?? false )
		&& 0 === $result['fatals']
		// The MCP call, the front page and the REST index each write one live line.
		&& $result['logged'] >= 3
		&& $result['key_works'];
	return $result;
}

/**
 * Read the uninstall proof of the isolated package runs for this commit.
 *
 * @param string $site     Target.
 * @param string $revision Tested commit.
 * @return array{preserve:bool,delete:bool}
 * @throws RuntimeException For missing, foreign or unfinished evidence.
 */
function xnetvn_sp_package_uninstall( string $site, string $revision ): array {
	$file = '/work/.local/package-lifecycle-' . $site . '.json';
	$data = is_file( $file ) && ! is_link( $file ) ? json_decode( (string) file_get_contents( $file ), true, 32 ) : null;
	if ( ! is_array( $data ) || 'package-lifecycle' !== ( $data['suite'] ?? '' ) || ( $data['site'] ?? '' ) !== $site || ( $data['tested_commit'] ?? '' ) !== $revision || true !== ( $data['ms_ok'] ?? false ) ) {
		throw new RuntimeException( 'Run check-package.sh for this site and commit first.' );
	}
	return array(
		'preserve' => true === ( $data['uninstall_data_kept'] ?? false ) && true === ( $data['cases']['uninstall_data_kept']['ok'] ?? false ),
		'delete'   => true === ( $data['uninstall_data_deleted'] ?? false ) && true === ( $data['cases']['uninstall_data_deleted']['ok'] ?? false ),
	);
}

/**
 * Ask the adapter default server for its abilities as a signed-in administrator.
 *
 * @param McpClient            $client Transport.
 * @param array<string,string> $pair Cookie and REST nonce.
 * @return array{status:int,names:array<int,string>|null,session:string}
 */
function xnetvn_sp_default_abilities( McpClient $client, #[\SensitiveParameter] array $pair ): array {
	$path    = '/wp-json/mcp/mcp-adapter-default-server';
	$headers = array(
		'Cookie'     => $pair['cookie'],
		'X-WP-Nonce' => $pair['nonce'],
	);
	$start   = $client->request(
		$path,
		(string) json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => 'initialize',
				'params'  => array(
					'protocolVersion' => '2025-06-18',
					'capabilities'    => new stdClass(),
					'clientInfo'      => array(
						'name'    => 'p12-default-server',
						'version' => '1.0.0',
					),
				),
			)
		),
		null,
		$headers
	);
	$session = (string) ( $start['headers']['mcp-session-id'] ?? '' );
	if ( 200 !== $start['status'] || '' === $session ) {
		return array(
			'status'  => $start['status'],
			'names'   => null,
			'session' => $session,
		);
	}
	$headers['Mcp-Session-Id']       = $session;
	$headers['MCP-Protocol-Version'] = (string) ( $start['body']['result']['protocolVersion'] ?? '2025-06-18' );
	$answer                          = $client->request(
		$path,
		(string) json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => 2,
				'method'  => 'tools/call',
				'params'  => array(
					'name'      => 'mcp-adapter-discover-abilities',
					'arguments' => new stdClass(),
				),
			)
		),
		null,
		$headers
	);
	$result                          = $answer['body']['result'] ?? null;
	$list                            = is_array( $result ) && true !== ( $result['isError'] ?? false ) ? ( $result['structuredContent']['abilities'] ?? null ) : null;
	return array(
		'status'  => $answer['status'],
		'names'   => is_array( $list ) ? array_values( array_map( static fn( $entry ): string => (string) ( $entry['name'] ?? '' ), $list ) ) : null,
		'session' => $session,
	);
}

/**
 * The adapter default server follows the setting and lists no tool of this plugin.
 *
 * @param string               $site Target.
 * @param string               $base Base URL.
 * @param string               $host Lab host.
 * @param McpClient            $client Transport.
 * @param array<string,string> $pair Administrator cookie and nonce.
 * @param bool                 $baseline Setting value to restore.
 * @return array<string,mixed>
 * @throws RuntimeException When the settings are not restored.
 */
function xnetvn_sp_default_server_case( string $site, string $base, string $host, McpClient $client, #[\SensitiveParameter] array $pair, bool $baseline ): array {
	$field                      = 'disable_adapter_default_server';
	$usable                     = static function ( array $answer ): bool {
		return 200 === $answer['status'] && is_array( $answer['names'] );
	};
	$off                        = xnetvn_sp_put_settings( $host, $pair, array( $field => true ) );
	$filter                     = xnetvn_sp_wp( $site, $base, 'default-server-filter' );
	$gone                       = xnetvn_sp_default_abilities( $client, $pair );
	$state                      = array( 'disabled_status' => $gone['status'] );
	$state['disabled_honoured'] = 200 === (int) $off['status'] && false === ( $filter['enabled'] ?? null ) && 404 === $gone['status'];

	// The stored value stays true while the option as a whole cannot be read.
	$digest = (string) ( xnetvn_sp_wp( $site, $base, 'counts' )['settings_digest'] ?? '' );
	try {
		$window = xnetvn_sp_wp( $site, $base, 'corrupt-setting', array( 'tier_ceiling', $digest ) );
		$kept   = xnetvn_sp_wp( $site, $base, 'default-server-filter' );
		$broken = xnetvn_sp_default_abilities( $client, $pair );
	} finally {
		$restored = xnetvn_sp_wp( $site, $base, 'restore-controlled' );
	}
	if ( true !== ( $restored['restored'] ?? false ) || ! hash_equals( $digest, (string) ( $restored['digest'] ?? '' ) ) ) {
		throw new RuntimeException( 'Controlled settings were not restored after the default server case.' );
	}
	$state['unreadable_keeps_upstream'] = true === ( $window['corrupt'] ?? false ) && true === ( $kept['enabled'] ?? null ) && $usable( $broken );

	$on                        = xnetvn_sp_put_settings( $host, $pair, array( $field => false ) );
	$filter                    = xnetvn_sp_wp( $site, $base, 'default-server-filter' );
	$open                      = xnetvn_sp_default_abilities( $client, $pair );
	$state['enabled_honoured'] = 200 === (int) $on['status'] && true === ( $filter['enabled'] ?? null ) && $usable( $open );

	$own                        = static fn( array $names ): array => array_filter( $names, static fn( string $name ): bool => str_starts_with( $name, 'xnetvn' ) );
	$state['no_plugin_ability'] = $usable( $open ) && $usable( $broken ) && array() === $own( $open['names'] ) && array() === $own( $broken['names'] );
	$state['listed']            = $usable( $open ) ? count( $open['names'] ) : -1;

	$opened = array_values( array_filter( array( $gone['session'], $broken['session'], $open['session'] ) ) );
	if ( $opened ) {
		$dropped = xnetvn_sp_wp( $site, $base, 'drop-sessions', $opened );
		if ( ( $dropped['dropped'] ?? -1 ) < count( $opened ) ) {
			throw new RuntimeException( 'Default server sessions were not removed.' );
		}
	}

	$back = xnetvn_sp_put_settings( $host, $pair, array( $field => $baseline ) );
	if ( 200 !== (int) $back['status'] ) {
		throw new RuntimeException( 'Default server setting was not restored.' );
	}
	return $state;
}

$xnetvn_sp_fields            = array_keys( WpSiteSettings::DEFAULTS );
$xnetvn_sp_settings_total    = count( $xnetvn_sp_fields );
$xnetvn_sp_secrets           = array();
$xnetvn_sp_field_results     = array();
$xnetvn_sp_field_errors      = array();
$xnetvn_sp_audit_detail      = array();
$xnetvn_sp_export_detail     = array();
$xnetvn_sp_valid_tested      = 0;
$xnetvn_sp_invalid_refused   = 0;
$xnetvn_sp_corrupt_safe      = 0;
$xnetvn_sp_corrupt_results   = array();
$xnetvn_sp_default_server    = array(
	'disabled_honoured'         => false,
	'enabled_honoured'          => false,
	'unreadable_keeps_upstream' => false,
	'no_plugin_ability'         => false,
);
$xnetvn_sp_iso               = array(
	'retention_ok'       => false,
	'expiry_ok'          => false,
	'uninstall_preserve' => false,
	'uninstall_delete'   => false,
	'guard_stop'         => false,
	'cleanup_ok'         => false,
	'isolated_cleanup'   => array(
		'dropped'   => 0,
		'remaining' => 0,
	),
);
$xnetvn_sp_notify_checks     = array(
	'notify_key_created'  => array(
		'before' => false,
		'after'  => false,
	),
	'notify_key_revoked'  => array(
		'before' => false,
		'after'  => false,
	),
	'notify_key_expiring' => array(
		'before' => false,
		'after'  => false,
	),
	'notify_unusual_ip'   => array(
		'before' => false,
		'after'  => false,
	),
);
$xnetvn_sp_audit_ok          = false;
$xnetvn_sp_ip_masked         = false;
$xnetvn_sp_privacy_export_ok = false;
$xnetvn_sp_privacy_erase_ok  = false;
$xnetvn_sp_cron_ok           = false;
$xnetvn_sp_fatal             = false;
$xnetvn_sp_stage             = 'start';
$xnetvn_sp_failure_message   = '';
$xnetvn_sp_baseline_counts   = array();
$xnetvn_sp_cleanup           = array();
$xnetvn_sp_counts_equal      = false;
$xnetvn_sp_settings_restored = false;
$xnetvn_sp_state             = array();
$xnetvn_sp_cookies           = array();
$xnetvn_sp_user_ids          = array();
$xnetvn_sp_ledger            = array();
$xnetvn_sp_target_id         = 0;
$xnetvn_sp_other_id          = 0;
$xnetvn_sp_admin_id          = 0;
$xnetvn_sp_control           = '';
$xnetvn_sp_control12         = '';
$xnetvn_sp_peer              = '';
$xnetvn_sp_prefix            = '';
$xnetvn_sp_target_read       = array();
$xnetvn_sp_target_write      = array();
$xnetvn_sp_other_read        = array();
$xnetvn_sp_rate_key          = array();
$xnetvn_sp_baseline_settings = array();
$xnetvn_sp_cron_exit         = array();
$xnetvn_sp_audit_rows        = array();
$xnetvn_sp_export            = array();
$xnetvn_sp_masked_audit_ip   = false;
$xnetvn_sp_direct_peer       = '';
$xnetvn_sp_web_log           = '/sites/' . $xnetvn_sp_site . '/wp-content/debug.log';
$xnetvn_sp_web_log_offset    = null;
$xnetvn_sp_web_log_content   = null;

try {
	$xnetvn_sp_stage                     = 'package-evidence';
	$package_proof                       = xnetvn_sp_package_uninstall( $xnetvn_sp_site, (string) getenv( 'XNETVN_REVISION' ) );
	$xnetvn_sp_iso['uninstall_preserve'] = $package_proof['preserve'];
	$xnetvn_sp_iso['uninstall_delete']   = $package_proof['delete'];

	$xnetvn_sp_stage           = 'setup';
	$xnetvn_sp_baseline_counts = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'counts' );
	xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'setup' );
	if ( is_link( $xnetvn_sp_state_file ) || ! is_file( $xnetvn_sp_state_file ) ) {
		throw new RuntimeException( 'Settings fixture state is unavailable.' );
	}
	$xnetvn_sp_state = json_decode( (string) file_get_contents( $xnetvn_sp_state_file ), true, 64 );
	if ( ! is_array( $xnetvn_sp_state ) || 'settings-privacy-fixture' !== ( $xnetvn_sp_state['suite'] ?? '' ) || ( $xnetvn_sp_state['site'] ?? '' ) !== $xnetvn_sp_site ) {
		throw new RuntimeException( 'Settings fixture state mismatch.' );
	}
	$xnetvn_sp_control   = (string) ( $xnetvn_sp_state['control'] ?? '' );
	$xnetvn_sp_control12 = substr( $xnetvn_sp_control, 0, 12 );
	$xnetvn_sp_admin_id  = (int) ( $xnetvn_sp_state['admin_id'] ?? 0 );
	$xnetvn_sp_target_id = (int) ( $xnetvn_sp_state['users']['target'] ?? 0 );
	$xnetvn_sp_other_id  = (int) ( $xnetvn_sp_state['users']['other'] ?? 0 );
	$xnetvn_sp_user_ids  = array_values( array_map( 'intval', (array) ( $xnetvn_sp_state['user_ids'] ?? array() ) ) );
	if ( $xnetvn_sp_admin_id < 1 || $xnetvn_sp_target_id < 1 || $xnetvn_sp_other_id < 1 ) {
		throw new RuntimeException( 'Settings fixture users unavailable.' );
	}
	foreach ( (array) ( $xnetvn_sp_state['cookies'] ?? array() ) as $alias => $pair ) {
		if ( ! is_array( $pair ) || ! is_string( $pair['cookie'] ?? null ) || ! is_string( $pair['nonce'] ?? null ) ) {
			throw new RuntimeException( 'Settings fixture cookie pair unavailable.' );
		}
		$xnetvn_sp_cookies[ (string) $alias ] = array(
			'cookie' => (string) $pair['cookie'],
			'nonce'  => (string) $pair['nonce'],
		);
		$xnetvn_sp_secrets[]                  = (string) $pair['cookie'];
		$xnetvn_sp_secrets[]                  = (string) $pair['nonce'];
	}
	if ( ! isset( $xnetvn_sp_cookies['admin'], $xnetvn_sp_cookies['target'], $xnetvn_sp_cookies['other'] ) ) {
		throw new RuntimeException( 'Settings fixture cookie roles unavailable.' );
	}
	$xnetvn_sp_web_log_offset = xnetvn_sp_log_size( $xnetvn_sp_web_log );
	xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'install-mail' );

	$xnetvn_sp_stage             = 'baseline-settings';
	$xnetvn_sp_baseline_settings = array(
		'enabled'                         => true,
		'allowed_roles_override'          => null,
		'tier_ceiling'                    => 'destructive',
		'max_keys_per_user'               => 10,
		'max_key_lifetime_days'           => 365,
		'allowed_origins'                 => array(),
		'site_ip_allowlist'               => array(),
		'trusted_proxy_headers'           => array( 'X-Forwarded-Proto' ),
		'trusted_proxy_cidrs'             => array(),
		'fallback_header_enabled'         => true,
		'rate_limit_key_per_min'          => 1000,
		'rate_limit_auth_fail_per_min_ip' => 1000,
		'output_max_bytes'                => 262144,
		'audit_retention_days'            => 90,
		'anonymize_ip'                    => false,
		'disable_adapter_default_server'  => false,
		'notify_key_created'              => true,
		'notify_key_revoked'              => true,
		'notify_key_expiring'             => true,
		'notify_unusual_ip'               => true,
		'delete_data_on_uninstall'        => true,
		'media_data_max_bytes'            => 1048576,
		'media_pixels_max'                => 40000000,
		'media_mime_denylist'             => array(),
	);
	if ( array_keys( $xnetvn_sp_baseline_settings ) !== $xnetvn_sp_fields ) {
		throw new RuntimeException( 'Controlled settings baseline drifted from WpSiteSettings::DEFAULTS.' );
	}
	$baseline_put = xnetvn_sp_put_settings( $xnetvn_sp_host, $xnetvn_sp_cookies['admin'], $xnetvn_sp_baseline_settings );
	if ( 200 !== (int) $baseline_put['status'] || ! is_array( $baseline_put['body'] ) ) {
		throw new RuntimeException( 'Controlled settings baseline was refused.' );
	}
	foreach ( $xnetvn_sp_baseline_settings as $field => $expected ) {
		if ( ! xnetvn_sp_same_value( $baseline_put['body'][ $field ] ?? null, $expected ) ) {
			throw new RuntimeException( 'Controlled settings baseline readback mismatch: ' . $field );
		}
	}

	$xnetvn_sp_stage        = 'keys';
	$xnetvn_sp_target_read  = xnetvn_sp_create_key(
		$xnetvn_sp_site,
		$xnetvn_sp_base,
		$xnetvn_sp_host,
		'target',
		$xnetvn_sp_cookies['target'],
		array(
			'name'     => 'P11 Settings ' . $xnetvn_sp_control12 . ' target-read',
			'tier_max' => 'read',
			'toolsets' => array( 'system' ),
		),
		$xnetvn_sp_secrets
	);
	$xnetvn_sp_target_write = xnetvn_sp_create_key(
		$xnetvn_sp_site,
		$xnetvn_sp_base,
		$xnetvn_sp_host,
		'target',
		$xnetvn_sp_cookies['target'],
		array(
			'name'     => 'P11 Settings ' . $xnetvn_sp_control12 . ' target-write',
			'tier_max' => 'write',
			'toolsets' => array( 'system', 'content', 'media' ),
		),
		$xnetvn_sp_secrets
	);
	$xnetvn_sp_other_read   = xnetvn_sp_create_key(
		$xnetvn_sp_site,
		$xnetvn_sp_base,
		$xnetvn_sp_host,
		'other',
		$xnetvn_sp_cookies['other'],
		array(
			'name'     => 'P11 Settings ' . $xnetvn_sp_control12 . ' other-read',
			'tier_max' => 'read',
			'toolsets' => array( 'system' ),
		),
		$xnetvn_sp_secrets
	);
	$xnetvn_sp_rate_key     = xnetvn_sp_create_key(
		$xnetvn_sp_site,
		$xnetvn_sp_base,
		$xnetvn_sp_host,
		'target',
		$xnetvn_sp_cookies['target'],
		array(
			'name'     => 'P11 Settings ' . $xnetvn_sp_control12 . ' rate',
			'tier_max' => 'read',
			'toolsets' => array( 'system' ),
		),
		$xnetvn_sp_secrets
	);
	foreach ( (array) ( json_decode( (string) file_get_contents( $xnetvn_sp_state_file ), true, 64 )['keys'] ?? array() ) as $entry ) {
		if ( is_array( $entry ) && isset( $entry['id'] ) ) {
			$xnetvn_sp_ledger[ (int) $entry['id'] ] = (string) ( $entry['key_id'] ?? '' );
		}
	}

	$xnetvn_sp_stage = 'peer';
	$peer_call       = xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_target_read['secret'], 'xnetvn-get-site-info' );
	if ( ! xnetvn_sp_allowed( $peer_call ) ) {
		throw new RuntimeException( 'Baseline MCP call failed.' );
	}
	$read_ips       = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'key-ips', array( (string) $xnetvn_sp_target_read['id'] ) );
	$xnetvn_sp_peer = (string) ( $read_ips['last_used_ip'] ?? '' );
	if ( false === filter_var( $xnetvn_sp_peer, FILTER_VALIDATE_IP ) ) {
		throw new RuntimeException( 'Baseline peer IP is unavailable.' );
	}
	$xnetvn_sp_baseline_settings['trusted_proxy_cidrs'] = array( $xnetvn_sp_peer . ( str_contains( $xnetvn_sp_peer, ':' ) ? '/128' : '/32' ) );
	// The proxy cases call the site container directly, so trust that address too.
	$direct = xnetvn_sp_plain_http_call( $xnetvn_sp_site, $xnetvn_sp_target_read['secret'], 'https' );
	if ( 200 !== $direct['status'] ) {
		throw new RuntimeException( 'Direct container call failed.' );
	}
	$direct_ips            = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'key-ips', array( (string) $xnetvn_sp_target_read['id'] ) );
	$xnetvn_sp_direct_peer = (string) ( $direct_ips['last_used_ip'] ?? '' );
	if ( false === filter_var( $xnetvn_sp_direct_peer, FILTER_VALIDATE_IP ) ) {
		throw new RuntimeException( 'Direct peer IP is unavailable.' );
	}
	if ( $xnetvn_sp_direct_peer !== $xnetvn_sp_peer ) {
		$xnetvn_sp_baseline_settings['trusted_proxy_cidrs'][] = $xnetvn_sp_direct_peer . ( str_contains( $xnetvn_sp_direct_peer, ':' ) ? '/128' : '/32' );
	}
	$cidr_put = xnetvn_sp_put_settings( $xnetvn_sp_host, $xnetvn_sp_cookies['admin'], array( 'trusted_proxy_cidrs' => $xnetvn_sp_baseline_settings['trusted_proxy_cidrs'] ) );
	if ( 200 !== (int) $cidr_put['status'] || ! is_array( $cidr_put['body'] ) || ! xnetvn_sp_same_value( $cidr_put['body']['trusted_proxy_cidrs'] ?? null, $xnetvn_sp_baseline_settings['trusted_proxy_cidrs'] ) ) {
		throw new RuntimeException( 'Trusted proxy baseline update was refused.' );
	}

	$xnetvn_sp_stage  = 'isolated';
	$xnetvn_sp_prefix = 'p11audit_' . substr( hash( 'sha256', $xnetvn_sp_site . ':' . $xnetvn_sp_run ), 0, 8 ) . '_';
	if ( 1 !== preg_match( '/\Ap11audit_[0-9a-f]{8}_\z/', $xnetvn_sp_prefix ) ) {
		throw new RuntimeException( 'Isolated audit prefix shape is invalid.' );
	}
	$shared_prefix  = 'wp69' === $xnetvn_sp_site ? 'site69_' : 'site71_';
	$existing_check = xnetvn_sp_raw_wp(
		$xnetvn_sp_site,
		$xnetvn_sp_base,
		$shared_prefix,
		array(
			'eval',
			'global $wpdb; $like = $wpdb->esc_like( "' . $xnetvn_sp_prefix . '" ) . "%"; echo (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s", $like ) );',
		)
	);
	if ( 0 !== $existing_check['code'] || '0' !== trim( $existing_check['out'] ) ) {
		throw new RuntimeException( 'Isolated audit prefix already has tables.' );
	}
	// Cleanup drops the recorded prefix, so record it only after it is proven free.
	xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'record-isolated-prefix', array( $xnetvn_sp_prefix ) );
	$audit_tag           = substr( hash( 'sha256', 'p11audit-tag:' . $xnetvn_sp_run ), 0, 12 );
	$admin_password      = bin2hex( random_bytes( 16 ) );
	$xnetvn_sp_secrets[] = $admin_password;
	$install             = xnetvn_sp_raw_wp(
		$xnetvn_sp_site,
		$xnetvn_sp_base,
		$xnetvn_sp_prefix,
		array(
			'core',
			'install',
			'--url=' . $xnetvn_sp_base,
			'--title=P11 Audit Fixture',
			'--admin_user=p11audit-' . $audit_tag,
			'--admin_password=' . $admin_password,
			'--admin_email=p11audit-' . $audit_tag . '@example.test',
			'--skip-email',
		)
	);
	if ( 0 !== $install['code'] ) {
		throw new RuntimeException( 'Isolated audit WordPress install failed.' );
	}
	$activate = xnetvn_sp_raw_wp( $xnetvn_sp_site, $xnetvn_sp_base, $xnetvn_sp_prefix, array( 'plugin', 'activate', 'xnetvn-agent-hub-wp' ) );
	if ( 0 !== $activate['code'] ) {
		throw new RuntimeException( 'Isolated audit plugin activation failed.' );
	}
	$probe = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'isolated-probe', array(), $xnetvn_sp_prefix );
	if ( true !== ( $probe['match'] ?? false ) || ( $probe['prefix'] ?? '' ) !== $xnetvn_sp_prefix ) {
		throw new RuntimeException( 'Isolated audit prefix guard failed.' );
	}
	$seed      = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'isolated-seed', array( $audit_tag ), $xnetvn_sp_prefix );
	$owned_csv = implode( ',', array_values( array_map( 'strval', (array) ( $seed['expired'] ?? array() ) ) ) );
	if ( array() === (array) ( $seed['owned'] ?? array() ) || ! is_string( $seed['foreign'] ?? null ) ) {
		throw new RuntimeException( 'Isolated audit seed evidence is incomplete.' );
	}
	$guard_bad      = xnetvn_sp_wp_try( $xnetvn_sp_site, $xnetvn_sp_base, 'isolated-guard', array( $owned_csv ), $xnetvn_sp_prefix );
	$guard_bad_json = array();
	if ( 0 !== $guard_bad['code'] ) {
		try {
			$guard_bad_json = xnetvn_sp_decode_last( $guard_bad['out'] );
		} catch ( Throwable ) {
			$guard_bad_json = array();
		}
	}
	$xnetvn_sp_iso['guard_stop'] = 3 === (int) $guard_bad['code'] && false === ( $guard_bad_json['ok'] ?? null );
	xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'isolated-delete-audit', array( (string) $seed['foreign'] ), $xnetvn_sp_prefix );
	$guard_ok = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'isolated-guard', array( $owned_csv ), $xnetvn_sp_prefix );
	if ( true !== ( $guard_ok['ok'] ?? false ) ) {
		throw new RuntimeException( 'Isolated audit guard did not admit the owned candidate set.' );
	}
	$purge_run                       = xnetvn_sp_raw_wp( $xnetvn_sp_site, $xnetvn_sp_base, $xnetvn_sp_prefix, array( 'cron', 'event', 'run', 'xnetvn_agent_hub_wp_purge_audit' ) );
	$continue_run                    = xnetvn_sp_raw_wp( $xnetvn_sp_site, $xnetvn_sp_base, $xnetvn_sp_prefix, array( 'cron', 'event', 'run', 'xnetvn_agent_hub_wp_purge_audit_backlog' ) );
	$xnetvn_sp_cron_exit['purge']    = 0 === (int) $purge_run['code'];
	$xnetvn_sp_cron_exit['continue'] = 0 === (int) $continue_run['code'];
	$verify                          = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'isolated-verify', array(), $xnetvn_sp_prefix );
	$remaining_ids                   = array_values( array_map( 'strval', (array) ( $verify['request_ids'] ?? array() ) ) );
	$fresh_ids                       = array_values( array_map( 'strval', (array) ( $seed['fresh'] ?? array() ) ) );
	$expired_ids                     = array_values( array_map( 'strval', (array) ( $seed['expired'] ?? array() ) ) );
	sort( $remaining_ids );
	sort( $fresh_ids );
	$xnetvn_sp_iso['retention_ok'] = $xnetvn_sp_iso['guard_stop']
		&& $xnetvn_sp_cron_exit['purge']
		&& $xnetvn_sp_cron_exit['continue']
		&& array() === array_intersect( $remaining_ids, $expired_ids )
		&& array() === array_intersect( $remaining_ids, array( (string) $seed['foreign'] ) )
		&& $remaining_ids === $fresh_ids
		&& 2 === (int) ( $verify['control_count'] ?? 0 )
		&& (string) ( $verify['control_digest'] ?? '' ) === (string) ( $seed['control_digest'] ?? 'x' );

	$exp_tag = substr( $audit_tag, 0, 8 ) . 'e001';
	xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'isolated-clear-mail', array(), $xnetvn_sp_prefix );
	xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'isolated-set-setting', array( 'notify_key_expiring', 'true' ), $xnetvn_sp_prefix );
	xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'isolated-seed-expiry', array( $exp_tag, '48' ), $xnetvn_sp_prefix );
	$expiry_run                    = xnetvn_sp_raw_wp( $xnetvn_sp_site, $xnetvn_sp_base, $xnetvn_sp_prefix, array( 'cron', 'event', 'run', 'xnetvn_agent_hub_wp_notify_expiring_keys' ) );
	$expiry_mail                   = xnetvn_sp_poll_mail( $xnetvn_sp_site, $xnetvn_sp_base, $xnetvn_sp_prefix, 1, 4000 );
	$expiry_once                   = 0 === (int) $expiry_run['code']
		&& 1 === count( $expiry_mail )
		&& (int) ( $expiry_mail[0]['user_id'] ?? 0 ) === (int) ( $seed['admin_id'] ?? 0 )
		&& 'Agent Hub key expires within seven days' === (string) ( $expiry_mail[0]['subject'] ?? '' );
	$expiry_run2                   = xnetvn_sp_raw_wp( $xnetvn_sp_site, $xnetvn_sp_base, $xnetvn_sp_prefix, array( 'cron', 'event', 'run', 'xnetvn_agent_hub_wp_notify_expiring_keys' ) );
	$xnetvn_sp_cron_exit['expiry'] = 0 === (int) $expiry_run2['code'];
	$expiry_mail2                  = xnetvn_sp_read_mail( $xnetvn_sp_site, $xnetvn_sp_base, $xnetvn_sp_prefix );
	$expiry_dedupe                 = 1 === count( $expiry_mail2 );
	xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'isolated-set-setting', array( 'notify_key_expiring', 'false' ), $xnetvn_sp_prefix );
	xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'isolated-seed-expiry', array( substr( $audit_tag, 0, 8 ) . 'e002', '48' ), $xnetvn_sp_prefix );
	$expiry_run3                  = xnetvn_sp_raw_wp( $xnetvn_sp_site, $xnetvn_sp_base, $xnetvn_sp_prefix, array( 'cron', 'event', 'run', 'xnetvn_agent_hub_wp_notify_expiring_keys' ) );
	$expiry_mail3                 = xnetvn_sp_read_mail( $xnetvn_sp_site, $xnetvn_sp_base, $xnetvn_sp_prefix );
	$expiry_off                   = 0 === (int) $expiry_run3['code'] && 1 === count( $expiry_mail3 );
	$batch_run                    = xnetvn_sp_raw_wp( $xnetvn_sp_site, $xnetvn_sp_base, $xnetvn_sp_prefix, array( 'cron', 'event', 'run', 'xnetvn_agent_hub_wp_notify_expiring_keys_batch' ) );
	$xnetvn_sp_cron_exit['batch'] = 0 === (int) $batch_run['code'];
	$xnetvn_sp_iso['expiry_ok']   = $expiry_once && $expiry_dedupe && $expiry_off;

	$xnetvn_sp_iso['isolated_cleanup'] = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'drop-isolated', array( $xnetvn_sp_prefix ) );
	$xnetvn_sp_iso['cleanup_ok']       = 0 === (int) ( $xnetvn_sp_iso['isolated_cleanup']['remaining'] ?? -1 );

	$xnetvn_sp_stage        = 'settings';
	$xnetvn_sp_targets      = array(
		'enabled'                         => false,
		'allowed_roles_override'          => array( 'subscriber' ),
		'tier_ceiling'                    => 'read',
		'max_keys_per_user'               => 1,
		'max_key_lifetime_days'           => 1,
		'allowed_origins'                 => array( 'https://p11-allowed.example.test' ),
		'site_ip_allowlist'               => array( '203.0.113.0/24' ),
		'trusted_proxy_headers'           => array(),
		'trusted_proxy_cidrs'             => array( '203.0.113.0/24' ),
		'fallback_header_enabled'         => false,
		'rate_limit_key_per_min'          => 1,
		'rate_limit_auth_fail_per_min_ip' => 1,
		'output_max_bytes'                => 1,
		'audit_retention_days'            => 1,
		'anonymize_ip'                    => true,
		'disable_adapter_default_server'  => true,
		'notify_key_created'              => false,
		'notify_key_revoked'              => false,
		'notify_key_expiring'             => false,
		'notify_unusual_ip'               => false,
		'delete_data_on_uninstall'        => false,
		'media_data_max_bytes'            => 1024,
		'media_pixels_max'                => 1000000,
		'media_mime_denylist'             => array( 'image/png' ),
	);
	$xnetvn_sp_invalids     = array(
		'enabled'                         => 'not-a-bool',
		'allowed_roles_override'          => array( 'not-a-role' ),
		'tier_ceiling'                    => 'root',
		'max_keys_per_user'               => 0,
		'max_key_lifetime_days'           => 0,
		'allowed_origins'                 => array( 'not-an-origin' ),
		'site_ip_allowlist'               => array( 'not-a-cidr' ),
		'trusted_proxy_headers'           => array( 'X-Evil' ),
		'trusted_proxy_cidrs'             => array( 'not-a-cidr' ),
		'fallback_header_enabled'         => 'not-a-bool',
		'rate_limit_key_per_min'          => 0,
		'rate_limit_auth_fail_per_min_ip' => 0,
		'output_max_bytes'                => 0,
		'audit_retention_days'            => 0,
		'anonymize_ip'                    => 'not-a-bool',
		'disable_adapter_default_server'  => 'not-a-bool',
		'notify_key_created'              => 'not-a-bool',
		'notify_key_revoked'              => 'not-a-bool',
		'notify_key_expiring'             => 'not-a-bool',
		'notify_unusual_ip'               => 'not-a-bool',
		'delete_data_on_uninstall'        => 'not-a-bool',
		'media_data_max_bytes'            => 0,
		'media_pixels_max'                => 0,
		'media_mime_denylist'             => array( 'not-a-mime' ),
	);
	$xnetvn_sp_temp_counter = 0;
	foreach ( $xnetvn_sp_fields as $field ) {
		if ( ! array_key_exists( $field, $xnetvn_sp_targets ) || ! array_key_exists( $field, $xnetvn_sp_invalids ) ) {
			throw new RuntimeException( 'Setting coverage map is incomplete: ' . $field );
		}
		$baseline_value = $xnetvn_sp_baseline_settings[ $field ];
		$target_value   = $xnetvn_sp_targets[ $field ];
		$invalid_value  = $xnetvn_sp_invalids[ $field ];
		$valid_changed  = false;
		$effect_before  = false;
		$effect_after   = true;
		$invalid_ok     = false;
		try {
			$valid         = xnetvn_sp_put_settings( $xnetvn_sp_host, $xnetvn_sp_cookies['admin'], array( $field => $target_value ) );
			$valid_changed = 200 === (int) $valid['status'] && is_array( $valid['body'] ) && xnetvn_sp_same_value( $valid['body'][ $field ] ?? null, $target_value );
			if ( $valid_changed ) {
				switch ( $field ) {
					case 'enabled':
						$effect_before = 403 === (int) ( xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_target_read['secret'], 'xnetvn-get-site-info' )['status'] ?? 0 );
						break;
					case 'allowed_roles_override':
						$effect_before = 403 === (int) ( xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_target_read['secret'], 'xnetvn-get-site-info' )['status'] ?? 0 );
						break;
					case 'tier_ceiling':
						$tier_before   = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'counts' );
						$tier_call     = xnetvn_sp_call(
							$xnetvn_sp_client,
							$xnetvn_sp_target_write['secret'],
							'xnetvn-create-post',
							array(
								'title'  => 'P11 ceiling probe',
								'status' => 'draft',
							)
						);
						$tier_after    = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'counts' );
						$effect_before = xnetvn_sp_denied( $tier_call ) && (int) ( $tier_before['posts'] ?? -1 ) === (int) ( $tier_after['posts'] ?? -2 );
						break;
					case 'max_keys_per_user':
						$limit_call    = xnetvn_sp_management(
							$xnetvn_sp_host,
							'POST',
							'/keys',
							$xnetvn_sp_cookies['target'],
							array(
								'name'     => 'P11 Settings limit',
								'tier_max' => 'read',
								'toolsets' => array( 'system' ),
							)
						);
						$effect_before = 409 === (int) $limit_call['status'];
						break;
					case 'max_key_lifetime_days':
						$life_call     = xnetvn_sp_management(
							$xnetvn_sp_host,
							'POST',
							'/keys',
							$xnetvn_sp_cookies['target'],
							array(
								'name'            => 'P11 Settings lifetime',
								'tier_max'        => 'read',
								'toolsets'        => array( 'system' ),
								'expires_in_days' => 2,
							)
						);
						$effect_before = 400 === (int) $life_call['status'];
						break;
					case 'allowed_origins':
						$origin_call   = xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_target_read['secret'], 'xnetvn-get-site-info', array(), array( 'Origin' => 'https://p11-allowed.example.test' ) );
						$effect_before = xnetvn_sp_allowed( $origin_call );
						break;
					case 'site_ip_allowlist':
						$ip_call       = xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_target_read['secret'], 'xnetvn-get-site-info' );
						$effect_before = 403 === (int) ( $ip_call['status'] ?? 0 );
						break;
					case 'trusted_proxy_headers':
					case 'trusted_proxy_cidrs':
						$proxied       = xnetvn_sp_plain_http_call( $xnetvn_sp_site, $xnetvn_sp_target_read['secret'], 'HTTPS' );
						$effect_before = 403 === $proxied['status'] && 'xnetvn_agent_hub_wp_insecure_transport' === $proxied['code'];
						break;
					case 'fallback_header_enabled':
						$fallback      = xnetvn_sp_call( $xnetvn_sp_client, null, 'xnetvn-get-site-info', array(), array( 'X-XNETVN-API-KEY' => 'Bearer ' . $xnetvn_sp_target_read['secret'] ) );
						$effect_before = 401 === (int) ( $fallback['status'] ?? 0 );
						break;
					case 'rate_limit_key_per_min':
						$first         = xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_rate_key['secret'], 'xnetvn-get-site-info' );
						$second        = xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_rate_key['secret'], 'xnetvn-get-site-info' );
						$effect_before = xnetvn_sp_allowed( $first ) && 429 === (int) ( $second['status'] ?? 0 );
						break;
					case 'rate_limit_auth_fail_per_min_ip':
						$invalid_one   = xnetvn_sp_call( $xnetvn_sp_client, 'invalid', 'xnetvn-get-site-info' );
						$invalid_two   = xnetvn_sp_call( $xnetvn_sp_client, 'invalid', 'xnetvn-get-site-info' );
						$statuses      = array( (int) ( $invalid_one['status'] ?? 0 ), (int) ( $invalid_two['status'] ?? 0 ) );
						$effect_before = ( in_array( 429, $statuses, true ) );
						break;
					case 'output_max_bytes':
						$output_call   = xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_target_read['secret'], 'xnetvn-get-site-info' );
						$effect_before = 200 === (int) ( $output_call['status'] ?? 0 ) && is_array( $output_call['body']['result'] ?? null ) && true === ( $output_call['body']['result']['isError'] ?? false );
						break;
					case 'audit_retention_days':
						$effect_before = true === $xnetvn_sp_iso['retention_ok'];
						break;
					case 'anonymize_ip':
						++$xnetvn_sp_temp_counter;
						$xnetvn_sp_ip_key = xnetvn_sp_create_key(
							$xnetvn_sp_site,
							$xnetvn_sp_base,
							$xnetvn_sp_host,
							'target',
							$xnetvn_sp_cookies['target'],
							array(
								'name'     => 'P11 Settings ' . $xnetvn_sp_control12 . ' ip-' . $xnetvn_sp_temp_counter,
								'tier_max' => 'read',
								'toolsets' => array( 'system' ),
							),
							$xnetvn_sp_secrets
						);
						$ip_row           = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'key-ips', array( (string) $xnetvn_sp_ip_key['id'] ) );
						$effect_before    = (string) ( $ip_row['created_ip'] ?? '' ) === xnetvn_sp_mask_ip( $xnetvn_sp_peer ) && (string) ( $ip_row['created_ip'] ?? '' ) !== $xnetvn_sp_peer;
						break;
					case 'disable_adapter_default_server':
						$filter        = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'default-server-filter' );
						$effect_before = false === ( $filter['enabled'] ?? true );
						break;
					case 'notify_key_created':
						++$xnetvn_sp_temp_counter;
						xnetvn_sp_clear_mail( $xnetvn_sp_site, $xnetvn_sp_base );
						xnetvn_sp_create_key(
							$xnetvn_sp_site,
							$xnetvn_sp_base,
							$xnetvn_sp_host,
							'target',
							$xnetvn_sp_cookies['target'],
							array(
								'name'     => 'P11 Settings ' . $xnetvn_sp_control12 . ' off-created-' . $xnetvn_sp_temp_counter,
								'tier_max' => 'read',
								'toolsets' => array( 'system' ),
							),
							$xnetvn_sp_secrets
						);
						usleep( 1200000 );
						$off_mail      = xnetvn_sp_read_mail( $xnetvn_sp_site, $xnetvn_sp_base );
						$effect_before = 0 === count( $off_mail );
						$xnetvn_sp_notify_checks['notify_key_created']['before'] = $effect_before;
						break;
					case 'notify_key_revoked':
						++$xnetvn_sp_temp_counter;
						$xnetvn_sp_revoke_off = xnetvn_sp_create_key(
							$xnetvn_sp_site,
							$xnetvn_sp_base,
							$xnetvn_sp_host,
							'target',
							$xnetvn_sp_cookies['target'],
							array(
								'name'     => 'P11 Settings ' . $xnetvn_sp_control12 . ' off-revoked-' . $xnetvn_sp_temp_counter,
								'tier_max' => 'read',
								'toolsets' => array( 'system' ),
							),
							$xnetvn_sp_secrets
						);
						xnetvn_sp_poll_mail( $xnetvn_sp_site, $xnetvn_sp_base, null, 1, 4000 );
						xnetvn_sp_clear_mail( $xnetvn_sp_site, $xnetvn_sp_base );
						$off_revoke = xnetvn_sp_management( $xnetvn_sp_host, 'DELETE', '/keys/' . $xnetvn_sp_revoke_off['id'], $xnetvn_sp_cookies['admin'] );
						usleep( 1200000 );
						$off_revoke_mail = xnetvn_sp_read_mail( $xnetvn_sp_site, $xnetvn_sp_base );
						$effect_before   = 200 === (int) $off_revoke['status'] && 0 === count( $off_revoke_mail );
						$xnetvn_sp_notify_checks['notify_key_revoked']['before'] = $effect_before;
						break;
					case 'notify_key_expiring':
						$effect_before = true === $xnetvn_sp_iso['expiry_ok'];
						break;
					case 'notify_unusual_ip':
						xnetvn_sp_clear_mail( $xnetvn_sp_site, $xnetvn_sp_base );
						xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'key-ip-set', array( (string) $xnetvn_sp_target_read['id'], '203.0.113.9' ) );
						xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_target_read['secret'], 'xnetvn-get-site-info' );
						usleep( 1200000 );
						$off_unusual_mail = xnetvn_sp_read_mail( $xnetvn_sp_site, $xnetvn_sp_base );
						$effect_before    = 0 === count( $off_unusual_mail );
						$xnetvn_sp_notify_checks['notify_unusual_ip']['before'] = $effect_before;
						break;
					case 'delete_data_on_uninstall':
						$effect_before = $xnetvn_sp_iso['uninstall_preserve'] && $xnetvn_sp_iso['uninstall_delete'];
						break;
					case 'media_data_max_bytes':
						$media_call    = xnetvn_sp_call(
							$xnetvn_sp_client,
							$xnetvn_sp_target_write['secret'],
							'xnetvn-upload-media-from-data',
							array(
								'filename'    => 'p11-too-large.png',
								'mime_type'   => 'image/png',
								'data_base64' => base64_encode( str_repeat( 'A', 2000 ) ),
							)
						);
						$effect_before = xnetvn_sp_reason_error( $media_call, 'payload_too_large' );
						break;
					case 'media_pixels_max':
						$media_call    = xnetvn_sp_call(
							$xnetvn_sp_client,
							$xnetvn_sp_target_write['secret'],
							'xnetvn-upload-media-from-data',
							array(
								'filename'    => 'p11-large.png',
								'mime_type'   => 'image/png',
								'data_base64' => base64_encode( xnetvn_sp_png( 1100, 1000 ) ),
							)
						);
						$effect_before = xnetvn_sp_reason_error( $media_call, 'image_too_large' );
						break;
					case 'media_mime_denylist':
						$media_call    = xnetvn_sp_call(
							$xnetvn_sp_client,
							$xnetvn_sp_target_write['secret'],
							'xnetvn-upload-media-from-data',
							array(
								'filename'    => 'p11-denied.png',
								'mime_type'   => 'image/png',
								'data_base64' => base64_encode( xnetvn_sp_png( 10, 10 ) ),
							)
						);
						$effect_before = xnetvn_sp_reason_error( $media_call, 'file_type_not_allowed' );
						break;
				}
			}
			$restore = xnetvn_sp_put_settings( $xnetvn_sp_host, $xnetvn_sp_cookies['admin'], array( $field => $baseline_value ) );
			if ( 200 !== (int) $restore['status'] || ! is_array( $restore['body'] ) || ! xnetvn_sp_same_value( $restore['body'][ $field ] ?? null, $baseline_value ) ) {
				throw new RuntimeException( 'Baseline setting restore failed: ' . $field );
			}
			if ( $valid_changed && $effect_before ) {
				switch ( $field ) {
					case 'enabled':
						$effect_after = xnetvn_sp_allowed( xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_target_read['secret'], 'xnetvn-get-site-info' ) );
						break;
					case 'allowed_roles_override':
						$effect_after = xnetvn_sp_allowed( xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_target_read['secret'], 'xnetvn-get-site-info' ) );
						break;
					case 'allowed_origins':
						$origin_again = xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_target_read['secret'], 'xnetvn-get-site-info', array(), array( 'Origin' => 'https://p11-allowed.example.test' ) );
						$effect_after = 403 === (int) ( $origin_again['status'] ?? 0 );
						break;
					case 'site_ip_allowlist':
						$effect_after = xnetvn_sp_allowed( xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_target_read['secret'], 'xnetvn-get-site-info' ) );
						break;
					case 'trusted_proxy_headers':
					case 'trusted_proxy_cidrs':
						// The same request without the header must stay refused: only the proxy settings open it.
						$proxied      = xnetvn_sp_plain_http_call( $xnetvn_sp_site, $xnetvn_sp_target_read['secret'], 'HTTPS' );
						$plain        = xnetvn_sp_plain_http_call( $xnetvn_sp_site, $xnetvn_sp_target_read['secret'], null );
						$effect_after = 200 === $proxied['status'] && $proxied['success'] && 403 === $plain['status'] && 'xnetvn_agent_hub_wp_insecure_transport' === $plain['code'];
						break;
					case 'fallback_header_enabled':
						$fallback     = xnetvn_sp_call( $xnetvn_sp_client, null, 'xnetvn-get-site-info', array(), array( 'X-XNETVN-API-KEY' => 'Bearer ' . $xnetvn_sp_target_read['secret'] ) );
						$effect_after = xnetvn_sp_allowed( $fallback );
						break;
					case 'rate_limit_key_per_min':
						$effect_after = xnetvn_sp_allowed( xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_rate_key['secret'], 'xnetvn-get-site-info' ) );
						break;
					case 'rate_limit_auth_fail_per_min_ip':
						$after_invalid = xnetvn_sp_call( $xnetvn_sp_client, 'invalid', 'xnetvn-get-site-info' );
						$effect_after  = 401 === (int) ( $after_invalid['status'] ?? 0 );
						break;
					case 'output_max_bytes':
						$effect_after = xnetvn_sp_allowed( xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_target_read['secret'], 'xnetvn-get-site-info' ) );
						break;
					case 'anonymize_ip':
						++$xnetvn_sp_temp_counter;
						$xnetvn_sp_ip_key2 = xnetvn_sp_create_key(
							$xnetvn_sp_site,
							$xnetvn_sp_base,
							$xnetvn_sp_host,
							'target',
							$xnetvn_sp_cookies['target'],
							array(
								'name'     => 'P11 Settings ' . $xnetvn_sp_control12 . ' ip-' . $xnetvn_sp_temp_counter,
								'tier_max' => 'read',
								'toolsets' => array( 'system' ),
							),
							$xnetvn_sp_secrets
						);
						$ip_row2           = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'key-ips', array( (string) $xnetvn_sp_ip_key2['id'] ) );
						$effect_after      = (string) ( $ip_row2['created_ip'] ?? '' ) === $xnetvn_sp_peer;
						break;
					case 'disable_adapter_default_server':
						$filter       = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'default-server-filter' );
						$effect_after = true === ( $filter['enabled'] ?? false );
						break;
					case 'notify_key_created':
						++$xnetvn_sp_temp_counter;
						xnetvn_sp_clear_mail( $xnetvn_sp_site, $xnetvn_sp_base );
						xnetvn_sp_create_key(
							$xnetvn_sp_site,
							$xnetvn_sp_base,
							$xnetvn_sp_host,
							'target',
							$xnetvn_sp_cookies['target'],
							array(
								'name'     => 'P11 Settings ' . $xnetvn_sp_control12 . ' created-' . $xnetvn_sp_temp_counter,
								'tier_max' => 'read',
								'toolsets' => array( 'system' ),
							),
							$xnetvn_sp_secrets
						);
						$mail         = xnetvn_sp_poll_mail( $xnetvn_sp_site, $xnetvn_sp_base, null, 1, 4000 );
						$effect_after = 1 === count( $mail ) && (int) ( $mail[0]['user_id'] ?? 0 ) === $xnetvn_sp_target_id && 'Agent Hub key created' === (string) ( $mail[0]['subject'] ?? '' );
						$xnetvn_sp_notify_checks['notify_key_created']['after'] = $effect_after;
						break;
					case 'notify_key_revoked':
						++$xnetvn_sp_temp_counter;
						$xnetvn_sp_revoke_key = xnetvn_sp_create_key(
							$xnetvn_sp_site,
							$xnetvn_sp_base,
							$xnetvn_sp_host,
							'target',
							$xnetvn_sp_cookies['target'],
							array(
								'name'     => 'P11 Settings ' . $xnetvn_sp_control12 . ' revoked-' . $xnetvn_sp_temp_counter,
								'tier_max' => 'read',
								'toolsets' => array( 'system' ),
							),
							$xnetvn_sp_secrets
						);
						xnetvn_sp_poll_mail( $xnetvn_sp_site, $xnetvn_sp_base, null, 1, 4000 );
						xnetvn_sp_clear_mail( $xnetvn_sp_site, $xnetvn_sp_base );
						$revoke_resp  = xnetvn_sp_management( $xnetvn_sp_host, 'DELETE', '/keys/' . $xnetvn_sp_revoke_key['id'], $xnetvn_sp_cookies['admin'] );
						$mail         = 200 === (int) $revoke_resp['status'] ? xnetvn_sp_poll_mail( $xnetvn_sp_site, $xnetvn_sp_base, null, 1, 4000 ) : array();
						$effect_after = 1 === count( $mail ) && (int) ( $mail[0]['user_id'] ?? 0 ) === $xnetvn_sp_target_id && 'Agent Hub key revoked by an administrator' === (string) ( $mail[0]['subject'] ?? '' );
						$xnetvn_sp_notify_checks['notify_key_revoked']['after'] = $effect_after;
						break;
					case 'notify_unusual_ip':
						xnetvn_sp_clear_mail( $xnetvn_sp_site, $xnetvn_sp_base );
						xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'key-ip-set', array( (string) $xnetvn_sp_target_read['id'], '203.0.113.10' ) );
						xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_target_read['secret'], 'xnetvn-get-site-info' );
						$mail         = xnetvn_sp_poll_mail( $xnetvn_sp_site, $xnetvn_sp_base, null, 1, 4000 );
						$effect_after = 1 === count( $mail ) && (int) ( $mail[0]['user_id'] ?? 0 ) === $xnetvn_sp_target_id && 'Agent Hub key used from a different network' === (string) ( $mail[0]['subject'] ?? '' );
						$xnetvn_sp_notify_checks['notify_unusual_ip']['after'] = $effect_after;
						break;
				}
			}
			$invalid = xnetvn_sp_put_settings( $xnetvn_sp_host, $xnetvn_sp_cookies['admin'], array( $field => $invalid_value ) );
			if ( 400 === (int) $invalid['status'] ) {
				$after_invalid_settings = xnetvn_sp_get_settings( $xnetvn_sp_host, $xnetvn_sp_cookies['admin'] );
				$invalid_ok             = xnetvn_sp_same_value( $after_invalid_settings[ $field ] ?? null, $baseline_value );
			}
		} catch ( Throwable $setting_error ) {
			$xnetvn_sp_field_errors[ $field ] = $setting_error->getMessage();
			$effect_before                    = false;
			$effect_after                     = false;
			$invalid_ok                       = false;
			try {
				xnetvn_sp_put_settings( $xnetvn_sp_host, $xnetvn_sp_cookies['admin'], array( $field => $baseline_value ) );
			} catch ( Throwable ) {
				$invalid_ok = false;
			}
		}
		$xnetvn_sp_field_results[ $field ] = array(
			'valid_changed'   => $valid_changed,
			'effect'          => $valid_changed && $effect_before && $effect_after,
			'invalid_refused' => $invalid_ok,
		);
		if ( $valid_changed && $effect_before && $effect_after ) {
			++$xnetvn_sp_valid_tested;
		}
		if ( $invalid_ok ) {
			++$xnetvn_sp_invalid_refused;
		}
	}

	$xnetvn_sp_stage   = 'corrupt';
	$controlled_digest = (string) ( xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'counts' )['settings_digest'] ?? '' );
	foreach ( $xnetvn_sp_fields as $field ) {
		$xnetvn_sp_corrupt_results[ $field ] = xnetvn_sp_corrupt_case( $xnetvn_sp_site, $xnetvn_sp_base, $xnetvn_sp_host, $xnetvn_sp_client, $xnetvn_sp_target_write['secret'], $field, $controlled_digest );
		if ( true === $xnetvn_sp_corrupt_results[ $field ]['ok'] ) {
			++$xnetvn_sp_corrupt_safe;
		}
	}

	$xnetvn_sp_stage          = 'default-server';
	$xnetvn_sp_default_server = xnetvn_sp_default_server_case( $xnetvn_sp_site, $xnetvn_sp_base, $xnetvn_sp_host, $xnetvn_sp_client, $xnetvn_sp_cookies['admin'], (bool) $xnetvn_sp_baseline_settings['disable_adapter_default_server'] );

	$xnetvn_sp_stage      = 'audit';
	$audit_allowed        = xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_target_write['secret'], 'xnetvn-list-posts', array( 'per_page' => 1 ) );
	$audit_denied         = xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_target_read['secret'], 'xnetvn-list-posts', array( 'per_page' => 1 ) );
	$xnetvn_sp_audit_rows = array();
	$write_audit_rows     = array();
	for ( $attempt = 0; $attempt < 40; ++$attempt ) {
		$raw_rows             = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'audit-raw-ip', array( (string) $xnetvn_sp_target_read['key_id'] ) );
		$xnetvn_sp_audit_rows = (array) ( $raw_rows['rows'] ?? array() );
		$write_raw            = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'audit-raw-ip', array( (string) $xnetvn_sp_target_write['key_id'] ) );
		$write_audit_rows     = (array) ( $write_raw['rows'] ?? array() );
		$seen_denied          = false;
		foreach ( $xnetvn_sp_audit_rows as $probe_row ) {
			if ( is_array( $probe_row ) && 'xnetvn/list-posts' === ( $probe_row['ability'] ?? null ) && in_array( (string) ( $probe_row['outcome'] ?? '' ), array( 'error', 'denied' ), true ) ) {
				$seen_denied = true;
			}
		}
		$seen_allowed = false;
		foreach ( $write_audit_rows as $probe_row ) {
			if ( is_array( $probe_row ) && 'xnetvn/list-posts' === ( $probe_row['ability'] ?? null ) && 'success' === ( $probe_row['outcome'] ?? null ) ) {
				$seen_allowed = true;
			}
		}
		if ( $seen_denied && $seen_allowed ) {
			break;
		}
		usleep( 100000 );
	}
	$allowed_audit_ok = false;
	$denied_audit_ok  = false;
	$arg_names_ok     = false;
	foreach ( $write_audit_rows as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		if ( 'xnetvn/list-posts' === ( $row['ability'] ?? null ) && 'success' === ( $row['outcome'] ?? null ) && (int) ( $row['user_id'] ?? 0 ) === $xnetvn_sp_target_id ) {
			$decoded_args     = json_decode( (string) ( $row['arg_keys'] ?? '' ), true );
			$allowed_audit_ok = true;
			$arg_names_ok     = array( 'per_page' ) === $decoded_args;
		}
	}
	foreach ( $xnetvn_sp_audit_rows as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		if ( 'xnetvn/list-posts' === ( $row['ability'] ?? null ) && in_array( (string) ( $row['outcome'] ?? '' ), array( 'error', 'denied' ), true ) && (int) ( $row['user_id'] ?? 0 ) === $xnetvn_sp_target_id ) {
			$denied_audit_ok = true;
		}
	}
	$now_time    = time();
	$filter_ok   = false;
	$filter_miss = false;
	$date_miss   = false;
	$date_hit    = false;
	$filter_hit  = xnetvn_sp_wp(
		$xnetvn_sp_site,
		$xnetvn_sp_base,
		'audit-query',
		array(
			(string) json_encode(
				array(
					'user_id'  => $xnetvn_sp_target_id,
					'ability'  => 'xnetvn/get-site-info',
					'outcome'  => 'success',
					'after'    => gmdate( 'Y-m-d H:i:s', $now_time - 3600 ),
					'before'   => gmdate( 'Y-m-d H:i:s', $now_time + 3600 ),
					'per_page' => 100,
				)
			),
		)
	);
	$filter_ok   = (int) ( $filter_hit['total'] ?? 0 ) >= 1;
	foreach ( (array) ( $filter_hit['items'] ?? array() ) as $item ) {
		$filter_ok = $filter_ok
			&& is_array( $item )
			&& (int) ( $item['user_id'] ?? 0 ) === $xnetvn_sp_target_id
			&& 'xnetvn/get-site-info' === ( $item['ability'] ?? null )
			&& 'success' === ( $item['outcome'] ?? null )
			&& 'http' === ( $item['transport'] ?? null );
	}
	$filter_other    = xnetvn_sp_wp(
		$xnetvn_sp_site,
		$xnetvn_sp_base,
		'audit-query',
		array(
			(string) json_encode(
				array(
					'user_id'  => $xnetvn_sp_other_id,
					'ability'  => 'xnetvn/get-site-info',
					'per_page' => 100,
				)
			),
		)
	);
	$filter_miss     = 0 === (int) ( $filter_other['total'] ?? -1 );
	$date_miss_hit   = xnetvn_sp_wp(
		$xnetvn_sp_site,
		$xnetvn_sp_base,
		'audit-query',
		array(
			(string) json_encode(
				array(
					'user_id'  => $xnetvn_sp_target_id,
					'ability'  => 'xnetvn/get-site-info',
					'before'   => gmdate( 'Y-m-d H:i:s', $now_time - 86400 ),
					'per_page' => 100,
				)
			),
		)
	);
	$date_miss       = 0 === (int) ( $date_miss_hit['total'] ?? -1 );
	$date_hit_hit    = xnetvn_sp_wp(
		$xnetvn_sp_site,
		$xnetvn_sp_base,
		'audit-query',
		array(
			(string) json_encode(
				array(
					'user_id'  => $xnetvn_sp_target_id,
					'ability'  => 'xnetvn/get-site-info',
					'after'    => gmdate( 'Y-m-d H:i:s', $now_time - 3600 ),
					'per_page' => 100,
				)
			),
		)
	);
	$date_hit        = (int) ( $date_hit_hit['total'] ?? 0 ) >= 1;
	$audit_encoded   = (string) json_encode( array( $xnetvn_sp_audit_rows, $write_audit_rows, $filter_hit, $filter_other, $date_miss_hit, $date_hit_hit ) );
	$audit_no_values = ! str_contains( $audit_encoded, 'P11 ceiling probe' );
	foreach ( $xnetvn_sp_secrets as $secret_value ) {
		if ( '' !== $secret_value && str_contains( $audit_encoded, $secret_value ) ) {
			$audit_no_values = false;
		}
	}
	$xnetvn_sp_audit_ok     = xnetvn_sp_allowed( $audit_allowed ) && xnetvn_sp_denied( $audit_denied ) && $allowed_audit_ok && $denied_audit_ok && $arg_names_ok && $filter_ok && $filter_miss && $date_miss && $date_hit && $audit_no_values;
	$xnetvn_sp_audit_detail = array(
		'allowed_call' => xnetvn_sp_allowed( $audit_allowed ),
		'denied_call'  => xnetvn_sp_denied( $audit_denied ),
		'allowed_row'  => $allowed_audit_ok,
		'denied_row'   => $denied_audit_ok,
		'arg_names'    => $arg_names_ok,
		'filter_ok'    => $filter_ok,
		'filter_miss'  => $filter_miss,
		'date_miss'    => $date_miss,
		'date_hit'     => $date_hit,
		'no_values'    => $audit_no_values,
		'row_count'    => count( $xnetvn_sp_audit_rows ),
		'write_rows'   => count( $write_audit_rows ),
	);

	$xnetvn_sp_stage = 'ip-masking';
	xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_other_read['secret'], 'xnetvn-get-site-info' );
	$before_full_ip = false;
	foreach ( $xnetvn_sp_audit_rows as $row ) {
		if ( is_array( $row ) && (string) ( $row['ip'] ?? '' ) === $xnetvn_sp_peer ) {
			$before_full_ip = true;
		}
	}
	$anon_put                  = xnetvn_sp_put_settings( $xnetvn_sp_host, $xnetvn_sp_cookies['admin'], array( 'anonymize_ip' => true ) );
	$xnetvn_sp_masked_audit_ip = 200 === (int) $anon_put['status'];
	if ( $xnetvn_sp_masked_audit_ip ) {
		xnetvn_sp_call( $xnetvn_sp_client, $xnetvn_sp_target_read['secret'], 'xnetvn-get-site-info' );
		$masked_rows = array();
		for ( $attempt = 0; $attempt < 30; ++$attempt ) {
			$raw_rows    = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'audit-raw-ip', array( (string) $xnetvn_sp_target_read['key_id'] ) );
			$masked_rows = (array) ( $raw_rows['rows'] ?? array() );
			$seen_mask   = false;
			foreach ( $masked_rows as $row ) {
				if ( is_array( $row ) && (string) ( $row['ip'] ?? '' ) === xnetvn_sp_mask_ip( $xnetvn_sp_peer ) ) {
					$seen_mask = true;
				}
			}
			if ( $seen_mask ) {
				break;
			}
			usleep( 100000 );
		}
		$seen_mask = false;
		foreach ( $masked_rows as $row ) {
			if ( is_array( $row ) && (string) ( $row['ip'] ?? '' ) === xnetvn_sp_mask_ip( $xnetvn_sp_peer ) ) {
				$seen_mask = true;
			}
		}
		$xnetvn_sp_masked_audit_ip = $before_full_ip && $seen_mask && xnetvn_sp_mask_ip( $xnetvn_sp_peer ) !== $xnetvn_sp_peer;
	}
	$anon_restore = xnetvn_sp_put_settings( $xnetvn_sp_host, $xnetvn_sp_cookies['admin'], array( 'anonymize_ip' => false ) );
	if ( 200 !== (int) $anon_restore['status'] || ! $xnetvn_sp_masked_audit_ip ) {
		$xnetvn_sp_ip_masked = false;
	} else {
		$xnetvn_sp_ip_masked = true;
	}

	$xnetvn_sp_stage = 'privacy';
	$other_rows      = array();
	for ( $attempt = 0; $attempt < 20; ++$attempt ) {
		$raw        = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'audit-raw-ip', array( (string) $xnetvn_sp_other_read['key_id'] ) );
		$other_rows = (array) ( $raw['rows'] ?? array() );
		if ( array() !== $other_rows ) {
			break;
		}
		usleep( 100000 );
	}
	$state_now = json_decode( (string) file_get_contents( $xnetvn_sp_state_file ), true, 64 );
	foreach ( (array) ( $state_now['keys'] ?? array() ) as $entry ) {
		if ( is_array( $entry ) && isset( $entry['id'] ) ) {
			$xnetvn_sp_ledger[ (int) $entry['id'] ] = (string) ( $entry['key_id'] ?? '' );
		}
	}
	$target_email     = 'target-' . $xnetvn_sp_control12 . '@example.test';
	$other_email      = 'other-' . $xnetvn_sp_control12 . '@example.test';
	$other_before     = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'privacy-count', array( $other_email ) );
	$target_before    = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'privacy-count', array( $target_email ) );
	$xnetvn_sp_export = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'privacy-export', array( $target_email ) );
	$export_groups    = (array) ( $xnetvn_sp_export['groups'] ?? array() );
	$export_keys      = (array) ( $xnetvn_sp_export['key_ids'] ?? array() );
	$export_ips       = (array) ( $xnetvn_sp_export['audit_ips'] ?? array() );
	$export_uids      = (array) ( $xnetvn_sp_export['audit_user_ids'] ?? array() );
	$ledger_values    = array_values( $xnetvn_sp_ledger );
	$export_keys_ok   = array() !== $export_keys && ! in_array( $xnetvn_sp_other_read['key_id'], $export_keys, true );
	foreach ( $export_keys as $export_key ) {
		if ( ! in_array( (string) $export_key, $ledger_values, true ) ) {
			$export_keys_ok = false;
		}
	}
	$export_uids_ok = array() !== $export_uids;
	foreach ( $export_uids as $uid ) {
		if ( (int) $uid !== $xnetvn_sp_target_id ) {
			$export_uids_ok = false;
		}
	}
	$export_mask_ok              = in_array( xnetvn_sp_mask_ip( $xnetvn_sp_peer ), array_map( 'strval', $export_ips ), true );
	$xnetvn_sp_privacy_export_ok = (int) ( $xnetvn_sp_export['user_id'] ?? 0 ) === $xnetvn_sp_target_id
		&& true === ( $xnetvn_sp_export['done'] ?? false )
		&& false === ( $xnetvn_sp_export['has_sensitive'] ?? true )
		&& (int) ( $export_groups['xnetvn-agent-hub-wp-keys'] ?? 0 ) >= 1
		&& (int) ( $export_groups['xnetvn-agent-hub-wp-audit'] ?? 0 ) >= 1
		&& (int) ( $export_groups['xnetvn-agent-hub-wp-preferences'] ?? 0 ) >= 1
		&& $export_keys_ok
		&& $export_uids_ok
		&& $export_mask_ok;
	$xnetvn_sp_export_detail     = array(
		'user_id'     => (int) ( $xnetvn_sp_export['user_id'] ?? 0 ),
		'expected_id' => $xnetvn_sp_target_id,
		'done'        => true === ( $xnetvn_sp_export['done'] ?? false ),
		'sensitive'   => true === ( $xnetvn_sp_export['has_sensitive'] ?? true ),
		'keys_group'  => (int) ( $export_groups['xnetvn-agent-hub-wp-keys'] ?? 0 ),
		'audit_group' => (int) ( $export_groups['xnetvn-agent-hub-wp-audit'] ?? 0 ),
		'prefs_group' => (int) ( $export_groups['xnetvn-agent-hub-wp-preferences'] ?? 0 ),
		'keys_ok'     => $export_keys_ok,
		'uids_ok'     => $export_uids_ok,
		'mask_ok'     => $export_mask_ok,
		'total_items' => (int) ( $xnetvn_sp_export['total_items'] ?? 0 ),
	);
	$erase                       = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'privacy-erase', array( $target_email ) );
	$other_after                 = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'privacy-count', array( $other_email ) );
	$target_after                = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'privacy-count', array( $target_email ) );
	$xnetvn_sp_privacy_erase_ok  = (int) ( $erase['user_id'] ?? 0 ) === $xnetvn_sp_target_id
		&& true === ( $erase['removed'] ?? false )
		&& true === ( $erase['done'] ?? false )
		&& 0 === (int) ( $erase['remaining_keys'] ?? -1 )
		&& 0 === (int) ( $erase['remaining_audit'] ?? -1 )
		&& (int) ( $other_after['keys'] ?? -1 ) === (int) ( $other_before['keys'] ?? -2 )
		&& (int) ( $other_after['audit'] ?? -1 ) === (int) ( $other_before['audit'] ?? -2 )
		&& (string) ( $other_after['preference'] ?? '' ) === (string) ( $other_before['preference'] ?? '' )
		&& 0 === (int) ( $target_after['keys'] ?? -1 )
		&& 0 === (int) ( $target_after['audit'] ?? -1 )
		&& '1' !== (string) ( $target_after['preference'] ?? '' );

	$xnetvn_sp_stage = 'cron';
	$cron            = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'cron-hooks' );
	$hooks           = (array) ( $cron['hooks'] ?? array() );
	$cron_registered = true;
	foreach ( array( 'xnetvn_agent_hub_wp_purge_audit', 'xnetvn_agent_hub_wp_purge_audit_backlog', 'xnetvn_agent_hub_wp_notify_expiring_keys', 'xnetvn_agent_hub_wp_notify_expiring_keys_batch' ) as $hook_name ) {
		if ( true !== ( $hooks[ $hook_name ]['has_action'] ?? false ) ) {
			$cron_registered = false;
		}
	}
	$xnetvn_sp_cron_ok = $cron_registered
		&& true === ( $hooks['xnetvn_agent_hub_wp_purge_audit']['scheduled'] ?? false )
		&& true === ( $hooks['xnetvn_agent_hub_wp_notify_expiring_keys']['scheduled'] ?? false )
		&& true === $xnetvn_sp_cron_exit['purge']
		&& true === $xnetvn_sp_cron_exit['continue']
		&& true === $xnetvn_sp_cron_exit['expiry']
		&& true === $xnetvn_sp_cron_exit['batch']
		&& true === $xnetvn_sp_iso['retention_ok']
		&& true === $xnetvn_sp_iso['expiry_ok'];
} catch ( Throwable $error ) {
	$xnetvn_sp_fatal           = true;
	$xnetvn_sp_failure_message = $error->getMessage();
} finally {
	// Cleanup removes the web log lines of this run, so read them for the secret scan now.
	if ( null !== $xnetvn_sp_web_log_offset && xnetvn_sp_log_size( $xnetvn_sp_web_log ) > $xnetvn_sp_web_log_offset ) {
		$web_log_part              = file_get_contents( $xnetvn_sp_web_log, false, null, $xnetvn_sp_web_log_offset );
		$xnetvn_sp_web_log_content = is_string( $web_log_part ) ? $web_log_part : null;
	}
	try {
		$xnetvn_sp_cleanup = xnetvn_sp_wp( $xnetvn_sp_site, $xnetvn_sp_base, 'cleanup' );
	} catch ( Throwable $error ) {
		$xnetvn_sp_cleanup = array( 'cleanup' => false );
	}
	$xnetvn_sp_settings_restored = true === ( $xnetvn_sp_cleanup['settings_restored'] ?? false )
		&& (string) ( $xnetvn_sp_cleanup['counts_after']['settings_digest'] ?? '' ) === (string) ( $xnetvn_sp_baseline_counts['settings_digest'] ?? 'x' );
	$xnetvn_sp_counts_equal      = array() !== $xnetvn_sp_baseline_counts
		&& (int) ( $xnetvn_sp_baseline_counts['users'] ?? -1 ) === (int) ( $xnetvn_sp_cleanup['counts_after']['users'] ?? -2 )
		&& (int) ( $xnetvn_sp_baseline_counts['keys'] ?? -1 ) === (int) ( $xnetvn_sp_cleanup['counts_after']['keys'] ?? -2 )
		&& (int) ( $xnetvn_sp_baseline_counts['posts'] ?? -1 ) === (int) ( $xnetvn_sp_cleanup['counts_after']['posts'] ?? -2 );
}

$notifications_ok = true === ( $xnetvn_sp_notify_checks['notify_key_created']['before'] ?? false )
	&& true === ( $xnetvn_sp_notify_checks['notify_key_created']['after'] ?? false )
	&& true === ( $xnetvn_sp_notify_checks['notify_key_revoked']['before'] ?? false )
	&& true === ( $xnetvn_sp_notify_checks['notify_key_revoked']['after'] ?? false )
	&& true === ( $xnetvn_sp_notify_checks['notify_unusual_ip']['before'] ?? false )
	&& true === ( $xnetvn_sp_notify_checks['notify_unusual_ip']['after'] ?? false )
	&& true === $xnetvn_sp_iso['expiry_ok'];
$all_cleaned      = true === ( $xnetvn_sp_cleanup['cleanup'] ?? false )
	&& true === ( $xnetvn_sp_cleanup['state_gone'] ?? false )
	&& true === ( $xnetvn_sp_cleanup['mail_removed'] ?? false )
	&& true === ( $xnetvn_sp_cleanup['log_restored'] ?? false )
	&& 0 === (int) ( $xnetvn_sp_cleanup['isolated_cleanup']['remaining'] ?? -1 )
	&& $xnetvn_sp_settings_restored
	&& $xnetvn_sp_counts_equal;

$summary         = array(
	'suite'                     => 'settings-privacy-e2e',
	'site'                      => $xnetvn_sp_site,
	'run_id'                    => $xnetvn_sp_run,
	'revision'                  => (string) getenv( 'XNETVN_REVISION' ),
	'settings_total'            => $xnetvn_sp_settings_total,
	'settings_tested'           => $xnetvn_sp_valid_tested,
	'invalid_refused'           => $xnetvn_sp_invalid_refused,
	'corrupt_safe'              => $xnetvn_sp_corrupt_safe,
	'corrupt_results'           => $xnetvn_sp_corrupt_results,
	'default_server'            => $xnetvn_sp_default_server,
	'settings_restored'         => $xnetvn_sp_settings_restored,
	'audit_ok'                  => $xnetvn_sp_audit_ok,
	'retention_ok'              => true === $xnetvn_sp_iso['retention_ok'],
	'ip_masked'                 => $xnetvn_sp_ip_masked,
	'privacy_export_ok'         => $xnetvn_sp_privacy_export_ok,
	'privacy_erasure_ok'        => $xnetvn_sp_privacy_erase_ok,
	'notifications_ok'          => $notifications_ok,
	'cron_ok'                   => $xnetvn_sp_cron_ok,
	'field_results'             => $xnetvn_sp_field_results,
	'field_errors'              => $xnetvn_sp_field_errors,
	'audit_detail'              => $xnetvn_sp_audit_detail,
	'privacy_export_detail'     => $xnetvn_sp_export_detail,
	'guard_stop_proof'          => true === $xnetvn_sp_iso['guard_stop'],
	'uninstall_preserve_proven' => true === $xnetvn_sp_iso['uninstall_preserve'],
	'uninstall_delete_proven'   => true === $xnetvn_sp_iso['uninstall_delete'],
	'isolated_prefix'           => $xnetvn_sp_prefix,
	'isolated_cleanup'          => $xnetvn_sp_iso['isolated_cleanup'],
	'cleanup'                   => $xnetvn_sp_cleanup,
	'counts_equal'              => $xnetvn_sp_counts_equal,
	'all_cleaned'               => $all_cleaned,
	'no_secret_in_artifacts'    => false,
	'failure_stage'             => $xnetvn_sp_stage,
	'failure_message'           => $xnetvn_sp_failure_message,
	'fatal'                     => $xnetvn_sp_fatal,
);
$log_readable    = is_file( $xnetvn_sp_log_file ) && ! is_link( $xnetvn_sp_log_file );
$log_content     = $log_readable ? (string) file_get_contents( $xnetvn_sp_log_file ) : '';
$summary_encoded = json_encode( $summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
$no_secret       = $log_readable && is_string( $summary_encoded ) && is_string( $xnetvn_sp_web_log_content );
if ( $no_secret ) {
	foreach ( array( $log_content, $summary_encoded, $xnetvn_sp_web_log_content ) as $artifact ) {
		foreach ( $xnetvn_sp_secrets as $secret_value ) {
			if ( '' !== $secret_value && str_contains( $artifact, $secret_value ) ) {
				$no_secret = false;
				break 2;
			}
		}
	}
}
$summary['no_secret_in_artifacts'] = $no_secret;
$required                          = array(
	'settings_restored',
	'audit_ok',
	'retention_ok',
	'ip_masked',
	'privacy_export_ok',
	'privacy_erasure_ok',
	'notifications_ok',
	'cron_ok',
	'all_cleaned',
	'no_secret_in_artifacts',
);
$ok                                = ! $xnetvn_sp_fatal
	&& $xnetvn_sp_settings_total >= 24
	&& $xnetvn_sp_valid_tested === $xnetvn_sp_settings_total
	&& $xnetvn_sp_invalid_refused === $xnetvn_sp_settings_total
	&& $xnetvn_sp_corrupt_safe === $xnetvn_sp_settings_total;
foreach ( $required as $key ) {
	$ok = $ok && true === $summary[ $key ];
}
foreach ( array( 'disabled_honoured', 'enabled_honoured', 'unreadable_keeps_upstream', 'no_plugin_ability' ) as $key ) {
	$ok = $ok && true === ( $xnetvn_sp_default_server[ $key ] ?? false );
}
$summary['ok'] = $ok;
$summary_dir   = dirname( $xnetvn_sp_summary_file );
if ( is_link( $summary_dir ) || is_link( $xnetvn_sp_summary_file ) ) {
	exit( 2 );
}
if ( ! is_dir( $summary_dir ) && ! mkdir( $summary_dir, 0700, true ) && ! is_dir( $summary_dir ) ) {
	exit( 2 );
}
$tmp         = $xnetvn_sp_summary_file . '.tmp-' . bin2hex( random_bytes( 4 ) );
$encoded_tmp = json_encode( $summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
if ( ! is_string( $encoded_tmp ) || false === file_put_contents( $tmp, $encoded_tmp . "\n", LOCK_EX ) ) {
	exit( 2 );
}
chmod( $tmp, 0600 );
if ( ! rename( $tmp, $xnetvn_sp_summary_file ) ) {
	unlink( $tmp );
	exit( 2 );
}
chmod( $xnetvn_sp_summary_file, 0600 );
exit( $ok ? 0 : 1 );
