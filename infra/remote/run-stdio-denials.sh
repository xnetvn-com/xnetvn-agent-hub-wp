#!/usr/bin/env bash
# STDIO refusal shape and audit checks for one lab site.
#
# Usage: run-stdio-denials.sh <wp69|wp71>   (default wp69)
# Runs only inside the toolbox (XNETVN_RTL=1).
#
# Resolved serve command for the installed official MCP Adapter 0.7.4:
#   source: includes/Core/McpAdapter.php registers WP_CLI::add_command('mcp-adapter', McpCommand::class)
#           and includes/Cli/McpCommand.php defines serve(); the script resolves the
#           exact command name from the installed adapter at run time and fails
#           with exit 2 when no registration exists.
#   argv:   wp --allow-root --path=/sites/<site> --user=<owned-non-admin-login> mcp-adapter serve --server=xnetvn-agent-hub-wp
# A temporary site policy (tier_ceiling=read) makes xnetvn-create-post a policy
# refusal while its input is schema-invalid. The saved settings option and the
# owned user are restored/removed on exit.
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
cd /work
site="${1:-wp69}"
case "$site" in
  wp69) site_alias="${RTL_ALIAS_WP69:-}" ;;
  wp71) site_alias="${RTL_ALIAS_WP71:-}" ;;
  *) printf 'Usage: run-stdio-denials.sh <wp69|wp71>\n' >&2; exit 2 ;;
esac
[[ -n "$site_alias" ]] || { printf 'Site alias is missing.\n' >&2; exit 2; }
site_path="/sites/$site"
[[ -d "$site_path/wp-content" ]] || { printf 'Site content directory is unavailable.\n' >&2; exit 2; }
adapter_dir="$site_path/wp-content/plugins/mcp-adapter"

# Resolve the WP-CLI command name from the installed adapter registration.
command_name="$(python3 - "$adapter_dir" <<'PY'
import pathlib
import re
import sys

root = pathlib.Path(sys.argv[1])
for rel in ('includes/Core/McpAdapter.php', 'mcp-adapter.php'):
    path = root / rel
    if not path.is_file():
        continue
    text = path.read_text(encoding='utf-8', errors='replace')
    for match in re.finditer(r"WP_CLI::add_command\(\s*'([A-Za-z0-9_-]+)'", text):
        print(match.group(1))
        raise SystemExit(0)
raise SystemExit(2)
PY
)" || { printf 'No WP_CLI::add_command registration was found in the installed adapter.\n' >&2; exit 2; }
grep -q 'public function serve' "$adapter_dir/includes/Cli/McpCommand.php" 2>/dev/null || { printf 'The registered adapter command has no serve method.\n' >&2; exit 2; }
if command -v wp >/dev/null 2>&1; then :; else printf 'WP-CLI is unavailable.\n' >&2; exit 2; fi

work_dir='/work/.local/stdio-denials'
output_dir='/work/.local/stdio-denials'
mkdir -p "$work_dir"
[[ ! -L "$work_dir" ]] || { printf 'STDIO denial work directory must not be a link.\n' >&2; exit 2; }
run_id="$(php -r 'echo bin2hex( random_bytes( 6 ) );')"
[[ "$run_id" =~ ^[0-9a-f]{12}$ ]] || { printf 'Could not create a run identifier.\n' >&2; exit 2; }
temp_dir="$(mktemp -d "$work_dir/run-XXXXXX")"
trap 'rm -rf -- "$temp_dir" 2>/dev/null || true' EXIT
settings_before="$temp_dir/settings.before.json"

run_wp() {
  bash /work/infra/remote/run-wp.sh "$site" "$@"
}

adapter_version="$(run_wp plugin get mcp-adapter --field=version 2>/dev/null | tr -d '[:space:]')"
[[ -n "$adapter_version" ]] || { printf 'Could not read the installed adapter version.\n' >&2; exit 2; }

# Save the exact settings option, then enable a temporary read ceiling.
run_wp eval 'echo wp_json_encode(get_option("xnetvn_agent_hub_wp_settings", null));' > "$settings_before"
[[ -s "$settings_before" ]] || { printf 'Could not save the settings option.\n' >&2; exit 2; }

