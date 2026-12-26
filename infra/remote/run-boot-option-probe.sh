#!/usr/bin/env bash
# Measure non-autoloaded boot option reads for one lab site.
#
# Usage: run-boot-option-probe.sh <wp69|wp71>
# Runs only inside the toolbox (XNETVN_RTL=1). Installs a temporary MU-plugin,
# runs 10 sequential HTTPS front-page and 10 REST requests, writes per-request
# and summary option-table query counts to /work/.local/boot-option-probe/<site>.json
# and removes every temporary file on exit.
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }

site="${1:-}"
case "$site" in
  wp69) site_alias="${RTL_ALIAS_WP69:-}";;
  wp71) site_alias="${RTL_ALIAS_WP71:-}";;
  *) printf 'Usage: run-boot-option-probe.sh wp69|wp71\n' >&2; exit 2;;
esac
[[ -n "$site_alias" ]] || { printf 'Site alias is missing.\n' >&2; exit 2; }

site_path="/sites/$site"
[[ -d "$site_path/wp-content" ]] || { printf 'Site content directory is unavailable.\n' >&2; exit 2; }
base_dir='/work/.local/boot-option-probe'
output_file="$base_dir/$site.json"
mu_dir="$site_path/wp-content/mu-plugins"
mu="$mu_dir/xnetvn-boot-option-probe.php"
mu_stage="$base_dir/mu.expected.php"
data_in_box="$site_path/wp-content/xnetvn-boot-option-probe-data.jsonl"

for existing in \
  /work/.local/http-matrix/state.json \
  "$mu_dir/xnetvn-http-matrix.php" \
  "$mu_dir/xnetvn-benchmark.php" \
  "$mu" \
  "$mu_stage" \
  "$data_in_box"; do
  if [[ -e "$existing" || -L "$existing" ]]; then
    printf 'The boot option probe state already exists (%s); reconcile it first.\n' "$existing" >&2
    exit 2
  fi
done

mkdir -p "$base_dir"
exec 9>"$base_dir/$site.lock"
flock -n 9 || { printf 'Another boot option probe holds this target.\n' >&2; exit 2; }

created_mu_dir=0
if [[ ! -d "$mu_dir" ]]; then
  mkdir -p "$mu_dir"
  created_mu_dir=1
fi

read_savequeries_state() {
  local value
  value="$(bash /work/infra/remote/run-wp.sh "$site" --url="https://$site_alias" eval 'echo ( defined( "SAVEQUERIES" ) && constant( "SAVEQUERIES" ) ) ? "enabled" : "disabled";')" || return 1
  [[ "$value" == 'enabled' || "$value" == 'disabled' ]] || return 1
  printf '%s' "$value"
}

savequeries_before="$(read_savequeries_state)" || { printf 'Could not read the SAVEQUERIES state.\n' >&2; exit 2; }
[[ "$savequeries_before" == 'disabled' ]] || { printf 'SAVEQUERIES must not be enabled for the probe.\n' >&2; exit 2; }

mu_plugins_before=''
if [[ -d "$mu_dir" ]]; then
  mu_plugins_before="$(find "$mu_dir" -maxdepth 1 -type f -name '*.php' -printf '%f\n' 2>/dev/null | sort || true)"
fi

run_id="$(php -r 'echo bin2hex( random_bytes( 8 ) );')"
[[ "$run_id" =~ ^[0-9a-f]{16}$ ]] || { printf 'Could not create the probe run identifier.\n' >&2; exit 2; }

cleanup_artifacts() {
  local status=0
  if [[ -e "$mu" || -L "$mu" ]]; then
    if [[ -f "$mu" && ! -L "$mu" && -f "$mu_stage" ]] && cmp -s -- "$mu_stage" "$mu"; then
      rm -- "$mu" || status=1
    else
      status=1
    fi
  fi
  if [[ -e "$data_in_box" || -L "$data_in_box" ]]; then
    if [[ -f "$data_in_box" && ! -L "$data_in_box" ]]; then
      rm -f -- "$data_in_box" || status=1
    else
      status=1
    fi
  fi
  rm -f -- "$mu_stage" 2>/dev/null || true
  if [[ "$created_mu_dir" == '1' ]]; then
    rmdir -- "$mu_dir" 2>/dev/null || true
  fi
  if [[ -e "$mu" || -L "$mu" || -e "$data_in_box" || -L "$data_in_box" ]]; then
    status=1
  fi
  return "$status"
}

