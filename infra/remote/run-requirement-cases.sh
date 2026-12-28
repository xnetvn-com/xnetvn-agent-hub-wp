#!/usr/bin/env bash
# Missing-requirement cases on an isolated disposable WordPress 7.2 install.
#
# Usage: run-requirement-cases.sh
# Runs inside the toolbox (XNETVN_RTL=1). Builds the release ZIP once, unpacks
# it into /work/.local/requirement-site with its own reqtest_ database prefix
# and its own core copy, and never switches PHP or removes the adapter on
# /sites/wp69, /sites/wp71 or /sites/wpnetwork.
# Scenarios: php74, php81 (page loads and direct activation refusal),
# adapter-missing, adapter-0.8.0. Keeps only the redacted summary and evidence
# under /work/.local/requirement-cases/ and removes tables, MU-plugins and
# temporary files on exit.
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
cd /work

results_dir='/work/.local/requirement-cases'
work_dir='/work/.local/requirement-cases-work'
site_dir='/work/.local/requirement-site'
table_prefix='reqtest_'
port='18073'
base_url="http://127.0.0.1:$port"
php_manifest='tests/Fixtures/php-matrix.json'

mkdir -p "$results_dir"
[[ ! -L "$results_dir" ]] || { printf 'Requirement results path must not be a link.\n' >&2; exit 2; }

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

php_binary() {
  python3 - "$php_manifest" "$1" <<'PY'
import json
import sys
data = json.load(open(sys.argv[1], encoding='utf-8'))
for item in data:
    if item['line'] == sys.argv[2]:
        print(item['version'])
        print(item['path'])
        raise SystemExit(0)
raise SystemExit(1)
PY
}

ensure_php() {
  local line="$1" binary
  binary="$(php_binary "$line" | sed -n '2p')"
  [[ -n "$binary" ]] || { printf 'PHP %s is missing from the manifest.\n' "$line" >&2; exit 2; }
  if [[ ! -x "$binary" ]]; then
    bash infra/remote/build-php-matrix.sh "$line"
  fi
  [[ -x "$binary" ]] || { printf 'PHP %s binary is unavailable.\n' "$line" >&2; exit 2; }
  printf '%s' "$binary"
}

php74_bin="$(ensure_php 7.4)"
php81_bin="$(ensure_php 8.1)"
system_php="$(command -v php)"
[[ -n "$system_php" ]] || { printf 'The toolbox PHP binary is unavailable.\n' >&2; exit 2; }
export XDEBUG_MODE=off

scenario_records="$work_dir/scenarios.jsonl"
fatals=0
http_5xx=0
cleanup_done='false'
server_pid=''

scan_fatals() {
  local file="$1" count=0
  if [[ -f "$file" ]]; then
    count="$(grep -cE 'Fatal error|Parse error|Uncaught ' "$file" 2>/dev/null || true)"
    count="${count//[[:space:]]/}"
    [[ -n "$count" ]] || count=0
  fi
  printf '%s' "$count"
}

drop_reqtest_tables() {
  "$system_php" -r '
    $host = getenv("WORDPRESS_DB_HOST");
    $user = getenv("WORDPRESS_DB_USER");
    $pass = getenv("RTL_DB_PASSWORD");
    $db = getenv("WORDPRESS_DB_NAME");
    $link = @new mysqli($host, $user, $pass, $db);
    if ($link->connect_errno) {
      fwrite(STDERR, "database unavailable\n");
      exit(1);
    }
    $result = $link->query("SHOW TABLES");
    if (! $result) {
      exit(1);
    }
    $failed = 0;
    while ($row = $result->fetch_row()) {
      $name = (string) $row[0];
      if (str_starts_with($name, "reqtest_")) {
        if (! $link->query("DROP TABLE IF EXISTS `" . str_replace("`", "", $name) . "`")) {
          $failed = 1;
        }
      }
    }
    $result->free();
    $link->close();
    exit($failed);
  '
}

