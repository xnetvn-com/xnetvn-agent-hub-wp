#!/usr/bin/env bash
# Isolated disposable permitted purge-comments probe with its own p11purge_<8hex>_ prefix.
#
# Usage: bash infra/remote/run-catalog-purge-disposable.sh <target> <campaign> <revision>
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
target="${1:-}"
campaign="${2:-}"
revision="${3:-}"
case "$target" in
  wp69|wp71|network-main|network-child) ;;
  *) printf 'Select one catalog target.\n' >&2; exit 2;;
esac
[[ "$campaign" =~ ^cat-[0-9]{8}T[0-9]{6}Z$ ]] || { printf 'Select one campaign.\n' >&2; exit 2; }
[[ "$revision" =~ ^[0-9a-f]{40}$ ]] || { printf 'Select the tested commit.\n' >&2; exit 2; }
# The disposable install copies core, themes and plugins from the tested target.
# The network stack mounts only /sites/wpnetwork, so nothing may assume wp69.
case "$target" in
  wp69|wp71) source_site="$target" ;;
  *)
    source_site='wpnetwork'
    : "${RTL_DOMAIN_WPNETWORK:?Provide the test network domain}"
    : "${RTL_ALIAS_WPNETWORK:?Provide the test network alias}"
    ;;
esac
source_path="/sites/$source_site"
[[ -d "$source_path/wp-content" && ! -L "$source_path" ]] || { printf 'The source site is unavailable.\n' >&2; exit 2; }

source_wp() {
  if [[ "$source_site" == 'wpnetwork' ]]; then
    WORDPRESS_TABLE_PREFIX=ui_network_ XNETVN_RTL_DOMAIN="$RTL_DOMAIN_WPNETWORK" XNETVN_RTL_ALIAS="$RTL_ALIAS_WPNETWORK" \
      wp --allow-root --path="$source_path" --url="https://$RTL_DOMAIN_WPNETWORK/" "$@"
  else
    bash /work/infra/remote/run-wp.sh "$source_site" "$@"
  fi
}
hash="$(printf '%s:%s' "$target" "$campaign" | sha256sum | cut -c1-8)"
prefix="p11purge_${hash}_"
[[ "$prefix" =~ ^p11purge_[0-9a-f]{8}_$ ]] || { printf 'Disposable prefix shape is invalid.\n' >&2; exit 2; }
base="/work/.local/purge-disposable-$target"
evidence_dir="/work/.local/catalog-role/disposable-purge/$target"
evidence_file="$evidence_dir/$campaign.json"
port=19443
mkdir -p /work/.local/catalog-role
exec 9>/work/.local/catalog-role/disposable-purge.lock
flock -n 9 || { printf 'Another disposable purge probe holds the lock.\n' >&2; exit 2; }
if [[ -e "$base" || -L "$base" ]]; then
  printf 'Reconcile the existing disposable purge fixture first.\n' >&2
  exit 2
fi
if [[ -e "$evidence_file" || -L "$evidence_file" ]]; then
  printf 'The disposable purge evidence already exists.\n' >&2
  exit 2
fi

# Print the comma-separated tables of this prefix. A failed query, or output
# without the marker, is an error: it never reads as "no tables".
tables_with_prefix() {
  local out=''
  out="$(XNETVN_PURGE_PREFIX="$prefix" source_wp eval 'global $wpdb; $like = $wpdb->esc_like( (string) getenv( "XNETVN_PURGE_PREFIX" ) ) . "%"; $rows = $wpdb->get_col( $wpdb->prepare( "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s", $like ) ); if ( ! is_array( $rows ) || "" !== $wpdb->last_error ) { throw new RuntimeException( "discovery" ); } echo "tables:" . implode( ",", $rows );')" || return 1
  out="${out//[$'\r\n']/}"
  [[ "$out" == tables:* ]] || return 1
  printf '%s' "${out#tables:}"
}

existing_tables="$(tables_with_prefix)" || { printf 'Disposable table discovery failed.\n' >&2; exit 2; }
if [[ -n "$existing_tables" ]]; then
  printf 'Disposable prefix tables already exist; reconcile before retrying.\n' >&2
  exit 2