on_exit() {
  local status=$?
  trap - EXIT INT TERM
  set +e
  if ! cleanup_artifacts; then
    printf 'Boot option probe cleanup failed; reconcile the site before retrying.\n' >&2
    exit 2
  fi
  exit "$status"
}
trap on_exit EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

cat <<'PHP' | sed "s/__PROBE_RUN_ID__/$run_id/g" > "$mu_stage"
<?php
/**
 * Temporary boot option probe; installed and removed by run-boot-option-probe.sh.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

if ( 'local' !== wp_get_environment_type() ) {
	return;
}

$xnetvn_boot_probe_run_id = '__PROBE_RUN_ID__';
$xnetvn_boot_probe_tag    = isset( $_SERVER['HTTP_X_AGENT_HUB_PROBE'] ) && is_string( $_SERVER['HTTP_X_AGENT_HUB_PROBE'] ) ? $_SERVER['HTTP_X_AGENT_HUB_PROBE'] : '';
if ( 1 !== preg_match( '/\A([0-9a-f]{16}):(front|rest):([1-9]|10)\z/', $xnetvn_boot_probe_tag, $xnetvn_boot_probe_match ) || $xnetvn_boot_probe_match[1] !== $xnetvn_boot_probe_run_id ) {
	return;
}

global $wpdb;
$xnetvn_boot_probe_options = isset( $wpdb->options ) && is_string( $wpdb->options ) ? $wpdb->options : '';
$GLOBALS['xnetvn_boot_option_probe_state'] = array(
	'run_id'                       => $xnetvn_boot_probe_run_id,
	'tag'                          => $xnetvn_boot_probe_tag,
	'kind'                         => $xnetvn_boot_probe_match[2],
	'seq'                          => (int) $xnetvn_boot_probe_match[3],
	'total_sql_queries'            => 0,
	'total_option_table_queries'   => 0,
	'alloptions_queries'           => 0,
	'options'                      => array(
		'xnetvn_agent_hub_wp_db_version'     => 0,
		'xnetvn_agent_hub_wp_settings'       => 0,
		'xnetvn_agent_hub_wp_pepper'         => 0,
		'xnetvn_agent_hub_wp_migration_lock' => 0,
	),
	'named_option_reads'           => 0,
	'named_option_confirm_queries' => 0,
	'other_option_read_queries'    => 0,
	'other_option_write_queries'   => 0,
	'other_option_names'           => array(),
);

add_filter(
	'query',
	static function ( $query ) use ( $xnetvn_boot_probe_options ) {
		if ( ! is_string( $query ) ) {
			return $query;
		}
		$xnetvn_boot_probe_state = &$GLOBALS['xnetvn_boot_option_probe_state'];
		++$xnetvn_boot_probe_state['total_sql_queries'];
		if ( '' === $xnetvn_boot_probe_options ) {
			return $query;
		}
		$xnetvn_boot_probe_table = preg_quote( $xnetvn_boot_probe_options, '~' );
		if ( 1 !== preg_match( '~(?<![A-Za-z0-9_])`?' . $xnetvn_boot_probe_table . '`?(?![A-Za-z0-9_])~i', $query ) ) {
			return $query;
		}
		++$xnetvn_boot_probe_state['total_option_table_queries'];
		$xnetvn_boot_probe_trimmed = ltrim( $query );
		$xnetvn_boot_probe_select  = 1 === preg_match( '/\ASELECT\b/i', $xnetvn_boot_probe_trimmed );
		foreach ( array_keys( $xnetvn_boot_probe_state['options'] ) as $xnetvn_boot_probe_name ) {
			if ( 1 === preg_match( '~\boption_name\s*=\s*\'' . preg_quote( $xnetvn_boot_probe_name, '~' ) . '\'~i', $query ) ) {
				++$xnetvn_boot_probe_state['options'][ $xnetvn_boot_probe_name ];
				if ( $xnetvn_boot_probe_select ) {
					++$xnetvn_boot_probe_state['named_option_reads'];
					if ( 1 === preg_match( '/\bCOUNT\s*\(/i', $query ) ) {
						++$xnetvn_boot_probe_state['named_option_confirm_queries'];
					}
				}
				return $query;
			}
		}
		if ( $xnetvn_boot_probe_select && 1 === preg_match( '/\bautoload\b/i', $query ) ) {
			++$xnetvn_boot_probe_state['alloptions_queries'];
			return $query;
		}
		if ( $xnetvn_boot_probe_select ) {
			++$xnetvn_boot_probe_state['other_option_read_queries'];
			if ( 1 === preg_match( '~\boption_name\s*=\s*\'([A-Za-z0-9_:-]{1,64})\'~i', $query, $xnetvn_boot_probe_match ) ) {
				$xnetvn_boot_probe_other = $xnetvn_boot_probe_match[1];
				$xnetvn_boot_probe_state['other_option_names'][ $xnetvn_boot_probe_other ] = ( $xnetvn_boot_probe_state['other_option_names'][ $xnetvn_boot_probe_other ] ?? 0 ) + 1;
			}
			return $query;
		}
		if ( 1 === preg_match( '/\A(?:INSERT|UPDATE|DELETE|REPLACE)\b/i', $xnetvn_boot_probe_trimmed ) ) {
			++$xnetvn_boot_probe_state['other_option_write_queries'];
		}
		return $query;
	},
	0,
	1
);

register_shutdown_function(
	static function () {
		if ( ! isset( $GLOBALS['xnetvn_boot_option_probe_state'] ) || ! is_array( $GLOBALS['xnetvn_boot_option_probe_state'] ) ) {
			return;
		}
		$xnetvn_boot_probe_record                          = $GLOBALS['xnetvn_boot_option_probe_state'];
		$xnetvn_boot_probe_record['http_status']           = function_exists( 'http_response_code' ) ? (int) http_response_code() : 0;
		$xnetvn_boot_probe_record['php']                   = PHP_VERSION;
		$xnetvn_boot_probe_record['wordpress']             = get_bloginfo( 'version' );
		$xnetvn_boot_probe_record['external_object_cache'] = wp_using_ext_object_cache();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary owned probe record in the disposable lab.
		file_put_contents( WP_CONTENT_DIR . '/xnetvn-boot-option-probe-data.jsonl', wp_json_encode( $xnetvn_boot_probe_record ) . "\n", FILE_APPEND | LOCK_EX );
	}
);
PHP

php -l "$mu_stage" >/dev/null || { printf 'The boot option probe MU-plugin did not lint.\n' >&2; exit 2; }
cp -- "$mu_stage" "$mu"

for kind in front rest; do
  if [[ "$kind" == 'front' ]]; then
    probe_path='/'
  else
    probe_path='/wp-json/'
  fi
  for seq in $(seq 1 10); do
    code="$(curl --silent --show-error --insecure --noproxy '*' --connect-timeout 5 --max-time 15 --max-redirs 0 --output /dev/null --write-out '%{http_code}' --header "X-Agent-Hub-Probe: ${run_id}:${kind}:${seq}" "https://${site_alias}${probe_path}")" || { printf 'Probe request %s-%s failed.\n' "$kind" "$seq" >&2; exit 1; }
    [[ "$code" == '200' ]] || { printf 'Probe request %s-%s returned HTTP %s.\n' "$kind" "$seq" "$code" >&2; exit 1; }
  done
done

[[ -f "$data_in_box" ]] || { printf 'The probe JSONL record file is missing.\n' >&2; exit 2; }

savequeries_after="$(read_savequeries_state)" || { printf 'Could not re-read the SAVEQUERIES state.\n' >&2; exit 2; }
[[ "$savequeries_after" == 'disabled' ]] || { printf 'SAVEQUERIES was left enabled by the probe.\n' >&2; exit 2; }

plugin_enabled="$(bash /work/infra/remote/run-wp.sh "$site" --url="https://$site_alias" eval 'try { echo class_exists( "\\XNetVN\\AgentHubWP\\Persistence\\WpSiteSettings" ) ? ( ( new \\XNetVN\\AgentHubWP\\Persistence\\WpSiteSettings() )->get( "enabled" ) ? "true" : "false" ) : "unavailable"; } catch ( \\Throwable $e ) { echo "unreadable"; }')" || { printf 'Could not read the plugin enabled setting.\n' >&2; exit 2; }

revision="${XNETVN_REVISION:-unavailable}"
if [[ "$revision" == 'unavailable' ]] && git -C /work rev-parse HEAD >/dev/null 2>&1; then
  revision="$(git -C /work rev-parse HEAD)"
fi
probe_script_sha256="$(sha256sum /work/infra/remote/run-boot-option-probe.sh 2>/dev/null | awk '{print $1}')"

export XNETVN_PROBE_SITE="$site"
export XNETVN_PROBE_RUN_ID="$run_id"
export XNETVN_PROBE_REVISION="$revision"
export XNETVN_PROBE_DATA="$data_in_box"
export XNETVN_PROBE_OUTPUT="$output_file"
export XNETVN_PROBE_SAVEQUERIES_BEFORE="$savequeries_before"
export XNETVN_PROBE_SAVEQUERIES_AFTER="$savequeries_after"
export XNETVN_PROBE_PLUGIN_ENABLED="$plugin_enabled"
export XNETVN_PROBE_MU_PLUGINS_BEFORE="$mu_plugins_before"
export XNETVN_PROBE_SCRIPT_SHA256="$probe_script_sha256"

php -r '
$data_file = getenv( "XNETVN_PROBE_DATA" );
$run_id    = getenv( "XNETVN_PROBE_RUN_ID" );
$lines     = is_file( $data_file ) ? file( $data_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : array();
$by_tag    = array();
$expected  = array();
for ( $i = 1; $i <= 10; ++$i ) {
	$expected[ "front-" . $i ] = true;
	$expected[ "rest-" . $i ]  = true;
}
foreach ( $lines as $line ) {
	$record = json_decode( $line, true );
	if ( ! is_array( $record ) || ! isset( $record["tag"], $record["run_id"] ) || ! is_string( $record["tag"] ) || ! is_string( $record["run_id"] ) ) {
		fwrite( STDERR, "Malformed probe record.\n" );
		exit( 2 );
	}
	if ( $record["run_id"] !== $run_id ) {
		fwrite( STDERR, "Foreign probe record.\n" );
		exit( 2 );
	}
	$parts = explode( ":", $record["tag"] );
	if ( count( $parts ) !== 3 || $parts[0] !== $run_id || ! isset( $expected[ $parts[1] . "-" . $parts[2] ] ) ) {
		fwrite( STDERR, "Unexpected probe tag.\n" );
		exit( 2 );
	}
	$short = $parts[1] . "-" . $parts[2];
	if ( isset( $by_tag[ $short ] ) ) {
		fwrite( STDERR, "Duplicate probe record.\n" );
		exit( 2 );
	}
	$by_tag[ $short ] = $record;
}
if ( count( $by_tag ) !== 20 ) {
	fwrite( STDERR, "Expected 20 probe records, found " . count( $by_tag ) . ".\n" );
	exit( 2 );
}
$named  = array( "xnetvn_agent_hub_wp_db_version", "xnetvn_agent_hub_wp_settings", "xnetvn_agent_hub_wp_pepper", "xnetvn_agent_hub_wp_migration_lock" );
$metric = array( "total_sql_queries", "total_option_table_queries", "alloptions_queries", "named_option_reads", "named_option_confirm_queries", "other_option_read_queries", "other_option_write_queries" );
$groups = array( "front" => array(), "rest" => array() );
$requests = array();
$totals_named = array_fill_keys( $named, 0 );
$totals_other_names = array();
$total_queries = 0;
$total_options = 0;
foreach ( array( "front", "rest" ) as $kind ) {
	for ( $seq = 1; $seq <= 10; ++$seq ) {
		$tag    = $run_id . ":" . $kind . ":" . $seq;
		$short  = $kind . "-" . $seq;
		$record = $by_tag[ $short ];
		if ( 200 !== (int) ( $record["http_status"] ?? 0 ) ) {
			fwrite( STDERR, "Probe request " . $short . " did not return HTTP 200.\n" );
			exit( 2 );
		}
		$options = array();
		foreach ( $named as $name ) {
			$options[ $name ] = isset( $record["options"] ) && is_array( $record["options"] ) && isset( $record["options"][ $name ] ) ? (int) $record["options"][ $name ] : 0;
			$totals_named[ $name ] += $options[ $name ];
		}
		$other_names = isset( $record["other_option_names"] ) && is_array( $record["other_option_names"] ) ? $record["other_option_names"] : array();
		foreach ( $other_names as $name => $count ) {
			if ( is_string( $name ) && 1 === preg_match( "/\\A[A-Za-z0-9_:-]{1,64}\\z/", $name ) && is_int( $count ) ) {
				$totals_other_names[ $name ] = ( $totals_other_names[ $name ] ?? 0 ) + $count;
			}
		}
		$row = array(
			"kind"                         => $kind,
			"seq"                          => $seq,
			"tag"                          => $tag,
			"http_status"                  => (int) $record["http_status"],
			"total_sql_queries"            => (int) ( $record["total_sql_queries"] ?? 0 ),
			"total_option_table_queries"   => (int) ( $record["total_option_table_queries"] ?? 0 ),
			"alloptions_queries"           => (int) ( $record["alloptions_queries"] ?? 0 ),
			"options"                      => $options,
			"named_option_reads"           => (int) ( $record["named_option_reads"] ?? 0 ),
			"named_option_confirm_queries" => (int) ( $record["named_option_confirm_queries"] ?? 0 ),
			"other_option_read_queries"    => (int) ( $record["other_option_read_queries"] ?? 0 ),
			"other_option_write_queries"   => (int) ( $record["other_option_write_queries"] ?? 0 ),
			"other_option_names"           => $other_names,
			"php"                          => $record["php"] ?? null,
			"wordpress"                    => $record["wordpress"] ?? null,
			"external_object_cache"        => (bool) ( $record["external_object_cache"] ?? false ),
		);
		$requests[]      = $row;
		$groups[ $kind ][] = $row;
		$total_queries  += $row["total_sql_queries"];
		$total_options  += $row["total_option_table_queries"];
	}
}
$stats = static function ( array $values ): array {
	sort( $values, SORT_NUMERIC );
	$count  = count( $values );
	$median = 0.0;
	if ( $count > 0 ) {
		$median = 0 === $count % 2 ? ( $values[ $count / 2 - 1 ] + $values[ $count / 2 ] ) / 2 : $values[ (int) floor( $count / 2 ) ];
	}
	return array(
		"min"    => $count > 0 ? $values[0] : 0,
		"median" => $median,
		"max"    => $count > 0 ? $values[ $count - 1 ] : 0,
		"mean"   => $count > 0 ? round( array_sum( $values ) / $count, 2 ) : 0,
		"sum"    => array_sum( $values ),
	);
};
$summary = array();
foreach ( $groups as $kind => $rows ) {
	$summary[ $kind ] = array();
	foreach ( $metric as $name ) {
		$summary[ $kind ][ $name ] = $stats( array_map( static fn( array $row ): int => (int) $row[ $name ], $rows ) );
	}
	foreach ( $named as $name ) {
		$summary[ $kind ][ "option_" . $name ] = $stats( array_map( static fn( array $row ): int => (int) $row["options"][ $name ], $rows ) );
	}
}
$mu_before = trim( (string) getenv( "XNETVN_PROBE_MU_PLUGINS_BEFORE" ) );
$output    = array(
	"site"                => getenv( "XNETVN_PROBE_SITE" ),
	"run_id"              => $run_id,
	"generated_at"        => gmdate( "Y-m-d\\TH:i:s\\Z" ),
	"method"              => "temporary MU-plugin query filter; SAVEQUERIES not enabled; queries before MU-plugin load are outside the filter window",
	"revision"            => getenv( "XNETVN_PROBE_REVISION" ),
	"probe_script_sha256" => getenv( "XNETVN_PROBE_SCRIPT_SHA256" ),
	"environment"         => array(
		"wordpress"             => $requests[0]["wordpress"] ?? null,
		"php"                   => $requests[0]["php"] ?? null,
		"external_object_cache" => (bool) ( $requests[0]["external_object_cache"] ?? false ),
		"plugin_enabled"        => getenv( "XNETVN_PROBE_PLUGIN_ENABLED" ),
		"savequeries"           => array(
			"before" => getenv( "XNETVN_PROBE_SAVEQUERIES_BEFORE" ),
			"after"  => getenv( "XNETVN_PROBE_SAVEQUERIES_AFTER" ),
		),
		"mu_plugins_before"     => "" === $mu_before ? array() : array_values( array_filter( explode( "\n", $mu_before ), static fn( string $value ): bool => "" !== $value ) ),
	),
	"requests"            => $requests,
	"summary"             => $summary,
	"totals"              => array(
		"request_count"                => count( $requests ),
		"total_sql_queries"            => $total_queries,
		"total_option_table_queries"   => $total_options,
		"options"                      => $totals_named,
		"other_option_names"           => $totals_other_names,
	),
);
$encoded = json_encode( $output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
if ( false === $encoded ) {
	fwrite( STDERR, "Could not encode the probe output.\n" );
	exit( 2 );
}
$temp_output = getenv( "XNETVN_PROBE_OUTPUT" ) . ".tmp";
if ( false === file_put_contents( $temp_output, $encoded . "\n" ) || ! rename( $temp_output, getenv( "XNETVN_PROBE_OUTPUT" ) ) ) {
	fwrite( STDERR, "Could not write the probe output.\n" );
	exit( 2 );
}
'

cleanup_result='ok'
if ! cleanup_artifacts; then
  cleanup_result='failed'
fi
mu_absent='false'
data_absent='false'
[[ ! -e "$mu" && ! -L "$mu" ]] && mu_absent='true'
[[ ! -e "$data_in_box" && ! -L "$data_in_box" ]] && data_absent='true'
export XNETVN_PROBE_CLEANUP_STATUS="$cleanup_result"
export XNETVN_PROBE_MU_ABSENT="$mu_absent"
export XNETVN_PROBE_DATA_ABSENT="$data_absent"
export XNETVN_PROBE_EXPECTED_OUTPUT="$output_file"

php -r '
$path = getenv( "XNETVN_PROBE_EXPECTED_OUTPUT" );
$decoded = json_decode( (string) file_get_contents( $path ), true );
if ( ! is_array( $decoded ) ) {
	exit( 2 );
}
$decoded["cleanup"] = array(
	"status"             => getenv( "XNETVN_PROBE_CLEANUP_STATUS" ),
	"mu_plugin_removed"  => "true" === getenv( "XNETVN_PROBE_MU_ABSENT" ),
	"data_jsonl_removed" => "true" === getenv( "XNETVN_PROBE_DATA_ABSENT" ),
	"verified"           => "true" === getenv( "XNETVN_PROBE_MU_ABSENT" ) && "true" === getenv( "XNETVN_PROBE_DATA_ABSENT" ),
);
file_put_contents( $path, json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
' || { printf 'Could not record the probe cleanup result.\n' >&2; exit 2; }
trap - EXIT INT TERM
if [[ "$cleanup_result" != 'ok' || "$mu_absent" != 'true' || "$data_absent" != 'true' ]]; then
  printf 'Boot option probe cleanup failed; reconcile the site before retrying.\n' >&2
  exit 2
fi
printf 'Boot option probe complete for %s: %s\n' "$site" "$output_file"
