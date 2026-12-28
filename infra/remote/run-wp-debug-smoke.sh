#!/usr/bin/env bash
# WP_DEBUG smoke checks for one lab site.
#
# Usage: run-wp-debug-smoke.sh <wp69|wp71>
# Runs inside the toolbox (XNETVN_RTL=1). Temporarily enables WP_DEBUG with a
# saved-state restore trap, checks front page, an owned post, an authenticated
# admin page, REST with and without rights on the MCP route, and due cron
# events. Counts only new debug.log bytes matching plugin slug or Fatal error.
# Writes /work/.local/wp-debug-smoke/<site>.json and removes run-owned data.
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
cd /work
site="${1:-}"
case "$site" in
  wp69) site_alias="${RTL_ALIAS_WP69:-}" ;;
  wp71) site_alias="${RTL_ALIAS_WP71:-}" ;;
  *) printf 'Usage: run-wp-debug-smoke.sh <wp69|wp71>\n' >&2; exit 2 ;;
esac
[[ -n "$site_alias" ]] || { printf 'Site alias is missing.\n' >&2; exit 2; }
site_path="/sites/$site"
[[ -d "$site_path/wp-content" ]] || { printf 'Site content directory is unavailable.\n' >&2; exit 2; }

output_dir='/work/.local/wp-debug-smoke'
work_dir="/work/.local/wp-debug-smoke-work-$site-$$"
mkdir -p "$output_dir" "$work_dir"
chmod 0700 "$work_dir"
[[ ! -L "$output_dir" && ! -L "$work_dir" ]] || { printf 'WP debug smoke paths must not be links.\n' >&2; exit 2; }

# The synced /work copy has no git history; the host branch HEAD is passed in
# XNETVN_REVISION or written to /work/.local/sync-revision after each sync.
revision="${XNETVN_REVISION:-}"
if [[ ! "$revision" =~ ^[0-9a-f]{40}$ ]]; then
  if [[ -f /work/.local/sync-revision && ! -L /work/.local/sync-revision ]]; then
    sync_stamp="$(tr -d '[:space:]' < /work/.local/sync-revision 2>/dev/null || true)"
    if [[ "$sync_stamp" =~ ^[0-9a-f]{40}$ ]]; then
      revision="$sync_stamp"
    fi
  fi
fi
if [[ ! "$revision" =~ ^[0-9a-f]{40}$ ]]; then
  if git -C /work rev-parse HEAD >/dev/null 2>&1; then
    revision="$(git -C /work rev-parse HEAD)"
  else
    revision='unavailable'
  fi
fi

run_wp() {
  bash /work/infra/remote/run-wp.sh "$site" --url="https://$site_alias" "$@"
}

read_constant_state() {
  local name="$1"
  P13_CONST_NAME="$name" run_wp eval 'echo defined(getenv("P13_CONST_NAME")) ? ((int) constant(getenv("P13_CONST_NAME")) ? "1" : "0") : "undefined";' 2>/dev/null | tr -d '[:space:]'
}

original_debug="$(read_constant_state WP_DEBUG)"
case "$original_debug" in
  0|1|undefined) ;;
  *) printf 'Could not read the WP_DEBUG state.\n' >&2; exit 2 ;;
esac

restore_constant() {
  local name="$1" state="$2"
  if [[ "$state" == 'undefined' ]]; then
    run_wp config delete "$name" >/dev/null 2>&1 || true
  elif [[ "$state" == '1' ]]; then
    run_wp config set "$name" true --raw >/dev/null 2>&1 || true
  elif [[ "$state" == '0' ]]; then
    run_wp config set "$name" false --raw >/dev/null 2>&1 || true
  fi
}

owned_post=''
auth_file="$work_dir/auth.json"
token_file="$work_dir/session-token"
log_file="$site_path/wp-content/debug.log"
offset=0
[[ -f "$log_file" ]] && offset="$(stat -c %s "$log_file")"