fi

apache_pid=''
apache_started=0
cleanup_done=0
cleanup_ok=0
remaining_tables=-1

cleanup_fixture() {
  local failed=0 tables='' remaining='' cmd='' name=''
  if [[ "$apache_started" == '1' && -n "$apache_pid" && -r "/proc/$apache_pid/cmdline" ]]; then
    cmd="$(tr '\0' ' ' < "/proc/$apache_pid/cmdline" 2>/dev/null || true)"
    if [[ "$cmd" == *"$base/httpd.conf"* ]]; then
      kill "$apache_pid" 2>/dev/null || true
      for _ in $(seq 1 40); do
        if ! kill -0 "$apache_pid" 2>/dev/null; then break; fi
        sleep 0.25
      done
      if kill -0 "$apache_pid" 2>/dev/null; then
        cmd="$(tr '\0' ' ' < "/proc/$apache_pid/cmdline" 2>/dev/null || true)"
        if [[ "$cmd" == *"$base/httpd.conf"* ]]; then
          kill -9 "$apache_pid" 2>/dev/null || true
        fi
      fi
    else
      failed=1
    fi
  fi
  apache_started=0
  tables="$(tables_with_prefix 2>/dev/null || printf 'UNVERIFIED')" || true
  if [[ "$tables" == 'UNVERIFIED' ]]; then
    failed=1
  elif [[ -n "$tables" ]]; then
    for name in ${tables//,/ }; do
      if [[ ! "$name" =~ ^p11purge_[0-9a-f]{8}_[a-z0-9_]+$ || "$name" != "$prefix"* ]]; then
        failed=1
        continue
      fi
    done
    if [[ "$failed" == '0' ]]; then
      XNETVN_PURGE_DROP="$tables" XNETVN_PURGE_PREFIX="$prefix" source_wp eval 'global $wpdb; $prefix = (string) getenv( "XNETVN_PURGE_PREFIX" ); if ( 1 !== preg_match( "/\\Ap11purge_[0-9a-f]{8}_\\z/", $prefix ) ) { throw new RuntimeException( "prefix" ); } foreach ( explode( ",", (string) getenv( "XNETVN_PURGE_DROP" ) ) as $name ) { $name = trim( $name ); if ( "" === $name ) { continue; } if ( 1 !== preg_match( "/\\Ap11purge_[0-9a-f]{8}_[a-z0-9_]+\\z/", $name ) || ! str_starts_with( $name, $prefix ) ) { throw new RuntimeException( "name" ); } if ( false === $wpdb->query( $wpdb->prepare( "DROP TABLE IF EXISTS %i", $name ) ) ) { throw new RuntimeException( "drop" ); } } echo "dropped";' >/dev/null 2>&1 || failed=1
    fi
  fi
  remaining="$(tables_with_prefix 2>/dev/null || printf 'UNVERIFIED')" || true
  if [[ "$remaining" == 'UNVERIFIED' ]]; then
    failed=1
    remaining_tables=-1
  elif [[ -n "$remaining" ]]; then
    failed=1
    remaining_tables="$(printf '%s' "$remaining" | tr ',' '\n' | grep -c '^[^[:space:]]' || true)"
  else
    remaining_tables=0
  fi
  if [[ -e "$base" || -L "$base" ]]; then
    if [[ ! -L "$base" && -f "$base/owner" && ! -L "$base/owner" && "$(cat "$base/owner" 2>/dev/null || true)" == "p11purge-owner $target $campaign $prefix" ]]; then
      rm -r -- "$base" || failed=1
    else
      failed=1
    fi
  fi
  if [[ -e "$base" || -L "$base" ]]; then
    failed=1
  fi
  if [[ "$failed" == '0' ]]; then
    cleanup_ok=1
  fi
  cleanup_done=1
}

. /work/infra/remote/driver-group.sh
cleanup_on_exit() {
  local status=$?
  trap - EXIT
  stop_driver || true
  if [[ "$cleanup_done" != '1' ]]; then
    cleanup_fixture || true
  fi
  if [[ "$cleanup_ok" != '1' ]]; then
    printf 'Disposable purge cleanup failed; reconcile %s and tables %s*.\n' "$base" "$prefix" >&2
    status=2
  fi
  exit "$status"
}
trap cleanup_on_exit EXIT

mkdir -p "$base/docroot" "$base/tls" "$base/run" "$base/logs"
chmod 0755 "$base" "$base/docroot" "$base/tls" "$base/run" "$base/logs"
printf 'p11purge-owner %s %s %s\n' "$target" "$campaign" "$prefix" > "$base/owner"
chmod 0600 "$base/owner"

rsync -a --exclude=wp-content --exclude=wp-config.php "$source_path/" "$base/docroot/"
mkdir -p "$base/docroot/wp-content/plugins" "$base/docroot/wp-content/uploads" "$base/docroot/wp-content/mu-plugins"
rsync -a "$source_path/wp-content/themes/" "$base/docroot/wp-content/themes/"
cp /work/infra/remote/wordpress.htaccess "$base/docroot/.htaccess"
rsync -a "$source_path/wp-content/plugins/mcp-adapter/" "$base/docroot/wp-content/plugins/mcp-adapter/"
rsync -a \
  --exclude=.git --exclude=.github --exclude=.local --exclude=.agents --exclude=.worktrees \
  --exclude=tests --exclude=bin --exclude=docs --exclude=skills --exclude=scripts --exclude=infra \
  --exclude=node_modules --exclude=dist --exclude=build --exclude=coverage --exclude='*.zip' \
  --exclude='*.md' --exclude=phpcs.xml.dist --exclude=phpstan.neon.dist --exclude='phpunit*.xml.dist' \
  --exclude='compose*.yaml' --exclude='package*.json' --exclude='.phpunit.result.cache' \
  --exclude='.phpcs-cache' --exclude='.phpstan-cache' \
  "$source_path/wp-content/plugins/xnetvn-agent-hub-wp/" "$base/docroot/wp-content/plugins/xnetvn-agent-hub-wp/"

cat > "$base/docroot/wp-config.php" <<PHP
<?php
define('DB_NAME', getenv('WORDPRESS_DB_NAME'));
define('DB_USER', getenv('WORDPRESS_DB_USER'));
define('DB_PASSWORD', getenv('WORDPRESS_DB_PASSWORD') ?: getenv('RTL_DB_PASSWORD'));
define('DB_HOST', getenv('WORDPRESS_DB_HOST'));
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
\$table_prefix = '${prefix}';
define('WP_HOME', 'https://127.0.0.1:${port}');
define('WP_SITEURL', 'https://127.0.0.1:${port}');
define('WP_ENVIRONMENT_TYPE', 'local');
define('WP_DEBUG', true);
define('WP_DEBUG_DISPLAY', false);
define('WP_DEBUG_LOG', '${base}/logs/debug.log');
define('DISABLE_WP_CRON', true);
define('AUTOMATIC_UPDATER_DISABLED', true);
define('WP_AUTO_UPDATE_CORE', false);
define('XNETVN_AGENT_HUB_WP_ALLOW_INSECURE', false);
if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }
if (!defined('XNETVN_PREFIX_PROBE_ONLY')) {
	require_once ABSPATH . 'wp-settings.php';
}
PHP
chmod 0640 "$base/docroot/wp-config.php"
chown root:www-data "$base/docroot/wp-config.php"

