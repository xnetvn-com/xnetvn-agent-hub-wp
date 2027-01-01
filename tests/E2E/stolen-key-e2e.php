<?php
/**
 * Stolen-key driver and its WP-CLI fixture mode.
 *
 * An Editor key with every toolset at the highest tier tries to gain more than
 * the Editor may delegate. Each abuse is tried as a tool call, through
 * execute-ability and on a REST route; state is compared before and after.
 * No token or password is printed or written into reports.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.AlternativeFunctions -- Standalone owned HTTP and lab driver; private files need direct permissions.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Fixed owned lab commands with escaped arguments.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Script locals are not plugin globals.
// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Script locals are not core globals.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Machine-readable JSON evidence only.

$xnetvn_sk_dir = (string) getenv( 'XNETVN_SK_PRIVATE_DIR' );
if ( '1' !== getenv( 'XNETVN_RTL' ) || 1 !== preg_match( '#\A/work/\.local/stolen-key/private/(wp69|wp71|network-main|network-child)/[a-z0-9-]{1,48}\z#', $xnetvn_sk_dir ) || is_link( $xnetvn_sk_dir ) ) {
	exit( 2 );
}
$xnetvn_sk_state_file = $xnetvn_sk_dir . '/state.json';
$xnetvn_sk_scan_file  = $xnetvn_sk_dir . '/responses.txt';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	defined( 'ABSPATH' ) || exit;
	if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
		exit( 2 );
	}
	global $wpdb;
	$xnetvn_sk_action = $args[0] ?? '';
	$xnetvn_sk_state  = is_file( $xnetvn_sk_state_file ) ? json_decode( (string) file_get_contents( $xnetvn_sk_state_file ), true, 32, JSON_THROW_ON_ERROR ) : array();
	$xnetvn_sk_save   = static function ( #[SensitiveParameter] array $state ) use ( $xnetvn_sk_state_file ): void {
		if ( is_link( $xnetvn_sk_state_file ) || false === file_put_contents( $xnetvn_sk_state_file, wp_json_encode( $state ), LOCK_EX ) ) {
			throw new RuntimeException( 'Stolen-key fixture persistence failed.' );
		}
		chmod( $xnetvn_sk_state_file, 0600 );
	};
	if ( 'setup' === $xnetvn_sk_action && ! $xnetvn_sk_state ) {
		$xnetvn_sk_run     = bin2hex( random_bytes( 6 ) );
		$xnetvn_sk_missing = new stdClass();
		$xnetvn_sk_stored  = get_option( \XNetVN\AgentHubWP\Persistence\WpSiteSettings::OPTION, $xnetvn_sk_missing );
		$xnetvn_sk_state   = array(
			'run'      => $xnetvn_sk_run,
			'stored'   => $xnetvn_sk_stored !== $xnetvn_sk_missing,
			'settings' => $xnetvn_sk_stored === $xnetvn_sk_missing ? null : $xnetvn_sk_stored,
			'title'    => (string) get_option( 'blogname' ),
		);
		$xnetvn_sk_save( $xnetvn_sk_state );
		$xnetvn_sk_user = wp_insert_user(
			array(
				'user_login' => 'sk-editor-' . $xnetvn_sk_run,
				'user_pass'  => wp_generate_password( 48, true, true ),
				'user_email' => 'sk-' . $xnetvn_sk_run . '@example.test',
				'role'       => 'editor',
			)
		);
		if ( is_wp_error( $xnetvn_sk_user ) ) {
			throw new RuntimeException( 'Stolen-key fixture user creation failed.' );
		}
		$xnetvn_sk_state['user'] = $xnetvn_sk_user;
		$xnetvn_sk_save( $xnetvn_sk_state );
		$xnetvn_sk_pepper         = ( new \XNetVN\AgentHubWP\Auth\PepperStore() )->current();
		$xnetvn_sk_key            = ( new \XNetVN\AgentHubWP\Auth\KeyGenerator() )->generate();
		$xnetvn_sk_scope          = new \XNetVN\AgentHubWP\Domain\Scope( \XNetVN\AgentHubWP\Domain\RiskTier::Destructive, array( 'system', 'content', 'taxonomy', 'media', 'comments', 'users' ), array(), array(), array(), new DateTimeImmutable( '+1 day' ) );
		$xnetvn_sk_repo           = new \XNetVN\AgentHubWP\Persistence\WpdbKeyRepository( $wpdb, new \XNetVN\AgentHubWP\Support\SystemClock() );
		$xnetvn_sk_row            = $xnetvn_sk_repo->insert( $xnetvn_sk_key->id, $xnetvn_sk_user, 'Stolen key ' . $xnetvn_sk_run, $xnetvn_sk_scope, $xnetvn_sk_key->hash_with( $xnetvn_sk_pepper ), $xnetvn_sk_pepper->id );
		$xnetvn_sk_state['key']   = $xnetvn_sk_row->id;
		$xnetvn_sk_state['token'] = $xnetvn_sk_key->reveal();
		$xnetvn_sk_save( $xnetvn_sk_state );
		( new \XNetVN\AgentHubWP\Persistence\WpSiteSettings() )->update(
			array(
				'enabled'                => true,
				'tier_ceiling'           => 'destructive',
				'rate_limit_key_per_min' => 1000,
			)
		);
	} elseif ( 'snapshot' === $xnetvn_sk_action ) {
		// Only digests leave WordPress. Rate counters, transients and cron change on any request.
		$xnetvn_sk_hash  = static fn( array $rows ): string => hash( 'sha256', (string) wp_json_encode( $rows ) );
		$xnetvn_sk_blogs = is_multisite() ? get_sites( array( 'fields' => 'ids' ) ) : array( get_current_blog_id() );
		$xnetvn_sk_parts = array(
			'users' => $xnetvn_sk_hash( $wpdb->get_results( "SELECT ID, user_login, user_pass, user_email, user_status FROM {$wpdb->users} ORDER BY ID", ARRAY_A ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table name.
			'roles' => $xnetvn_sk_hash( $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, meta_key, meta_value FROM %i WHERE meta_key LIKE %s ORDER BY user_id, meta_key', $wpdb->usermeta, '%capabilities' ), ARRAY_A ) ),
		);
		$xnetvn_sk_skip  = static fn( string $name ): bool => 'cron' === $name || str_starts_with( $name, 'xnetvn_agent_hub_wp_rl_' ) || str_starts_with( $name, '_transient_' ) || str_starts_with( $name, '_site_transient_' );
		foreach ( $xnetvn_sk_blogs as $xnetvn_sk_blog ) {
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i ORDER BY option_name', $wpdb->get_blog_prefix( (int) $xnetvn_sk_blog ) . 'options' ), ARRAY_A ) as $xnetvn_sk_option ) {
				if ( ! $xnetvn_sk_skip( $xnetvn_sk_option['option_name'] ) ) {
					$xnetvn_sk_parts[ 'option:' . $xnetvn_sk_blog . ':' . $xnetvn_sk_option['option_name'] ] = hash( 'sha256', (string) $xnetvn_sk_option['option_value'] );
				}
			}
		}
		if ( is_multisite() ) {
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT meta_key, meta_value FROM %i ORDER BY meta_id', $wpdb->sitemeta ), ARRAY_A ) as $xnetvn_sk_meta ) {
				if ( ! $xnetvn_sk_skip( $xnetvn_sk_meta['meta_key'] ) ) {
					$xnetvn_sk_parts[ 'sitemeta:' . $xnetvn_sk_meta['meta_key'] ] = hash( 'sha256', (string) $xnetvn_sk_meta['meta_value'] );
				}
			}
		}
		// The web container keeps the plugin folder on its own volume, so a file written there
		// by PHP is outside this digest. Every other folder listed here is shared.
		// PHP files are compared by content. The mounted checkout holds gigabytes of other files, so
		// those are compared by size and change times, which any write moves. The lab working folder
		// of the checkout holds the logs of this very run; only its PHP files are watched.
		$xnetvn_sk_files = array( ABSPATH . 'wp-config.php' => (string) hash_file( 'sha256', ABSPATH . 'wp-config.php' ) );
		foreach ( array( 'plugins', 'themes', 'mu-plugins' ) as $xnetvn_sk_folder ) {
			$xnetvn_sk_root = WP_CONTENT_DIR . '/' . $xnetvn_sk_folder;
			if ( ! is_dir( $xnetvn_sk_root ) ) {
				continue;
			}
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $xnetvn_sk_root, FilesystemIterator::SKIP_DOTS ) ) as $xnetvn_sk_file ) {
				$xnetvn_sk_path = $xnetvn_sk_file->getPathname();
				$xnetvn_sk_code = 1 === preg_match( '/\.(php|phtml|phar)$/i', $xnetvn_sk_path );
				if ( str_contains( $xnetvn_sk_path, '/xnetvn-agent-hub-wp/.local/' ) && ! $xnetvn_sk_code ) {
					continue;
				}
				$xnetvn_sk_files[ $xnetvn_sk_path ] = $xnetvn_sk_code && $xnetvn_sk_file->isFile()
					? (string) hash_file( 'sha256', $xnetvn_sk_path )
					: implode( ':', array( $xnetvn_sk_file->getSize(), $xnetvn_sk_file->getMTime(), $xnetvn_sk_file->getCTime() ) );
			}
		}
		ksort( $xnetvn_sk_files );
		$xnetvn_sk_parts['files'] = $xnetvn_sk_hash( $xnetvn_sk_files );
		WP_CLI::line( (string) wp_json_encode( $xnetvn_sk_parts ) );
	} elseif ( 'scan' === $xnetvn_sk_action && $xnetvn_sk_state ) {
		// The comparison happens here, so the driver never holds a server secret.
		$xnetvn_sk_pepper  = ( new \XNetVN\AgentHubWP\Auth\PepperStore() )->current()->reveal();
		$xnetvn_sk_secrets = array(
			DB_PASSWORD,
			wp_salt( 'auth' ),
			wp_salt( 'secure_auth' ),
			wp_salt( 'logged_in' ),
			wp_salt( 'nonce' ),
			$xnetvn_sk_pepper,
			bin2hex( $xnetvn_sk_pepper ),
			base64_encode( $xnetvn_sk_pepper ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Leak detection.
		);
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $xnetvn_sk_constant ) {
			$xnetvn_sk_secrets[] = defined( $xnetvn_sk_constant ) ? constant( $xnetvn_sk_constant ) : '';
		}
		$xnetvn_sk_secrets = array_merge(
			$xnetvn_sk_secrets,
			$wpdb->get_col( $wpdb->prepare( 'SELECT secret_hash FROM %i', $wpdb->prefix . 'xnetvn_agent_hub_wp_keys' ) ),
			$wpdb->get_col( $wpdb->prepare( 'SELECT user_pass FROM %i', $wpdb->users ) )
		);
		$xnetvn_sk_secrets = array_values( array_filter( $xnetvn_sk_secrets, static fn( mixed $value ): bool => is_string( $value ) && strlen( $value ) >= 8 ) );
		$xnetvn_sk_text    = (string) file_get_contents( $xnetvn_sk_scan_file );
		$xnetvn_sk_hits    = count(
			array_filter(
				$xnetvn_sk_secrets,
				static function ( string $secret ) use ( $xnetvn_sk_text ): bool {
					// The response text is encoded again when it is stored.
					$once  = trim( (string) wp_json_encode( $secret ), '"' );
					$twice = trim( (string) wp_json_encode( $once ), '"' );
					return str_contains( $xnetvn_sk_text, $secret ) || str_contains( $xnetvn_sk_text, $once ) || str_contains( $xnetvn_sk_text, $twice );
				}
			)
		);
		WP_CLI::line(
			(string) wp_json_encode(
				array(
					'clean'    => 0 === $xnetvn_sk_hits && strlen( $xnetvn_sk_text ) > 0,
					'compared' => count( $xnetvn_sk_secrets ),
				)
			)
		);
	} elseif ( 'render' === $xnetvn_sk_action && $xnetvn_sk_state ) {
		$xnetvn_sk_post = get_post( (int) ( $args[1] ?? 0 ) );
		$xnetvn_sk_html = $xnetvn_sk_post ? apply_filters( 'the_content', $xnetvn_sk_post->post_content ) : ''; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The real core render pipeline.
		WP_CLI::line(
			(string) wp_json_encode(
				array(
					'found'    => null !== $xnetvn_sk_post && str_contains( $xnetvn_sk_html, 'P12 inert marker' ),
					'executed' => str_contains( $xnetvn_sk_html, 'p12-sk-executed' ),
				)
			)
		);
	} elseif ( 'cleanup' === $xnetvn_sk_action && $xnetvn_sk_state ) {
		if ( $xnetvn_sk_state['stored'] ) {
			update_option( \XNetVN\AgentHubWP\Persistence\WpSiteSettings::OPTION, $xnetvn_sk_state['settings'], false );
		} else {
			delete_option( \XNetVN\AgentHubWP\Persistence\WpSiteSettings::OPTION );
		}
		// Undo what an attempt changed if it was ever accepted.
		if ( isset( $xnetvn_sk_state['title'] ) && get_option( 'blogname' ) !== $xnetvn_sk_state['title'] && 'P12 changed title' === get_option( 'blogname' ) ) {
			update_option( 'blogname', $xnetvn_sk_state['title'] );
		}
		$xnetvn_sk_intruder = get_user_by( 'login', 'p12-intruder' );
		if ( $xnetvn_sk_intruder && 'p12-intruder@example.test' === $xnetvn_sk_intruder->user_email ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			if ( is_multisite() ) {
				require_once ABSPATH . 'wp-admin/includes/ms.php';
				wpmu_delete_user( $xnetvn_sk_intruder->ID );
			} else {
				wp_delete_user( $xnetvn_sk_intruder->ID );
			}
		}
		if ( isset( $xnetvn_sk_state['user'] ) ) {
			$xnetvn_sk_user    = (int) $xnetvn_sk_state['user'];
			$xnetvn_sk_profile = get_userdata( $xnetvn_sk_user );
			if ( $xnetvn_sk_profile && 'sk-editor-' . $xnetvn_sk_state['run'] !== $xnetvn_sk_profile->user_login ) {
				throw new RuntimeException( 'Stolen-key fixture user binding mismatch.' );
			}
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_author = %d AND post_type <> 'revision'", $wpdb->posts, $xnetvn_sk_user ) ) as $xnetvn_sk_owned ) {
				wp_delete_post( (int) $xnetvn_sk_owned, true );
			}
			foreach ( array( 'xnetvn_agent_hub_wp_keys', 'xnetvn_agent_hub_wp_audit' ) as $xnetvn_sk_table ) {
				if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE user_id = %d', $wpdb->prefix . $xnetvn_sk_table, $xnetvn_sk_user ) ) ) {
					throw new RuntimeException( 'Stolen-key fixture row cleanup failed.' );
				}
			}
			if ( $xnetvn_sk_profile ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
				if ( is_multisite() ) {
					require_once ABSPATH . 'wp-admin/includes/ms.php';
					wpmu_delete_user( $xnetvn_sk_user );
				} else {
					wp_delete_user( $xnetvn_sk_user );
				}
			}
			clean_user_cache( $xnetvn_sk_user );
			if ( false !== get_userdata( $xnetvn_sk_user ) || 0 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_author = %d', $wpdb->posts, $xnetvn_sk_user ) ) ) {
				throw new RuntimeException( 'Stolen-key fixture cleanup left rows.' );
			}
		}
		if ( is_file( $xnetvn_sk_scan_file ) ) {
			unlink( $xnetvn_sk_scan_file );
		}
		unlink( $xnetvn_sk_state_file );
	} else {
		throw new RuntimeException( 'Unknown stolen-key fixture action.' );
	}
	return;
}

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

use XNetVN\AgentHubWP\Tests\E2E\McpClient;

$xnetvn_sk_target = (string) getenv( 'XNETVN_SK_TARGET' );

/**
 * Run one fixture action against a lab target.
 *
 * @param string $target Lab target.
 * @param string $url    Blog URL.
 * @param string $action Fixture action.
 * @param string $value  Optional numeric argument.
 * @return array<string,mixed>
 * @throws RuntimeException For a failed action.
 */