cleanup() {
  local status=$? cleanup_status=0
  trap - EXIT INT TERM
  set +e
  if [[ -n "${admin_id:-}" && -f "$token_file" ]]; then
    P13_TOKEN_FILE="$token_file" P13_ADMIN_ID="$admin_id" \
      bash /work/infra/remote/run-wp.sh "$site" --url="https://$site_alias" eval \
      'if (is_file(getenv("P13_TOKEN_FILE"))) { WP_Session_Tokens::get_instance((int) getenv("P13_ADMIN_ID"))->destroy(trim(file_get_contents(getenv("P13_TOKEN_FILE")))); }' \
      >/dev/null 2>&1 || cleanup_status=1
  fi
  if [[ -n "${owned_post:-}" ]]; then
    run_wp post delete "$owned_post" --force >/dev/null 2>&1 || cleanup_status=1
  fi
  restore_constant WP_DEBUG "$original_debug"
  local restored
  restored="$(read_constant_state WP_DEBUG)"
  if [[ "$restored" != "$original_debug" ]]; then
    cleanup_status=1
  fi
  rm -rf -- "$work_dir" 2>/dev/null || true
  if [[ "$cleanup_status" -ne 0 ]]; then
    printf 'WP debug smoke cleanup failed; reconcile WP_DEBUG and the owned post.\n' >&2
    exit 2
  fi
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

if [[ "$original_debug" != '1' ]]; then
  run_wp config set WP_DEBUG true --raw >/dev/null
fi
wp_debug="$(run_wp eval 'echo (int) WP_DEBUG;' 2>/dev/null | tr -d '[:space:]')"
[[ "$wp_debug" == '1' ]] || { printf 'WP_DEBUG could not be enabled.\n' >&2; exit 2; }
wp_debug_log="$(run_wp eval 'echo defined("WP_DEBUG_LOG") && WP_DEBUG_LOG ? 1 : 0;' 2>/dev/null | tr -d '[:space:]')"
[[ "$wp_debug_log" == '1' ]] || { printf 'WP_DEBUG_LOG is unavailable for the offset log check.\n' >&2; exit 2; }

wordpress_version="$(run_wp core version 2>/dev/null | tr -d '[:space:]')"
php_version="$(run_wp eval 'echo PHP_VERSION;' 2>/dev/null | tr -d '[:space:]')"
adapter_version="$(run_wp plugin get mcp-adapter --field=version 2>/dev/null | tr -d '[:space:]')"

owned_post="$(run_wp post create --post_type=post --post_status=publish --post_title='P13 WP debug smoke owned post' --post_content='Disposable smoke content' --porcelain 2>/dev/null | tr -d '[:space:]')"
[[ "$owned_post" =~ ^[0-9]+$ ]] || { owned_post=''; printf 'Could not create the owned smoke post.\n' >&2; exit 2; }
post_url="$(run_wp eval "echo get_permalink($owned_post);" 2>/dev/null | tr -d '\r\n')"
[[ "$post_url" == https://* ]] || { printf 'Owned post permalink is unavailable.\n' >&2; exit 2; }

admin_id="$(run_wp user list --role=administrator --number=1 --field=ID 2>/dev/null | head -n 1 | tr -d '[:space:]')"
[[ "$admin_id" =~ ^[0-9]+$ ]] || { printf 'Administrator identity is unavailable.\n' >&2; exit 2; }
P13_ADMIN_ID="$admin_id" bash /work/infra/remote/run-wp.sh "$site" --url="https://$site_alias" eval '
  $id = (int) getenv("P13_ADMIN_ID");
  wp_set_current_user($id);
  $sessions = WP_Session_Tokens::get_instance($id);
  $expiration = time() + 600;
  $token = $sessions->create($expiration);
  $logged_in = wp_generate_auth_cookie($id, $expiration, "logged_in", $token);
  $secure = wp_generate_auth_cookie($id, $expiration, "secure_auth", $token);
  $_COOKIE[LOGGED_IN_COOKIE] = $logged_in;
  $nonce = wp_create_nonce("wp_rest");
  echo wp_json_encode(array(
    "logged_in_cookie" => LOGGED_IN_COOKIE . "=" . $logged_in,
    "secure_cookie" => SECURE_AUTH_COOKIE . "=" . $secure,
    "nonce" => $nonce,
    "token" => $token,
  ));
' > "$auth_file" 2>/dev/null
chmod 0600 "$auth_file"
admin_cookie="$(python3 - "$auth_file" <<'PY'
import json
import sys
data = json.load(open(sys.argv[1], encoding='utf-8'))
print(data['logged_in_cookie'] + '; ' + data['secure_cookie'])
PY
)"
rest_nonce="$(python3 - "$auth_file" <<'PY'
import json
import sys
print(json.load(open(sys.argv[1], encoding='utf-8'))['nonce'])
PY
)"
python3 - "$auth_file" "$token_file" <<'PY'
import json
import sys
data = json.load(open(sys.argv[1], encoding='utf-8'))
with open(sys.argv[2], 'w', encoding='utf-8') as handle:
    handle.write(data['token'])
PY
chmod 0600 "$token_file"
rm -f -- "$auth_file"
[[ -n "$admin_cookie" && -n "$rest_nonce" ]] || { printf 'Could not create the bounded admin session.\n' >&2; exit 2; }

curl_code() {
  local url="$1"
  shift
  curl --silent --insecure --noproxy '*' --connect-timeout 5 --max-time 20 --max-redirs 0 \
    --output /dev/null --write-out '%{http_code}' "$@" "$url" || true
}

front_code="$(curl_code "https://$site_alias/")"
post_code="$(curl_code "$post_url")"
admin_code="$(curl_code "https://$site_alias/wp-admin/" -H "Cookie: $admin_cookie")"
rest_rights_code="$(curl_code "https://$site_alias/wp-json/wp/v2/users/me" -H "Cookie: $admin_cookie" -H "X-WP-Nonce: $rest_nonce")"
rest_public_code="$(curl_code "https://$site_alias/wp-json/xnetvn-agent-hub-wp/mcp" \
  -X POST \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json' \
  -H 'MCP-Protocol-Version: 2026-07-28' \
  -H 'Mcp-Method: tools/list' \
  --data '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}')"