# Child-PHP prefix guard: never proceed on an unreadable or wrong prefix.
prefix_probe="$base/prefix-probe.php"
cat > "$prefix_probe" <<'PHP'
<?php
$config = $argv[1] ?? '';
$state = $argv[2] ?? '';
$prefix_file = $argv[3] ?? '';
define('XNETVN_PREFIX_PROBE_ONLY', true);
$table_prefix = null;
include $config;
if (isset($table_prefix) && is_string($table_prefix) && '' !== $table_prefix) {
	file_put_contents($prefix_file, $table_prefix);
	file_put_contents($state, "present\n");
} else {
	file_put_contents($prefix_file, '');
	file_put_contents($state, "absent\n");
}
PHP
scratch="$base/prefix-check"
mkdir -p "$scratch"
chmod 0700 "$scratch"
php -d display_errors=stderr -d log_errors=0 -d html_errors=0 "$prefix_probe" "$base/docroot/wp-config.php" "$scratch/state" "$scratch/prefix" >"$scratch/out" 2>"$scratch/err" || true
if [[ -s "$scratch/out" || ! -f "$scratch/state" || ! -f "$scratch/prefix" ]]; then
  printf 'Disposable prefix guard could not decide.\n' >&2
  exit 2
fi
read_prefix="$(cat "$scratch/prefix")"
if [[ "$read_prefix" != "$prefix" || ! "$read_prefix" =~ ^p11purge_[0-9a-f]{8}_$ ]]; then
  printf 'Disposable prefix guard refused the config prefix.\n' >&2
  exit 3