login="p13-stdio-$run_id"
password="$(openssl rand -hex 16)"
user_id="$(run_wp user create "$login" "$login@example.test" --role=editor --porcelain --user_pass="$password" 2>/dev/null | tr -d '[:space:]')"
[[ "$user_id" =~ ^[0-9]+$ ]] || { printf 'Could not create the owned STDIO user.\n' >&2; exit 2; }

cleanup() {
  local status=$? cleanup_status=0
  trap - EXIT INT TERM
  set +e
  if [[ -n "${user_id:-}" ]]; then
    run_wp user delete "$user_id" --yes >/dev/null 2>&1 || cleanup_status=1
  fi
  if [[ -s "$settings_before" ]]; then
    if [[ "$(tr -d '[:space:]' < "$settings_before")" == 'null' ]]; then
      run_wp option delete xnetvn_agent_hub_wp_settings >/dev/null 2>&1 || cleanup_status=1
    else
      P13_ORIGINAL_SETTINGS="$settings_before" bash /work/infra/remote/run-wp.sh "$site" eval 'update_option("xnetvn_agent_hub_wp_settings", json_decode(file_get_contents(getenv("P13_ORIGINAL_SETTINGS")), true), false);' >/dev/null 2>&1 || cleanup_status=1
    fi
  fi
  rm -rf -- "$temp_dir" 2>/dev/null || true
  if [[ "$cleanup_status" -ne 0 ]]; then
    printf 'STDIO denial cleanup failed; reconcile settings and the owned user.\n' >&2
    exit 2
  fi
  exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

run_wp eval '$s = new \XNetVN\AgentHubWP\Persistence\WpSiteSettings(); $s->update(array("enabled" => true, "tier_ceiling" => "read")); echo "policy-set";' >/dev/null

audit_total() {
  run_wp eval 'global $wpdb; echo (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $wpdb->prefix . "xnetvn_agent_hub_wp_audit" ) );' 2>/dev/null | tr -d '[:space:]'
}

invalid_args='{"title":{"nested":true},"bogus_argument":true}'

build_requests() {
  local tool_name="$1" output_file="$2"
  python3 - "$tool_name" "$invalid_args" > "$output_file" <<'PY'
import json
import sys

name = sys.argv[1]
arguments = json.loads(sys.argv[2])
messages = [
    {
        'jsonrpc': '2.0',
        'id': 1,
        'method': 'initialize',
        'params': {
            'protocolVersion': '2025-11-25',
            'capabilities': {},
            'clientInfo': {'name': 'p13-stdio-denials', 'version': '1.0'},
        },
    },
    {'jsonrpc': '2.0', 'method': 'notifications/initialized', 'params': {}},
    {
        'jsonrpc': '2.0',
        'id': 2,
        'method': 'tools/call',
        'params': {'name': name, 'arguments': arguments},
    },
]
for message in messages:
    print(json.dumps(message))
PY
}

canonical_response() {
  local response_file="$1" tool_name="$2"
  python3 - "$response_file" "$tool_name" <<'PY'
import json
import sys

path, tool_name = sys.argv[1], sys.argv[2]
response = None
with open(path, encoding='utf-8', errors='replace') as handle:
    for line in handle:
        line = line.strip()
        if not line.startswith('{'):
            continue
        try:
            message = json.loads(line)
        except ValueError:
            continue
        if message.get('id') == 2:
            response = message
if response is None:
    print(json.dumps({'kind': 'missing', 'error': 'no tool response'}))
    raise SystemExit(0)
if 'error' in response and isinstance(response['error'], dict):
    text = str(response['error'].get('message', ''))
    print(json.dumps({
        'kind': 'error',
        'code': response['error'].get('code'),
        'message': text.replace(tool_name, '<tool>'),
    }, sort_keys=True))
elif 'result' in response and isinstance(response['result'], dict):
    content = response['result'].get('content', [])
    text = ''
    if isinstance(content, list) and content and isinstance(content[0], dict):
        text = str(content[0].get('text', ''))
    print(json.dumps({
        'kind': 'result',
        'isError': bool(response['result'].get('isError', False)),
        'text': text.replace(tool_name, '<tool>'),
    }, sort_keys=True))
else:
    print(json.dumps({'kind': 'unknown', 'keys': sorted(response.keys())}))
PY
}

call_stdio() {
  local label="$1" tool_name="$2"
  local request_file="$temp_dir/$label.request.jsonl"
  local stdout_file="$temp_dir/$label.stdout.jsonl"
  local stderr_file="$temp_dir/$label.stderr.log"
  build_requests "$tool_name" "$request_file"
  local exit_code=0
  set +e
  timeout 60 bash /work/infra/remote/run-wp.sh "$site" --user="$login" "$command_name" serve --server=xnetvn-agent-hub-wp \
    < "$request_file" > "$stdout_file" 2> "$stderr_file"
  exit_code=$?
  set -e
  printf '%s' "$exit_code" > "$temp_dir/$label.exit"
}

audit_before="$(audit_total)"
call_stdio refused 'xnetvn-create-post'
audit_after_refused="$(audit_total)"
call_stdio unknown 'xnetvn-never-registered'
audit_after_unknown="$(audit_total)"

refused_exit="$(tr -d '[:space:]' < "$temp_dir/refused.exit")"
unknown_exit="$(tr -d '[:space:]' < "$temp_dir/unknown.exit")"
refused_canonical="$(canonical_response "$temp_dir/refused.stdout.jsonl" 'xnetvn-create-post')"
unknown_canonical="$(canonical_response "$temp_dir/unknown.stdout.jsonl" 'xnetvn-never-registered')"

refused_delta=$(( audit_after_refused - audit_before ))
unknown_delta=$(( audit_after_unknown - audit_after_refused ))
match='false'
if [[ "$refused_canonical" == "$unknown_canonical" ]]; then
  match='true'
fi
result='fail'
if [[ "$match" == 'true' && "$refused_delta" -eq 1 && "$refused_exit" -eq 0 && "$unknown_exit" -eq 0 ]]; then
  result='pass'
fi

XNETVN_STDIO_SITE="$site" XNETVN_STDIO_ADAPTER="$adapter_version" XNETVN_STDIO_COMMAND="$command_name" \
XNETVN_STDIO_USER="$login" XNETVN_STDIO_MATCH="$match" XNETVN_STDIO_REFUSED_DELTA="$refused_delta" \
XNETVN_STDIO_UNKNOWN_DELTA="$unknown_delta" XNETVN_STDIO_REFUSED_CANONICAL="$refused_canonical" \
XNETVN_STDIO_UNKNOWN_CANONICAL="$unknown_canonical" XNETVN_STDIO_RESULT="$result" \
python3 - "$output_dir/$site.json" <<'PY'
import datetime
import json
import os
import sys

payload = {
    'site': os.environ['XNETVN_STDIO_SITE'],
    'adapter_version': os.environ['XNETVN_STDIO_ADAPTER'],
    'resolved_command': f"wp --allow-root --path=/sites/{os.environ['XNETVN_STDIO_SITE']} --user=<owned-non-admin> {os.environ['XNETVN_STDIO_COMMAND']} serve --server=xnetvn-agent-hub-wp",
    'envelope_equal': os.environ['XNETVN_STDIO_MATCH'] == 'true',
    'refused_audit_delta': int(os.environ['XNETVN_STDIO_REFUSED_DELTA']),
    'unknown_audit_delta': int(os.environ['XNETVN_STDIO_UNKNOWN_DELTA']),
    'refused_canonical_response': json.loads(os.environ['XNETVN_STDIO_REFUSED_CANONICAL']),
    'unknown_canonical_response': json.loads(os.environ['XNETVN_STDIO_UNKNOWN_CANONICAL']),
    'result': os.environ['XNETVN_STDIO_RESULT'],
    'checked_at': datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'),
}
with open(sys.argv[1], 'w', encoding='utf-8') as handle:
    json.dump(payload, handle, indent=2, sort_keys=True)
    handle.write('\n')
PY

printf 'STDIO denials on %s (adapter %s)\n' "$site" "$adapter_version"
printf 'resolved serve command: wp --allow-root --path=/sites/%s --user=<owned-non-admin> %s serve --server=xnetvn-agent-hub-wp\n' "$site" "$command_name"
printf 'refused canonical response: %s\n' "$refused_canonical"
printf 'unknown canonical response: %s\n' "$unknown_canonical"
printf 'envelope_equal=%s refused_audit_delta=%s unknown_audit_delta=%s result=%s\n' "$match" "$refused_delta" "$unknown_delta" "$result"
if [[ "$result" != 'pass' ]]; then
  printf 'STDIO refusal contract failed on %s.\n' "$site" >&2
  exit 1
fi
printf 'STDIO refusal contract passed on %s.\n' "$site"