cron_exit=0
set +e
run_wp cron event run --due-now > "$work_dir/cron-run.log" 2>&1
cron_exit=$?
run_wp cron event list --fields=hook --format=csv > "$work_dir/cron-list.log" 2>&1
cron_list_exit=$?
set -e
cron_hooks="$(tail -n +2 "$work_dir/cron-list.log" | tr '\n' ',' | sed 's/,$//')"

new_log="$work_dir/new-debug.log"
after_offset=0
[[ -f "$log_file" ]] && after_offset="$(stat -c %s "$log_file")"
: > "$new_log"
if [[ "$after_offset" -gt "$offset" ]]; then
  tail -c "+$((offset + 1))" "$log_file" | head -c "$((after_offset - offset))" > "$new_log"
fi
plugin_log_lines="$(grep -ciE 'xnetvn|Fatal error' "$new_log" 2>/dev/null || true)"
plugin_log_lines="${plugin_log_lines//[[:space:]]/}"
[[ -n "$plugin_log_lines" ]] || plugin_log_lines=0

http_5xx=0
for code in "$front_code" "$post_code" "$admin_code" "$rest_rights_code" "$rest_public_code"; do
  if [[ -z "$code" || "$code" == '000' || ! "$code" =~ ^[0-9]{3}$ || "$code" -ge 500 ]]; then
    http_5xx=$(( http_5xx + 1 ))
  fi
done

checks=6
checks_passed=6
[[ "$front_code" == '200' ]] || checks_passed=$(( checks_passed - 1 ))
[[ "$post_code" == '200' ]] || checks_passed=$(( checks_passed - 1 ))
[[ "$admin_code" == '200' ]] || checks_passed=$(( checks_passed - 1 ))
[[ "$rest_rights_code" == '200' ]] || checks_passed=$(( checks_passed - 1 ))
case "$rest_public_code" in 200|401|403) ;; *) checks_passed=$(( checks_passed - 1 )) ;; esac
[[ "$cron_exit" -eq 0 && "$cron_list_exit" -eq 0 ]] || checks_passed=$(( checks_passed - 1 ))