count_reqtest_tables() {
  "$system_php" -r '
    $link = @new mysqli(getenv("WORDPRESS_DB_HOST"), getenv("WORDPRESS_DB_USER"), getenv("RTL_DB_PASSWORD"), getenv("WORDPRESS_DB_NAME"));
    if ($link->connect_errno) {
      echo "1000";
      exit(0);
    }
    $result = $link->query("SHOW TABLES");
    $count = 0;
    if ($result) {
      while ($row = $result->fetch_row()) {
        if (str_starts_with((string) $row[0], "reqtest_")) {
          ++$count;
        }
      }
      $result->free();
    }
    $link->close();
    echo $count;
  '
}

cleanup_all() {
  local status=$?
  trap - EXIT INT TERM
  set +e
  if [[ -n "${server_pid:-}" ]] && kill -0 "$server_pid" 2>/dev/null; then
    kill "$server_pid" 2>/dev/null || true
    wait "$server_pid" 2>/dev/null || true
  fi
  local failed=0
  drop_reqtest_tables || failed=1
  if [[ -d "$site_dir" ]]; then
    rm -rf -- "$site_dir" || failed=1
  fi
  rm -f -- dist/xnetvn-agent-hub-wp-1.0.0.zip 2>/dev/null || true
  rm -rf -- "$work_dir" 2>/dev/null || true
  local remaining=0
  remaining="$(count_reqtest_tables 2>/dev/null || printf 'unknown')"
  if [[ "$remaining" != '0' || -e "$site_dir" || -L "$site_dir" ]]; then
    failed=1
  fi
  cleanup_done='true'
  if [[ "$failed" -ne 0 ]]; then
    printf 'Requirement cases cleanup failed; reconcile the isolated site and reqtest_ tables.\n' >&2
    exit 2
  fi
  exit "$status"
}

write_summary() {
  local scenarios_file="$1"
  XNETVN_REQ_SCENARIOS="$scenarios_file" XNETVN_REQ_FATALS="$fatals" XNETVN_REQ_5XX="$http_5xx" \
  XNETVN_REQ_REFUSED74="${direct_activation_refused_php74:-false}" \
  XNETVN_REQ_REFUSED81="${direct_activation_refused_php81:-false}" \
  XNETVN_REQ_CLEANUP="$cleanup_done" XNETVN_REQ_REVISION="$revision" \
  python3 - "$results_dir/summary.json" <<'PY'
import datetime
import json
import os
import sys

path = sys.argv[1]
scenarios = []
line = os.environ['XNETVN_REQ_SCENARIOS']
if os.path.isfile(line):
    with open(line, encoding='utf-8') as handle:
        for row in handle:
            row = row.strip()
            if row:
                scenarios.append(json.loads(row))
summary = {
    'tested_commit': os.environ['XNETVN_REQ_REVISION'],
    'wordpress': '7.2',
    'adapter': '0.7.4',
    'scenarios': scenarios,
    'fatals': int(os.environ['XNETVN_REQ_FATALS']),
    'http_5xx': int(os.environ['XNETVN_REQ_5XX']),
    'direct_activation_refused_php74': os.environ['XNETVN_REQ_REFUSED74'] == 'true',
    'direct_activation_refused_php81': os.environ['XNETVN_REQ_REFUSED81'] == 'true',
    'cleanup_ok': os.environ['XNETVN_REQ_CLEANUP'] == 'true',
    'generated_at': datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'),
}
with open(path, 'w', encoding='utf-8') as handle:
    json.dump(summary, handle, indent=2, sort_keys=True)
    handle.write('\n')
PY
}

trap cleanup_all EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

rm -rf -- "$work_dir" "$site_dir"
mkdir -p "$work_dir"
: > "$scenario_records"

# Build the release ZIP once in the synced worktree copy.
if ! bash bin/build-zip.sh > "$work_dir/build-zip.log" 2>&1; then
  printf 'Release ZIP build failed.\n' >&2
  tail -20 "$work_dir/build-zip.log" >&2 || true
  exit 1