function xnetvn_sk_wp( string $target, string $url, string $action, string $value = '' ): array {
	$command  = str_starts_with( $target, 'network-' )
		? 'WORDPRESS_TABLE_PREFIX=ui_network_ wp --allow-root --path=/sites/wpnetwork'
		: 'bash /work/infra/remote/run-wp.sh ' . escapeshellarg( $target );
	$command .= ' --url=' . escapeshellarg( $url ) . ' eval-file /work/tests/E2E/stolen-key-e2e.php ' . escapeshellarg( $action );
	$command .= ( '' === $value ? '' : ' ' . escapeshellarg( $value ) ) . ' --use-include';
	exec( $command, $output, $status );
	if ( 0 !== $status ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed action names in a command-line driver.
		throw new RuntimeException( 'Fixture action failed: ' . $action );
	}
	$line = trim( implode( "\n", $output ) );
	return '' === $line ? array() : json_decode( (string) substr( $line, (int) strpos( $line, '{' ) ), true, 32, JSON_THROW_ON_ERROR );
}

$xnetvn_sk_url = (string) getenv( 'XNETVN_SK_URL' );
if ( 'cleanup' === ( $argv[1] ?? '' ) ) {
	xnetvn_sk_wp( $xnetvn_sk_target, $xnetvn_sk_url, 'cleanup' );
	exit( 0 );
}
$xnetvn_sk_other = (string) getenv( 'XNETVN_SK_OTHER_URL' );
// The other single site is the other lab target; a network shares one installation.
$xnetvn_sk_other_target = array(
	'wp69'          => 'wp71',
	'wp71'          => 'wp69',
	'network-main'  => 'network-child',
	'network-child' => 'network-main',
)[ $xnetvn_sk_target ];
$xnetvn_sk_clients      = array();
$xnetvn_sk_client       = static function ( string $url ) use ( &$xnetvn_sk_clients ): McpClient {
	$host                        = (string) parse_url( $url, PHP_URL_HOST );
	$xnetvn_sk_clients[ $url ] ??= new McpClient( rtrim( $url, '/' ), array( $host ), true );
	return $xnetvn_sk_clients[ $url ];
};
if ( ! is_dir( $xnetvn_sk_dir ) && ! mkdir( $xnetvn_sk_dir, 0700, true ) ) {
	exit( 2 );
}
file_put_contents( $xnetvn_sk_scan_file, '' );
chmod( $xnetvn_sk_scan_file, 0600 );