fi
rm -rf -- "$scratch"

umask 077
openssl req -x509 -newkey rsa:2048 -sha256 -nodes -days 1 \
  -subj '/CN=127.0.0.1' -addext 'subjectAltName=IP:127.0.0.1' \
  -keyout "$base/tls/server.key" -out "$base/tls/server.crt" >/dev/null 2>&1
chmod 0600 "$base/tls/server.key"
chmod 0644 "$base/tls/server.crt"
umask 022

httpd_conf="$base/httpd.conf"
{
  printf 'Define APACHE_LOG_DIR %s/logs\n' "$base"
  printf 'ServerRoot /etc/apache2\n'
  printf 'ServerName 127.0.0.1\n'
  printf 'Listen 127.0.0.1:%s\n' "$port"
  printf 'PidFile %s/httpd.pid\n' "$base"
  printf 'ErrorLog %s/httpd-error.log\n' "$base"
  printf 'Mutex file:%s/run default\n' "$base"
  printf 'User www-data\n'
  printf 'Group www-data\n'
  printf 'TypesConfig /etc/mime.types\n'
  printf 'IncludeOptional /etc/apache2/mods-enabled/*.load\n'
  printf 'IncludeOptional /etc/apache2/mods-enabled/*.conf\n'
  printf 'Include /etc/apache2/mods-available/socache_shmcb.load\n'
  printf 'Include /etc/apache2/mods-available/ssl.load\n'
  printf 'IncludeOptional /etc/apache2/conf-enabled/*.conf\n'
  printf '<VirtualHost 127.0.0.1:%s>\n' "$port"
  printf '  ServerName 127.0.0.1\n'
  printf '  DocumentRoot %s/docroot\n' "$base"
  printf '  SSLEngine on\n'
  printf '  SSLProtocol -all +TLSv1.2 +TLSv1.3\n'
  printf '  SSLCertificateFile %s/tls/server.crt\n' "$base"
  printf '  SSLCertificateKeyFile %s/tls/server.key\n' "$base"
  printf '  <Directory %s/docroot>\n' "$base"
  printf '    AllowOverride All\n'
  printf '    Require all granted\n'
  printf '  </Directory>\n'
  printf '</VirtualHost>\n'
} > "$httpd_conf"
chown -R www-data:www-data "$base/logs" "$base/run"
chown -R www-data:www-data "$base/docroot/wp-content/uploads" "$base/docroot/wp-content/mu-plugins"
chmod 0755 "$base/docroot/wp-content/uploads"
apache2 -t -f "$httpd_conf" >/dev/null

cli=(wp --allow-root --path="$base/docroot")
"${cli[@]}" core install --url="https://127.0.0.1:$port" --title='Disposable purge probe' --admin_user=admin --admin_password="$(openssl rand -hex 24)" --admin_email=admin@example.test --skip-email >/dev/null
"${cli[@]}" plugin activate mcp-adapter xnetvn-agent-hub-wp >/dev/null
"${cli[@]}" option update permalink_structure '/%postname%/' >/dev/null
"${cli[@]}" eval '(new \XNetVN\AgentHubWP\Persistence\WpSiteSettings())->update(array("enabled"=>true,"tier_ceiling"=>"destructive"));' >/dev/null

