#!/usr/bin/env bash
# WP-CLI behaviour checks while the stored plugin settings cannot be read.
#
# Usage: run-stdio-corrupt-settings.sh <wp69|wp71>
# Runs only inside the toolbox (XNETVN_RTL=1).
#
# Replaces the settings option of one lab site with three corrupt values, runs
# real wp processes, then restores and compares the original option. The saved
# copy is deleted only after both succeed. The result line is printed last, so
# output without it always means that the run is not valid evidence.
# Exit codes: 0 pass, 1 fail, 2 setup or restore failure.
# PHP code is passed to wp eval in single quotes on purpose.
# shellcheck disable=SC2016
set -euo pipefail
umask 077
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
cd /work || exit 2
site="${1:-}"
case "$site" in
  wp69) site_alias="${RTL_ALIAS_WP69:-}" ;;
  wp71) site_alias="${RTL_ALIAS_WP71:-}" ;;
  *) printf 'Usage: run-stdio-corrupt-settings.sh <wp69|wp71>\n' >&2; exit 2 ;;
esac
[[ -n "$site_alias" ]] || { printf 'Site alias is missing.\n' >&2; exit 2; }
[[ -d "/sites/$site/wp-content" ]] || { printf 'Site content directory is unavailable.\n' >&2; exit 2; }

readonly option_name='xnetvn_agent_hub_wp_settings'
readonly refusal='Agent Hub settings are unavailable, so the MCP server was not started. Repair the stored settings, then run this command again.'
readonly base_dir='/work/.local/stdio-corrupt-settings'
[[ ! -L "$base_dir" ]] || { printf 'The work directory must not be a link.\n' >&2; exit 2; }
mkdir -p "$base_dir" || exit 2
exec 9> "$base_dir/$site.lock" || exit 2
flock -n 9 || { printf 'Another run holds the lock for %s.\n' "$site" >&2; exit 2; }

# A directory left by an earlier run can hold the only copy of the original settings.
kept="$(compgen -G "$base_dir/$site.run-*" || true)"
if [[ -n "$kept" ]]; then
  printf 'An earlier run left saved settings; reconcile them by hand first:\n%s\n' "$kept" >&2
  exit 2
fi
temp_dir="$(mktemp -d "$base_dir/$site.run-XXXXXX")" || exit 2
trap 'rm -rf -- "$temp_dir"; exit 2' EXIT
trap 'exit 2' INT TERM

fail_setup() {
  printf '%s\n' "$1" >&2
  exit 2
}

# Plain commands load the plugin; safe commands stay usable while its settings are corrupt.
run_wp() {
  bash /work/infra/remote/run-wp.sh "$site" "$@"
}
run_safe() {
  run_wp --skip-plugins=xnetvn-agent-hub-wp "$@" < /dev/null
}

read_settings() {
  run_safe eval 'echo wp_json_encode(get_option("xnetvn_agent_hub_wp_settings", null));' 2>/dev/null
}
read_autoload() {
  run_safe eval 'global $wpdb; echo (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM %i WHERE option_name = %s", $wpdb->options, "xnetvn_agent_hub_wp_settings" ) );' 2>/dev/null
}
audit_total() {
  run_safe eval 'global $wpdb; $count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $wpdb->prefix . "xnetvn_agent_hub_wp_audit" ) ); echo null === $count ? "unavailable" : (int) $count;' 2>/dev/null
}
# Write one JSON value from a file and confirm it with a fresh read.
write_settings() {
  XNETVN_SETTINGS_FILE="$1" run_safe eval '$value = json_decode( file_get_contents( getenv( "XNETVN_SETTINGS_FILE" ) ), true, 512, JSON_THROW_ON_ERROR ); update_option( "xnetvn_agent_hub_wp_settings", $value ); wp_cache_delete( "alloptions", "options" ); wp_cache_delete( "xnetvn_agent_hub_wp_settings", "options" ); exit( get_option( "xnetvn_agent_hub_wp_settings", null ) === $value ? 0 : 1 );' > /dev/null 2>&1
}

settings_before="$temp_dir/settings.before.json"
autoload_before="$temp_dir/autoload.before"
read_settings > "$settings_before" || fail_setup 'Could not save the settings option.'
[[ -s "$settings_before" ]] || fail_setup 'Could not save the settings option.'
option_absent=0
[[ "$(< "$settings_before")" != 'null' ]] || option_absent=1
if [[ "$option_absent" -eq 0 ]]; then
  read_autoload > "$autoload_before" || fail_setup 'Could not save the autoload flag.'
  [[ -s "$autoload_before" ]] || fail_setup 'Could not save the autoload flag.'