fi
zip_file="dist/xnetvn-agent-hub-wp-1.0.0.zip"
[[ -f "$zip_file" ]] || { printf 'Release ZIP artifact is missing.\n' >&2; exit 1; }
zip_sha256="$(sha256sum "$zip_file" | awk '{print $1}')"
export XNETVN_ZIP_SHA256="$zip_sha256"

# Isolated site with its own core copy and isolated database prefix.
mkdir -p "$site_dir"
rsync -a --exclude 'wp-content/plugins/mcp-adapter' /opt/wp-core/7.2/ "$site_dir/"
cp -a /sites/wp71/wp-content/plugins/mcp-adapter "$site_dir/wp-content/plugins/mcp-adapter"
unzip -q "$zip_file" -d "$site_dir/wp-content/plugins/"

cat > "$site_dir/wp-config.php" <<'PHP'
<?php
define( 'DB_NAME', getenv( 'WORDPRESS_DB_NAME' ) );
define( 'DB_USER', getenv( 'WORDPRESS_DB_USER' ) );
define( 'DB_PASSWORD', getenv( 'WORDPRESS_DB_PASSWORD' ) );
define( 'DB_HOST', getenv( 'WORDPRESS_DB_HOST' ) );
define( 'DB_CHARSET', 'utf8' );
define( 'DB_COLLATE', '' );
$table_prefix = 'reqtest_';
define( 'AUTH_KEY', 'requirement-case-test-key-auth' );
define( 'SECURE_AUTH_KEY', 'requirement-case-test-key-secure-auth' );
define( 'LOGGED_IN_KEY', 'requirement-case-test-key-logged-in' );
define( 'NONCE_KEY', 'requirement-case-test-key-nonce' );
define( 'AUTH_SALT', 'requirement-case-test-salt-auth' );
define( 'SECURE_AUTH_SALT', 'requirement-case-test-salt-secure-auth' );
define( 'LOGGED_IN_SALT', 'requirement-case-test-salt-logged-in' );
define( 'NONCE_SALT', 'requirement-case-test-salt-nonce' );
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', false );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_HOME', 'http://127.0.0.1:18073' );
define( 'WP_SITEURL', 'http://127.0.0.1:18073' );
define( 'WP_AUTO_UPDATE_CORE', false );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
PHP

wp_site() {
  "$system_php" /usr/local/bin/wp --allow-root --path="$site_dir" "$@"
}

admin_password="$(openssl rand -hex 16)"
if ! wp_site core install --url="$base_url" --title='Agent Hub requirement cases' --admin_user=reqadmin --admin_password="$admin_password" --admin_email=reqadmin@example.test --skip-email > "$work_dir/core-install.log" 2>&1; then
  printf 'Isolated WordPress install failed.\n' >&2
  tail -20 "$work_dir/core-install.log" >&2 || true
  exit 1
fi
if ! wp_site plugin activate mcp-adapter xnetvn-agent-hub-wp > "$work_dir/activate.log" 2>&1; then
  printf 'Isolated plugin activation under PHP 8.2 failed.\n' >&2
  tail -20 "$work_dir/activate.log" >&2 || true
  exit 1
fi

cat > "$work_dir/notice-probe.php" <<'PHP'
<?php
$admin = get_user_by( 'login', 'reqadmin' );
if ( ! $admin ) {
	echo wp_json_encode( array( 'error' => 'missing admin' ) );
	return;
}
wp_set_current_user( $admin->ID );
do_action( 'admin_init' );
ob_start();
do_action( 'admin_notices' );
$html = ob_get_clean();
$count = preg_match_all( '/<div class="notice notice-error"><p>/', $html );
preg_match_all( '/<div class="notice notice-error"><p>(.*?)<\/p><\/div>/s', $html, $matches );
$messages = array_map(
	static function ( $value ) {
		return html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES, 'UTF-8' );
	},
	$matches[1]
);
echo wp_json_encode(
	array(
		'php'      => PHP_VERSION,
		'count'    => (int) $count,
		'messages' => array_values( $messages ),
	)
);
PHP