XNETVN_SMOKE_SITE="$site" XNETVN_SMOKE_REVISION="$revision" XNETVN_SMOKE_WP="$wordpress_version" \
XNETVN_SMOKE_PHP="$php_version" XNETVN_SMOKE_ADAPTER="$adapter_version" XNETVN_SMOKE_DEBUG="$wp_debug" \
XNETVN_SMOKE_5XX="$http_5xx" XNETVN_SMOKE_LOGLINES="$plugin_log_lines" XNETVN_SMOKE_CHECKS="$checks" \
XNETVN_SMOKE_PASSED="$checks_passed" XNETVN_SMOKE_FRONT="$front_code" XNETVN_SMOKE_POST="$post_code" \
XNETVN_SMOKE_ADMIN="$admin_code" XNETVN_SMOKE_RIGHTS="$rest_rights_code" XNETVN_SMOKE_PUBLIC="$rest_public_code" \
XNETVN_SMOKE_CRON_EXIT="$cron_exit" XNETVN_SMOKE_CRON_HOOKS="$cron_hooks" \
XNETVN_SMOKE_OFFSET="$offset" XNETVN_SMOKE_AFTER="$after_offset" XNETVN_SMOKE_ORIGINAL="$original_debug" \
python3 - "$output_dir/$site.json" <<'PY'
import datetime
import json
import os
import sys

payload = {
    'site': os.environ['XNETVN_SMOKE_SITE'],
    'tested_commit': os.environ['XNETVN_SMOKE_REVISION'],
    'wordpress': os.environ['XNETVN_SMOKE_WP'],
    'php': os.environ['XNETVN_SMOKE_PHP'],
    'adapter': os.environ['XNETVN_SMOKE_ADAPTER'],
    'wp_debug': int(os.environ['XNETVN_SMOKE_DEBUG']),
    'wp_debug_before': os.environ['XNETVN_SMOKE_ORIGINAL'],
    'http_5xx': int(os.environ['XNETVN_SMOKE_5XX']),
    'plugin_log_lines': int(os.environ['XNETVN_SMOKE_LOGLINES']),
    'checks': int(os.environ['XNETVN_SMOKE_CHECKS']),
    'checks_passed': int(os.environ['XNETVN_SMOKE_PASSED']),
    'statuses': {
        'front': os.environ['XNETVN_SMOKE_FRONT'],
        'owned_post': os.environ['XNETVN_SMOKE_POST'],
        'admin': os.environ['XNETVN_SMOKE_ADMIN'],
        'rest_with_rights': os.environ['XNETVN_SMOKE_RIGHTS'],
        'rest_without_rights_mcp': os.environ['XNETVN_SMOKE_PUBLIC'],
    },
    'cron_exit': int(os.environ['XNETVN_SMOKE_CRON_EXIT']),
    'cron_hooks': os.environ['XNETVN_SMOKE_CRON_HOOKS'],
    'debug_log_bytes_before': int(os.environ['XNETVN_SMOKE_OFFSET']),
    'debug_log_bytes_after': int(os.environ['XNETVN_SMOKE_AFTER']),
    'checked_at': datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'),
}
with open(sys.argv[1], 'w', encoding='utf-8') as handle:
    json.dump(payload, handle, indent=2, sort_keys=True)
    handle.write('\n')
PY

printf 'WP_DEBUG smoke %s: wp_debug=%s http_5xx=%s plugin_log_lines=%s checks=%s/%s front=%s post=%s admin=%s rest_rights=%s rest_public=%s cron=%s\n' \
  "$site" "$wp_debug" "$http_5xx" "$plugin_log_lines" "$checks_passed" "$checks" "$front_code" "$post_code" \
  "$admin_code" "$rest_rights_code" "$rest_public_code" "$cron_exit"

if [[ "$http_5xx" -ne 0 || "$plugin_log_lines" -ne 0 || "$checks_passed" -ne "$checks" ]]; then
  printf 'WP_DEBUG smoke failed on %s.\n' "$site" >&2
  exit 1
fi
printf 'WP_DEBUG smoke passed on %s.\n' "$site"