fi
chmod 600 "$temp_dir"/*
[[ "$(audit_total)" =~ ^[0-9]+$ ]] || fail_setup 'Could not read the audit row count.'

restore_settings() {
  if [[ "$option_absent" -eq 1 ]]; then
    run_safe option delete "$option_name" > /dev/null 2>&1 || return 1
  else
    write_settings "$settings_before" || return 1
    if [[ "$(read_autoload)" != "$(< "$autoload_before")" ]]; then
      XNETVN_AUTOLOAD="$(< "$autoload_before")" run_safe eval 'global $wpdb; $wpdb->update( $wpdb->options, array( "autoload" => getenv( "XNETVN_AUTOLOAD" ) ), array( "option_name" => "xnetvn_agent_hub_wp_settings" ) ); wp_cache_delete( "alloptions", "options" );' > /dev/null 2>&1 || return 1
    fi
    [[ "$(read_autoload)" == "$(< "$autoload_before")" ]] || return 1
  fi
  read_settings > "$temp_dir/settings.after.json" || return 1
  cmp -s "$settings_before" "$temp_dir/settings.after.json"
}

# A signal can arrive while a check has redirected its output, so keep the real streams.
exec 3>&1 4>&2
outcome=''
finish() {
  trap - EXIT
  trap '' INT TERM
  exec 1>&3 2>&4
  set +e
  if ! restore_settings; then
    printf 'Restore failed on %s; the site may still hold a corrupt value. The original settings are kept in:\n%s\n' "$site" "$settings_before" >&2
    exit 2
  fi
  rm -rf -- "$temp_dir"
  case "$outcome" in
    pass) printf 'result=pass\n'; exit 0 ;;
    fail) printf 'result=fail\n'; exit 1 ;;
    *) printf 'The run stopped early; the original settings are restored.\n' >&2; exit 2 ;;
  esac
}
trap finish EXIT

failures=0
report() {
  local value="$1" label="$2" code="$3" verdict="$4"
  [[ "$verdict" == 'pass' ]] || failures=$((failures + 1))
  printf '%s | %s | exit=%s | %s\n' "$value" "$label" "$code" "$verdict"
}
clean_output() {
  ! grep -qE 'PHP Fatal|StorageException' "$temp_dir/stdout" "$temp_dir/stderr"
}
check_command() {
  local value="$1" code=0 verdict='fail'
  shift
  run_wp "$@" < /dev/null > "$temp_dir/stdout" 2> "$temp_dir/stderr" || code=$?
  if [[ "$code" -eq 0 ]] && clean_output; then verdict='pass'; fi
  report "$value" "$*" "$code" "$verdict"
}
check_serve() {
  local value="$1" code=0 verdict='fail' before after
  before="$(audit_total)" || fail_setup 'Could not read the audit row count.'
  timeout 60 bash /work/infra/remote/run-wp.sh "$site" mcp-adapter serve --server=xnetvn-agent-hub-wp \
    < "$temp_dir/requests.jsonl" > "$temp_dir/stdout" 2> "$temp_dir/stderr" || code=$?
  after="$(audit_total)" || fail_setup 'Could not read the audit row count.'
  if [[ "$code" -eq 1 && ! -s "$temp_dir/stdout" && "$before" =~ ^[0-9]+$ && "$before" == "$after" ]] \
    && grep -qF "$refusal" "$temp_dir/stderr" && clean_output; then
    verdict='pass'
  fi
  report "$value" 'mcp-adapter serve --server=xnetvn-agent-hub-wp' "$code" "$verdict"
}
corrupt() {
  printf '%s' "$1" > "$temp_dir/corrupt.json"
  write_settings "$temp_dir/corrupt.json" || fail_setup 'Could not write a corrupt value.'
}

printf '%s\n' \
  '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"stdio-corrupt-settings","version":"1.0"}}}' \
  '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"xnetvn-get-site-info","arguments":{}}}' \
  > "$temp_dir/requests.jsonl"

for entry in 'broken="broken"' 'unknown-field={"not_a_setting":true}' 'wrong-type={"enabled":"yes"}'; do
  name="${entry%%=*}"
  corrupt "${entry#*=}"
  check_command "$name" option get siteurl
  check_command "$name" plugin list --field=name
  check_command "$name" cron event list --format=count
  check_serve "$name"
done
# This command replaces the option, so it runs last on a freshly written value.
corrupt '"broken"'
check_command broken option update "$option_name" '{"enabled":false}' --format=json

outcome='pass'
[[ "$failures" -eq 0 ]] || outcome='fail'