run_scenario_load() {
  local name="$1" binary="$2" label="$3"
  local stdout_file="$work_dir/$label.notice.out"
  local stderr_file="$work_dir/$label.notice.err"
  local server_log="$work_dir/$label.server.log"
  local exit_code=0
  set +e
  "$binary" /usr/local/bin/wp --allow-root --path="$site_dir" eval-file "$work_dir/notice-probe.php" \
    > "$stdout_file" 2> "$stderr_file"
  exit_code=$?
  set -e
  local notice_json='{}'
  if [[ -s "$stdout_file" ]]; then
    notice_json="$(python3 - "$stdout_file" <<'PY'
import json
import sys
last = None
with open(sys.argv[1], encoding='utf-8', errors='replace') as handle:
    for line in handle:
        line = line.strip()
        if line.startswith('{'):
            try:
                last = json.loads(line)
            except ValueError:
                pass
print(json.dumps(last if isinstance(last, dict) else {}))
PY
)"
  fi
  local notice_count notice_messages php_seen
  notice_count="$(python3 -c 'import json,sys; print(int(json.loads(sys.argv[1]).get("count",0)))' "$notice_json")"
  notice_messages="$(python3 -c 'import json,sys; print(json.dumps(json.loads(sys.argv[1]).get("messages",[])))' "$notice_json")"
  php_seen="$(python3 -c 'import json,sys; print(json.loads(sys.argv[1]).get("php",""))' "$notice_json")"

  local front_code admin_code
  "$binary" -d display_errors=0 -d log_errors=1 -d error_log="$work_dir/$label.php-error.log" \
    -S "127.0.0.1:$port" -t "$site_dir" > "$server_log" 2>&1 &
  server_pid=$!
  local ready=0
  for _attempt in $(seq 1 30); do
    if curl --silent --noproxy '*' --max-time 2 --output /dev/null "http://127.0.0.1:$port/wp-login.php"; then
      ready=1
      break
    fi
    sleep 0.2
  done
  front_code="$(curl --silent --noproxy '*' --connect-timeout 3 --max-time 15 --output /dev/null --write-out '%{http_code}' "$base_url/" || true)"
  admin_code="$(curl --silent --noproxy '*' --connect-timeout 3 --max-time 15 --output /dev/null --write-out '%{http_code}' "$base_url/wp-admin/" || true)"
  kill "$server_pid" 2>/dev/null || true
  wait "$server_pid" 2>/dev/null || true
  server_pid=''
  if [[ "$ready" -ne 1 ]]; then
    front_code='000'
  fi

  local fatal_count=0 file
  for file in "$stderr_file" "$server_log" "$work_dir/$label.php-error.log"; do
    fatal_count=$(( fatal_count + $(scan_fatals "$file") ))
  done
  fatals=$(( fatals + fatal_count ))
  local code
  for code in "$front_code" "$admin_code"; do
    if [[ -z "$code" || "$code" == '000' || ! "$code" =~ ^[0-9]{3}$ || "$code" -ge 500 ]]; then
      http_5xx=$(( http_5xx + 1 ))
    fi
  done

  XNETVN_SC_NAME="$name" XNETVN_SC_PHP="$php_seen" XNETVN_SC_EXIT="$exit_code" \
  XNETVN_SC_NOTICE_COUNT="$notice_count" XNETVN_SC_NOTICE_MESSAGES="$notice_messages" \
  XNETVN_SC_FRONT="$front_code" XNETVN_SC_ADMIN="$admin_code" XNETVN_SC_FATALS="$fatal_count" \
  python3 - "$scenario_records" <<'PY'
import json
import os
import sys