state_json="$base/state.json"
install -m 0600 /dev/null "$state_json"
XNETVN_PURGE_STATE="$state_json" XNETVN_PURGE_PREFIX="$prefix" "${cli[@]}" eval '
global $wpdb;
$login = "p11purge-" . substr( (string) getenv( "XNETVN_PURGE_PREFIX" ), 9, 8 ) . "-editor";
$user  = wp_insert_user( array( "user_login" => $login, "user_pass" => wp_generate_password( 48, true, true ), "user_email" => $login . "@example.test", "role" => "editor" ) );
if ( is_wp_error( $user ) ) { throw new RuntimeException( "user" ); }
$repo      = new \XNetVN\AgentHubWP\Persistence\WpdbKeyRepository( $wpdb, new \XNetVN\AgentHubWP\Support\SystemClock() );
$pepper    = ( new \XNetVN\AgentHubWP\Auth\PepperStore() )->current();
$generated = ( new \XNetVN\AgentHubWP\Auth\KeyGenerator() )->generate();
$scope     = new \XNetVN\AgentHubWP\Domain\Scope( \XNetVN\AgentHubWP\Domain\RiskTier::Destructive, array( "comments" ), array(), array(), array(), new DateTimeImmutable( "+1 day" ) );
$row       = $repo->insert( $generated->id, (int) $user, "P11 disposable purge probe", $scope, $generated->hash_with( $pepper ), $pepper->id );
$state     = array( "token" => $generated->reveal(), "user_id" => (int) $user, "key_id" => $row->id, "prefix" => (string) getenv( "XNETVN_PURGE_PREFIX" ) );
if ( false === file_put_contents( (string) getenv( "XNETVN_PURGE_STATE" ), json_encode( $state ), LOCK_EX ) ) { throw new RuntimeException( "state" ); }
chmod( (string) getenv( "XNETVN_PURGE_STATE" ), 0600 );
' >/dev/null
chmod 0600 "$state_json"

# Own session/process group so stopping Apache cannot signal the runner shell.
setsid apache2 -f "$httpd_conf" -DFOREGROUND >"$base/foreground.log" 2>&1 &
apache_pid=$!
apache_started=1
ready=0
for _ in $(seq 1 60); do
  if curl --silent --show-error --fail --cacert "$base/tls/server.crt" "https://127.0.0.1:$port/wp-login.php" >/dev/null 2>&1; then
    ready=1
    break
  fi
  if ! kill -0 "$apache_pid" 2>/dev/null; then break; fi
  sleep 0.25
done
if [[ "$ready" != '1' ]]; then
  printf 'Disposable purge Apache did not become ready.\n' >&2
  exit 2
fi

probe="$base/probe.php"
cat > "$probe" <<'PHP'
<?php
/**
 * Disposable purge-comments HTTPS probe; never prints credentials.
 */
declare(strict_types=1);

require '/work/vendor/autoload.php';

use XNetVN\AgentHubWP\Tests\E2E\McpClient;

$base    = (string) ( $argv[1] ?? '' );
$docroot = (string) ( $argv[2] ?? '' );
$hash    = (string) ( $argv[3] ?? '' );
$port    = (int) ( $argv[4] ?? 0 );
if ( '' === $base || '' === $docroot || 1 !== preg_match( '/\A[0-9a-f]{8}\z/', $hash ) || $port < 1 ) {
	exit( 2 );
}
$state_file = $base . '/state.json';
if ( is_link( $state_file ) || ! is_file( $state_file ) ) {
	exit( 2 );
}
$state = json_decode( (string) file_get_contents( $state_file ), true, 16, JSON_THROW_ON_ERROR );
$token = $state['token'] ?? '';
if ( ! is_string( $token ) || '' === $token ) {
	exit( 2 );
}

/**
 * Run one fixed WP-CLI eval against the isolated install and decode its JSON line.
 *
 * @param string $docroot Isolated document root.
 * @param string $code    Fixed PHP code, no secret value.
 * @return array<string,mixed>
 * @throws RuntimeException For a failed isolated command.
 */