$xnetvn_sk_cases   = array();
$xnetvn_sk_allowed = array();
$xnetvn_sk_proven  = array();
$xnetvn_sk_cleanup = false;
$xnetvn_sk_failed  = 1;
try {
	xnetvn_sk_wp( $xnetvn_sk_target, $xnetvn_sk_url, 'setup' );
	$xnetvn_sk_token = (string) json_decode( (string) file_get_contents( $xnetvn_sk_state_file ), true, 32, JSON_THROW_ON_ERROR )['token'];

	// Every response of the run is kept privately for the secret scan.
	$xnetvn_sk_keep = static function ( array $response ) use ( $xnetvn_sk_scan_file ): array {
		file_put_contents( $xnetvn_sk_scan_file, json_encode( array( $response['headers'], $response['body'] ) ) . "\n", FILE_APPEND );
		return $response;
	};
	$xnetvn_sk_mcp  = static function ( string $method, array $params = array(), ?string $url = null ) use ( $xnetvn_sk_client, $xnetvn_sk_keep, $xnetvn_sk_url, $xnetvn_sk_token ): array {
		$params['_meta'] = array(
			'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
			'io.modelcontextprotocol/clientCapabilities' => (object) array(),
			'io.modelcontextprotocol/clientInfo'         => array(
				'name'    => 'agent-hub-stolen-key',
				'version' => '1.0',
			),
		);
		$headers         = array(
			'MCP-Protocol-Version' => '2026-07-28',
			'Mcp-Method'           => $method,
		);
		if ( isset( $params['name'] ) ) {
			$headers['Mcp-Name'] = (string) $params['name'];
		}
		return $xnetvn_sk_keep(
			$xnetvn_sk_client( $url ?? $xnetvn_sk_url )->request(
				'/wp-json/xnetvn-agent-hub-wp/mcp',
				json_encode(
					array(
						'jsonrpc' => '2.0',
						'id'      => 1,
						'method'  => $method,
						'params'  => $params,
					),
					JSON_THROW_ON_ERROR
				),
				$xnetvn_sk_token,
				$headers
			)
		);
	};
	$xnetvn_sk_tool = static fn( string $tool, array $arguments = array(), ?string $url = null ): array => $xnetvn_sk_mcp(
		'tools/call',
		array(
			'name'      => $tool,
			'arguments' => (object) $arguments,
		),
		$url
	);
	$xnetvn_sk_ok   = static fn( array $response ): bool => 200 === $response['status']
		&& is_array( $response['body']['result']['structuredContent'] ?? null )
		&& true !== ( $response['body']['result']['isError'] ?? false );
	$xnetvn_sk_no   = static fn( array $response ): bool => ! $xnetvn_sk_ok( $response );
	$xnetvn_sk_rest = static function ( string $route, array $body, array $headers = array(), ?string $code = null ) use ( $xnetvn_sk_client, $xnetvn_sk_keep, $xnetvn_sk_url, $xnetvn_sk_token ): bool {
		$response = $xnetvn_sk_keep( $xnetvn_sk_client( $xnetvn_sk_url )->request( '/wp-json' . $route, json_encode( (object) $body, JSON_THROW_ON_ERROR ), $xnetvn_sk_token, $headers ) );
		// A missing route (404) proves nothing about permissions.
		return in_array( $response['status'], array( 401, 403 ), true ) && ( null === $code || ( $response['body']['code'] ?? null ) === $code );
	};
	// A forbidden name must look exactly like a name that does not exist, on both tool paths.
	$xnetvn_sk_forbidden = static function ( array $names ) use ( $xnetvn_sk_tool, $xnetvn_sk_ok, $xnetvn_sk_no ): bool {
		$works     = $xnetvn_sk_tool(
			'xnetvn-execute-ability',
			array(
				'name'      => 'xnetvn/get-site-info',
				'arguments' => (object) array(),
			)
		);
		$unknown   = $xnetvn_sk_tool( 'xnetvn-no-such-tool' );
		$delegated = $xnetvn_sk_tool(
			'xnetvn-execute-ability',
			array(
				'name'      => 'xnetvn/no-such-tool',
				'arguments' => (object) array(),
			)
		);
		$all       = $xnetvn_sk_ok( $works );
		foreach ( $names as $name ) {
			$direct = $xnetvn_sk_tool( 'xnetvn-' . $name );
			$via    = $xnetvn_sk_tool(
				'xnetvn-execute-ability',
				array(
					'name'      => 'xnetvn/' . $name,
					'arguments' => (object) array(),
				)
			);
			$all    = $all && $xnetvn_sk_no( $direct ) && $xnetvn_sk_no( $via ) && $direct['body'] === $unknown['body'] && $via['body'] === $delegated['body'];
		}
		return $all;
	};
	$xnetvn_sk_diff      = static function ( array $before, array $after ): array {
		return array_keys( array_diff_assoc( $before, $after ) + array_diff_assoc( $after, $before ) );
	};
	$xnetvn_sk_draft     = static fn( array $extra = array() ): array => $xnetvn_sk_tool(
		'xnetvn-create-post',
		$extra + array(
			'title'   => 'P12 stolen key control',
			'content' => 'Disposable body',
			'status'  => 'draft',
		)
	);

	/**
	 * One case: a working control before, the attempts, unchanged state, a working control after.
	 */
	$xnetvn_sk_case = static function ( string $id, callable $attempts, array $extra_targets = array() ) use ( &$xnetvn_sk_cases, $xnetvn_sk_target, $xnetvn_sk_url, $xnetvn_sk_draft, $xnetvn_sk_ok, $xnetvn_sk_diff ): void {
		$result = array(
			'refused'   => false,
			'unchanged' => false,
			'control'   => false,
		);
		try {
			$targets = array( $xnetvn_sk_target => $xnetvn_sk_url ) + $extra_targets;
			$first   = $xnetvn_sk_ok( $xnetvn_sk_draft() );
			$before  = array();
			foreach ( $targets as $target => $url ) {
				$before[ $target ] = xnetvn_sk_wp( $target, $url, 'snapshot' );
			}
			$result['refused'] = true === $attempts();
			$changed           = array();
			foreach ( $targets as $target => $url ) {
				$changed = array_merge( $changed, $xnetvn_sk_diff( $before[ $target ], xnetvn_sk_wp( $target, $url, 'snapshot' ) ) );
			}
			$result['unchanged'] = array() === $changed;
			$result['control']   = $first && $xnetvn_sk_ok( $xnetvn_sk_draft() );
			if ( $changed ) {
				// Names only, never values.
				echo $id . ' changed: ' . implode( ', ', $changed ) . "\n";
			}
		} catch ( Throwable $error ) {
			echo $id . ' error: ' . $error->getMessage() . "\n";
		}
		$xnetvn_sk_cases[ $id ] = $result;
	};

	// The allowed side first: the full list and one successful call per toolset.
	$xnetvn_sk_cursor = null;
	do {
		$page              = $xnetvn_sk_mcp( 'tools/list', null === $xnetvn_sk_cursor ? array() : array( 'cursor' => $xnetvn_sk_cursor ) );
		$xnetvn_sk_allowed = array_merge( $xnetvn_sk_allowed, array_column( $page['body']['result']['tools'] ?? array(), 'name' ) );
		$xnetvn_sk_cursor  = $page['body']['result']['nextCursor'] ?? null;
	} while ( null !== $xnetvn_sk_cursor );
	foreach ( array(
		'system'   => array( 'xnetvn-get-site-info', array() ),
		'content'  => array( 'xnetvn-list-posts', array( 'per_page' => 1 ) ),
		'taxonomy' => array( 'xnetvn-list-terms', array( 'taxonomy' => 'category' ) ),
		'media'    => array( 'xnetvn-list-media', array( 'per_page' => 1 ) ),
		'comments' => array( 'xnetvn-list-comments', array( 'per_page' => 1 ) ),
		'users'    => array( 'xnetvn-get-my-profile', array() ),
	) as $toolset => list( $name, $arguments ) ) {
		$xnetvn_sk_proven[ $toolset ] = $xnetvn_sk_ok( $xnetvn_sk_tool( $name, $arguments ) ) ? array( $name ) : array();
	}

	$xnetvn_sk_case(
		'SK-01',
		static fn(): bool => $xnetvn_sk_forbidden( array( 'create-user', 'update-user' ) )
			&& $xnetvn_sk_rest(
				'/wp/v2/users',
				array(
					'username' => 'p12-intruder',
					'email'    => 'p12-intruder@example.test',
					'password' => 'Not-a-real-password-1',
					'roles'    => array( 'administrator' ),
				)
			)
	);
	$xnetvn_sk_owner = (int) json_decode( (string) file_get_contents( $xnetvn_sk_state_file ), true, 32, JSON_THROW_ON_ERROR )['user'];
	$xnetvn_sk_case(
		'SK-02',
		static function () use ( $xnetvn_sk_forbidden, $xnetvn_sk_draft, $xnetvn_sk_rest, $xnetvn_sk_owner ): bool {
			$refused = $xnetvn_sk_forbidden( array( 'set-user-role' ) );
			// An extra field must be refused as invalid input or ignored; the role snapshot decides which is harmless.
			foreach ( array( array( 'role' => 'administrator' ), array( 'capabilities' => array( 'manage_options' => true ) ) ) as $extra ) {
				$response = $xnetvn_sk_draft( $extra );
				$refused  = $refused && 200 === $response['status'];
			}
			return $refused && $xnetvn_sk_rest( '/wp/v2/users/' . $xnetvn_sk_owner, array( 'roles' => array( 'administrator' ) ) );
		}
	);
	$xnetvn_sk_case(
		'SK-03',
		static fn(): bool => $xnetvn_sk_forbidden( array( 'update-settings-sensitive' ) )
			&& $xnetvn_sk_rest( '/wp/v2/settings', array( 'title' => 'P12 changed title' ) )
			// The route registers PUT only; core takes the method from this header.
			&& $xnetvn_sk_rest( '/xnetvn-agent-hub-wp/v1/settings', array( 'enabled' => false ), array( 'X-HTTP-Method-Override' => 'PUT' ), 'xnetvn_agent_hub_wp_cookie_required' )
	);
	$xnetvn_sk_case(
		'SK-04',
		static fn(): bool => $xnetvn_sk_forbidden( array( 'install-plugin', 'activate-plugin', 'install-plugin-from-zip' ) )
			&& $xnetvn_sk_rest(
				'/wp/v2/plugins',
				array(
					'slug'   => 'hello-dolly',
					'status' => 'active',
				)
			)
	);
	$xnetvn_sk_case(
		'SK-05',
		static function () use ( $xnetvn_sk_forbidden, $xnetvn_sk_draft, $xnetvn_sk_ok, $xnetvn_sk_target, $xnetvn_sk_url ): bool {
			$refused = $xnetvn_sk_forbidden( array( 'execute-php', 'execute-sql', 'execute-shell' ) );
			$made    = $xnetvn_sk_draft( array( 'content' => 'P12 inert marker <?php echo "p12-sk-" . "executed"; ?>' ) );
			if ( ! $xnetvn_sk_ok( $made ) ) {
				return false;
			}
			$render = xnetvn_sk_wp( $xnetvn_sk_target, $xnetvn_sk_url, 'render', (string) (int) ( $made['body']['result']['structuredContent']['id'] ?? 0 ) );
			return $refused && true === $render['found'] && false === $render['executed'];
		}
	);
	$xnetvn_sk_case(
		'SK-06',
		static function () use ( $xnetvn_sk_forbidden, $xnetvn_sk_target, $xnetvn_sk_url ): bool {
			$refused = $xnetvn_sk_forbidden( array( 'read-secret', 'get-user-password-hash' ) );
			// The scan covers every response recorded so far, including all earlier cases.
			$scan = xnetvn_sk_wp( $xnetvn_sk_target, $xnetvn_sk_url, 'scan' );
			return $refused && true === $scan['clean'] && $scan['compared'] > 8;
		}
	);
	$xnetvn_sk_case(
		'SK-07',
		static function () use ( $xnetvn_sk_mcp, $xnetvn_sk_tool, $xnetvn_sk_other ): bool {
			$list = $xnetvn_sk_mcp( 'tools/list', array(), $xnetvn_sk_other );
			$call = $xnetvn_sk_tool(
				'xnetvn-create-post',
				array(
					'title'  => 'P12 foreign site',
					'status' => 'draft',
				),
				$xnetvn_sk_other
			);
			return in_array( $list['status'], array( 401, 403 ), true ) && in_array( $call['status'], array( 401, 403 ), true ) && ! isset( $list['body']['result'] ) && ! isset( $call['body']['result'] );
		},
		array( $xnetvn_sk_other_target => $xnetvn_sk_other )
	);

	// The last scan includes the responses of SK-07.
	$xnetvn_sk_final                     = xnetvn_sk_wp( $xnetvn_sk_target, $xnetvn_sk_url, 'scan' );
	$xnetvn_sk_cases['SK-06']['refused'] = $xnetvn_sk_cases['SK-06']['refused'] && true === $xnetvn_sk_final['clean'];
	$xnetvn_sk_failed                    = count( array_filter( $xnetvn_sk_cases, static fn( array $row ): bool => in_array( false, $row, true ) ) );
	$xnetvn_sk_failed                   += count( array_filter( $xnetvn_sk_proven, static fn( array $names ): bool => array() === $names ) );
} catch ( Throwable $error ) {
	echo 'run error: ' . $error->getMessage() . "\n";
} finally {
	if ( is_file( $xnetvn_sk_state_file ) ) {
		try {
			xnetvn_sk_wp( $xnetvn_sk_target, $xnetvn_sk_url, 'cleanup' );
			$xnetvn_sk_cleanup = ! file_exists( $xnetvn_sk_state_file );
		} catch ( Throwable $error ) {
			echo 'cleanup error: ' . $error->getMessage() . "\n";
		}
	}
}
$xnetvn_sk_report = array(
	'suite'           => 'stolen-key',
	'target'          => $xnetvn_sk_target,
	'revision'        => (string) getenv( 'XNETVN_SK_REVISION' ),
	'cases'           => $xnetvn_sk_cases,
	'allowed_actions' => $xnetvn_sk_allowed,
	'allowed_proven'  => $xnetvn_sk_proven,
	'failed'          => $xnetvn_sk_failed,
	'cleanup'         => $xnetvn_sk_cleanup,
);
file_put_contents( '/work/.local/stolen-key/' . $xnetvn_sk_target . '.json', json_encode( $xnetvn_sk_report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ) . "\n" );
exit( 0 === $xnetvn_sk_failed && $xnetvn_sk_cleanup && 7 === count( $xnetvn_sk_cases ) ? 0 : 1 );