row = {
    'name': os.environ['XNETVN_SC_NAME'],
    'php': os.environ['XNETVN_SC_PHP'],
    'wp_cli_exit': int(os.environ['XNETVN_SC_EXIT']),
    'notice_count': int(os.environ['XNETVN_SC_NOTICE_COUNT']),
    'notices_counted_on_load': int(os.environ['XNETVN_SC_NOTICE_COUNT']),
    'notice_messages': json.loads(os.environ['XNETVN_SC_NOTICE_MESSAGES']),
    'http_statuses': {'front': os.environ['XNETVN_SC_FRONT'], 'wp_admin': os.environ['XNETVN_SC_ADMIN']},
    'fatals': int(os.environ['XNETVN_SC_FATALS']),
}
with open(sys.argv[1], 'a', encoding='utf-8') as handle:
    handle.write(json.dumps(row, sort_keys=True) + '\n')
PY
  printf 'Scenario %s: notices=%s php=%s front=%s admin=%s fatals=%s\n' "$name" "$notice_count" "$php_seen" "$front_code" "$admin_code" "$fatal_count"
}

direct_activation_refused_php74='false'
direct_activation_refused_php81='false'

run_direct_activation() {
  local binary="$1" label="$2"
  local output_file="$work_dir/$label.activate.out"
  local deactivate_log="$work_dir/$label.deactivate.log"
  local reactivate_log="$work_dir/$label.reactivate.log"
  wp_site plugin deactivate xnetvn-agent-hub-wp > "$deactivate_log" 2>&1 || return 1
  local exit_code=0
  set +e
  "$binary" /usr/local/bin/wp --allow-root --path="$site_dir" plugin activate xnetvn-agent-hub-wp \
    > "$output_file" 2>&1
  exit_code=$?
  set -e
  local fatal_count
  fatal_count="$(scan_fatals "$output_file")"
  fatals=$(( fatals + fatal_count ))
  wp_site plugin activate xnetvn-agent-hub-wp > "$reactivate_log" 2>&1 || return 1
  local refused='false'
  if [[ "$exit_code" -ne 0 && "$fatal_count" -eq 0 ]] && grep -qiE 'PHP.*8\.2|requires PHP' "$output_file"; then
    refused='true'
  fi
  printf '%s' "$refused" > "$work_dir/$label.refused"
  return 0
}

# Scenario 1: PHP 7.4 page load and direct activation refusal.
run_scenario_load 'php74' "$php74_bin" 'php74'
if run_direct_activation "$php74_bin" 'php74'; then
  direct_activation_refused_php74="$(cat "$work_dir/php74.refused")"
fi

# Scenario 2: PHP 8.1 page load and direct activation refusal.
run_scenario_load 'php81' "$php81_bin" 'php81'
if run_direct_activation "$php81_bin" 'php81'; then
  direct_activation_refused_php81="$(cat "$work_dir/php81.refused")"
fi

# Scenario 3: adapter not installed and removed from active plugins.
mu_dir="$site_dir/wp-content/mu-plugins"
mkdir -p "$mu_dir"
mv "$site_dir/wp-content/plugins/mcp-adapter" "$site_dir/wp-content/mcp-adapter.reqtest-hold"
cat > "$mu_dir/requirement-missing-adapter.php" <<'PHP'
<?php
add_filter( 'option_active_plugins', static fn( array $plugins ): array => array_values( array_diff( $plugins, array( 'mcp-adapter/mcp-adapter.php' ) ) ) );
PHP
run_scenario_load 'adapter-missing' "$system_php" 'adapter-missing'
rm -f "$mu_dir/requirement-missing-adapter.php"
mv "$site_dir/wp-content/mcp-adapter.reqtest-hold" "$site_dir/wp-content/plugins/mcp-adapter"