function xnetvn_agent_hub_wp_purge_probe_wp( string $docroot, string $code ): array {
	$process = proc_open(
		array( 'wp', '--allow-root', '--path=' . $docroot, 'eval', $code ),
		array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		),
		$pipes
	);
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'isolated wp unavailable' );
	}
	fclose( $pipes[0] );
	$out = stream_get_contents( $pipes[1] );
	stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	if ( 0 !== proc_close( $process ) || ! is_string( $out ) ) {
		throw new RuntimeException( 'isolated wp failed' );
	}
	$lines = array_values( array_filter( array_map( 'trim', explode( "\n", $out ) ), static fn( string $line ): bool => '' !== $line ) );
	if ( array() === $lines ) {
		throw new RuntimeException( 'isolated wp empty' );
	}
	$decoded = json_decode( (string) end( $lines ), true, 32, JSON_THROW_ON_ERROR );
	if ( ! is_array( $decoded ) ) {
		throw new RuntimeException( 'isolated wp shape' );
	}
	return $decoded;
}

$sentinel_marker = '[P11PURGE:' . $hash . ':sentinel]';
$sentinel        = xnetvn_agent_hub_wp_purge_probe_wp(
	$docroot,
	'global $wpdb; $marker = ' . var_export( $sentinel_marker, true ) . '; $id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_content = %s LIMIT 1", $marker ) ); if ( $id < 1 ) { $id = wp_insert_comment( array( "comment_post_ID" => 1, "comment_author" => "P11 Disposable", "comment_author_email" => "p11-disposable@example.test", "comment_content" => $marker, "comment_approved" => "1" ) ); } if ( ! $id || is_wp_error( $id ) ) { throw new RuntimeException( "sentinel" ); } $wpdb->update( $wpdb->comments, array( "comment_date_gmt" => gmdate( "Y-m-d H:i:s", time() - 60 ), "comment_date" => gmdate( "Y-m-d H:i:s", time() - 60 ) ), array( "comment_ID" => (int) $id ) ); clean_comment_cache( (int) $id ); $row = $wpdb->get_row( $wpdb->prepare( "SELECT comment_ID, comment_approved, comment_content, comment_post_ID FROM {$wpdb->comments} WHERE comment_ID = %d", (int) $id ), ARRAY_A ); echo json_encode( array( "id" => (int) $row["comment_ID"], "status" => (string) $row["comment_approved"], "content" => (string) $row["comment_content"], "post" => (int) $row["comment_post_ID"] ) );'
);
$sentinel_id     = (int) ( $sentinel['id'] ?? 0 );
if ( $sentinel_id < 1 || '1' !== ( $sentinel['status'] ?? '' ) ) {
	exit( 2 );
}

$client = new McpClient( 'https://127.0.0.1:' . $port, array( '127.0.0.1' ), true );
$cases  = array(
	array(
		'id'     => 'CAT-comments-purge-comments-admin-allowed',
		'target' => 'comment_purge_admin',
	),
	array(
		'id'     => 'CAT-comments-purge-comments-editor-allowed',
		'target' => 'comment_purge_editor',
	),
);
$results = array();
$all_ok  = true;
foreach ( $cases as $index => $case ) {
	$marker = '[P11PURGE:' . $hash . ':' . $case['target'] . ']';
	try {
		$seeded = xnetvn_agent_hub_wp_purge_probe_wp(
			$docroot,
			'global $wpdb; $marker = ' . var_export( $marker, true ) . '; $id = wp_insert_comment( array( "comment_post_ID" => 1, "comment_author" => "P11 Disposable", "comment_author_email" => "p11-disposable@example.test", "comment_content" => $marker, "comment_approved" => "spam" ) ); if ( ! $id || is_wp_error( $id ) ) { throw new RuntimeException( "seed" ); } $wpdb->update( $wpdb->comments, array( "comment_date_gmt" => gmdate( "Y-m-d H:i:s", time() - ' . ( 900 - $index * 60 ) . ' ), "comment_date" => gmdate( "Y-m-d H:i:s", time() - ' . ( 900 - $index * 60 ) . ' ) ), array( "comment_ID" => (int) $id ) ); clean_comment_cache( (int) $id ); $row = $wpdb->get_row( $wpdb->prepare( "SELECT comment_ID, comment_approved FROM {$wpdb->comments} WHERE comment_ID = %d", (int) $id ), ARRAY_A ); echo json_encode( array( "id" => (int) $row["comment_ID"], "status" => (string) $row["comment_approved"] ) );'
		);
		$spam_id = (int) ( $seeded['id'] ?? 0 );
		if ( $spam_id < 1 || 'spam' !== ( $seeded['status'] ?? '' ) ) {
			throw new RuntimeException( 'seed shape' );
		}
		$params = array(
			'name'      => 'xnetvn-purge-comments',
			'arguments' => (object) array(
				'status' => 'spam',
				'limit'  => 1,
			),
			'_meta'     => array(
				'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
				'io.modelcontextprotocol/clientCapabilities' => (object) array(),
				'io.modelcontextprotocol/clientInfo'         => array(
					'name'    => 'p11-purge-disposable',
					'version' => '1',
				),
			),
		);
		$body     = json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => 'tools/call',
				'params'  => $params,
			),
			JSON_THROW_ON_ERROR
		);
		$response   = $client->request(
			'/wp-json/xnetvn-agent-hub-wp/mcp',
			$body,
			$token,
			array(
				'MCP-Protocol-Version' => '2026-07-28',
				'Mcp-Method'           => 'tools/call',
				'Mcp-Name'             => 'xnetvn-purge-comments',
			)
		);
		$status     = (int) ( $response['status'] ?? 0 );
		$result     = $response['body']['result'] ?? null;
		$structured = is_array( $result ) ? ( $result['structuredContent'] ?? null ) : null;
		$is_error   = is_array( $result ) ? true === ( $result['isError'] ?? false ) : true;
		$deleted    = is_array( $structured ) ? (int) ( $structured['deleted'] ?? -1 ) : -1;
		$allowed    = 200 === $status && is_array( $result ) && ! $is_error && is_array( $structured ) && 1 === $deleted;
		$readback   = xnetvn_agent_hub_wp_purge_probe_wp(
			$docroot,
			'global $wpdb; $spam_id = ' . $spam_id . '; $sentinel_id = ' . $sentinel_id . '; $row = $wpdb->get_row( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_ID = %d", $spam_id ), ARRAY_A ); $remaining = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = \'spam\'" ); $sentinel = $wpdb->get_row( $wpdb->prepare( "SELECT comment_ID, comment_approved, comment_content, comment_post_ID FROM {$wpdb->comments} WHERE comment_ID = %d", $sentinel_id ), ARRAY_A ); echo json_encode( array( "spam_present" => is_array( $row ), "spam_remaining" => $remaining, "sentinel" => is_array( $sentinel ) ? array( "id" => (int) $sentinel["comment_ID"], "status" => (string) $sentinel["comment_approved"], "content" => (string) $sentinel["comment_content"], "post" => (int) $sentinel["comment_post_ID"] ) : null ) );'
		);
		$sentinel_ok = is_array( $readback['sentinel'] ?? null ) && $sentinel_id === (int) ( $readback['sentinel']['id'] ?? 0 ) && $sentinel['status'] === ( $readback['sentinel']['status'] ?? '' ) && $sentinel['content'] === ( $readback['sentinel']['content'] ?? '' ) && $sentinel['post'] === ( $readback['sentinel']['post'] ?? -1 );
		$case_ok     = $allowed && false === ( $readback['spam_present'] ?? true ) && 0 === (int) ( $readback['spam_remaining'] ?? -1 ) && $sentinel_ok;
		$results[]   = array(
			'id'          => (string) $case['id'],
			'tool'        => 'xnetvn-purge-comments',
			'outcome'     => $case_ok ? 'allowed' : 'failed',
			'ok'          => $case_ok,
			'http'        => $status,
			'state_proof' => $case_ok ? 'spam_comment_absent;approved_sentinel_unchanged;spam_remaining=0' : 'read_back_failed',
		);
		$all_ok      = $all_ok && $case_ok;
	} catch ( Throwable ) {
		$results[] = array(
			'id'          => (string) $case['id'],
			'tool'        => 'xnetvn-purge-comments',
			'outcome'     => 'failed',
			'ok'          => false,
			'http'        => 0,
			'state_proof' => 'probe_failed',
		);
		$all_ok    = false;
	}
}
echo json_encode( array( 'ok' => $all_ok, 'allowed_cases' => $results ), JSON_THROW_ON_ERROR ) . "\n";
exit( $all_ok ? 0 : 1 );
PHP
chmod 0600 "$probe"