# Scenario 4: adapter 0.8.0 MU-plugin fixture.
cat > "$mu_dir/requirement-adapter-0.8.0.php" <<'PHP'
<?php
if ( ! defined( 'WP_MCP_VERSION' ) ) {
	define( 'WP_MCP_VERSION', '0.8.0' );
}
add_filter( 'option_active_plugins', static fn( array $plugins ): array => array_values( array_diff( $plugins, array( 'mcp-adapter/mcp-adapter.php' ) ) ) );
PHP
run_scenario_load 'adapter-0.8.0' "$system_php" 'adapter-0.8.0'
rm -f "$mu_dir/requirement-adapter-0.8.0.php"

# Remove isolated tables, site and temporary files; keep only the summary and
# the redacted evidence text under /work/.local/requirement-cases/.
if [[ -n "${server_pid:-}" ]] && kill -0 "$server_pid" 2>/dev/null; then
  kill "$server_pid" 2>/dev/null || true
  wait "$server_pid" 2>/dev/null || true
  server_pid=''
fi
drop_reqtest_tables
drop_status=$?
remaining_tables="$(count_reqtest_tables)"
rm -rf -- "$site_dir"
rm -f -- "$zip_file"
cleanup_ok='false'
if [[ "$drop_status" -eq 0 && "$remaining_tables" == '0' && ! -e "$site_dir" && ! -L "$site_dir" ]]; then
  cleanup_ok='true'
fi
cleanup_done="$cleanup_ok"

write_summary "$scenario_records"

XNETVN_EVIDENCE_SUMMARY="$results_dir/summary.json" XNETVN_EVIDENCE_OUT="$results_dir/evidence.txt" \
python3 - <<'PYEOF'
import json
import os

summary = json.load(open(os.environ['XNETVN_EVIDENCE_SUMMARY'], encoding='utf-8'))
lines = [
    'tested_commit: ' + str(summary.get('tested_commit')),
    'wordpress: ' + str(summary.get('wordpress')),
    'adapter: ' + str(summary.get('adapter')),
    'zip_sha256: ' + str(os.environ.get('XNETVN_ZIP_SHA256', '')),
    'fatals: ' + str(summary.get('fatals')),
    'http_5xx: ' + str(summary.get('http_5xx')),
    'direct_activation_refused_php74: ' + str(summary.get('direct_activation_refused_php74')),
    'direct_activation_refused_php81: ' + str(summary.get('direct_activation_refused_php81')),
    'cleanup_ok: ' + str(summary.get('cleanup_ok')),
]
for row in summary.get('scenarios', []):
    lines.append(
        'scenario {name}: php={php} notices={count} http={http} fatals={fatals} messages={messages}'.format(
            name=row.get('name'),
            php=row.get('php'),
            count=row.get('notice_count'),
            http=row.get('http_statuses'),
            fatals=row.get('fatals'),
            messages=row.get('notice_messages'),
        )
    )
with open(os.environ['XNETVN_EVIDENCE_OUT'], 'w', encoding='utf-8') as handle:
    handle.write('\n'.join(lines) + '\n')
PYEOF
rm -rf -- "$work_dir"

if [[ "$cleanup_ok" != 'true' ]]; then
  printf 'Requirement cases cleanup did not verify clean.\n' >&2
  exit 2
fi
notices_total="$(python3 -c 'import json,sys; print(sum(int(s.get("notice_count",0)) for s in json.load(open(sys.argv[1]))["scenarios"]))' "$results_dir/summary.json")"
if [[ "$notices_total" -ne 4 || "$fatals" -ne 0 || "$http_5xx" -ne 0 || "$direct_activation_refused_php74" != 'true' || "$direct_activation_refused_php81" != 'true' ]]; then
  printf 'Requirement cases failed: notices=%s fatals=%s http_5xx=%s refused74=%s refused81=%s\n' "$notices_total" "$fatals" "$http_5xx" "$direct_activation_refused_php74" "$direct_activation_refused_php81" >&2
  exit 1
fi
printf 'Requirement cases complete: 4 notices, 0 fatals, cleanup_ok=true\n'