probe_code=0
probe_out="$(php "$probe" "$base" "$base/docroot" "$hash" "$port" 2>"$base/probe.err")" || probe_code=$?
probe_ok=0
if [[ "$probe_code" == '0' ]]; then
  probe_ok=1
fi

cleanup_fixture || true
probe_cases_json="$(XNETVN_PROBE_OUT="$probe_out" python3 -I -B - <<'PY'
import json
import os
try:
    data = json.loads(os.environ.get("XNETVN_PROBE_OUT", ""))
except Exception:
    data = {}
cases = data.get("allowed_cases") if isinstance(data, dict) else []
print(json.dumps(cases if isinstance(cases, list) else []))
PY
)"
evidence_json="$(XNETVN_EV_TARGET="$target" XNETVN_EV_CAMPAIGN="$campaign" XNETVN_EV_REVISION="$revision" XNETVN_EV_PREFIX="$prefix" XNETVN_EV_PROBE_OK="$probe_ok" XNETVN_EV_CLEANUP_OK="$cleanup_ok" XNETVN_EV_CASES="$probe_cases_json" XNETVN_EV_REMAINING="$remaining_tables" python3 -I -B - <<'PY'
import json
import os
try:
    cases = json.loads(os.environ.get("XNETVN_EV_CASES", "[]"))
except Exception:
    cases = []
if not isinstance(cases, list):
    cases = []
probe_ok = os.environ.get("XNETVN_EV_PROBE_OK") == "1"
ok_cases = [
    row for row in cases
    if isinstance(row, dict)
    and row.get("tool") == "xnetvn-purge-comments"
    and row.get("outcome") == "allowed"
    and row.get("ok") is True
    and row.get("http") == 200
    and isinstance(row.get("state_proof"), str)
    and row.get("state_proof") != ""
]
evidence = {
    "suite": "catalog-purge-disposable",
    "target": os.environ["XNETVN_EV_TARGET"],
    "campaign": os.environ["XNETVN_EV_CAMPAIGN"],
    "revision": os.environ["XNETVN_EV_REVISION"],
    "tool": "xnetvn-purge-comments",
    "prefix": os.environ["XNETVN_EV_PREFIX"],
    "ok": bool(probe_ok and len(ok_cases) == 2),
    "cleanup_ok": os.environ.get("XNETVN_EV_CLEANUP_OK") == "1",
    "foreign_candidates_attempted_on_retained": False,
    "allowed_cases": cases,
    "remaining_tables": int(os.environ.get("XNETVN_EV_REMAINING", "-1")),
}
print(json.dumps(evidence, sort_keys=True))
PY
)"
install -d -m 0700 "$evidence_dir"
tmp_evidence="$(mktemp "$evidence_dir/.evidence-XXXXXX")"
chmod 0600 "$tmp_evidence"
printf '%s\n' "$evidence_json" > "$tmp_evidence"
if [[ -L "$evidence_file" ]]; then
  rm -f -- "$tmp_evidence"
  printf 'Disposable purge evidence target is a symlink.\n' >&2
  exit 2
fi
mv -f -- "$tmp_evidence" "$evidence_file"
chmod 0600 "$evidence_file"

if [[ "$probe_ok" == '1' && "$cleanup_ok" == '1' ]]; then
  exit 0
fi
if [[ "$cleanup_ok" != '1' ]]; then
  exit 2
fi
exit 1
