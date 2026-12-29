#!/usr/bin/env bash
# Compatibility matrix for WordPress 6.9 and 7.2 with PHP 8.2 to 8.6 and the
# newest official MCP Adapter 0.7.x, plus the WordPress 6.9 / PHP 8.2 /
# Adapter 0.7.0 baseline pair.
#
# Usage:
#   run-compat-matrix.sh --all
#   run-compat-matrix.sh --pair <6.9|7.2> <8.2|8.3|8.4|8.5|8.6>
#   run-compat-matrix.sh --verify-only
#   run-compat-matrix.sh --verify-network
#   run-compat-matrix.sh --stamp-revision
#   run-compat-matrix.sh --init-campaign
#   run-compat-matrix.sh --run-baseline
#   run-compat-matrix.sh --probe-smoke-visibility
#   run-compat-matrix.sh --probe-lifecycle
#   run-compat-matrix.sh --self-test
#
# Runs inside the lab toolbox (XNETVN_RTL=1) except --self-test. Results live
# under /work/.local/compat-matrix/. Never runs a pair whose official
# WordPress support table marks it unsupported.
set -euo pipefail

matrix_root='/work'
matrix_dir='/work/.local/compat-matrix'
logs_dir='/work/.local/compat-matrix/logs'
matrix_lock_file='/work/.local/compat-matrix.lock'
plan_file='tests/Fixtures/compat-matrix-plan.json'
core_file='tests/Fixtures/wp72-core.json'
php_manifest='tests/Fixtures/php-matrix.json'
campaign_file='/work/.local/compat-matrix/campaign.json'
receipt_file='/work/.local/compat-matrix/wpnetwork-live-receipt.json'
clean_site_url='https://wp72clean/'
clean_site_mountinfo='/sites/wp72clean/.wp72clean-mountinfo'

source_digest() {
  python3 - "$PWD" <<'PY'
import hashlib
import os
import sys

root = sys.argv[1]
files = []
for entry in ('compose.yaml', 'composer.json', 'composer.lock', 'package.json', 'xnetvn-agent-hub-wp.php'):
    if os.path.isfile(os.path.join(root, entry)):
        files.append(entry)
for base in ('src', 'tests/Integration', 'tests/E2E', 'tests/Fixtures', 'infra/remote'):
    for directory, _dirs, names in os.walk(os.path.join(root, base)):
        for name in names:
            full = os.path.join(directory, name)
            if os.path.isfile(full):
                files.append(os.path.relpath(full, root))
digest = hashlib.sha256()
for rel in sorted(set(files)):
    digest.update(rel.encode('utf-8'))
    digest.update(b'\0')
    with open(os.path.join(root, rel), 'rb') as handle:
        while True:
            chunk = handle.read(65536)
            if not chunk:
                break
            digest.update(chunk)
    digest.update(b'\0')
print(digest.hexdigest())
PY
}

current_commit() {
  if [[ -n "${XNETVN_REVISION:-}" && "${XNETVN_REVISION:-}" =~ ^[0-9a-f]{40}$ ]]; then
    printf '%s' "$XNETVN_REVISION"
    return 0
  fi
  # The synced /work copy has no git history; the host branch HEAD is written
  # to /work/.local/sync-revision after each sync.
  if [[ -f /work/.local/sync-revision && ! -L /work/.local/sync-revision ]]; then
    local sync_stamp
    sync_stamp="$(tr -d '[:space:]' < /work/.local/sync-revision 2>/dev/null || true)"
    if [[ "$sync_stamp" =~ ^[0-9a-f]{40}$ ]]; then
      printf '%s' "$sync_stamp"
      return 0
    fi
  fi
  if git -C /work rev-parse HEAD >/dev/null 2>&1; then
    git -C /work rev-parse HEAD
    return 0
  fi
  printf '%s' 'unavailable'
}

current_adapter_version() {
  bash infra/remote/run-wp.sh wp69 plugin get mcp-adapter --field=version 2>/dev/null | tr -d '[:space:]'
}

core_final_adapter() {
  python3 -c 'import json,sys; print(json.load(open(sys.argv[1], encoding="utf-8"))["adapter_version_final"])' "$1"
}

# ---------------------------------------------------------------------------
# Atomic JSON writer (same directory, non-symlink checks, read-back verify).
# ---------------------------------------------------------------------------
atomic_json_write() {
  local path="$1" payload="$2"
  XNETVN_ATOMIC_PATH="$path" XNETVN_ATOMIC_JSON="$payload" python3 - <<'PY'
import json
import os
import tempfile

path = os.environ['XNETVN_ATOMIC_PATH']
payload = json.loads(os.environ['XNETVN_ATOMIC_JSON'])
parent = os.path.dirname(path) or '.'
if not os.path.isdir(parent) or os.path.islink(parent):
    raise SystemExit('atomic write parent is not a real directory')
if os.path.islink(path):
    raise SystemExit('atomic write target is a symlink')
fd, tmp = tempfile.mkstemp(prefix='.atomic-', dir=parent)
try:
    os.chmod(tmp, 0o600)
    with os.fdopen(fd, 'w', encoding='utf-8') as handle:
        json.dump(payload, handle, indent=2, sort_keys=True)
        handle.write('\n')
        handle.flush()
        os.fsync(handle.fileno())
    if os.path.islink(path):
        raise SystemExit('atomic write target became a symlink')
    os.replace(tmp, path)
except BaseException:
    try:
        os.unlink(tmp)
    except OSError:
        pass
    raise
with open(path, encoding='utf-8') as handle:
    if json.load(handle) != payload:
        raise SystemExit('atomic write read-back mismatch')
PY
}

# ---------------------------------------------------------------------------
# Lock: stable sibling file outside matrix_dir, never truncated or unlinked.
# ---------------------------------------------------------------------------
with_matrix_lock_at() {
  local lock_file="$1"
  shift
  local lock_parent
  lock_parent="$(dirname "$lock_file")"
  if [[ ! -d "$lock_parent" || -L "$lock_parent" ]]; then
    printf 'Lock parent is not a real directory.\n' >&2
    return 3
  fi
  if [[ -L "$lock_file" ]]; then
    printf 'Lock path must not be a symlink.\n' >&2
    return 3
  fi
  ( set -o noclobber; : > "$lock_file" ) 2>/dev/null || true
  if [[ ! -f "$lock_file" || -L "$lock_file" ]]; then
    printf 'Lock file could not be created safely.\n' >&2
    return 3
  fi
  local lock_fd
  exec {lock_fd}<> "$lock_file"
  if ! flock -n "$lock_fd"; then
    exec {lock_fd}>&-
    printf 'Another matrix operation holds the lock.\n' >&2
    return 3
  fi
  local rc=0
  ( export MATRIX_LOCK_HELD=1; "$@" ) || rc=$?
  exec {lock_fd}>&-
  return "$rc"
}

with_matrix_lock() {
  with_matrix_lock_at "$matrix_lock_file" "$@"
}

# ---------------------------------------------------------------------------
# F2: pure value-file smoke and plugin diagnostic visibility.
# ---------------------------------------------------------------------------
is_plugin_diagnostic_line() {
  local line="$1"
  if [[ "$line" != *xnetvn* ]]; then
    return 1
  fi
  if [[ "$line" == *Deprecated* || "$line" == *Warning* || "$line" == *"Fatal error"* || "$line" == *Notice* || "$line" == *plugin_deprecation_visible* || "$line" == *plugin_warning_visible* ]]; then
    return 0
  fi
  return 1
}

is_phar_deprecation_line() {
  local line="$1"
  if [[ "$line" == *Deprecated* && "$line" == *"phar://"* ]]; then
    return 0
  fi
  return 1
}

parse_smoke_value_file() {
  local path="$1"
  XNETVN_SMOKE_VALUE_PATH="$path" python3 - <<'PY'
import os
import re
import sys

path = os.environ['XNETVN_SMOKE_VALUE_PATH']
try:
    raw = open(path, 'rb').read()
except OSError:
    raise SystemExit(1)
try:
    text = raw.decode('utf-8')
except UnicodeDecodeError:
    raise SystemExit(1)
match = re.fullmatch(r'\A([0-9]+\.[0-9]+(?:\.[0-9]+)?)\|([0-9]+\.[0-9]+\.[0-9]+)\|(ok|missing)\n?\Z', text)
if match is None:
    raise SystemExit(1)
print(match.group(1))
print(match.group(2))
print(match.group(3))
PY
}

# Prints a shell-compatible set of counts for the diagnostic streams.
# Non-plugin diagnostics are classified separately: only a PHP Deprecated line
# whose origin is inside a phar counts as phar_deprecation_lines.
scan_smoke_diagnostics() {
  local out_log="$1" err_log="$2" plugin=0 phar=0 lib_dep=0 lib_warn=0 lib_fatal=0 lib_notice=0
  local dep_raw=0 warn_raw=0 dep_pred=0 warn_pred=0 file line
  for file in "$out_log" "$err_log"; do
    [[ -f "$file" ]] || continue
    while IFS= read -r line || [[ -n "$line" ]]; do
      [[ -n "$line" ]] || continue
      if [[ "$line" == *plugin_deprecation_visible* ]]; then
        dep_raw=$(( dep_raw + 1 ))
        if is_plugin_diagnostic_line "$line"; then dep_pred=$(( dep_pred + 1 )); fi
      fi
      if [[ "$line" == *plugin_warning_visible* ]]; then
        warn_raw=$(( warn_raw + 1 ))
        if is_plugin_diagnostic_line "$line"; then warn_pred=$(( warn_pred + 1 )); fi
      fi
      if is_plugin_diagnostic_line "$line"; then
        plugin=$(( plugin + 1 ))
      elif is_phar_deprecation_line "$line"; then
        phar=$(( phar + 1 ))
      elif [[ "$line" == *Deprecated* ]]; then
        lib_dep=$(( lib_dep + 1 ))
      elif [[ "$line" == *Warning* ]]; then
        lib_warn=$(( lib_warn + 1 ))
      elif [[ "$line" == *"Fatal error"* || "$line" == *"Parse error"* ]]; then
        lib_fatal=$(( lib_fatal + 1 ))
      elif [[ "$line" == *Notice* ]]; then
        lib_notice=$(( lib_notice + 1 ))
      fi
    done < "$file"
  done
  printf 'plugin_smoke_log_lines=%s\nphar_deprecation_lines=%s\nlibrary_deprecation_lines=%s\nlibrary_warning_lines=%s\nlibrary_fatal_lines=%s\nlibrary_notice_lines=%s\nplugin_deprecation_raw=%s\nplugin_warning_raw=%s\nplugin_deprecation_predicate=%s\nplugin_warning_predicate=%s\n' \
    "$plugin" "$phar" "$lib_dep" "$lib_warn" "$lib_fatal" "$lib_notice" "$dep_raw" "$warn_raw" "$dep_pred" "$warn_pred"
}

smoke_diagnostics_clear() {
  local out_log="$1" err_log="$2" scan plugin
  scan="$(scan_smoke_diagnostics "$out_log" "$err_log")"
  plugin="$(printf '%s\n' "$scan" | sed -n 's/^plugin_smoke_log_lines=//p')"
  printf '%s\n' "$scan"
  [[ "$plugin" == '0' ]]
}

# Shared production smoke invocation, value-file read and diagnostic scan.
run_wp_cli_smoke() {
  local site_path="$1" prefix="$2" domain="$3" binary="$4" out_prefix="$5"
  local parent tmp_root result_file smoke_log smoke_err smoke_exit=0 parse_ok=1
  local smoke_wordpress='' smoke_php='' smoke_ability='' scan
  parent="$(dirname "$out_prefix")"
  tmp_root="$(mktemp -d "$parent/.smoke-XXXXXX")" || return 1
  if [[ ! -d "$tmp_root" || -L "$tmp_root" ]]; then
    return 1
  fi
  chmod 0700 "$tmp_root"
  result_file="$tmp_root/result.txt"
  smoke_log="$tmp_root/stdout.log"
  smoke_err="$tmp_root/stderr.log"
  if ! XNETVN_SMOKE_RESULT_PATH="$result_file" python3 - <<'PY'
import os
path = os.environ['XNETVN_SMOKE_RESULT_PATH']
if os.path.lexists(path):
    raise SystemExit(1)
fd = os.open(path, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
os.close(fd)
PY
  then
    rm -rf -- "$tmp_root"
    return 1
  fi
  set +e
  env WORDPRESS_TABLE_PREFIX="$prefix" XNETVN_RTL_DOMAIN="$domain" XNETVN_RTL_ALIAS="$domain" \
    XNETVN_SMOKE_RESULT_FILE="$result_file" \
    "$binary" -d display_errors=stderr -d log_errors=0 \
    /usr/local/bin/wp --allow-root --path="$site_path" --url="https://$domain" eval \
    'file_put_contents(getenv("XNETVN_SMOKE_RESULT_FILE"), get_bloginfo("version")."|".PHP_VERSION."|".(wp_has_ability("xnetvn/get-site-info")?"ok":"missing"));' \
    > "$smoke_log" 2> "$smoke_err"
  smoke_exit=$?
  set -e
  if [[ -f "$result_file" && ! -L "$result_file" ]]; then
    local parsed=''
    if parsed="$(parse_smoke_value_file "$result_file")"; then
      parse_ok=0
      smoke_wordpress="$(printf '%s\n' "$parsed" | sed -n '1p')"
      smoke_php="$(printf '%s\n' "$parsed" | sed -n '2p')"
      smoke_ability="$(printf '%s\n' "$parsed" | sed -n '3p')"
    fi
  fi
  if [[ "$smoke_exit" -ne 0 || "$parse_ok" -ne 0 ]]; then
    smoke_exit=1
  fi
  scan="$(scan_smoke_diagnostics "$smoke_log" "$smoke_err")"
  rm -rf -- "$tmp_root"
  printf 'smoke_exit=%s\nsmoke_wordpress=%s\nsmoke_php=%s\nsmoke_ability=%s\n' \
    "$smoke_exit" "$smoke_wordpress" "$smoke_php" "$smoke_ability"
  printf '%s\n' "$scan"
  return 0
}

# ---------------------------------------------------------------------------
# F3: fail-closed summary/pair/campaign cross-check.
# ---------------------------------------------------------------------------
run_verifier() {
  local v_matrix="$1" v_plan="$2" v_core="$3" v_php="$4" v_campaign="$5" v_commit="$6" v_digest="$7"
  python3 - "$v_matrix" "$v_plan" "$v_core" "$v_php" "$v_campaign" "$v_commit" "$v_digest" <<'PY'
import datetime
import json
import os
import re
import sys


def fail(message):
    print(message, file=sys.stderr)
    raise SystemExit(1)


def load_regular_json(path, label):
    if os.path.islink(path) or not os.path.isfile(path):
        fail(f'{label} is missing or not a regular non-symlink file')
    try:
        with open(path, encoding='utf-8') as handle:
            data = json.load(handle)
    except Exception as exc:
        fail(f'{label} is not valid JSON: {exc}')
    return data


try:
    matrix_dir, plan_path, core_path, php_path, campaign_path, expected_commit, expected_digest = sys.argv[1:8]
    if not (type(expected_commit) is str and re.fullmatch(r'[0-9a-f]{40}', expected_commit)):
        fail('expected commit is not a 40-hex sha')
    if not (type(expected_digest) is str and re.fullmatch(r'[0-9a-f]{64}', expected_digest)):
        fail('expected digest is not a 64-hex value')

    plan = load_regular_json(plan_path, 'plan.json')
    core = load_regular_json(core_path, 'wp72-core.json')
    php_matrix = load_regular_json(php_path, 'php-matrix.json')
    campaign = load_regular_json(campaign_path, 'campaign.json')
    summary = load_regular_json(os.path.join(matrix_dir, 'summary.json'), 'summary.json')
    if type(plan) is not dict or type(plan.get('pairs')) is not list or any(type(e) is not dict for e in plan['pairs']):
        fail('plan.json has an invalid pairs list')
    if type(core) is not dict or type(core.get('adapter_version_final')) is not str:
        fail('wp72-core.json has no adapter_version_final')
    if type(php_matrix) is not list or any(type(e) is not dict for e in php_matrix):
        fail('php-matrix.json is not a list of objects')
    if type(campaign) is not dict:
        fail('campaign.json is not an object')

    final = core['adapter_version_final']
    if not (type(campaign.get('campaign_id')) is str and re.fullmatch(r'[0-9a-f]{32}', campaign['campaign_id'])):
        fail('campaign_id is not 32 lowercase hex')
    if not (type(campaign.get('tested_commit')) is str and campaign['tested_commit'] == expected_commit):
        fail('campaign tested_commit does not match expected commit')
    if not (type(campaign.get('source_digest')) is str and campaign['source_digest'] == expected_digest):
        fail('campaign source_digest does not match expected digest')
    started_at = campaign.get('started_at')
    if not (type(started_at) is str and re.fullmatch(r'\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z', started_at)):
        fail('campaign started_at is malformed')
    try:
        datetime.datetime.strptime(started_at, '%Y-%m-%dT%H:%M:%SZ')
    except ValueError:
        fail('campaign started_at is not a valid UTC timestamp')

    if type(summary) is not dict:
        fail('summary.json is not an object')
    if not (type(summary.get('tested_commit')) is str and summary['tested_commit'] == expected_commit):
        fail('summary tested_commit does not match expected commit')
    if not (type(summary.get('source_digest')) is str and summary['source_digest'] == expected_digest):
        fail('summary source_digest does not match expected digest')
    if not (type(summary.get('adapter_version')) is str and summary['adapter_version'] == final):
        fail('summary adapter_version does not match wp72-core.json')
    if not (type(summary.get('campaign_id')) is str and summary['campaign_id'] == campaign['campaign_id']):
        fail('summary campaign_id does not match campaign.json')
    rows = summary.get('rows')
    if type(rows) is not list or any(type(r) is not dict for r in rows):
        fail('summary rows is not a list of objects')

    def resolved_adapter(entry):
        return final if entry.get('adapter') == 'newest' else entry.get('adapter')

    expected_entries = {}
    expected_keys = []
    for entry in plan['pairs']:
        if not all(type(entry.get(k)) is str for k in ('core', 'php', 'adapter', 'status')):
            fail('plan entry has non-string identity fields')
        key = (entry['core'], entry['php'], resolved_adapter(entry))
        if any(type(part) is not str for part in key):
            fail('plan canonical triple has non-string part')
        expected_keys.append(key)
        expected_entries[key] = entry
    if len(set(expected_keys)) != len(expected_keys) or len(expected_keys) != len(plan['pairs']):
        fail('plan canonical triples are not unique')
    if len(rows) != len(plan['pairs']):
        fail('summary row count does not match plan')
    row_keys = []
    for row in rows:
        key = (row.get('core'), row.get('php'), row.get('adapter'))
        if not all(type(part) is str for part in key):
            fail('summary row canonical triple has non-string part')
        row_keys.append(key)
    if len(set(row_keys)) != len(rows):
        fail('summary has duplicate canonical triple')
    if set(row_keys) != set(expected_keys):
        fail('summary row set does not match plan canonical triples')
    by_key = {(row['core'], row['php'], row['adapter']): row for row in rows}

    for key in expected_keys:
        entry = expected_entries[key]
        row = by_key[key]
        if entry['status'] == 'unsupported-by-core':
            if row.get('status') != 'unsupported-by-core':
                fail(f'unsupported row {key} is not unsupported-by-core')
            if not (type(row.get('source_url')) is str and row['source_url'] == entry.get('source_url') and row['source_url'].startswith('https://')):
                fail(f'unsupported row {key} source_url mismatch')
            if not (type(row.get('checked_date')) is str and row['checked_date'] == entry.get('checked_date') and len(row['checked_date']) == 10):
                fail(f'unsupported row {key} checked_date mismatch')
            if row.get('single_exit') is not None or row.get('multisite_exit') is not None:
                fail(f'unsupported row {key} has integration exits')
            if not (row.get('tested_commit') == expected_commit and row.get('campaign_id') == campaign['campaign_id']):
                fail(f'unsupported row {key} commitment mismatch')
            continue
        if entry['status'] != 'supported':
            fail(f'plan entry {key} has unknown status')
        matches = [item for item in php_matrix if item.get('line') == entry['php']]
        if len(matches) != 1:
            fail(f'php manifest line {entry["php"]} is not unique')
        expected_patch = matches[0].get('version')
        if not (type(expected_patch) is str and re.fullmatch(r'^' + re.escape(entry['php']) + r'\.[0-9]+$', expected_patch)):
            fail(f'php manifest version for {entry["php"]} is malformed')
        if matches[0].get('version') != expected_patch:
            fail(f'php manifest version mismatch for {entry["php"]}')
        expected_adapter = key[2]

        def validate_supported(obj, label):
            if type(obj) is not dict:
                fail(f'{label} is not an object')
            if not (type(obj.get('core')) is str and obj['core'] == entry['core']):
                fail(f'{label} core mismatch')
            if not (type(obj.get('php')) is str and obj['php'] == entry['php']):
                fail(f'{label} php mismatch')
            if not (type(obj.get('adapter')) is str and obj['adapter'] == expected_adapter and obj['adapter'].startswith('0.7.')):
                fail(f'{label} adapter mismatch')
            if not (type(obj.get('adapter_version')) is str and obj['adapter_version'] == obj['adapter']):
                fail(f'{label} adapter_version mismatch')
            if not (type(obj.get('status')) is str and obj['status'] == 'pass'):
                fail(f'{label} status is not pass')
            for field in ('single_exit', 'multisite_exit', 'smoke_exit', 'activation_exit'):
                if not (type(obj.get(field)) is int and obj[field] == 0):
                    fail(f'{label} {field} is not integer zero')
            for field in ('activation_attempted', 'activation_inactive_start', 'activation_active_after', 'activation_smoke_ok', 'activation_cleanup_ok'):
                if not (type(obj.get(field)) is bool and obj[field] is True):
                    fail(f'{label} {field} is not boolean true')
            if not (type(obj.get('ability_smoke')) is str and obj['ability_smoke'] == 'ok'):
                fail(f'{label} ability_smoke mismatch')
            if not (type(obj.get('wordpress')) is str and obj['wordpress'] == entry['core']):
                fail(f'{label} wordpress mismatch')
            if not (type(obj.get('php_version')) is str and obj['php_version'] == expected_patch):
                fail(f'{label} php_version mismatch')
            if not (type(obj.get('php_release')) is str and obj['php_release'] == expected_patch):
                fail(f'{label} php_release mismatch')
            if not (type(obj.get('tested_commit')) is str and obj['tested_commit'] == expected_commit):
                fail(f'{label} tested_commit mismatch')
            if not (type(obj.get('source_digest')) is str and obj['source_digest'] == expected_digest):
                fail(f'{label} source_digest mismatch')
            if not (type(obj.get('campaign_id')) is str and obj['campaign_id'] == campaign['campaign_id']):
                fail(f'{label} campaign_id mismatch')

        pair_path = os.path.join(matrix_dir, f'{entry["core"]}-{entry["php"]}-{expected_adapter}.json')
        pair = load_regular_json(pair_path, f'pair {key}')
        validate_supported(row, f'summary row {key}')
        validate_supported(pair, f'pair file {key}')
        for field in ('core', 'php', 'adapter', 'adapter_version', 'status', 'single_exit', 'multisite_exit',
                      'smoke_exit', 'activation_exit', 'activation_attempted', 'activation_inactive_start',
                      'activation_active_after', 'activation_smoke_ok', 'activation_cleanup_ok', 'ability_smoke',
                      'wordpress', 'php_version', 'php_release', 'tested_commit', 'source_digest', 'campaign_id'):
            if row.get(field) != pair.get(field):
                fail(f'summary row and pair differ on {field} for {key}')

    print(f'campaign_id={campaign["campaign_id"]}')
    print(f'adapter_version={final}')
except SystemExit:
    raise
except Exception as exc:
    fail(f'summary verification failed: {exc}')
PY
}

# ---------------------------------------------------------------------------
# F4: revision stamp, campaign init, receipt validation, live network check.
# ---------------------------------------------------------------------------
stamp_revision_at() {
  local local_dir="$1" target="$2" revision="$3" digest="$4"
  if [[ ! "$revision" =~ ^[0-9a-f]{40}$ ]]; then
    printf 'stamp_revision: XNETVN_REVISION must be 40 lowercase hex\n' >&2
    return 2
  fi
  XNETVN_STAMP_DIR="$local_dir" XNETVN_STAMP_TARGET="$target" XNETVN_STAMP_VALUE="$revision" python3 - <<'PY'
import os
import stat
import tempfile

local_dir = os.environ['XNETVN_STAMP_DIR']
target = os.environ['XNETVN_STAMP_TARGET']
value = os.environ['XNETVN_STAMP_VALUE']
if not os.path.isdir(local_dir) or os.path.islink(local_dir):
    raise SystemExit('stamp directory is not a real directory')
if os.path.islink(target):
    raise SystemExit('stamp target must not be a symlink')
fd, tmp = tempfile.mkstemp(prefix='.sync-revision-', dir=local_dir)
try:
    os.write(fd, (value + '\n').encode('utf-8'))
    os.fsync(fd)
    os.close(fd)
    fd = -1
    if os.path.islink(target):
        raise SystemExit('stamp target became a symlink')
    os.replace(tmp, target)
except BaseException:
    if fd >= 0:
        os.close(fd)
    try:
        os.unlink(tmp)
    except OSError:
        pass
    raise
st = os.lstat(target)
if not stat.S_ISREG(st.st_mode) or st.st_size == 0:
    raise SystemExit('stamp target is not a regular file after replace')
with open(target, 'rb') as handle:
    if handle.read() != (value + '\n').encode('utf-8'):
        raise SystemExit('stamp read-back mismatch')
PY
  printf 'stamped_revision=%s source_digest=%s\n' "$revision" "$digest"
}

init_campaign_at() {
  local i_matrix="$1" i_archive_parent="$2" i_campaign="$3" i_logs="$4" i_commit="$5" i_digest="$6"
  XNETVN_INIT_MATRIX="$i_matrix" XNETVN_INIT_ARCHIVE_PARENT="$i_archive_parent" \
  XNETVN_INIT_CAMPAIGN="$i_campaign" XNETVN_INIT_LOGS="$i_logs" \
  XNETVN_INIT_COMMIT="$i_commit" XNETVN_INIT_DIGEST="$i_digest" python3 - <<'PY'
import datetime
import json
import os
import secrets
import shutil
import tempfile

if os.environ.get('MATRIX_LOCK_HELD') != '1':
    raise SystemExit('campaign initialization requires the held matrix lock')
matrix_dir = os.environ['XNETVN_INIT_MATRIX']
archive_parent = os.environ['XNETVN_INIT_ARCHIVE_PARENT']
campaign_path = os.environ['XNETVN_INIT_CAMPAIGN']
logs_dir = os.environ['XNETVN_INIT_LOGS']
commit = os.environ['XNETVN_INIT_COMMIT']
digest = os.environ['XNETVN_INIT_DIGEST']
if len(commit) != 40 or any(c not in '0123456789abcdef' for c in commit):
    raise SystemExit('campaign commit is not 40 lowercase hex')
if len(digest) != 64 or any(c not in '0123456789abcdef' for c in digest):
    raise SystemExit('campaign digest is not 64 lowercase hex')
if not os.path.isdir(archive_parent) or os.path.islink(archive_parent):
    raise SystemExit('archive parent is not a real directory')
if os.path.lexists(matrix_dir):
    if os.path.islink(matrix_dir) or not os.path.isdir(matrix_dir):
        raise SystemExit('matrix directory is not a real directory')
    stamp = datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%SZ')
    archive = os.path.join(archive_parent, f'compat-matrix-archive-{stamp}-{secrets.token_hex(3)}')
    if os.path.lexists(archive):
        raise SystemExit('archive target already exists')
    os.rename(matrix_dir, archive)
if os.path.lexists(matrix_dir):
    raise SystemExit('matrix directory still exists after archive')
os.mkdir(matrix_dir, 0o755)
os.mkdir(logs_dir, 0o755)
if os.path.lexists(campaign_path):
    raise SystemExit('campaign.json already exists at fresh start')
campaign = {
    'campaign_id': secrets.token_hex(16),
    'tested_commit': commit,
    'source_digest': digest,
    'started_at': datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'),
}
fd, tmp = tempfile.mkstemp(prefix='.campaign-', dir=matrix_dir)
try:
    os.chmod(tmp, 0o600)
    with os.fdopen(fd, 'w', encoding='utf-8') as handle:
        json.dump(campaign, handle, indent=2, sort_keys=True)
        handle.write('\n')
        handle.flush()
        os.fsync(handle.fileno())
    os.replace(tmp, campaign_path)
except BaseException:
    try:
        os.unlink(tmp)
    except OSError:
        pass
    raise
with open(campaign_path, encoding='utf-8') as handle:
    if json.load(handle) != campaign:
        raise SystemExit('campaign read-back mismatch')
print(f'campaign_id={campaign["campaign_id"]} source_digest={digest}')
PY
}

main_file_sha256() {
  local path="$1" sha
  if [[ ! -f "$path" || -L "$path" ]]; then
    printf 'Adapter main file is missing or a symlink: %s\n' "$path" >&2
    return 1
  fi
  sha="$(sha256sum "$path" | awk '{print $1}')"
  if [[ ! "$sha" =~ ^[0-9a-f]{64}$ ]]; then
    printf 'Adapter main file sha256 is malformed.\n' >&2
    return 1
  fi
  printf '%s' "$sha"
}

validate_network_receipt() {
  local v_receipt="$1" v_campaign="$2" v_version="$3" v_commit="$4" v_digest="$5" v_main_sha="$6" v_campaign_id="$7" v_now="$8"
  python3 - "$v_receipt" "$v_campaign" "$v_version" "$v_commit" "$v_digest" "$v_main_sha" "$v_campaign_id" "$v_now" <<'PY'
import datetime
import json
import os
import re
import sys


def fail(message):
    print(message, file=sys.stderr)
    raise SystemExit(1)


def load_regular(path, label):
    if os.path.islink(path) or not os.path.isfile(path):
        fail(f'{label} is missing or not a regular non-symlink file')
    try:
        data = json.load(open(path, encoding='utf-8'))
    except Exception as exc:
        fail(f'{label} is not valid JSON: {exc}')
    if type(data) is not dict:
        fail(f'{label} is not an object')
    return data


def parse_utc(value, label):
    if not (type(value) is str and re.fullmatch(r'\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z', value)):
        fail(f'{label} timestamp is malformed')
    try:
        return datetime.datetime.strptime(value, '%Y-%m-%dT%H:%M:%SZ').replace(tzinfo=datetime.timezone.utc)
    except ValueError:
        fail(f'{label} timestamp is not a valid UTC date')


try:
    receipt_path, campaign_path, expected_version, expected_commit, expected_digest, expected_main_sha, expected_campaign_id, now_text = sys.argv[1:9]
    receipt = load_regular(receipt_path, 'receipt')
    campaign = load_regular(campaign_path, 'campaign')
    if not (type(receipt.get('path')) is str and receipt['path'] == '/sites/wpnetwork'):
        fail('receipt path mismatch')
    if not (type(receipt.get('live_check')) is bool and receipt['live_check'] is True):
        fail('receipt live_check is not boolean true')
    if not (type(receipt.get('plugin_get_exit')) is int and receipt['plugin_get_exit'] == 0):
        fail('receipt plugin_get_exit is not integer zero')
    if not (type(receipt.get('version')) is str and receipt['version'] == expected_version):
        fail('receipt version mismatch')
    if not (type(receipt.get('adapter_main_sha256')) is str and re.fullmatch(r'[0-9a-f]{64}', receipt['adapter_main_sha256']) and receipt['adapter_main_sha256'] == expected_main_sha):
        fail('receipt adapter_main_sha256 mismatch')
    if not (type(receipt.get('tested_commit')) is str and receipt['tested_commit'] == expected_commit):
        fail('receipt tested_commit mismatch')
    if not (type(receipt.get('source_digest')) is str and receipt['source_digest'] == expected_digest):
        fail('receipt source_digest mismatch')
    if not (type(receipt.get('campaign_id')) is str and receipt['campaign_id'] == campaign.get('campaign_id') and receipt['campaign_id'] == expected_campaign_id):
        fail('receipt campaign_id mismatch')
    if not (type(campaign.get('campaign_id')) is str and re.fullmatch(r'[0-9a-f]{32}', campaign['campaign_id'])):
        fail('campaign_id is not 32 hex')
    if not (type(campaign.get('tested_commit')) is str and campaign['tested_commit'] == expected_commit):
        fail('campaign tested_commit mismatch')
    if not (type(campaign.get('source_digest')) is str and campaign['source_digest'] == expected_digest):
        fail('campaign source_digest mismatch')
    started = parse_utc(campaign.get('started_at'), 'campaign started_at')
    checked = parse_utc(receipt.get('checked_at'), 'receipt checked_at')
    now = parse_utc(now_text, 'current utc')
    if checked < started:
        fail('receipt checked_at is earlier than campaign started_at')
    if checked > now + datetime.timedelta(seconds=60):
        fail('receipt checked_at is in the future')
    if started > now + datetime.timedelta(seconds=60):
        fail('campaign started_at is in the future')
except SystemExit:
    raise
except Exception as exc:
    fail(f'receipt validation failed: {exc}')
PY
}

run_wp_get_version() {
  local site_path="$1"
  env WORDPRESS_TABLE_PREFIX=ui_network_ XNETVN_RTL_DOMAIN="${RTL_DOMAIN_WPNETWORK:?}" XNETVN_RTL_ALIAS="${RTL_ALIAS_WPNETWORK:?}" \
    wp --allow-root --path="$site_path" --url="https://$RTL_DOMAIN_WPNETWORK" plugin get mcp-adapter --field=version
}

verify_network_core() {
  local v_matrix="$1" v_receipt="$2" v_campaign="$3" v_main_path="$4" v_wpnetwork="$5" v_core="$6" v_commit="$7" v_digest="$8" v_revision="$9"
  local final campaign_id campaign_meta
  final="$(core_final_adapter "$v_core")" || return 1
  if [[ -n "$v_revision" && "$v_revision" != "$v_commit" ]]; then
    printf 'XNETVN_REVISION does not match the current tested commit.\n' >&2
    return 1
  fi
  if ! campaign_meta="$(XNETVN_VN_CAMPAIGN="$v_campaign" XNETVN_VN_COMMIT="$v_commit" XNETVN_VN_DIGEST="$v_digest" python3 - <<'PY'
import datetime
import json
import os
import re
path = os.environ['XNETVN_VN_CAMPAIGN']
if os.path.islink(path) or not os.path.isfile(path):
    raise SystemExit(1)
data = json.load(open(path, encoding='utf-8'))
if type(data) is not dict:
    raise SystemExit(1)
if not (type(data.get('tested_commit')) is str and data['tested_commit'] == os.environ['XNETVN_VN_COMMIT']):
    raise SystemExit(1)
if not (type(data.get('source_digest')) is str and data['source_digest'] == os.environ['XNETVN_VN_DIGEST']):
    raise SystemExit(1)
if not (type(data.get('campaign_id')) is str and re.fullmatch(r'[0-9a-f]{32}', data['campaign_id'])):
    raise SystemExit(1)
when = data.get('started_at')
if not (type(when) is str and re.fullmatch(r'\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z', when)):
    raise SystemExit(1)
datetime.datetime.strptime(when, '%Y-%m-%dT%H:%M:%SZ')
print(data['campaign_id'])
PY
  )"; then
    printf 'Network campaign validation failed.\n' >&2
    return 1
  fi
  campaign_id="$campaign_meta"
  # Invalidate any prior receipt before attempting the live check.
  if [[ -L "$v_receipt" ]]; then
    printf 'Prior network receipt path is a symlink.\n' >&2
    return 1
  fi
  if [[ -e "$v_receipt" ]]; then
    if [[ ! -f "$v_receipt" ]]; then
      printf 'Prior network receipt path is not a regular file.\n' >&2
      return 1
    fi
    rm -f -- "$v_receipt" || return 1
    if [[ -e "$v_receipt" || -L "$v_receipt" ]]; then
      printf 'Prior network receipt could not be invalidated.\n' >&2
      return 1
    fi
  fi
  if [[ ! -f "$v_main_path" || -L "$v_main_path" ]]; then
    printf 'wpnetwork adapter main file is missing or a symlink.\n' >&2
    return 1
  fi
  local version='' wp_exit=0
  set +e
  version="$(run_wp_get_version "$v_wpnetwork" 2>/dev/null)"
  wp_exit=$?
  set -e
  version="$(printf '%s' "$version" | tr -d '[:space:]')"
  if [[ "$wp_exit" -ne 0 || "$version" != "$final" ]]; then
    printf 'Live wpnetwork adapter check failed (exit=%s version=%s).\n' "$wp_exit" "${version:-unavailable}" >&2
    return 1
  fi
  local main_sha
  main_sha="$(main_file_sha256 "$v_main_path")" || return 1
  local campaign_after
  campaign_after="$(XNETVN_VN_CAMPAIGN="$v_campaign" XNETVN_VN_COMMIT="$v_commit" XNETVN_VN_DIGEST="$v_digest" python3 - <<'PY'
import json
import os
path = os.environ['XNETVN_VN_CAMPAIGN']
if os.path.islink(path) or not os.path.isfile(path):
    raise SystemExit(1)
data = json.load(open(path, encoding='utf-8'))
if not (type(data) is dict and data.get('tested_commit') == os.environ['XNETVN_VN_COMMIT']
        and data.get('source_digest') == os.environ['XNETVN_VN_DIGEST']):
    raise SystemExit(1)
print(data.get('campaign_id', ''))
PY
  )" || { printf 'Campaign changed during live network check.\n' >&2; return 1; }
  if [[ "$campaign_after" != "$campaign_id" ]]; then
    printf 'Campaign id changed during live network check.\n' >&2
    return 1
  fi
  local checked_at payload
  checked_at="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  payload="$(XNETVN_VN_VERSION="$version" XNETVN_VN_SHA="$main_sha" XNETVN_VN_COMMIT="$v_commit" XNETVN_VN_DIGEST="$v_digest" XNETVN_VN_CAMPAIGN_ID="$campaign_id" XNETVN_VN_CHECKED="$checked_at" python3 - <<'PY'
import json
import os
print(json.dumps({
    'version': os.environ['XNETVN_VN_VERSION'],
    'adapter_main_sha256': os.environ['XNETVN_VN_SHA'],
    'plugin_get_exit': 0,
    'live_check': True,
    'path': '/sites/wpnetwork',
    'tested_commit': os.environ['XNETVN_VN_COMMIT'],
    'source_digest': os.environ['XNETVN_VN_DIGEST'],
    'campaign_id': os.environ['XNETVN_VN_CAMPAIGN_ID'],
    'checked_at': os.environ['XNETVN_VN_CHECKED'],
}))
PY
)"
  if ! atomic_json_write "$v_receipt" "$payload"; then
    printf 'Could not write the network receipt.\n' >&2
    return 1
  fi
  printf 'network receipt written: version=%s main_sha256=%s campaign=%s\n' "$version" "$main_sha" "$campaign_id"
}

# ---------------------------------------------------------------------------
# F5: per-pair isolated activation and smoke.
# ---------------------------------------------------------------------------
act_expected_suffixes() {
  printf '%s\n' options users usermeta posts comments postmeta commentmeta terms \
    term_taxonomy term_relationships termmeta links \
    xnetvn_agent_hub_wp_keys xnetvn_agent_hub_wp_audit
}

act_is_expected_name() {
  local name="$1" prefix="$2" suffix expected
  while IFS= read -r suffix; do
    expected="${prefix}${suffix}"
    if [[ "$name" == "$expected" ]]; then
      return 0
    fi
  done < <(act_expected_suffixes)
  return 1
}

act_generate_prefix() {
  local core="$1"
  python3 - "$core" <<'PY'
import secrets
import sys
core = sys.argv[1]
if core == '6.9':
    print('p69a' + secrets.token_hex(4) + '_')
elif core == '7.2':
    print('p72a' + secrets.token_hex(4) + '_')
else:
    raise SystemExit(1)
PY
}

act_write_tables_helper() {
  local target="$1"
  cat > "$target" <<'PHP'
<?php
if ( $argc < 4 ) {
	fwrite( STDERR, "usage\n" );
	exit( 2 );
}
$mode   = $argv[1];
$core   = $argv[2];
$prefix = $argv[3];
if ( preg_match( '/^p(?:69|72)a[0-9a-f]{8}_$/', $prefix ) !== 1 ) {
	fwrite( STDERR, "invalid prefix\n" );
	exit( 2 );
}
if ( '6.9' === $core ) {
	if ( preg_match( '/^p69a[0-9a-f]{8}_$/', $prefix ) !== 1 ) {
		exit( 2 );
	}
} elseif ( '7.2' === $core ) {
	if ( preg_match( '/^p72a[0-9a-f]{8}_$/', $prefix ) !== 1 ) {
		exit( 2 );
	}
} else {
	exit( 2 );
}
$suffixes = array(
	'options', 'users', 'usermeta', 'posts', 'comments', 'postmeta',
	'commentmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'links',
	'xnetvn_agent_hub_wp_keys', 'xnetvn_agent_hub_wp_audit',
);
$expected = array();
foreach ( $suffixes as $suffix ) {
	$expected[ $prefix . $suffix ] = true;
}
$link = @new mysqli(
	getenv( 'XNETVN_ACT_DB_HOST' ),
	getenv( 'XNETVN_ACT_DB_USER' ),
	getenv( 'XNETVN_ACT_DB_PASS' ),
	getenv( 'XNETVN_ACT_DB_NAME' )
);
if ( $link->connect_errno ) {
	exit( 1 );
}
if ( 'list' === $mode ) {
	$stmt = $link->prepare( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LEFT(TABLE_NAME, CHAR_LENGTH(?)) = ? ORDER BY TABLE_NAME' );
	if ( ! $stmt ) {
		exit( 1 );
	}
	$stmt->bind_param( 'ss', $prefix, $prefix );
	if ( ! $stmt->execute() ) {
		exit( 1 );
	}
	$result = $stmt->get_result();
	if ( ! $result ) {
		exit( 1 );
	}
	$names = array();
	while ( $row = $result->fetch_row() ) {
		$names[] = (string) $row[0];
	}
	$stmt->close();
	$link->close();
	echo json_encode( $names );
	exit( 0 );
}
if ( 'drop' === $mode ) {
	if ( $argc < 5 ) {
		exit( 2 );
	}
	$state_path = $argv[4];
	if ( is_link( $state_path ) || ! is_file( $state_path ) ) {
		exit( 1 );
	}
	$state = json_decode( (string) file_get_contents( $state_path ), true );
	if ( ! is_array( $state ) || ! isset( $state['owned_tables'] ) || ! is_array( $state['owned_tables'] ) ) {
		exit( 1 );
	}
	foreach ( $state['owned_tables'] as $name ) {
		if ( ! is_string( $name ) || ! isset( $expected[ $name ] ) ) {
			exit( 1 );
		}
	}
	foreach ( $state['owned_tables'] as $name ) {
		$escaped = str_replace( '`', '``', $name );
		if ( ! $link->query( 'DROP TABLE IF EXISTS `' . $escaped . '`' ) ) {
			$link->close();
			exit( 1 );
		}
	}
	$link->close();
	exit( 0 );
}
exit( 2 );
PHP
}

act_db_list() {
  local act_root="$1" core="$2" prefix="$3" binary="$4" php_ini="$5"
  if [[ -n "$php_ini" && -f "$php_ini" && ! -L "$php_ini" ]]; then
    env PHPRC="$php_ini" XNETVN_ACT_DB_HOST="${WORDPRESS_DB_HOST:?}" XNETVN_ACT_DB_NAME="${WORDPRESS_DB_NAME:?}" \
      XNETVN_ACT_DB_USER="${WORDPRESS_DB_USER:?}" XNETVN_ACT_DB_PASS="${RTL_DB_PASSWORD:?}" \
      "$binary" "$act_root/tables.php" list "$core" "$prefix"
  else
    env XNETVN_ACT_DB_HOST="${WORDPRESS_DB_HOST:?}" XNETVN_ACT_DB_NAME="${WORDPRESS_DB_NAME:?}" \
      XNETVN_ACT_DB_USER="${WORDPRESS_DB_USER:?}" XNETVN_ACT_DB_PASS="${RTL_DB_PASSWORD:?}" \
      "$binary" "$act_root/tables.php" list "$core" "$prefix"
  fi
}

act_db_drop() {
  local act_root="$1" core="$2" prefix="$3" binary="$4" php_ini="$5" state_path="$6"
  if [[ -n "$php_ini" && -f "$php_ini" && ! -L "$php_ini" ]]; then
    env PHPRC="$php_ini" XNETVN_ACT_DB_HOST="${WORDPRESS_DB_HOST:?}" XNETVN_ACT_DB_NAME="${WORDPRESS_DB_NAME:?}" \
      XNETVN_ACT_DB_USER="${WORDPRESS_DB_USER:?}" XNETVN_ACT_DB_PASS="${RTL_DB_PASSWORD:?}" \
      "$binary" "$act_root/tables.php" drop "$core" "$prefix" "$state_path"
  else
    env XNETVN_ACT_DB_HOST="${WORDPRESS_DB_HOST:?}" XNETVN_ACT_DB_NAME="${WORDPRESS_DB_NAME:?}" \
      XNETVN_ACT_DB_USER="${WORDPRESS_DB_USER:?}" XNETVN_ACT_DB_PASS="${RTL_DB_PASSWORD:?}" \
      "$binary" "$act_root/tables.php" drop "$core" "$prefix" "$state_path"
  fi
}

act_state_init() {
  local state_path="$1"
  XNETVN_ACT_STATE="$state_path" python3 - <<'PY'
import json
import os
import tempfile

path = os.environ['XNETVN_ACT_STATE']
if os.path.lexists(path):
    raise SystemExit('activation state already exists')
parent = os.path.dirname(path) or '.'
fd, tmp = tempfile.mkstemp(prefix='.act-state-', dir=parent)
try:
    os.chmod(tmp, 0o600)
    with os.fdopen(fd, 'w', encoding='utf-8') as handle:
        json.dump({'owned_tables': [], 'unexplained_tables': [],
                   'unexplained_ever_detected': False, 'stop_mutations': False}, handle)
        handle.flush()
        os.fsync(handle.fileno())
    os.replace(tmp, path)
except BaseException:
    try:
        os.unlink(tmp)
    except OSError:
        pass
    raise
PY
}

act_reconcile_phase() {
  local act_root="$1" core="$2" prefix="$3" phase="$4" binary="$5" php_ini="$6"
  local current=''
  if ! current="$(act_db_list "$act_root" "$core" "$prefix" "$binary" "$php_ini")"; then
    printf 'act_reconcile_phase: table list query failed\n' >&2
    return 1
  fi
  if ! XNETVN_ACT_STATE="$act_root/owned-state.json" XNETVN_ACT_CURRENT="$current" \
    XNETVN_ACT_PREFIX="$prefix" XNETVN_ACT_PHASE="$phase" python3 - <<'PY'
import json
import os
import tempfile

path = os.environ['XNETVN_ACT_STATE']
prefix = os.environ['XNETVN_ACT_PREFIX']
phase = int(os.environ['XNETVN_ACT_PHASE'])
try:
    current = json.loads(os.environ['XNETVN_ACT_CURRENT'])
except Exception:
    raise SystemExit('table list output is not JSON')
if type(current) is not list or any(type(item) is not str for item in current):
    raise SystemExit('table list is not a list of strings')
core_suffixes = ['options', 'users', 'usermeta', 'posts', 'comments', 'postmeta',
                 'commentmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'links']
plugin_suffixes = ['xnetvn_agent_hub_wp_keys', 'xnetvn_agent_hub_wp_audit']
expected = {prefix + s for s in core_suffixes + plugin_suffixes}
if os.path.islink(path) or not os.path.isfile(path):
    raise SystemExit('activation state is missing')
state = json.load(open(path, encoding='utf-8'))
owned = list(state.get('owned_tables', []))
unexplained = list(state.get('unexplained_tables', []))
new = sorted({name for name in current if name not in owned and name not in unexplained})
changed = False
added = []
for name in new:
    suffix = name[len(prefix):] if name.startswith(prefix) else ''
    allowed = name in expected and (
        (suffix in core_suffixes and phase >= 1) or (suffix in plugin_suffixes and phase >= 3)
    )
    if allowed:
        if name not in owned:
            owned.append(name)
            changed = True
    else:
        if name not in unexplained:
            unexplained.append(name)
            changed = True
        added.append(name)
if added:
    state['unexplained_ever_detected'] = True
    state['stop_mutations'] = True
    changed = True
state['owned_tables'] = sorted(set(owned))
state['unexplained_tables'] = sorted(set(unexplained))
if changed:
    parent = os.path.dirname(path) or '.'
    if os.path.islink(parent) or not os.path.isdir(parent):
        raise SystemExit('state parent invalid')
    fd, tmp = tempfile.mkstemp(prefix='.act-state-', dir=parent)
    try:
        os.chmod(tmp, 0o600)
        with os.fdopen(fd, 'w', encoding='utf-8') as handle:
            json.dump(state, handle, indent=2, sort_keys=True)
            handle.write('\n')
            handle.flush()
            os.fsync(handle.fileno())
        os.replace(tmp, path)
    except BaseException:
        try:
            os.unlink(tmp)
        except OSError:
            pass
        raise
print(f"owned={len(state['owned_tables'])} unexplained={len(state['unexplained_tables'])} stop={'true' if state['stop_mutations'] else 'false'}")
PY
  then
    return 1
  fi
}

act_state_flag() {
  local state_path="$1" key="$2"
  XNETVN_ACT_STATE="$state_path" XNETVN_ACT_KEY="$key" python3 - <<'PY'
import json
import os
state = json.load(open(os.environ['XNETVN_ACT_STATE'], encoding='utf-8'))
value = state.get(os.environ['XNETVN_ACT_KEY'])
if type(value) is bool:
    print('true' if value else 'false')
else:
    print('' if value is None else str(value))
PY
}

act_state_list() {
  local state_path="$1" key="$2"
  XNETVN_ACT_STATE="$state_path" XNETVN_ACT_KEY="$key" python3 - <<'PY'
import json
import os
state = json.load(open(os.environ['XNETVN_ACT_STATE'], encoding='utf-8'))
for item in state.get(os.environ['XNETVN_ACT_KEY'], []):
    print(item)
PY
}

act_preflight_tables() {
  local act_root="$1" core="$2" prefix="$3" binary="$4" php_ini="$5"
  local listing
  if ! listing="$(act_db_list "$act_root" "$core" "$prefix" "$binary" "$php_ini")"; then
    return 1
  fi
  XNETVN_ACT_CURRENT="$listing" python3 - <<'PY'
import json
import os
try:
    data = json.loads(os.environ['XNETVN_ACT_CURRENT'])
except Exception:
    raise SystemExit(1)
if type(data) is not list or len(data) != 0:
    raise SystemExit(1)
PY
}

act_status_is_exact() {
  local file="$1" expected="$2"
  XNETVN_ACT_STATUS_FILE="$file" XNETVN_ACT_EXPECTED="$expected" python3 - <<'PY'
import os
import sys
try:
    raw = open(os.environ['XNETVN_ACT_STATUS_FILE'], 'rb').read()
    text = raw.decode('utf-8')
except Exception:
    raise SystemExit(1)
if text.endswith('\n'):
    text = text[:-1]
if '\n' in text or '\r' in text:
    raise SystemExit(1)
if text != os.environ['XNETVN_ACT_EXPECTED']:
    raise SystemExit(1)
PY
}

act_write_result() {
  local result_path="$1" exit_value="$2" attempted="$3" inactive_start="$4" active_after="$5" smoke_ok="$6" cleanup_ok="$7"
  local payload
  payload="$(XNETVN_AR_EXIT="$exit_value" XNETVN_AR_ATTEMPTED="$attempted" XNETVN_AR_INACTIVE="$inactive_start" \
    XNETVN_AR_ACTIVE="$active_after" XNETVN_AR_SMOKE="$smoke_ok" XNETVN_AR_CLEANUP="$cleanup_ok" python3 - <<'PY'
import json
import os

exit_value = os.environ['XNETVN_AR_EXIT']
if exit_value == '':
    exit_value = None
else:
    exit_value = int(exit_value)
print(json.dumps({
    'activation_exit': exit_value,
    'activation_attempted': os.environ['XNETVN_AR_ATTEMPTED'] == 'true',
    'activation_inactive_start': os.environ['XNETVN_AR_INACTIVE'] == 'true',
    'activation_active_after': os.environ['XNETVN_AR_ACTIVE'] == 'true',
    'activation_smoke_ok': os.environ['XNETVN_AR_SMOKE'] == 'true',
    'activation_cleanup_ok': os.environ['XNETVN_AR_CLEANUP'] == 'true',
}))
PY
)"
  atomic_json_write "$result_path" "$payload"
}

act_cleanup_once() {
  if [[ "${act_cleanup_done:-false}" == 'true' ]]; then
    [[ "${act_cleanup_ok:-false}" == 'true' ]]
    return $?
  fi
  act_cleanup_done='true'
  if [[ "${MATRIX_LOCK_HELD:-}" != '1' ]]; then
    act_cleanup_ok='false'
    return 1
  fi
  local ok='true' rec_failed=0 drop_failed=0 remain_failed=0
  if [[ -n "${act_root:-}" && -d "$act_root" && ! -L "$act_root" ]]; then
    if ! act_reconcile_phase "$act_root" "$act_core" "$act_prefix" "${act_phase:-0}" "$act_binary" "$act_php_ini" >/dev/null; then
      rec_failed=1
    fi
  elif [[ "$rec_failed" -eq 0 ]]; then
    rec_failed=1
  fi
  local state_path="$act_root/owned-state.json"
  if [[ "$rec_failed" -eq 0 ]]; then
    local owned_list=''
    owned_list="$(act_state_list "$state_path" owned_tables 2>/dev/null || true)"
    if [[ -n "$owned_list" ]]; then
      if ! act_db_drop "$act_root" "$act_core" "$act_prefix" "$act_binary" "$act_php_ini" "$state_path"; then
        drop_failed=1
      fi
    fi
  else
    drop_failed=1
  fi
  if [[ "$rec_failed" -eq 0 && "$drop_failed" -eq 0 ]]; then
    local after='' count
    if ! after="$(act_db_list "$act_root" "$act_core" "$act_prefix" "$act_binary" "$act_php_ini")"; then
      remain_failed=1
    else
      count="$(XNETVN_ACT_CURRENT="$after" python3 - <<'PY'
import json
import os
try:
    data = json.loads(os.environ['XNETVN_ACT_CURRENT'])
except Exception:
    raise SystemExit(1)
print(len(data))
PY
)" || remain_failed=1
      if [[ "${count:-1}" != '0' ]]; then
        remain_failed=1
      fi
    fi
  fi
  local unexplained_ever='false' unexplained_list=''
  if [[ -f "$state_path" && ! -L "$state_path" ]]; then
    unexplained_ever="$(act_state_flag "$state_path" unexplained_ever_detected 2>/dev/null || printf 'true')"
    unexplained_list="$(act_state_list "$state_path" unexplained_tables 2>/dev/null || printf 'unknown')"
  else
    unexplained_ever='true'
  fi
  if [[ "$rec_failed" -ne 0 || "$drop_failed" -ne 0 || "$remain_failed" -ne 0 || "$unexplained_ever" != 'false' || -n "$unexplained_list" ]]; then
    ok='false'
  fi
  local removed='true'
  if [[ -n "${act_root:-}" && "$act_root" == *'/compat-matrix-act-'* ]]; then
    if [[ -L "$act_root" ]]; then
      removed='false'
    elif [[ -d "$act_root" ]]; then
      rm -rf -- "$act_root" || removed='false'
      [[ ! -e "$act_root" && ! -L "$act_root" ]] || removed='false'
    fi
  else
    removed='false'
  fi
  if [[ "$removed" != 'true' ]]; then
    ok='false'
  fi
  act_cleanup_ok="$ok"
  if [[ -n "${act_result_file:-}" ]]; then
    act_write_result "$act_result_file" "${act_activation_exit:-}" "${act_activation_attempted:-false}" \
      "${act_activation_inactive_start:-false}" "${act_activation_active_after:-false}" \
      "${act_activation_smoke_ok:-false}" "$act_cleanup_ok" || true
  fi
  if [[ "$act_cleanup_ok" == 'true' ]]; then
    return 0
  fi
  return 1
}

act_on_exit() {
  local status=$?
  trap - EXIT INT TERM
  set +e
  if [[ "${act_cleanup_armed:-false}" == 'true' && "${act_cleanup_done:-false}" != 'true' ]]; then
    if ! act_cleanup_once; then
      if [[ "$status" -eq 0 ]]; then
        status=1
      fi
    fi
  fi
  exit "$status"
}

run_pair_activation() {
  local act_core="$1" act_php_line="$2" act_binary="$3" act_php_actual="$4" act_result_file="$5"
  act_cleanup_armed='false'
  act_cleanup_done='false'
  act_cleanup_ok='false'
  act_activation_exit=''
  act_activation_attempted='false'
  act_activation_inactive_start='false'
  act_activation_active_after='false'
  act_activation_smoke_ok='false'
  act_phase=0
  act_php_ini="$PWD/.local/php-matrix/php.ini"
  if [[ ! -f "$act_php_ini" || -L "$act_php_ini" ]]; then
    act_php_ini=''
  fi
  act_prefix="$(act_generate_prefix "$act_core")" || return 1
  act_root="$(mktemp -d /work/.local/compat-matrix-act-XXXXXX)" || return 1
  if [[ ! -d "$act_root" || -L "$act_root" ]]; then
    return 1
  fi
  chmod 0700 "$act_root"
  trap act_on_exit EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM
  act_cleanup_armed='true'
  act_write_tables_helper "$act_root/tables.php" || exit 1
  act_state_init "$act_root/owned-state.json" || exit 1
  if ! act_preflight_tables "$act_root" "$act_core" "$act_prefix" "$act_binary" "$act_php_ini"; then
    printf 'Activation fixture preflight refused occupied tables or failed query.\n' >&2
    exit 1
  fi
  local core_src='/sites/wp69/'
  if [[ "$act_core" == '7.2' ]]; then
    core_src='/opt/wp-core/7.2/'
  fi
  mkdir "$act_root/site" "$act_root/content" "$act_root/content/themes" "$act_root/content/plugins" \
    "$act_root/content/uploads" "$act_root/content/mu-plugins" || exit 1
  chmod 0700 "$act_root/content" "$act_root/content/themes" "$act_root/content/plugins" \
    "$act_root/content/uploads" "$act_root/content/mu-plugins" 2>/dev/null || true
  rsync -a --exclude 'wp-config.php' --exclude 'wp-content' "$core_src" "$act_root/site/" || exit 1
  python3 - "$core_src/wp-content/themes" "$act_root/content/themes" <<'PY'
import os
import shutil
import sys

source, target = sys.argv[1], sys.argv[2]
for directory, dirs, files in os.walk(source, followlinks=False):
    for name in list(dirs) + list(files):
        full = os.path.join(directory, name)
        if os.path.islink(full):
            raise SystemExit('theme source contains a symlink')
for entry in os.listdir(source):
    full = os.path.join(source, entry)
    dest = os.path.join(target, entry)
    if os.path.islink(full):
        raise SystemExit('theme source contains a symlink')
    if os.path.isdir(full):
        shutil.copytree(full, dest, symlinks=False)
    elif os.path.isfile(full):
        shutil.copy2(full, dest)
PY
  ln -s /work "$act_root/content/plugins/xnetvn-agent-hub-wp" || exit 1
  ln -s /sites/wp69/wp-content/plugins/mcp-adapter "$act_root/content/plugins/mcp-adapter" || exit 1
  printf '%s\n' "<?php add_filter('pre_wp_mail', '__return_true', PHP_INT_MAX);" > "$act_root/content/mu-plugins/disable-mail.php" || exit 1
  cat > "$act_root/site/wp-config.php" <<'PHP'
<?php
define( 'DB_NAME', getenv( 'XNETVN_ACT_DB_NAME' ) );
define( 'DB_USER', getenv( 'XNETVN_ACT_DB_USER' ) );
define( 'DB_PASSWORD', getenv( 'XNETVN_ACT_DB_PASS' ) );
define( 'DB_HOST', getenv( 'XNETVN_ACT_DB_HOST' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', false );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_HOME', 'http://example.test' );
define( 'WP_SITEURL', 'http://example.test' );
define( 'WP_CONTENT_URL', 'http://example.test/wp-content' );
$table_prefix = '__ACT_PREFIX__';
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
PHP
  python3 - "$act_root/site/wp-config.php" "$act_root/content" "$act_prefix" <<'PY'
import sys
path, content_dir, prefix = sys.argv[1], sys.argv[2], sys.argv[3]
text = open(path, encoding='utf-8').read()
text = text.replace("$table_prefix = '__ACT_PREFIX__';", "$table_prefix = '" + prefix + "';")
needle = "define( 'WP_HOME', 'http://example.test' );"
text = text.replace(needle, "define( 'WP_CONTENT_DIR', '" + content_dir + "' );\n" + needle)
open(path, 'w', encoding='utf-8').write(text)
PY
  chmod 0600 "$act_root/site/wp-config.php"
  if [[ -n "$act_php_ini" ]]; then
    PHPRC="$act_php_ini" "$act_binary" -l "$act_root/site/wp-config.php" >/dev/null || exit 1
  else
    "$act_binary" -l "$act_root/site/wp-config.php" >/dev/null || exit 1
  fi

  act_wp() {
    if [[ -n "$act_php_ini" ]]; then
      env PHPRC="$act_php_ini" WORDPRESS_TABLE_PREFIX="$act_prefix" \
        XNETVN_ACT_DB_HOST="${WORDPRESS_DB_HOST:?}" XNETVN_ACT_DB_NAME="${WORDPRESS_DB_NAME:?}" \
        XNETVN_ACT_DB_USER="${WORDPRESS_DB_USER:?}" XNETVN_ACT_DB_PASS="${RTL_DB_PASSWORD:?}" \
        "$act_binary" /usr/local/bin/wp --allow-root --path="$act_root/site" --url="http://example.test" "$@"
    else
      env WORDPRESS_TABLE_PREFIX="$act_prefix" \
        XNETVN_ACT_DB_HOST="${WORDPRESS_DB_HOST:?}" XNETVN_ACT_DB_NAME="${WORDPRESS_DB_NAME:?}" \
        XNETVN_ACT_DB_USER="${WORDPRESS_DB_USER:?}" XNETVN_ACT_DB_PASS="${RTL_DB_PASSWORD:?}" \
        "$act_binary" /usr/local/bin/wp --allow-root --path="$act_root/site" --url="http://example.test" "$@"
    fi
  }
  act_stop_check() {
    if [[ "$(act_state_flag "$act_root/owned-state.json" stop_mutations)" == 'true' ]]; then
      return 1
    fi
    return 0
  }
  act_phase=1
  act_stop_check || exit 1
  local admin_password install_exit=0
  admin_password="$(python3 -c 'import secrets; print(secrets.token_urlsafe(18))')"
  set +e
  act_wp core install --url=http://example.test --title=Activation-Fixture --admin_user=admin \
    --admin_password="$admin_password" --admin_email=admin@example.test --skip-email > "$act_root/core-install.log" 2>&1
  install_exit=$?
  set -e
  act_reconcile_phase "$act_root" "$act_core" "$act_prefix" 1 "$act_binary" "$act_php_ini" >/dev/null || exit 1
  if [[ "$install_exit" -ne 0 ]]; then
    printf 'Activation fixture core install failed.\n' >&2
    exit 1
  fi
  act_phase=2
  act_stop_check || exit 1
  local status_exit=0
  set +e
  act_wp plugin list --name=xnetvn-agent-hub-wp --field=status > "$act_root/plugin-inactive.out" 2> "$act_root/plugin-inactive.err"
  status_exit=$?
  set -e
  if [[ "$status_exit" -eq 0 ]] && act_status_is_exact "$act_root/plugin-inactive.out" inactive; then
    act_activation_inactive_start='true'
  else
    act_activation_inactive_start='false'
    exit 1
  fi
  act_phase=2
  act_stop_check || exit 1
  local adapter_exit=0
  set +e
  act_wp plugin activate mcp-adapter > "$act_root/adapter-activate.log" 2>&1
  adapter_exit=$?
  set -e
  act_reconcile_phase "$act_root" "$act_core" "$act_prefix" 2 "$act_binary" "$act_php_ini" >/dev/null || exit 1
  if [[ "$adapter_exit" -ne 0 ]]; then
    printf 'Activation fixture adapter activation failed.\n' >&2
    exit 1
  fi
  set +e
  act_wp plugin list --name=mcp-adapter --field=status > "$act_root/adapter-status.out" 2> "$act_root/adapter-status.err"
  status_exit=$?
  set -e
  if [[ "$status_exit" -ne 0 ]] || ! act_status_is_exact "$act_root/adapter-status.out" active; then
    printf 'Activation fixture adapter is not active.\n' >&2
    exit 1
  fi
  act_phase=3
  act_stop_check || exit 1
  set +e
  act_wp plugin list --name=xnetvn-agent-hub-wp --field=status > "$act_root/plugin-inactive2.out" 2> "$act_root/plugin-inactive2.err"
  status_exit=$?
  set -e
  if [[ "$status_exit" -ne 0 ]] || ! act_status_is_exact "$act_root/plugin-inactive2.out" inactive; then
    printf 'Activation fixture plugin is not inactive immediately before activation.\n' >&2
    exit 1
  fi
  act_activation_attempted='true'
  local activation_exit=0
  set +e
  act_wp plugin activate xnetvn-agent-hub-wp > "$act_root/plugin-activate.log" 2>&1
  activation_exit=$?
  set -e
  act_activation_exit="$activation_exit"
  act_reconcile_phase "$act_root" "$act_core" "$act_prefix" 3 "$act_binary" "$act_php_ini" >/dev/null || exit 1
  set +e
  act_wp plugin list --name=xnetvn-agent-hub-wp --field=status > "$act_root/plugin-active.out" 2> "$act_root/plugin-active.err"
  status_exit=$?
  set -e
  if [[ "$status_exit" -eq 0 ]] && act_status_is_exact "$act_root/plugin-active.out" active; then
    act_activation_active_after='true'
  else
    act_activation_active_after='false'
  fi
  if act_stop_check; then
    act_phase=4
    local smoke_file="$act_root/smoke-act-value.txt" smoke_exit=0
    if XNETVN_SMOKE_ACT_PATH="$smoke_file" python3 - <<'PY'
import os
path = os.environ['XNETVN_SMOKE_ACT_PATH']
if os.path.lexists(path):
    raise SystemExit(1)
fd = os.open(path, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
os.close(fd)
PY
    then
      set +e
      XNETVN_SMOKE_ACT_FILE="$smoke_file" act_wp eval \
        'file_put_contents(getenv("XNETVN_SMOKE_ACT_FILE"), get_bloginfo("version")."|".PHP_VERSION."|".(wp_has_ability("xnetvn/get-site-info")?"ok":"missing"));' \
        > "$act_root/smoke-act.log" 2>&1
      smoke_exit=$?
      set -e
      if [[ "$smoke_exit" -eq 0 && -f "$smoke_file" && ! -L "$smoke_file" ]]; then
        if XNETVN_SMOKE_ACT_PATH="$smoke_file" XNETVN_EXPECT="${act_core}|${act_php_actual}|ok" python3 - <<'PY'
import os
try:
    raw = open(os.environ['XNETVN_SMOKE_ACT_PATH'], 'rb').read()
    if raw != os.environ['XNETVN_EXPECT'].encode('utf-8'):
        raise SystemExit(1)
except Exception:
    raise SystemExit(1)
PY
        then
          act_activation_smoke_ok='true'
        fi
      fi
    fi
  fi
  if act_cleanup_once; then
    exit 0
  fi
  exit 1
}

# ---------------------------------------------------------------------------
# Summary writing and pair execution.
# ---------------------------------------------------------------------------
write_summary() {
  local commit="$1" digest="$2"
  XNETVN_SUMMARY_COMMIT="$commit" XNETVN_SUMMARY_DIGEST="$digest" \
  XNETVN_SUMMARY_MATRIX="$matrix_dir" XNETVN_SUMMARY_PLAN="$plan_file" \
  XNETVN_SUMMARY_CORE="$core_file" XNETVN_SUMMARY_CAMPAIGN="$campaign_file" \
  python3 - <<'PY'
import datetime
import json
import os
import sys
import tempfile

matrix_dir = os.environ['XNETVN_SUMMARY_MATRIX']
plan_file = os.environ['XNETVN_SUMMARY_PLAN']
core_file = os.environ['XNETVN_SUMMARY_CORE']
campaign_path = os.environ['XNETVN_SUMMARY_CAMPAIGN']
commit = os.environ['XNETVN_SUMMARY_COMMIT']
digest = os.environ['XNETVN_SUMMARY_DIGEST']
if os.path.islink(campaign_path) or not os.path.isfile(campaign_path):
    raise SystemExit('campaign.json is missing')
campaign = json.load(open(campaign_path, encoding='utf-8'))
if type(campaign) is not dict or campaign.get('tested_commit') != commit or campaign.get('source_digest') != digest:
    raise SystemExit('campaign.json does not match the summary commit and digest')
campaign_id = campaign.get('campaign_id')
if not (type(campaign_id) is str and len(campaign_id) == 32 and all(c in '0123456789abcdef' for c in campaign_id)):
    raise SystemExit('campaign_id is malformed')
plan = json.load(open(plan_file, encoding='utf-8'))
core = json.load(open(core_file, encoding='utf-8'))
final = core['adapter_version_final']
rows = []
for entry in plan['pairs']:
    core_version = entry['core']
    php_line = entry['php']
    expected_adapter = final if entry['adapter'] == 'newest' else entry['adapter']
    if entry['status'] == 'unsupported-by-core':
        rows.append({
            'core': core_version,
            'php': php_line,
            'adapter': final,
            'single_exit': None,
            'multisite_exit': None,
            'smoke_exit': None,
            'activation_exit': None,
            'activation_attempted': False,
            'activation_inactive_start': False,
            'activation_active_after': False,
            'activation_smoke_ok': False,
            'activation_cleanup_ok': False,
            'status': 'unsupported-by-core',
            'source_url': entry['source_url'],
            'checked_date': entry['checked_date'],
            'wordpress': core_version,
            'php_version': None,
            'adapter_version': final,
            'tested_commit': commit,
            'source_digest': digest,
            'campaign_id': campaign_id,
            'reason': entry.get('quote', ''),
        })
        continue
    pair_file = os.path.join(matrix_dir, f'{core_version}-{php_line}-{expected_adapter}.json')
    if os.path.isfile(pair_file) and not os.path.islink(pair_file):
        row = json.load(open(pair_file, encoding='utf-8'))
        if (row.get('tested_commit') == commit and row.get('source_digest') == digest
                and row.get('campaign_id') == campaign_id):
            rows.append(row)
        else:
            state = 'stale'
            rows.append({
                'core': core_version, 'php': php_line, 'adapter': expected_adapter,
                'single_exit': None, 'multisite_exit': None, 'smoke_exit': None,
                'activation_exit': None, 'activation_attempted': False,
                'activation_inactive_start': False, 'activation_active_after': False,
                'activation_smoke_ok': False, 'activation_cleanup_ok': False,
                'status': state, 'source_url': entry['source_url'],
                'checked_date': entry['checked_date'], 'wordpress': core_version,
                'php_version': None, 'adapter_version': expected_adapter,
                'tested_commit': commit, 'source_digest': digest, 'campaign_id': campaign_id,
            })
    else:
        rows.append({
            'core': core_version, 'php': php_line, 'adapter': expected_adapter,
            'single_exit': None, 'multisite_exit': None, 'smoke_exit': None,
            'activation_exit': None, 'activation_attempted': False,
            'activation_inactive_start': False, 'activation_active_after': False,
            'activation_smoke_ok': False, 'activation_cleanup_ok': False,
            'status': 'missing', 'source_url': entry['source_url'],
            'checked_date': entry['checked_date'], 'wordpress': core_version,
            'php_version': None, 'adapter_version': expected_adapter,
            'tested_commit': commit, 'source_digest': digest, 'campaign_id': campaign_id,
        })
summary = {
    'tested_commit': commit,
    'adapter_version': final,
    'source_digest': digest,
    'campaign_id': campaign_id,
    'generated_at': datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'),
    'rows': rows,
}
if os.path.islink(matrix_dir) or not os.path.isdir(matrix_dir):
    raise SystemExit('matrix directory is not a real directory')
tmp = os.path.join(matrix_dir, '.summary.tmp')
with open(tmp, 'w', encoding='utf-8') as handle:
    json.dump(summary, handle, indent=2, sort_keys=True)
    handle.write('\n')
    handle.flush()
    os.fsync(handle.fileno())
os.replace(tmp, os.path.join(matrix_dir, 'summary.json'))
PY
}

pair_php_binary() {
  python3 - "$php_manifest" "$1" <<'PY'
import json
import sys

data = json.load(open(sys.argv[1], encoding='utf-8'))
line = sys.argv[2]
for item in data:
    if item['line'] == line:
        print(item['version'])
        print(item['path'])
        raise SystemExit(0)
raise SystemExit(1)
PY
}

run_pair() {
  [[ "${MATRIX_LOCK_HELD:-}" == '1' ]] || { printf 'run_pair requires the held matrix lock.\n' >&2; exit 3; }
  local core_version="$1" php_line="$2"
  local digest commit
  digest="$(source_digest)"
  commit="$(current_commit)"
  [[ "$commit" =~ ^[0-9a-f]{40}$ ]] || { printf 'A tested git commit is required (pass XNETVN_REVISION or run inside a git checkout).\n' >&2; exit 2; }
  if [[ ! -f "$campaign_file" || -L "$campaign_file" ]]; then
    printf 'campaign.json is missing; run --init-campaign first.\n' >&2
    exit 3
  fi
  local campaign_id
  campaign_id="$(XNETVN_RP_CAMPAIGN="$campaign_file" XNETVN_RP_COMMIT="$commit" XNETVN_RP_DIGEST="$digest" python3 - <<'PY'
import json
import os
import sys
campaign = json.load(open(os.environ['XNETVN_RP_CAMPAIGN'], encoding='utf-8'))
if type(campaign) is not dict or campaign.get('tested_commit') != os.environ['XNETVN_RP_COMMIT'] or campaign.get('source_digest') != os.environ['XNETVN_RP_DIGEST']:
    raise SystemExit(1)
cid = campaign.get('campaign_id')
if not (type(cid) is str and len(cid) == 32):
    raise SystemExit(1)
print(cid)
PY
  )" || { printf 'campaign.json does not match the current commit and digest.\n' >&2; exit 3; }
  case "$core_version" in
    6.9|6.9.0) core_version='6.9' ;;
    7.2|7.2.0) core_version='7.2' ;;
    *) printf 'Unsupported core version: %s\n' "$core_version" >&2; exit 2 ;;
  esac
  case "$php_line" in
    8.2|8.3|8.4|8.5|8.6) ;;
    *) printf 'Unsupported PHP line: %s\n' "$php_line" >&2; exit 2 ;;
  esac
  if python3 - "$plan_file" "$core_version" "$php_line" <<'PY'
import json
import sys
plan = json.load(open(sys.argv[1], encoding='utf-8'))
core, php = sys.argv[2], sys.argv[3]
for entry in plan['pairs']:
    if entry['core'] == core and entry['php'] == php and entry['status'] == 'unsupported-by-core':
        raise SystemExit(0)
raise SystemExit(1)
PY
  then
    printf 'Pair %s + PHP %s is unsupported by core; not running tests.\n' "$core_version" "$php_line"
    write_summary "$commit" "$digest"
    return 0
  fi

  local adapter_version final_adapter
  adapter_version="$(current_adapter_version)"
  [[ -n "$adapter_version" ]] || { printf 'Could not read the installed adapter version.\n' >&2; exit 1; }
  final_adapter="$(core_final_adapter "$core_file")"
  local plan_adapter=''
  if [[ "$adapter_version" == '0.7.0' ]]; then
    if python3 - "$plan_file" "$core_version" "$php_line" '0.7.0' <<'PY'
import json
import sys
plan = json.load(open(sys.argv[1], encoding='utf-8'))
for entry in plan['pairs']:
    if entry['core'] == sys.argv[2] and entry['php'] == sys.argv[3] and entry['adapter'] == sys.argv[4] and entry['status'] == 'supported':
        raise SystemExit(0)
raise SystemExit(1)
PY
    then
      plan_adapter='0.7.0'
    fi
  elif [[ "$adapter_version" == "$final_adapter" ]]; then
    if python3 - "$plan_file" "$core_version" "$php_line" <<'PY'
import json
import sys
plan = json.load(open(sys.argv[1], encoding='utf-8'))
for entry in plan['pairs']:
    if entry['core'] == sys.argv[2] and entry['php'] == sys.argv[3] and entry['adapter'] == 'newest' and entry['status'] == 'supported':
        raise SystemExit(0)
raise SystemExit(1)
PY
    then
      plan_adapter="$final_adapter"
    fi
  fi
  if [[ -z "$plan_adapter" ]]; then
    printf 'The installed adapter version %s does not match a supported planned pair for %s + PHP %s.\n' "$adapter_version" "$core_version" "$php_line" >&2
    exit 3
  fi

  local version binary
  version="$(pair_php_binary "$php_line" | sed -n '1p')"
  binary="$(pair_php_binary "$php_line" | sed -n '2p')"
  [[ -n "$version" && -n "$binary" ]] || { printf 'PHP %s is missing from the manifest.\n' "$php_line" >&2; exit 2; }
  if [[ ! -x "$binary" ]]; then
    bash infra/remote/build-php-matrix.sh "$php_line"
  fi
  [[ -x "$binary" ]] || { printf 'PHP %s binary is unavailable.\n' "$php_line" >&2; exit 1; }

  local site site_path prefix site_prefix site_domain alias
  if [[ "$core_version" == '6.9' ]]; then
    site='wp69'; site_path='/sites/wp69'; prefix='integration69_'; site_prefix='site69_'; site_domain="${RTL_DOMAIN_WP69:?}"; alias="${RTL_ALIAS_WP69:?}"
  else
    site='wp71'; site_path='/sites/wp71'; prefix='integration71_'; site_prefix='site71_'; site_domain="${RTL_DOMAIN_WP71:?}"; alias="${RTL_ALIAS_WP71:?}"
  fi
  local single_log="$logs_dir/$core_version-$php_line-$plan_adapter-single.log"
  local multi_log="$logs_dir/$core_version-$php_line-$plan_adapter-multisite.log"
  local single_exit=0 multi_exit=0 smoke_exit=0
  set +e
  env WP_MULTISITE=0 XNETVN_TEST_MULTISITE=0 \
    XNETVN_PHP_BINARY="$binary" XNETVN_REVISION="$commit" \
    XNETVN_RTL_SITE_PATH="$site_path" XNETVN_RTL_TABLE_PREFIX="$prefix" \
    bash infra/remote/run-integration.sh "$core_version" > "$single_log" 2>&1
  single_exit=$?
  env WP_MULTISITE=1 XNETVN_TEST_MULTISITE=1 \
    XNETVN_PHP_BINARY="$binary" XNETVN_REVISION="$commit" \
    XNETVN_RTL_SITE_PATH="$site_path" XNETVN_RTL_TABLE_PREFIX="$prefix" \
    bash infra/remote/run-integration.sh "$core_version" > "$multi_log" 2>&1
  multi_exit=$?
  set -e

  local php_actual
  php_actual="$("$binary" -n -r 'echo PHP_VERSION;')"
  local act_result_file="$matrix_dir/.activation-result-$$-$RANDOM.json"
  local activation_rc=0
  set +e
  ( run_pair_activation "$core_version" "$php_line" "$binary" "$php_actual" "$act_result_file" )
  activation_rc=$?
  set -e
  local activation_exit='' activation_attempted='false' activation_inactive_start='false'
  local activation_active_after='false' activation_smoke_ok='false' activation_cleanup_ok='false'
  if [[ -f "$act_result_file" && ! -L "$act_result_file" ]]; then
    activation_exit="$(XNETVN_AR_FILE="$act_result_file" python3 - <<'PY'
import json, os
v = json.load(open(os.environ['XNETVN_AR_FILE'], encoding='utf-8')).get('activation_exit')
print('' if v is None else str(v))
PY
)"
    activation_attempted="$(XNETVN_AR_FILE="$act_result_file" python3 -c 'import json,os,sys; print("true" if json.load(open(os.environ["XNETVN_AR_FILE"])).get("activation_attempted") is True else "false")')"
    activation_inactive_start="$(XNETVN_AR_FILE="$act_result_file" python3 -c 'import json,os,sys; print("true" if json.load(open(os.environ["XNETVN_AR_FILE"])).get("activation_inactive_start") is True else "false")')"
    activation_active_after="$(XNETVN_AR_FILE="$act_result_file" python3 -c 'import json,os,sys; print("true" if json.load(open(os.environ["XNETVN_AR_FILE"])).get("activation_active_after") is True else "false")')"
    activation_smoke_ok="$(XNETVN_AR_FILE="$act_result_file" python3 -c 'import json,os,sys; print("true" if json.load(open(os.environ["XNETVN_AR_FILE"])).get("activation_smoke_ok") is True else "false")')"
    activation_cleanup_ok="$(XNETVN_AR_FILE="$act_result_file" python3 -c 'import json,os,sys; print("true" if json.load(open(os.environ["XNETVN_AR_FILE"])).get("activation_cleanup_ok") is True else "false")')"
    rm -f -- "$act_result_file"
  fi

  local smoke_out smoke_line
  smoke_out="$(run_wp_cli_smoke "$site_path" "$site_prefix" "$site_domain" "$binary" "$logs_dir/$core_version-$php_line-$plan_adapter")" || smoke_out=""
  smoke_exit="$(printf '%s\n' "$smoke_out" | sed -n 's/^smoke_exit=//p')"
  [[ -n "$smoke_exit" ]] || smoke_exit=1
  local smoke_wordpress smoke_php smoke_ability plugin_lines phar_lines lib_lines
  local lib_dep_lines lib_warn_lines lib_fatal_lines lib_notice_lines
  smoke_wordpress="$(printf '%s\n' "$smoke_out" | sed -n 's/^smoke_wordpress=//p')"
  smoke_php="$(printf '%s\n' "$smoke_out" | sed -n 's/^smoke_php=//p')"
  smoke_ability="$(printf '%s\n' "$smoke_out" | sed -n 's/^smoke_ability=//p')"
  plugin_lines="$(printf '%s\n' "$smoke_out" | sed -n 's/^plugin_smoke_log_lines=//p')"
  phar_lines="$(printf '%s\n' "$smoke_out" | sed -n 's/^phar_deprecation_lines=//p')"
  lib_dep_lines="$(printf '%s\n' "$smoke_out" | sed -n 's/^library_deprecation_lines=//p')"
  lib_warn_lines="$(printf '%s\n' "$smoke_out" | sed -n 's/^library_warning_lines=//p')"
  lib_fatal_lines="$(printf '%s\n' "$smoke_out" | sed -n 's/^library_fatal_lines=//p')"
  lib_notice_lines="$(printf '%s\n' "$smoke_out" | sed -n 's/^library_notice_lines=//p')"
  [[ -n "$plugin_lines" ]] || plugin_lines=1
  [[ -n "$phar_lines" ]] || phar_lines=0
  [[ -n "$lib_dep_lines" ]] || lib_dep_lines=0
  [[ -n "$lib_warn_lines" ]] || lib_warn_lines=0
  [[ -n "$lib_fatal_lines" ]] || lib_fatal_lines=0
  [[ -n "$lib_notice_lines" ]] || lib_notice_lines=0

  local status='pass'
  if [[ "$single_exit" -ne 0 || "$multi_exit" -ne 0 || "$smoke_exit" -ne 0 || "$smoke_ability" != 'ok' \
        || "$smoke_wordpress" != "$core_version" || "$smoke_php" != "$php_actual" \
        || "$plugin_lines" != '0' || "$activation_rc" -ne 0 \
        || "$activation_exit" != '0' || "$activation_attempted" != 'true' \
        || "$activation_inactive_start" != 'true' || "$activation_active_after" != 'true' \
        || "$activation_smoke_ok" != 'true' || "$activation_cleanup_ok" != 'true' ]]; then
    status='fail'
  fi

  local plan_source plan_date
  plan_source="$(python3 - "$plan_file" "$core_version" "$php_line" "$plan_adapter" <<'PY'
import json
import sys
plan = json.load(open(sys.argv[1], encoding='utf-8'))
for entry in plan['pairs']:
    if entry['core'] == sys.argv[2] and entry['php'] == sys.argv[3]:
        if entry['status'] == 'unsupported-by-core':
            continue
        if sys.argv[4] == '0.7.0' and entry['adapter'] != '0.7.0':
            continue
        if sys.argv[4] != '0.7.0' and entry['adapter'] != 'newest':
            continue
        print(entry['source_url'])
        print(entry['checked_date'])
        raise SystemExit(0)
raise SystemExit(1)
PY
)"
  plan_date="$(printf '%s\n' "$plan_source" | sed -n '2p')"
  plan_source="$(printf '%s\n' "$plan_source" | sed -n '1p')"

  local pair_file="$matrix_dir/$core_version-$php_line-$plan_adapter.json"
  local pair_payload
  pair_payload="$(XNETVN_PAIR_CORE="$core_version" XNETVN_PAIR_PHP="$php_line" \
    XNETVN_PAIR_ADAPTER="$plan_adapter" XNETVN_PAIR_SINGLE="$single_exit" XNETVN_PAIR_MULTI="$multi_exit" \
    XNETVN_PAIR_SMOKE="$smoke_exit" XNETVN_PAIR_STATUS="$status" XNETVN_PAIR_SOURCE="$plan_source" \
    XNETVN_PAIR_DATE="$plan_date" XNETVN_PAIR_COMMIT="$commit" XNETVN_PAIR_DIGEST="$digest" \
    XNETVN_PAIR_VERSION="$version" XNETVN_PAIR_PHP_ACTUAL="$php_actual" XNETVN_PAIR_WP="$smoke_wordpress" \
    XNETVN_PAIR_ABILITY="$smoke_ability" XNETVN_PAIR_PLUGIN_LINES="$plugin_lines" \
    XNETVN_PAIR_PHAR_LINES="$phar_lines" XNETVN_PAIR_LIB_DEP="$lib_dep_lines" \
    XNETVN_PAIR_LIB_WARN="$lib_warn_lines" XNETVN_PAIR_LIB_FATAL="$lib_fatal_lines" \
    XNETVN_PAIR_LIB_NOTICE="$lib_notice_lines" XNETVN_PAIR_CAMPAIGN="$campaign_id" \
    XNETVN_PAIR_ACT_EXIT="$activation_exit" XNETVN_PAIR_ACT_ATTEMPTED="$activation_attempted" \
    XNETVN_PAIR_ACT_INACTIVE="$activation_inactive_start" XNETVN_PAIR_ACT_ACTIVE="$activation_active_after" \
    XNETVN_PAIR_ACT_SMOKE="$activation_smoke_ok" XNETVN_PAIR_ACT_CLEANUP="$activation_cleanup_ok" \
    python3 - <<'PY'
import datetime
import json
import os

act_exit = os.environ['XNETVN_PAIR_ACT_EXIT']
act_exit = None if act_exit == '' else int(act_exit)
row = {
    'core': os.environ['XNETVN_PAIR_CORE'],
    'php': os.environ['XNETVN_PAIR_PHP'],
    'adapter': os.environ['XNETVN_PAIR_ADAPTER'],
    'single_exit': int(os.environ['XNETVN_PAIR_SINGLE']),
    'multisite_exit': int(os.environ['XNETVN_PAIR_MULTI']),
    'smoke_exit': int(os.environ['XNETVN_PAIR_SMOKE']),
    'activation_exit': act_exit,
    'activation_attempted': os.environ['XNETVN_PAIR_ACT_ATTEMPTED'] == 'true',
    'activation_inactive_start': os.environ['XNETVN_PAIR_ACT_INACTIVE'] == 'true',
    'activation_active_after': os.environ['XNETVN_PAIR_ACT_ACTIVE'] == 'true',
    'activation_smoke_ok': os.environ['XNETVN_PAIR_ACT_SMOKE'] == 'true',
    'activation_cleanup_ok': os.environ['XNETVN_PAIR_ACT_CLEANUP'] == 'true',
    'status': os.environ['XNETVN_PAIR_STATUS'],
    'source_url': os.environ['XNETVN_PAIR_SOURCE'],
    'checked_date': os.environ['XNETVN_PAIR_DATE'],
    'wordpress': os.environ['XNETVN_PAIR_WP'],
    'php_version': os.environ['XNETVN_PAIR_PHP_ACTUAL'],
    'php_release': os.environ['XNETVN_PAIR_VERSION'],
    'adapter_version': os.environ['XNETVN_PAIR_ADAPTER'],
    'ability_smoke': os.environ['XNETVN_PAIR_ABILITY'],
    'plugin_smoke_log_lines': int(os.environ['XNETVN_PAIR_PLUGIN_LINES']),
    'phar_deprecation_lines': int(os.environ['XNETVN_PAIR_PHAR_LINES']),
    'library_deprecation_lines': int(os.environ['XNETVN_PAIR_LIB_DEP']),
    'library_warning_lines': int(os.environ['XNETVN_PAIR_LIB_WARN']),
    'library_fatal_lines': int(os.environ['XNETVN_PAIR_LIB_FATAL']),
    'library_notice_lines': int(os.environ['XNETVN_PAIR_LIB_NOTICE']),
    'tested_commit': os.environ['XNETVN_PAIR_COMMIT'],
    'source_digest': os.environ['XNETVN_PAIR_DIGEST'],
    'campaign_id': os.environ['XNETVN_PAIR_CAMPAIGN'],
    'checked_at': datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'),
}
print(json.dumps(row))
PY
)"
  atomic_json_write "$pair_file" "$pair_payload"
  write_summary "$commit" "$digest"
  printf 'Pair %s / PHP %s / adapter %s: single=%s multisite=%s smoke=%s activation=%s status=%s\n' \
    "$core_version" "$php_line" "$plan_adapter" "$single_exit" "$multi_exit" "$smoke_exit" "$activation_exit" "$status"
  if [[ "$status" != 'pass' ]]; then
    printf 'Pair logs: %s %s\n' "$single_log" "$multi_log" >&2
    return 1
  fi
  return 0
}

verify_only() {
  local digest commit adapter_version campaign_id verifier_out
  digest="$(source_digest)"
  commit="$(current_commit)"
  if [[ ! "$commit" =~ ^[0-9a-f]{40}$ ]]; then
    printf 'A tested git commit is required; refusing verify-only.\n' >&2
    return 1
  fi
  if ! verifier_out="$(run_verifier "$matrix_dir" "$plan_file" "$core_file" "$php_manifest" "$campaign_file" "$commit" "$digest")"; then
    return 1
  fi
  campaign_id="$(printf '%s\n' "$verifier_out" | sed -n 's/^campaign_id=//p')"
  adapter_version="$(printf '%s\n' "$verifier_out" | sed -n 's/^adapter_version=//p')"
  if [[ ! "$campaign_id" =~ ^[0-9a-f]{32}$ || -z "$adapter_version" ]]; then
    printf 'Verifier did not return campaign and adapter identity.\n' >&2
    return 1
  fi
  local site version
  for site in wp69 wp71; do
    version="$(bash infra/remote/run-wp.sh "$site" plugin get mcp-adapter --field=version 2>/dev/null | tr -d '[:space:]')"
    if [[ "$version" != "$adapter_version" ]]; then
      printf 'Adapter version mismatch on %s: %s != %s\n' "$site" "${version:-unavailable}" "$adapter_version" >&2
      return 1
    fi
    printf 'adapter %s on %s: %s\n' "$site" "$adapter_version" "$version"
  done
  local expected_live_main_sha
  expected_live_main_sha="$(main_file_sha256 /sites/wp69/wp-content/plugins/mcp-adapter/mcp-adapter.php)" || return 1
  local now_utc
  now_utc="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  if ! validate_network_receipt "$receipt_file" "$campaign_file" "$adapter_version" "$commit" "$digest" \
    "$expected_live_main_sha" "$campaign_id" "$now_utc"; then
    return 1
  fi
  printf 'adapter wpnetwork: %s (live network-phase receipt verified for campaign %s and commit %s, main sha256 %s)\n' \
    "$adapter_version" "$campaign_id" "$commit" "$expected_live_main_sha"

  local clean_code
  clean_code="$(curl --silent --insecure --noproxy '*' --connect-timeout 5 --max-time 20 --output /dev/null --write-out '%{http_code}' "$clean_site_url" || true)"
  if [[ "$clean_code" != '200' ]]; then
    printf 'Clean site %s returned HTTP %s\n' "$clean_site_url" "${clean_code:-000}" >&2
    return 1
  fi
  printf 'clean site %s: HTTP %s\n' "$clean_site_url" "$clean_code"
  if [[ ! -f "$clean_site_mountinfo" || -L "$clean_site_mountinfo" ]]; then
    printf 'Clean site mount inspection file is missing.\n' >&2
    return 1
  fi
  if ! python3 - "$clean_site_mountinfo" <<'PY'
import sys

mounts = []
with open(sys.argv[1], encoding='utf-8', errors='replace') as handle:
    for line in handle:
        parts = line.split()
        if len(parts) >= 5:
            mounts.append((parts[3], parts[4]))
targets = [target for _root, target in mounts]
if targets.count('/var/www/html') != 1:
    raise SystemExit('wp72clean must mount exactly one WordPress content root')
root = [root for root, target in mounts if target == '/var/www/html'][0]
if 'wp72clean_data' not in root:
    raise SystemExit('wp72clean WordPress content is not backed by wp72clean_data')
if any(target.startswith('/var/www/html/') for _root, target in mounts):
    raise SystemExit('wp72clean has an unexpected mount inside WordPress content')
if any('/opt/remote-test-lab/projects/' in root or root == '/work' or root.startswith('/work/') for root, _target in mounts):
    raise SystemExit('wp72clean has a project repository bind mount')
print('mounts verified: /var/www/html from wp72clean_data, no project bind mounts')
PY
  then
    return 1
  fi
  # Affirmative success lines appear only after every verification stage passed.
  printf 'summary verified\n'
  printf '%s\n' "$verifier_out"
  printf 'compat matrix verify-only: OK\n'
  return 0
}

verify_network_body() {
  local digest commit final_revision
  digest="$(source_digest)"
  commit="$(current_commit)"
  [[ "$commit" =~ ^[0-9a-f]{40}$ ]] || { printf 'A tested git commit is required.\n' >&2; return 1; }
  final_revision="${XNETVN_REVISION:-}"
  if [[ -n "$final_revision" && ! "$final_revision" =~ ^[0-9a-f]{40}$ ]]; then
    printf 'XNETVN_REVISION is malformed.\n' >&2
    return 1
  fi
  verify_network_core "$matrix_dir" "$receipt_file" "$campaign_file" \
    /sites/wpnetwork/wp-content/plugins/mcp-adapter/mcp-adapter.php \
    /sites/wpnetwork "$core_file" "$commit" "$digest" "$final_revision"
}

stamp_revision_body() {
  local revision="${XNETVN_REVISION:-}" digest
  [[ "$revision" =~ ^[0-9a-f]{40}$ ]] || { printf '--stamp-revision requires XNETVN_REVISION as 40 lowercase hex.\n' >&2; exit 2; }
  digest="$(source_digest)"
  stamp_revision_at /work/.local /work/.local/sync-revision "$revision" "$digest"
}

init_campaign_body() {
  [[ "${MATRIX_LOCK_HELD:-}" == '1' ]] || { printf '--init-campaign requires the held matrix lock.\n' >&2; exit 3; }
  local commit digest
  commit="$(current_commit)"
  [[ "$commit" =~ ^[0-9a-f]{40}$ ]] || { printf 'A tested git commit is required.\n' >&2; exit 2; }
  digest="$(source_digest)"
  init_campaign_at /work/.local/compat-matrix /work/.local \
    /work/.local/compat-matrix/campaign.json /work/.local/compat-matrix/logs "$commit" "$digest"
}

run_baseline_body() {
  [[ "${MATRIX_LOCK_HELD:-}" == '1' ]] || { printf '--run-baseline requires the held matrix lock.\n' >&2; exit 3; }
  local commit digest live_main
  local pair_rc=0
  final_adapter=''
  backup_root=''
  backup_main=''
  baseline_restored='false'
  commit="$(current_commit)"
  [[ "$commit" =~ ^[0-9a-f]{40}$ ]] || { printf 'A tested git commit is required.\n' >&2; exit 2; }
  digest="$(source_digest)"
  final_adapter="$(core_final_adapter "$core_file")"
  if [[ ! -f "$campaign_file" || -L "$campaign_file" ]]; then
    printf 'campaign.json is missing.\n' >&2
    exit 3
  fi
  XNETVN_BL_CAMPAIGN="$campaign_file" XNETVN_BL_COMMIT="$commit" XNETVN_BL_DIGEST="$digest" python3 - <<'PY' || exit 3
import json
import os
import re
campaign = json.load(open(os.environ['XNETVN_BL_CAMPAIGN'], encoding='utf-8'))
if type(campaign) is not dict or campaign.get('tested_commit') != os.environ['XNETVN_BL_COMMIT'] or campaign.get('source_digest') != os.environ['XNETVN_BL_DIGEST']:
    raise SystemExit(1)
if not (type(campaign.get('campaign_id')) is str and re.fullmatch(r'[0-9a-f]{32}', campaign['campaign_id'])):
    raise SystemExit(1)
PY
  local live_version
  live_version="$(current_adapter_version)"
  if [[ "$live_version" != "$final_adapter" ]]; then
    printf 'Baseline requires live wp69 adapter %s, found %s.\n' "$final_adapter" "${live_version:-unavailable}" >&2
    exit 3
  fi
  backup_root="$(mktemp -d /work/.local/compat-matrix-baseline-XXXXXX)" || exit 1
  chmod 0700 "$backup_root"
  rsync -a /sites/wp69/wp-content/plugins/mcp-adapter/ "$backup_root/backup/" || exit 1
  live_main="$(main_file_sha256 /sites/wp69/wp-content/plugins/mcp-adapter/mcp-adapter.php)" || exit 1
  backup_main="$(main_file_sha256 "$backup_root/backup/mcp-adapter.php")" || exit 1
  if [[ "$live_main" != "$backup_main" ]]; then
    printf 'Adapter backup hash mismatch.\n' >&2
    exit 1
  fi
  baseline_restore() {
    [[ -d "$backup_root/backup" && ! -L "$backup_root/backup" ]] || { printf 'Verified backup is missing.\n' >&2; return 1; }
    local failed=0 s v sha
    rsync -a --delete "$backup_root/backup/" /sites/wp69/wp-content/plugins/mcp-adapter/ || failed=1
    for s in wp69 wp71; do
      v="$(bash infra/remote/run-wp.sh "$s" plugin get mcp-adapter --field=version 2>/dev/null | tr -d '[:space:]')"
      if [[ "$v" != "$final_adapter" ]]; then
        failed=1
      fi
    done
    sha="$(main_file_sha256 /sites/wp69/wp-content/plugins/mcp-adapter/mcp-adapter.php 2>/dev/null || true)"
    if [[ "$sha" != "$backup_main" ]]; then
      failed=1
    fi
    if [[ "$failed" -ne 0 ]]; then
      printf 'Baseline adapter restore failed; verified backup preserved at %s\n' "$backup_root" >&2
      return 1
    fi
    rm -rf -- "$backup_root"
    return 0
  }
  baseline_on_exit() {
    local st=$?
    trap - EXIT INT TERM
    set +e
    if [[ "$baseline_restored" != 'true' ]]; then
      if baseline_restore; then
        baseline_restored='true'
      else
        exit 1
      fi
    fi
    exit "$st"
  }
  trap baseline_on_exit EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM

  local zip_path="$backup_root/mcp-adapter.0.7.0.zip" unpack_dir="$backup_root/unpacked"
  curl --fail --location --proto '=https' --output "$zip_path" \
    https://downloads.wordpress.org/plugin/mcp-adapter.0.7.0.zip || exit 1
  printf '%s  %s\n' '37494e71072cde9f486041bb292e1d7b2ab55670ffaf0252ad1ee656b16906ca' "$zip_path" | sha256sum --check >/dev/null || exit 1
  mkdir "$unpack_dir"
  unzip -q "$zip_path" -d "$unpack_dir" || exit 1
  rsync -a --delete "$unpack_dir/mcp-adapter/" /sites/wp69/wp-content/plugins/mcp-adapter/ || exit 1
  local v
  for s in wp69 wp71; do
    v="$(bash infra/remote/run-wp.sh "$s" plugin get mcp-adapter --field=version 2>/dev/null | tr -d '[:space:]')"
    if [[ "$v" != '0.7.0' ]]; then
      printf 'Baseline adapter install did not reach 0.7.0 on %s.\n' "$s" >&2
      exit 1
    fi
  done
  set +e
  run_pair '6.9' '8.2'
  pair_rc=$?
  set -e
  if ! baseline_restore; then
    exit 1
  fi
  baseline_restored='true'
  if [[ "$pair_rc" -ne 0 ]]; then
    exit 1
  fi
  trap - EXIT INT TERM
  printf 'Baseline pair passed and adapter %s was restored and verified.\n' "$final_adapter"
}

# ---------------------------------------------------------------------------
# F2 negative probes (internal lab-only modes; no pair JSON/summary writes).
# ---------------------------------------------------------------------------
# Probe lifecycle: cleanup is filesystem-only until the zero-table preflight
# succeeds and the first authorized DB mutation is about to start. Only then
# does the probe arm DB reconciliation and drops, with a sticky stop flag that
# prevents further mutations after any failure or listing error.
probe_authorize_phase() {
  local phase="$1"
  local state_path="${act_root:-}/owned-state.json"
  if [[ "${probe_cleanup_done:-false}" == 'true' || "${probe_stop:-false}" == 'true' ]]; then
    probe_stop='true'
    return 1
  fi
  if [[ -z "${act_root:-}" || ! -d "$act_root" || -L "$act_root" ]]; then
    probe_stop='true'
    return 1
  fi
  if [[ ! -f "$state_path" || -L "$state_path" ]]; then
    probe_stop='true'
    return 1
  fi
  local flag
  flag="$(act_state_flag "$state_path" stop_mutations 2>/dev/null || printf 'true')"
  if [[ "$flag" == 'true' ]]; then
    probe_stop='true'
    return 1
  fi
  local current="${probe_phase:-0}"
  if [[ ! "$phase" =~ ^[0-9]+$ || ! "$current" =~ ^[0-9]+$ ]]; then
    probe_stop='true'
    return 1
  fi
  if [[ "$phase" -lt "$current" || "$phase" -lt 1 ]]; then
    probe_stop='true'
    return 1
  fi
  probe_phase="$phase"
  probe_db_authorized='true'
  return 0
}

probe_cleanup_run() {
  if [[ "${probe_cleanup_done:-false}" == 'true' ]]; then
    [[ "${probe_cleanup_ok:-false}" == 'true' ]]
    return $?
  fi
  probe_cleanup_done='true'
  local ok='true'
  if [[ "${probe_cleanup_armed:-false}" != 'true' || "${MATRIX_LOCK_HELD:-}" != '1' ]]; then
    probe_cleanup_ok='false'
    return 1
  fi
  local state_path="${act_root:-}/owned-state.json"
  if [[ "${probe_db_authorized:-false}" == 'true' ]]; then
    local rec_failed=0 drop_failed=0 remain_failed=0
    local phase="${probe_phase:-0}"
    if [[ ! "$phase" =~ ^[0-9]+$ || "$phase" -lt 1 ]]; then
      rec_failed=1
      probe_stop='true'
    elif ! act_reconcile_phase "$act_root" "$probe_core" "$probe_prefix" "$phase" "$probe_binary" "$probe_php_ini" >/dev/null; then
      rec_failed=1
      probe_stop='true'
    fi
    if [[ "$rec_failed" -eq 0 ]]; then
      local owned_list=''
      owned_list="$(act_state_list "$state_path" owned_tables 2>/dev/null || true)"
      if [[ -n "$owned_list" ]]; then
        if ! act_db_drop "$act_root" "$probe_core" "$probe_prefix" "$probe_binary" "$probe_php_ini" "$state_path"; then
          drop_failed=1
          probe_stop='true'
        fi
      fi
    fi
    if [[ "$rec_failed" -eq 0 && "$drop_failed" -eq 0 ]]; then
      local after='' count
      if ! after="$(act_db_list "$act_root" "$probe_core" "$probe_prefix" "$probe_binary" "$probe_php_ini")"; then
        remain_failed=1
        probe_stop='true'
      else
        count="$(XNETVN_ACT_CURRENT="$after" python3 - <<'PY'
import json
import os
try:
    data = json.loads(os.environ['XNETVN_ACT_CURRENT'])
except Exception:
    raise SystemExit(1)
print(len(data))
PY
)" || remain_failed=1
        if [[ "${count:-1}" != '0' ]]; then
          remain_failed=1
        fi
      fi
    fi
    local unexplained_ever='false' unexplained_list=''
    if [[ -f "$state_path" && ! -L "$state_path" ]]; then
      unexplained_ever="$(act_state_flag "$state_path" unexplained_ever_detected 2>/dev/null || printf 'true')"
      unexplained_list="$(act_state_list "$state_path" unexplained_tables 2>/dev/null || printf 'unknown')"
    else
      unexplained_ever='true'
    fi
    if [[ "$rec_failed" -ne 0 || "$drop_failed" -ne 0 || "$remain_failed" -ne 0 || "$unexplained_ever" != 'false' || -n "$unexplained_list" ]]; then
      ok='false'
    fi
  fi
  # Remove the owned fixture only when cleanup succeeded; failed cleanup keeps
  # the owned state ledger and residual evidence for reconciliation.
  if [[ -n "${act_root:-}" && "$act_root" == *'/compat-matrix-act-'* ]]; then
    if [[ -L "$act_root" ]]; then
      ok='false'
    elif [[ -d "$act_root" ]]; then
      if [[ "$ok" == 'true' ]]; then
        rm -rf -- "$act_root" || ok='false'
        [[ ! -e "$act_root" && ! -L "$act_root" ]] || ok='false'
      fi
    fi
  else
    ok='false'
  fi
  probe_cleanup_ok="$ok"
  if [[ "$probe_cleanup_ok" == 'true' ]]; then
    return 0
  fi
  return 1
}

probe_on_exit() {
  local status=$?
  trap - EXIT INT TERM
  set +e
  if [[ "${probe_cleanup_armed:-false}" == 'true' && "${probe_cleanup_done:-false}" != 'true' ]]; then
    if ! probe_cleanup_run; then
      if [[ "$status" -eq 0 ]]; then
        status=1
      fi
    fi
  fi
  exit "$status"
}

probe_smoke_visibility_body() {
  [[ "${MATRIX_LOCK_HELD:-}" == '1' ]] || { printf 'probe requires the held matrix lock.\n' >&2; exit 3; }
  local commit digest core_version binary php_actual php_ini prefix
  commit="$(current_commit)"
  digest="$(source_digest)"
  [[ "$commit" =~ ^[0-9a-f]{40}$ ]] || { printf 'A tested git commit is required.\n' >&2; exit 2; }
  XNETVN_PR_CAMPAIGN="$campaign_file" XNETVN_PR_COMMIT="$commit" XNETVN_PR_DIGEST="$digest" python3 - <<'PY' || exit 3
import json
import os
c = json.load(open(os.environ['XNETVN_PR_CAMPAIGN'], encoding='utf-8'))
if type(c) is not dict or c.get('tested_commit') != os.environ['XNETVN_PR_COMMIT'] or c.get('source_digest') != os.environ['XNETVN_PR_DIGEST']:
    raise SystemExit(1)
PY
  core_version='7.2'
  binary="$(pair_php_binary '8.5' | sed -n '2p')"
  [[ -x "$binary" ]] || { printf 'Diagnostic probe PHP binary is unavailable.\n' >&2; exit 1; }
  php_actual="$("$binary" -n -r 'echo PHP_VERSION;')"
  php_ini="$PWD/.local/php-matrix/php.ini"
  [[ -f "$php_ini" && ! -L "$php_ini" ]] || php_ini=''
  export XNETVN_ACT_DB_HOST="${WORDPRESS_DB_HOST:?}" XNETVN_ACT_DB_NAME="${WORDPRESS_DB_NAME:?}" \
    XNETVN_ACT_DB_USER="${WORDPRESS_DB_USER:?}" XNETVN_ACT_DB_PASS="${RTL_DB_PASSWORD:?}"
  if [[ -n "$php_ini" ]]; then export PHPRC="$php_ini"; fi
  prefix="$(act_generate_prefix "$core_version")" || exit 1
  act_root="$(mktemp -d /work/.local/compat-matrix-act-XXXXXX)" || exit 1
  chmod 0700 "$act_root"
  probe_core="$core_version"
  probe_prefix="$prefix"
  probe_binary="$binary"
  probe_php_ini="$php_ini"
  probe_phase=0
  probe_db_authorized='false'
  probe_stop='false'
  probe_cleanup_armed='true'
  probe_cleanup_done='false'
  probe_cleanup_ok='false'
  trap probe_on_exit EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM
  act_write_tables_helper "$act_root/tables.php" || exit 1
  act_state_init "$act_root/owned-state.json" || exit 1
  if ! act_preflight_tables "$act_root" "$core_version" "$prefix" "$binary" "$php_ini"; then
    probe_stop='true'
    exit 1
  fi
  mkdir "$act_root/site" "$act_root/content" "$act_root/content/themes" "$act_root/content/plugins" \
    "$act_root/content/uploads" "$act_root/content/mu-plugins" || exit 1
  rsync -a --exclude 'wp-config.php' --exclude 'wp-content' /opt/wp-core/7.2/ "$act_root/site/" || exit 1
  python3 - /opt/wp-core/7.2/wp-content/themes "$act_root/content/themes" <<'PY'
import os
import shutil
import sys
source, target = sys.argv[1], sys.argv[2]
for directory, dirs, files in os.walk(source, followlinks=False):
    for name in list(dirs) + list(files):
        if os.path.islink(os.path.join(directory, name)):
            raise SystemExit(1)
for entry in os.listdir(source):
    full = os.path.join(source, entry)
    dest = os.path.join(target, entry)
    if os.path.isdir(full):
        shutil.copytree(full, dest, symlinks=False)
    else:
        shutil.copy2(full, dest)
PY
  ln -s /work "$act_root/content/plugins/xnetvn-agent-hub-wp" || exit 1
  ln -s /sites/wp69/wp-content/plugins/mcp-adapter "$act_root/content/plugins/mcp-adapter" || exit 1
  mkdir "$act_root/content/plugins/xnetvn-probe-plugin" || exit 1
  cat > "$act_root/content/plugins/xnetvn-probe-plugin/xnetvn-probe-plugin.php" <<'PHP'
<?php
/**
 * Plugin Name: XNetVN probe plugin
 */
trigger_error( 'plugin_deprecation_visible', E_USER_DEPRECATED );
trigger_error( 'plugin_warning_visible', E_USER_WARNING );
PHP
  printf '%s\n' "<?php add_filter('pre_wp_mail', '__return_true', PHP_INT_MAX);" > "$act_root/content/mu-plugins/disable-mail.php"
  cat > "$act_root/site/wp-config.php" <<PHP
<?php
define( 'DB_NAME', getenv( 'XNETVN_ACT_DB_NAME' ) );
define( 'DB_USER', getenv( 'XNETVN_ACT_DB_USER' ) );
define( 'DB_PASSWORD', getenv( 'XNETVN_ACT_DB_PASS' ) );
define( 'DB_HOST', getenv( 'XNETVN_ACT_DB_HOST' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', true );
define( 'WP_DEBUG_LOG', false );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_HOME', 'http://example.test' );
define( 'WP_SITEURL', 'http://example.test' );
define( 'WP_CONTENT_DIR', '$act_root/content' );
define( 'WP_CONTENT_URL', 'http://example.test/wp-content' );
\$table_prefix = '$prefix';
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
PHP
  chmod 0600 "$act_root/site/wp-config.php"
  "$binary" -l "$act_root/site/wp-config.php" >/dev/null || exit 1
  local admin_password
  admin_password="$(python3 -c 'import secrets; print(secrets.token_urlsafe(18))')"
  run_act_wp() {
    env WORDPRESS_TABLE_PREFIX="$prefix" XNETVN_ACT_DB_HOST="$XNETVN_ACT_DB_HOST" \
      XNETVN_ACT_DB_NAME="$XNETVN_ACT_DB_NAME" XNETVN_ACT_DB_USER="$XNETVN_ACT_DB_USER" \
      XNETVN_ACT_DB_PASS="$XNETVN_ACT_DB_PASS" \
      "$binary" /usr/local/bin/wp --allow-root --path="$act_root/site" --url="http://example.test" "$@"
  }
  probe_authorize_phase 1 || exit 1
  run_act_wp core install --url=http://example.test --title=Probe-Fixture --admin_user=admin \
    --admin_password="$admin_password" --admin_email=admin@example.test --skip-email > "$act_root/install.log" 2>&1 || exit 1
  if ! act_reconcile_phase "$act_root" "$core_version" "$prefix" 1 "$binary" "$php_ini" >/dev/null; then
    probe_stop='true'
    exit 1
  fi
  if [[ "$(act_state_flag "$act_root/owned-state.json" stop_mutations 2>/dev/null || printf 'true')" == 'true' ]]; then
    probe_stop='true'
    exit 1
  fi
  probe_authorize_phase 3 || exit 1
  run_act_wp plugin activate mcp-adapter xnetvn-agent-hub-wp xnetvn-probe-plugin > "$act_root/activate.log" 2>&1 || exit 1
  if ! act_reconcile_phase "$act_root" "$core_version" "$prefix" 3 "$binary" "$php_ini" >/dev/null; then
    probe_stop='true'
    exit 1
  fi
  if [[ "$(act_state_flag "$act_root/owned-state.json" stop_mutations 2>/dev/null || printf 'true')" == 'true' ]]; then
    probe_stop='true'
    exit 1
  fi
  local smoke_out dep_raw warn_raw dep_pred warn_pred plugin_lines
  smoke_out="$(run_wp_cli_smoke "$act_root/site" "$prefix" "example.test" "$binary" "$act_root/probe")" || smoke_out=''
  dep_raw="$(printf '%s\n' "$smoke_out" | sed -n 's/^plugin_deprecation_raw=//p')"
  warn_raw="$(printf '%s\n' "$smoke_out" | sed -n 's/^plugin_warning_raw=//p')"
  dep_pred="$(printf '%s\n' "$smoke_out" | sed -n 's/^plugin_deprecation_predicate=//p')"
  warn_pred="$(printf '%s\n' "$smoke_out" | sed -n 's/^plugin_warning_predicate=//p')"
  plugin_lines="$(printf '%s\n' "$smoke_out" | sed -n 's/^plugin_smoke_log_lines=//p')"
  local dep_file="$act_root/only-dep.stderr" warn_file="$act_root/only-warn.stderr" clean_file="$act_root/clean.stderr"
  printf '%s\n' 'PHP Deprecated:  plugin_deprecation_visible in /work/.local/compat-matrix-act-x/content/plugins/xnetvn-probe-plugin/xnetvn-probe-plugin.php on line 7' > "$dep_file"
  printf '%s\n' 'PHP Warning:  plugin_warning_visible in /work/.local/compat-matrix-act-x/content/plugins/xnetvn-probe-plugin/xnetvn-probe-plugin.php on line 8' > "$warn_file"
  : > "$clean_file"
  local gate_ok='true'
  if smoke_diagnostics_clear "$clean_file" "$clean_file" >/dev/null; then :; else gate_ok='false'; fi
  if smoke_diagnostics_clear "$dep_file" "$clean_file" >/dev/null; then gate_ok='false'; fi
  if smoke_diagnostics_clear "$clean_file" "$warn_file" >/dev/null; then gate_ok='false'; fi
  printf 'probe_smoke_visibility: dep_raw=%s warn_raw=%s dep_predicate=%s warn_predicate=%s plugin_lines=%s gate_ok=%s\n' \
    "$dep_raw" "$warn_raw" "$dep_pred" "$warn_pred" "$plugin_lines" "$gate_ok"
  local ok='true'
  if [[ "${dep_raw:-0}" -lt 1 || "${warn_raw:-0}" -lt 1 || "${dep_pred:-0}" -lt 1 || "${warn_pred:-0}" -lt 1 || "${plugin_lines:-0}" -lt 1 || "$gate_ok" != 'true' ]]; then
    ok='false'
  fi
  if ! probe_cleanup_run; then
    ok='false'
  fi
  if [[ "$ok" != 'true' ]]; then
    printf 'Diagnostic visibility probe failed.\n' >&2
    exit 1
  fi
  printf 'Diagnostic visibility probe passed.\n'
}

probe_lifecycle_body() {
  [[ "${MATRIX_LOCK_HELD:-}" == '1' ]] || { printf 'probe requires the held matrix lock.\n' >&2; exit 3; }
  local commit digest binary php_ini probe_dir test_file dep_log warn_out dep_out
  commit="$(current_commit)"
  digest="$(source_digest)"
  [[ "$commit" =~ ^[0-9a-f]{40}$ ]] || { printf 'A tested git commit is required.\n' >&2; exit 2; }
  XNETVN_PR_CAMPAIGN="$campaign_file" XNETVN_PR_COMMIT="$commit" XNETVN_PR_DIGEST="$digest" python3 - <<'PY' || exit 3
import json
import os
c = json.load(open(os.environ['XNETVN_PR_CAMPAIGN'], encoding='utf-8'))
if type(c) is not dict or c.get('tested_commit') != os.environ['XNETVN_PR_COMMIT'] or c.get('source_digest') != os.environ['XNETVN_PR_DIGEST']:
    raise SystemExit(1)
PY
  [[ -f /opt/wp-tests/7.2/wp-tests-config.php ]] || { printf 'Integration config is unavailable.\n' >&2; exit 1; }
  binary="$(pair_php_binary '8.5' | sed -n '2p')"
  [[ -x "$binary" ]] || { printf 'Lifecycle probe PHP binary is unavailable.\n' >&2; exit 1; }
  php_ini="$PWD/.local/php-matrix/php.ini"
  [[ -f "$php_ini" && ! -L "$php_ini" ]] || php_ini=''
  probe_dir="$(mktemp -d /work/.local/compat-matrix-lifecycle-probe-XXXXXX)" || exit 1
  chmod 0700 "$probe_dir"
  probe_done='false'
  lifecycle_cleanup() {
    local st=$?
    trap - EXIT INT TERM
    set +e
    if [[ -n "${probe_dir:-}" && "$probe_dir" == /work/.local/compat-matrix-lifecycle-probe-* && -d "$probe_dir" && ! -L "$probe_dir" ]]; then
      rm -rf -- "$probe_dir" 2>/dev/null || true
    fi
    exit "$st"
  }
  trap lifecycle_cleanup EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM
  mkdir -p "$probe_dir/wp-content/plugins/fake-plugin"
  cat > "$probe_dir/wp-content/plugins/fake-plugin/probe.php" <<'PHP'
<?php
function xnetvn_probe_fake_plugin_deprecation(): void {
	trigger_error( 'plugin_deprecation_visible', E_USER_DEPRECATED );
}
PHP
  test_file="$probe_dir/PluginDeprecationVisibilityTest.php"
  cat > "$test_file" <<PHP
<?php
class PluginDeprecationVisibilityTest extends WP_UnitTestCase {
	public function test_plugin_warning_visible(): void {
		trigger_error( 'plugin_warning_visible', E_USER_WARNING );
	}
	public function test_plugin_deprecation_visible(): void {
		require_once '$probe_dir/wp-content/plugins/fake-plugin/probe.php';
		xnetvn_probe_fake_plugin_deprecation();
	}
}
PHP
  dep_log="$probe_dir/php-error.log"
  warn_out="$probe_dir/warn.out"
  dep_out="$probe_dir/dep.out"
  local warn_rc=0 dep_rc=0
  set +e
  if [[ -n "$php_ini" ]]; then
    env PHPRC="$php_ini" WP_TESTS_DIR=/opt/wp-tests/7.2 WP_TESTS_CONFIG_FILE_PATH=/opt/wp-tests/7.2/wp-tests-config.php \
      XNETVN_RTL=1 XNETVN_PHP_BINARY="$binary" \
      timeout 500 "$binary" vendor/bin/phpunit -c phpunit.integration.xml.dist "$test_file" --filter test_plugin_warning_visible \
      > "$warn_out" 2>&1
    warn_rc=$?
    env PHPRC="$php_ini" WP_TESTS_DIR=/opt/wp-tests/7.2 WP_TESTS_CONFIG_FILE_PATH=/opt/wp-tests/7.2/wp-tests-config.php \
      XNETVN_RTL=1 XNETVN_PHP_BINARY="$binary" \
      timeout 500 "$binary" -d log_errors=1 -d error_log="$dep_log" vendor/bin/phpunit -c phpunit.integration.xml.dist "$test_file" --filter test_plugin_deprecation_visible \
      > "$dep_out" 2>&1
    dep_rc=$?
  else
    env WP_TESTS_DIR=/opt/wp-tests/7.2 WP_TESTS_CONFIG_FILE_PATH=/opt/wp-tests/7.2/wp-tests-config.php \
      XNETVN_RTL=1 XNETVN_PHP_BINARY="$binary" \
      timeout 500 "$binary" vendor/bin/phpunit -c phpunit.integration.xml.dist "$test_file" --filter test_plugin_warning_visible \
      > "$warn_out" 2>&1
    warn_rc=$?
    env WP_TESTS_DIR=/opt/wp-tests/7.2 WP_TESTS_CONFIG_FILE_PATH=/opt/wp-tests/7.2/wp-tests-config.php \
      XNETVN_RTL=1 XNETVN_PHP_BINARY="$binary" \
      timeout 500 "$binary" -d log_errors=1 -d error_log="$dep_log" vendor/bin/phpunit -c phpunit.integration.xml.dist "$test_file" --filter test_plugin_deprecation_visible \
      > "$dep_out" 2>&1
    dep_rc=$?
  fi
  set -e
  local warn_ok='false' dep_ok='false'
  if [[ "$warn_rc" -ne 0 ]] && grep -Fq 'plugin_warning_visible' "$warn_out"; then
    warn_ok='true'
  fi
  if grep -Fq 'plugin_deprecation_visible' "$dep_out" 2>/dev/null || { [[ -f "$dep_log" ]] && grep -Fq 'plugin_deprecation_visible' "$dep_log"; }; then
    dep_ok='true'
  fi
  printf 'probe_lifecycle: warning_exit=%s warning_visible=%s deprecation_exit=%s deprecation_visible=%s\n' \
    "$warn_rc" "$warn_ok" "$dep_rc" "$dep_ok"
  probe_done='true'
  trap - EXIT INT TERM
  rm -rf -- "$probe_dir"
  if [[ "$warn_ok" != 'true' || "$dep_ok" != 'true' ]]; then
    printf 'Lifecycle diagnostic visibility probe failed.\n' >&2
    exit 1
  fi
  printf 'Lifecycle diagnostic visibility probe passed.\n'
}

all_body() {
  [[ "${MATRIX_LOCK_HELD:-}" == '1' ]] || { printf '--all requires the held matrix lock.\n' >&2; exit 3; }
  bash infra/remote/build-php-matrix.sh
  local commit digest current_adapter final_adapter status=0 core_version php_line pair_status pair_adapter pair_file
  commit="$(current_commit)"
  digest="$(source_digest)"
  [[ "$commit" =~ ^[0-9a-f]{40}$ ]] || { printf 'A tested git commit is required.\n' >&2; exit 2; }
  current_adapter="$(current_adapter_version)"
  final_adapter="$(core_final_adapter "$core_file")"
  while IFS='|' read -r core_version php_line pair_status pair_adapter; do
    [[ -n "$core_version" ]] || continue
    [[ "$pair_status" == 'unsupported-by-core' ]] && continue
    if [[ "$pair_adapter" == '0.7.0' && "$current_adapter" != '0.7.0' ]]; then
      pair_file="$matrix_dir/$core_version-$php_line-0.7.0.json"
      if [[ ! -f "$pair_file" ]]; then
        printf 'Baseline 0.7.0 pair result is missing after the adapter upgrade.\n' >&2
        status=1
      fi
      continue
    fi
    if ! run_pair "$core_version" "$php_line"; then status=1; fi
  done < <(python3 - "$plan_file" <<'PY'
import json
import sys
plan = json.load(open(sys.argv[1], encoding='utf-8'))
for entry in plan['pairs']:
    print('|'.join((entry['core'], entry['php'], entry['status'], entry['adapter'])))
PY
)
  write_summary "$commit" "$digest"
  exit "$status"
}


pair_pass_gate() {
  local single="$1" multi="$2" smoke="$3" plugin_lines="$4" activation_rc="$5"
  local act_exit="$6" attempted="$7" inactive="$8" active="$9" smoke_ok="${10}" cleanup_ok="${11}"
  if [[ "$single" != '0' || "$multi" != '0' || "$smoke" != '0' || "$plugin_lines" != '0' \
        || "$activation_rc" != '0' || "$act_exit" != '0' || "$attempted" != 'true' \
        || "$inactive" != 'true' || "$active" != 'true' || "$smoke_ok" != 'true' \
        || "$cleanup_ok" != 'true' ]]; then
    return 1
  fi
  return 0
}

matrix_self_test_run() {
  local sandbox="$1"
  local passed=0 failed=0
  st_case() {
    local name="$1"; shift
    local rc=0
    ( "$@" ) > "$sandbox/$name.log" 2>&1 || rc=$?
    if [[ "$rc" -eq 0 ]]; then
      passed=$(( passed + 1 ))
      printf 'PASS %s\n' "$name"
    else
      failed=$(( failed + 1 ))
      printf 'FAIL %s (rc=%s)\n' "$name" "$rc" >&2
      tail -20 "$sandbox/$name.log" >&2 || true
    fi
  }

  # ---- Lock and campaign init ----
  st_lock_contention() {
    local dir="$sandbox/lock" lock="$sandbox/lock/outside.lock" marker="$sandbox/lock/held" body="$sandbox/lock/body"
    mkdir -p "$dir"
    hold_fn() { touch "$marker"; sleep 2; }
    ( with_matrix_lock_at "$lock" hold_fn ) &
    local holder=$!
    local i=0
    while [[ ! -e "$marker" && "$i" -lt 100 ]]; do sleep 0.05; i=$(( i + 1 )); done
    [[ -e "$marker" ]] || { kill "$holder" 2>/dev/null || true; return 1; }
    body_fn() { touch "$body"; }
    local rc=0
    with_matrix_lock_at "$lock" body_fn || rc=$?
    kill "$holder" 2>/dev/null || true
    wait "$holder" 2>/dev/null || true
    [[ "$rc" -ne 0 && ! -e "$body" && -f "$lock" ]]
  }
  st_init_lock_archive() {
    local dir="$sandbox/init" matrix="$sandbox/init/compat-matrix" lock="$sandbox/init/compat-matrix.lock"
    mkdir -p "$matrix"
    printf 'OLD\n' > "$matrix/marker.txt"
    local before
    before="$(sha256sum "$matrix/marker.txt" | awk '{print $1}')"
    local rc=0
    init_campaign_at "$matrix" "$sandbox/init" "$matrix/campaign.json" "$matrix/logs" \
      '0123456789abcdef0123456789abcdef01234567' 'fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210' >/dev/null 2>&1 || rc=$?
    [[ "$rc" -ne 0 && -f "$matrix/marker.txt" && "$(sha256sum "$matrix/marker.txt" | awk '{print $1}')" == "$before" ]] || return 1
    touch "$lock"
    local inode_before
    inode_before="$(stat -c '%d:%i' "$lock")"
    init_body() {
      init_campaign_at "$matrix" "$sandbox/init" "$matrix/campaign.json" "$matrix/logs" \
        '0123456789abcdef0123456789abcdef01234567' 'fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210'
    }
    with_matrix_lock_at "$lock" init_body >/dev/null || return 1
    local inode_after
    inode_after="$(stat -c '%d:%i' "$lock")"
    [[ "$inode_before" == "$inode_after" ]] || return 1
    [[ -f "$matrix/campaign.json" && -d "$matrix/logs" ]] || return 1
    [[ ! -e "$matrix/marker.txt" ]] || return 1
    local archive
    archive="$(find "$sandbox/init" -maxdepth 1 -type d -name 'compat-matrix-archive-*' | head -n 1)"
    [[ -n "$archive" && -f "$archive/marker.txt" ]] || return 1
    [[ "$(cat "$archive/marker.txt")" == 'OLD' ]]
  }

  # ---- F2 parser and diagnostics ----
  st_f2() {
    local dir="$sandbox/f2"
    mkdir -p "$dir"
    printf '6.9|8.5.0|ok' > "$dir/clean.txt"
    local out
    out="$(parse_smoke_value_file "$dir/clean.txt")" || return 1
    [[ "$(printf '%s\n' "$out" | sed -n '1p')" == '6.9' ]] || return 1
    [[ "$(printf '%s\n' "$out" | sed -n '2p')" == '8.5.0' ]] || return 1
    [[ "$(printf '%s\n' "$out" | sed -n '3p')" == 'ok' ]] || return 1
    printf '6.9|8.5.0|ok\n\n' > "$dir/blank.txt"
    parse_smoke_value_file "$dir/blank.txt" && return 1
    printf '6.9|8.5.0|ok\njunk\n' > "$dir/junk.txt"
    parse_smoke_value_file "$dir/junk.txt" && return 1
    : > "$dir/empty.txt"
    parse_smoke_value_file "$dir/empty.txt" && return 1
    printf '6.9|8.5.0|missing' > "$dir/missing.txt"
    out="$(parse_smoke_value_file "$dir/missing.txt")" || return 1
    [[ "$(printf '%s\n' "$out" | sed -n '3p')" == 'missing' ]] || return 1
    printf '%s\n' 'PHP Deprecated:  xnetvn-agent-hub-wp deprecated in /work/tests/Integration/MediaPackTest.php on line 1' > "$dir/dep.stderr"
    printf '%s\n' 'PHP Warning:  plugin_warning_visible in /work/plugins/xnetvn-agent-hub-wp/x.php on line 2' > "$dir/warn.stderr"
    local scan
    scan="$(scan_smoke_diagnostics "$dir/empty.txt" "$dir/dep.stderr")"
    [[ "$(printf '%s\n' "$scan" | sed -n 's/^plugin_smoke_log_lines=//p')" -gt 0 ]] || return 1
    scan="$(scan_smoke_diagnostics "$dir/empty.txt" "$dir/warn.stderr")"
    [[ "$(printf '%s\n' "$scan" | sed -n 's/^plugin_smoke_log_lines=//p')" -gt 0 ]] || return 1
    : > "$dir/empty.stderr"
    smoke_diagnostics_clear "$dir/empty.txt" "$dir/empty.stderr" >/dev/null || return 1
    smoke_diagnostics_clear "$dir/dep.stderr" "$dir/empty.stderr" >/dev/null && return 1
    smoke_diagnostics_clear "$dir/empty.stderr" "$dir/warn.stderr" >/dev/null && return 1
    printf '%s\n' 'PHP Deprecated:  foo in phar:///usr/local/bin/wp/vendor/foo.php on line 3' > "$dir/phar.stderr"
    scan="$(scan_smoke_diagnostics "$dir/empty.txt" "$dir/phar.stderr")"
    [[ "$(printf '%s\n' "$scan" | sed -n 's/^plugin_smoke_log_lines=//p')" == '0' ]] || return 1
    [[ "$(printf '%s\n' "$scan" | sed -n 's/^phar_deprecation_lines=//p')" -eq 1 ]]
  }

  # ---- F2-05 mixed diagnostics classification ----
  st_mixed_diagnostics() {
    local dir="$sandbox/mixed-diagnostics"
    mkdir -p "$dir"
    : > "$dir/empty.txt"
    printf '%s\n' \
      'PHP Deprecated:  Creation of dynamic property Foo::$bar is deprecated in phar:///usr/local/bin/wp/vendor/foo.php on line 3' \
      'PHP Warning:  unrelated library warning in /usr/local/lib/libfoo.php on line 4' \
      'PHP Fatal error:  Uncaught Error: boom in /usr/local/lib/libfoo.php on line 5' \
      'PHP Notice:  unrelated library notice in /usr/local/lib/libfoo.php on line 6' \
      'PHP Warning:  plugin_warning_visible in /work/.local/compat-matrix-act-x/content/plugins/xnetvn-probe-plugin/xnetvn-probe-plugin.php on line 8' \
      'PHP Deprecated:  plugin_deprecation_visible in /work/.local/compat-matrix-act-x/content/plugins/xnetvn-probe-plugin/xnetvn-probe-plugin.php on line 7' \
      > "$dir/mixed.stderr"
    local scan
    scan="$(scan_smoke_diagnostics "$dir/empty.txt" "$dir/mixed.stderr")" || return 1
    [[ "$(printf '%s\n' "$scan" | sed -n 's/^phar_deprecation_lines=//p')" == '1' ]] || return 1
    [[ "$(printf '%s\n' "$scan" | sed -n 's/^library_deprecation_lines=//p')" == '0' ]] || return 1
    [[ "$(printf '%s\n' "$scan" | sed -n 's/^library_warning_lines=//p')" == '1' ]] || return 1
    [[ "$(printf '%s\n' "$scan" | sed -n 's/^library_fatal_lines=//p')" == '1' ]] || return 1
    [[ "$(printf '%s\n' "$scan" | sed -n 's/^library_notice_lines=//p')" == '1' ]] || return 1
    [[ "$(printf '%s\n' "$scan" | sed -n 's/^plugin_smoke_log_lines=//p')" == '2' ]] || return 1
    [[ "$(printf '%s\n' "$scan" | sed -n 's/^plugin_deprecation_raw=//p')" == '1' ]] || return 1
    [[ "$(printf '%s\n' "$scan" | sed -n 's/^plugin_warning_raw=//p')" == '1' ]] || return 1
    [[ "$(printf '%s\n' "$scan" | sed -n 's/^plugin_deprecation_predicate=//p')" == '1' ]] || return 1
    [[ "$(printf '%s\n' "$scan" | sed -n 's/^plugin_warning_predicate=//p')" == '1' ]] || return 1
    smoke_diagnostics_clear "$dir/empty.txt" "$dir/mixed.stderr" >/dev/null && return 1
    printf '%s\n' 'PHP Deprecated:  foo in /usr/local/lib/helper.php on line 7' > "$dir/lib-dep.stderr"
    scan="$(scan_smoke_diagnostics "$dir/empty.txt" "$dir/lib-dep.stderr")" || return 1
    [[ "$(printf '%s\n' "$scan" | sed -n 's/^phar_deprecation_lines=//p')" == '0' ]] || return 1
    [[ "$(printf '%s\n' "$scan" | sed -n 's/^library_deprecation_lines=//p')" == '1' ]] || return 1
    smoke_diagnostics_clear "$dir/empty.txt" "$dir/lib-dep.stderr" >/dev/null || return 1
    printf '%s\n' 'PHP Deprecated:  plugin_deprecation_visible in /work/xnetvn-probe-plugin/a.php on line 1' > "$dir/only-dep.stderr"
    printf '%s\n' 'PHP Warning:  plugin_warning_visible in /work/xnetvn-probe-plugin/a.php on line 2' > "$dir/only-warn.stderr"
    smoke_diagnostics_clear "$dir/empty.txt" "$dir/only-dep.stderr" >/dev/null && return 1
    smoke_diagnostics_clear "$dir/empty.txt" "$dir/only-warn.stderr" >/dev/null && return 1
    :
  }

  # ---- F3 verifier fixtures ----
  st_f3() {
    local base="$sandbox/f3"
    python3 - "$base" "$PWD" <<'PY'
import copy
import json
import os
import shutil
import sys

base = sys.argv[1]
cwd = sys.argv[2]
os.makedirs(base, exist_ok=True)
plan = json.load(open(os.path.join(cwd, 'tests/Fixtures/compat-matrix-plan.json'), encoding='utf-8'))
core = json.load(open(os.path.join(cwd, 'tests/Fixtures/wp72-core.json'), encoding='utf-8'))
php = json.load(open(os.path.join(cwd, 'tests/Fixtures/php-matrix.json'), encoding='utf-8'))
final = core['adapter_version_final']
commit = '0123456789abcdef0123456789abcdef01234567'
digest = 'fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210'
cid = '0123456789abcdef0123456789abcdef'
php_map = {item['line']: item['version'] for item in php}

def pair_obj(entry):
    adapter = final if entry['adapter'] == 'newest' else entry['adapter']
    return {
        'core': entry['core'], 'php': entry['php'], 'adapter': adapter, 'adapter_version': adapter,
        'single_exit': 0, 'multisite_exit': 0, 'smoke_exit': 0, 'activation_exit': 0,
        'activation_attempted': True, 'activation_inactive_start': True,
        'activation_active_after': True, 'activation_smoke_ok': True, 'activation_cleanup_ok': True,
        'status': 'pass', 'source_url': entry['source_url'], 'checked_date': entry['checked_date'],
        'wordpress': entry['core'], 'php_version': php_map[entry['php']],
        'php_release': php_map[entry['php']], 'ability_smoke': 'ok',
        'tested_commit': commit, 'source_digest': digest, 'campaign_id': cid,
        'checked_at': '2026-12-29T00:01:00Z',
    }

def unsupported_obj(entry):
    return {
        'core': entry['core'], 'php': entry['php'], 'adapter': final, 'adapter_version': final,
        'single_exit': None, 'multisite_exit': None, 'smoke_exit': None, 'activation_exit': None,
        'activation_attempted': False, 'activation_inactive_start': False,
        'activation_active_after': False, 'activation_smoke_ok': False, 'activation_cleanup_ok': False,
        'status': 'unsupported-by-core', 'source_url': entry['source_url'],
        'checked_date': entry['checked_date'], 'wordpress': entry['core'], 'php_version': None,
        'tested_commit': commit, 'source_digest': digest, 'campaign_id': cid,
        'reason': '',
    }

rows = []
pairs = {}
for entry in plan['pairs']:
    if entry['status'] == 'unsupported-by-core':
        rows.append(unsupported_obj(entry))
    else:
        obj = pair_obj(entry)
        rows.append(copy.deepcopy(obj))
        name = f"{entry['core']}-{entry['php']}-{obj['adapter']}.json"
        pairs[name] = obj

def write_base(dst):
    os.makedirs(os.path.join(dst, 'matrix'), exist_ok=True)
    json.dump(plan, open(os.path.join(dst, 'plan.json'), 'w', encoding='utf-8'))
    json.dump(core, open(os.path.join(dst, 'core.json'), 'w', encoding='utf-8'))
    json.dump(php, open(os.path.join(dst, 'php-matrix.json'), 'w', encoding='utf-8'))
    campaign = {'campaign_id': cid, 'tested_commit': commit, 'source_digest': digest,
                'started_at': '2026-12-29T00:00:00Z'}
    json.dump(campaign, open(os.path.join(dst, 'campaign.json'), 'w', encoding='utf-8'))
    summary = {'tested_commit': commit, 'source_digest': digest, 'adapter_version': final,
               'campaign_id': cid, 'generated_at': '2026-12-29T00:02:00Z', 'rows': copy.deepcopy(rows)}
    json.dump(summary, open(os.path.join(dst, 'matrix', 'summary.json'), 'w', encoding='utf-8'))
    for name, obj in pairs.items():
        json.dump(obj, open(os.path.join(dst, 'matrix', name), 'w', encoding='utf-8'))

valid = os.path.join(base, 'valid')
write_base(valid)

def load(dst, rel):
    return json.load(open(os.path.join(dst, rel), encoding='utf-8'))

def save(dst, rel, obj):
    json.dump(obj, open(os.path.join(dst, rel), 'w', encoding='utf-8'))

def pair_path(entry):
    adapter = final if entry['adapter'] == 'newest' else entry['adapter']
    return f"matrix/{entry['core']}-{entry['php']}-{adapter}.json"

def supported_entry(core_v, php_v, adapter):
    for e in plan['pairs']:
        if e['core'] == core_v and e['php'] == php_v:
            resolved = final if e['adapter'] == 'newest' else e['adapter']
            if resolved == adapter:
                return e
    raise SystemExit('entry not found')

cases = {}

def add(name, fn):
    dst = os.path.join(base, 'invalid', name)
    shutil.copytree(valid, dst)
    fn(dst)
    cases[name] = dst

# (a) summary single_exit 0, pair 1
def m_a(dst):
    save(dst, 'matrix/6.9-8.3-0.7.4.json', {**load(dst, 'matrix/6.9-8.3-0.7.4.json'), 'single_exit': 1})
add('a_pair_single_exit_1', m_a)

# (b) summary tested_commit removed
def m_b(dst):
    s = load(dst, 'matrix/summary.json'); del s['tested_commit']; save(dst, 'matrix/summary.json', s)
add('b_summary_commit_removed', m_b)

# (c) pair tested_commit removed
def m_c(dst):
    p = load(dst, 'matrix/6.9-8.3-0.7.4.json'); del p['tested_commit']; save(dst, 'matrix/6.9-8.3-0.7.4.json', p)
add('c_pair_commit_removed', m_c)

# (d) pair tested_commit other sha
def m_d(dst):
    p = load(dst, 'matrix/6.9-8.3-0.7.4.json'); p['tested_commit'] = 'a' * 40; save(dst, 'matrix/6.9-8.3-0.7.4.json', p)
add('d_pair_commit_other', m_d)

# (f) duplicate canonical triple row count 11
def m_f1(dst):
    s = load(dst, 'matrix/summary.json')
    row = copy.deepcopy(next(r for r in s['rows'] if r['core'] == '6.9' and r['php'] == '8.2' and r['adapter'] == final))
    for i, r in enumerate(s['rows']):
        if r['core'] == '6.9' and r['php'] == '8.3' and r['adapter'] == final:
            s['rows'][i] = row
    save(dst, 'matrix/summary.json', s)
add('f_duplicate_triple_row', m_f1)

def m_f2(dst):
    s = load(dst, 'matrix/summary.json')
    base_row = copy.deepcopy(next(r for r in s['rows'] if r['core'] == '6.9' and r['php'] == '8.2' and r['adapter'] == '0.7.0'))
    for i, r in enumerate(s['rows']):
        if r['core'] == '6.9' and r['php'] == '8.2' and r['adapter'] == final:
            s['rows'][i] = copy.deepcopy(base_row)
    save(dst, 'matrix/summary.json', s)
    base_pair = load(dst, 'matrix/6.9-8.2-0.7.0.json')
    save(dst, 'matrix/6.9-8.2-0.7.4.json', copy.deepcopy(base_pair))
add('f_baseline_substituted_for_newest', m_f2)

def m_f3(dst):
    s = load(dst, 'matrix/summary.json')
    uns = copy.deepcopy(next(r for r in s['rows'] if r['status'] == 'unsupported-by-core'))
    s['rows'].append(uns)
    save(dst, 'matrix/summary.json', s)
add('f_duplicate_unsupported_12_rows', m_f3)

# (g) unsupported row mutations
for gname, mut in [
    ('g_unsupported_status_pass', lambda r: r.update({'status': 'pass', 'single_exit': 0, 'multisite_exit': 0})),
    ('g_unsupported_source_url', lambda r: r.update({'source_url': 'https://example.test/other'})),
    ('g_unsupported_checked_date', lambda r: r.update({'checked_date': '2026-01-01'})),
]:
    def make(dst, mut=mut):
        s = load(dst, 'matrix/summary.json')
        for r in s['rows']:
            if r['status'] == 'unsupported-by-core':
                mut(r)
        save(dst, 'matrix/summary.json', s)
    add(gname, make)

# (h) malformed JSON
def m_h1(dst):
    open(os.path.join(dst, 'matrix/summary.json'), 'w').write('{not json')
add('h_summary_malformed', m_h1)
def m_h2(dst):
    open(os.path.join(dst, 'matrix/6.9-8.3-0.7.4.json'), 'w').write('{not json')
add('h_pair_malformed', m_h2)

# (i) type confusion
def m_i1(dst):
    save(dst, 'matrix/6.9-8.3-0.7.4.json', {**load(dst, 'matrix/6.9-8.3-0.7.4.json'), 'single_exit': '0'})
add('i_pair_single_exit_string', m_i1)
def m_i2(dst):
    save(dst, 'matrix/6.9-8.3-0.7.4.json', {**load(dst, 'matrix/6.9-8.3-0.7.4.json'), 'single_exit': True})
add('i_pair_single_exit_bool', m_i2)
def m_i3(dst):
    save(dst, 'matrix/6.9-8.3-0.7.4.json', {**load(dst, 'matrix/6.9-8.3-0.7.4.json'), 'multisite_exit': None})
add('i_pair_multisite_exit_none', m_i3)
def m_i4(dst):
    s = load(dst, 'matrix/summary.json')
    for r in s['rows']:
        if r['core'] == '6.9' and r['php'] == '8.3' and r['adapter'] == final:
            r['smoke_exit'] = False
    save(dst, 'matrix/summary.json', s)
add('i_summary_smoke_exit_false', m_i4)
def m_i5(dst):
    s = load(dst, 'matrix/summary.json')
    for r in s['rows']:
        if r['core'] == '6.9' and r['php'] == '8.3' and r['adapter'] == final:
            r['activation_exit'] = False
    save(dst, 'matrix/summary.json', s)
add('i_summary_activation_exit_false', m_i5)

# (j) missing/extra rows
def m_j1(dst):
    s = load(dst, 'matrix/summary.json')
    s['rows'] = [r for r in s['rows'] if not (r['core'] == '6.9' and r['php'] == '8.2' and r['adapter'] == '0.7.0')]
    save(dst, 'matrix/summary.json', s)
add('j_baseline_row_removed', m_j1)
def m_j2(dst):
    s = load(dst, 'matrix/summary.json')
    s['rows'] = [r for r in s['rows'] if not (r['core'] == '6.9' and r['php'] == '8.3' and r['adapter'] == final)]
    save(dst, 'matrix/summary.json', s)
add('j_supported_row_removed', m_j2)
def m_j3(dst):
    s = load(dst, 'matrix/summary.json')
    extra = copy.deepcopy(s['rows'][0]); extra['core'] = '7.9'; extra['php'] = '8.9'
    s['rows'].append(extra)
    save(dst, 'matrix/summary.json', s)
add('j_extra_row', m_j3)

# (k) activation field mutations
def m_k1(dst):
    save(dst, 'matrix/6.9-8.3-0.7.4.json', {**load(dst, 'matrix/6.9-8.3-0.7.4.json'), 'activation_exit': 1})
add('k_pair_activation_exit_1', m_k1)
def m_k2(dst):
    for rel in ('matrix/6.9-8.3-0.7.4.json',):
        save(dst, rel, {**load(dst, rel), 'activation_exit': 1})
    s = load(dst, 'matrix/summary.json')
    for r in s['rows']:
        if r['core'] == '6.9' and r['php'] == '8.3' and r['adapter'] == final:
            r['activation_exit'] = 1
    save(dst, 'matrix/summary.json', s)
add('k_both_activation_exit_1', m_k2)
def m_k3(dst):
    p = load(dst, 'matrix/6.9-8.3-0.7.4.json'); p['activation_exit'] = None; p['activation_attempted'] = False
    save(dst, 'matrix/6.9-8.3-0.7.4.json', p)
    s = load(dst, 'matrix/summary.json')
    for r in s['rows']:
        if r['core'] == '6.9' and r['php'] == '8.3' and r['adapter'] == final:
            r['activation_exit'] = None; r['activation_attempted'] = False
    save(dst, 'matrix/summary.json', s)
add('k_activation_not_attempted', m_k3)
for field in ('activation_attempted', 'activation_inactive_start', 'activation_active_after', 'activation_smoke_ok', 'activation_cleanup_ok'):
    for value_name, value in (('false', False), ('zero', 0)):
        name = f'k_{field}_{value_name}'
        def make(dst, field=field, value=value):
            p = load(dst, 'matrix/6.9-8.3-0.7.4.json'); p[field] = value
            save(dst, 'matrix/6.9-8.3-0.7.4.json', p)
            s = load(dst, 'matrix/summary.json')
            for r in s['rows']:
                if r['core'] == '6.9' and r['php'] == '8.3' and r['adapter'] == final:
                    r[field] = value
            save(dst, 'matrix/summary.json', s)
        add(name, make)

# (l) runtime/identity
for lname, field, value in [
    ('l_pair_wordpress_wrong', 'wordpress', '6.8'),
    ('l_pair_php_version_wrong', 'php_version', '8.3.0'),
    ('l_pair_php_release_wrong', 'php_release', '8.3.0'),
    ('l_pair_adapter_version_diff', 'adapter_version', '0.7.9'),
    ('l_pair_ability_missing', 'ability_smoke', 'missing'),
]:
    def make(dst, field=field, value=value):
        p = load(dst, 'matrix/6.9-8.3-0.7.4.json'); p[field] = value
        save(dst, 'matrix/6.9-8.3-0.7.4.json', p)
    add(lname, make)
def m_l_summary_wp(dst):
    s = load(dst, 'matrix/summary.json')
    for r in s['rows']:
        if r['core'] == '6.9' and r['php'] == '8.3' and r['adapter'] == final:
            r['wordpress'] = '6.8'
    save(dst, 'matrix/summary.json', s)
add('l_summary_wordpress_wrong', m_l_summary_wp)
def m_l_php_matrix(dst):
    data = load(dst, 'php-matrix.json')
    data = [x for x in data if x.get('line') != '8.2']
    save(dst, 'php-matrix.json', data)
add('l_php_manifest_missing_line', m_l_php_matrix)

# (m) campaign/binding
def m_m1(dst):
    p = load(dst, 'matrix/6.9-8.3-0.7.4.json'); p['campaign_id'] = 'a' * 32
    save(dst, 'matrix/6.9-8.3-0.7.4.json', p)
add('m_pair_campaign_diff', m_m1)
def m_m2(dst):
    s = load(dst, 'matrix/summary.json')
    for r in s['rows']:
        if r['core'] == '6.9' and r['php'] == '8.3' and r['adapter'] == final:
            r['campaign_id'] = 'a' * 32
    save(dst, 'matrix/summary.json', s)
add('m_summary_row_campaign_diff', m_m2)
def m_m3(dst):
    s = load(dst, 'matrix/summary.json'); s['campaign_id'] = 'a' * 32
    save(dst, 'matrix/summary.json', s)
add('m_summary_top_campaign_diff', m_m3)
def m_m4(dst):
    c = load(dst, 'campaign.json'); c['tested_commit'] = 'a' * 40
    save(dst, 'campaign.json', c)
add('m_campaign_commit_diff', m_m4)
def m_m5(dst):
    c = load(dst, 'campaign.json'); c['source_digest'] = 'a' * 64
    save(dst, 'campaign.json', c)
add('m_campaign_digest_diff', m_m5)
def m_m6(dst):
    p = load(dst, 'matrix/6.9-8.3-0.7.4.json'); p['source_digest'] = 'a' * 64
    save(dst, 'matrix/6.9-8.3-0.7.4.json', p)
add('m_pair_digest_diff', m_m6)
print(len(cases))
PY
    local f3="$sandbox/f3"
    run_verifier "$f3/valid/matrix" "$f3/valid/plan.json" "$f3/valid/core.json" \
      "$f3/valid/php-matrix.json" "$f3/valid/campaign.json" \
      '0123456789abcdef0123456789abcdef01234567' \
      'fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210' >/dev/null || return 1
    run_verifier "$f3/valid/matrix" "$f3/valid/plan.json" "$f3/valid/core.json" \
      "$f3/valid/php-matrix.json" "$f3/valid/campaign.json" 'unavailable' \
      'fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210' >/dev/null 2>&1 && return 1
    run_verifier "$f3/valid/matrix" "$f3/valid/plan.json" "$f3/valid/core.json" \
      "$f3/valid/php-matrix.json" "$f3/valid/campaign.json" '' \
      'fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210' >/dev/null 2>&1 && return 1
    local dir name
    for dir in "$f3"/invalid/*; do
      name="$(basename "$dir")"
      if run_verifier "$dir/matrix" "$dir/plan.json" "$dir/core.json" "$dir/php-matrix.json" \
        "$dir/campaign.json" '0123456789abcdef0123456789abcdef01234567' \
        'fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210' >/dev/null 2>&1; then
        printf 'verifier accepted invalid case %s\n' "$name" >&2
        return 1
      fi
    done
    printf 'f3 verifier cases passed: %s invalid\n' "$(find "$f3/invalid" -mindepth 1 -maxdepth 1 -type d | wc -l)"
  }

  # ---- F4 receipt validator fixtures ----
  st_f4() {
    local base="$sandbox/f4"
    python3 - "$base" <<'PY'
import copy
import json
import os
import shutil
import sys

base = sys.argv[1]
os.makedirs(base, exist_ok=True)
cid = '0123456789abcdef0123456789abcdef'
commit = '0123456789abcdef0123456789abcdef01234567'
digest = 'fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210'
main_sha = 'b' * 64
campaign = {'campaign_id': cid, 'tested_commit': commit, 'source_digest': digest,
            'started_at': '2026-12-29T00:00:00Z'}
receipt = {'version': '0.7.4', 'adapter_main_sha256': main_sha, 'plugin_get_exit': 0,
           'live_check': True, 'path': '/sites/wpnetwork', 'tested_commit': commit,
           'source_digest': digest, 'campaign_id': cid, 'checked_at': '2026-12-29T00:01:00Z'}

def write(dst, c, r, write_c=True, write_r=True):
    os.makedirs(dst, exist_ok=True)
    if write_c:
        json.dump(c, open(os.path.join(dst, 'campaign.json'), 'w', encoding='utf-8'))
    if write_r:
        json.dump(r, open(os.path.join(dst, 'receipt.json'), 'w', encoding='utf-8'))

valid = os.path.join(base, 'valid')
write(valid, campaign, receipt)
cases = []

def add(name, c_mut=None, r_mut=None, write_c=True, write_r=True):
    dst = os.path.join(base, 'invalid', name)
    c = copy.deepcopy(campaign); r = copy.deepcopy(receipt)
    if c_mut: c_mut(c)
    if r_mut: r_mut(r)
    write(dst, c, r, write_c=write_c, write_r=write_r)
    cases.append(dst)

add('i_receipt_commit_old', r_mut=lambda r: r.update({'tested_commit': 'a' * 40}))
add('ii_campaign_commit_old', c_mut=lambda c: c.update({'tested_commit': 'a' * 40}))
add('iii_campaign_id_mismatch', c_mut=lambda c: c.update({'campaign_id': 'a' * 32}))
add('iv_receipt_missing', write_r=False)
add('v_campaign_missing', write_c=False)
add('vi_main_sha_wrong', r_mut=lambda r: r.update({'adapter_main_sha256': 'c' * 64}))
add('vii_main_sha_missing', r_mut=lambda r: r.pop('adapter_main_sha256'))
add('vii_main_sha_empty', r_mut=lambda r: r.update({'adapter_main_sha256': ''}))
add('vii_main_sha_short', r_mut=lambda r: r.update({'adapter_main_sha256': 'b' * 6}))
add('viii_version_070', r_mut=lambda r: r.update({'version': '0.7.0'}))
add('ix_live_check_false', r_mut=lambda r: r.update({'live_check': False}))
add('ix_live_check_missing', r_mut=lambda r: r.pop('live_check'))
add('x_plugin_get_exit_1', r_mut=lambda r: r.update({'plugin_get_exit': 1}))
add('xi_source_digest_mismatch', r_mut=lambda r: r.update({'source_digest': 'a' * 64}))
add('xii_checked_before_started', r_mut=lambda r: r.update({'checked_at': '2026-12-28T23:59:59Z'}))
add('xiii_old_campaign_pair_new_id', c_mut=lambda c: c.update({'campaign_id': 'a' * 32}), r_mut=lambda r: None)
add('xv_path_wp69', r_mut=lambda r: r.update({'path': '/sites/wp69'}))
add('xv_path_trailing_slash', r_mut=lambda r: r.update({'path': '/sites/wpnetwork/'}))
add('xvi_checked_future', r_mut=lambda r: r.update({'checked_at': '2026-12-29T01:10:00Z'}))
add('xvii_bad_date', r_mut=lambda r: r.update({'checked_at': '2026-02-30T00:00:00Z'}))
add('xvii_missing_z', r_mut=lambda r: r.update({'checked_at': '2026-12-29T00:01:00'}))
add('xvii_fractional', r_mut=lambda r: r.update({'checked_at': '2026-12-29T00:01:00.123Z'}))
print(len(cases))
PY
    local f4="$sandbox/f4" dir name
    local now='2026-12-29T00:10:00Z' main='bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'
    local cid='0123456789abcdef0123456789abcdef'
    local other_cid='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'
    local commit='0123456789abcdef0123456789abcdef01234567'
    local digest='fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210'
    validate_network_receipt "$f4/valid/receipt.json" "$f4/valid/campaign.json" '0.7.4' "$commit" "$digest" "$main" "$cid" "$now" || return 1
    validate_network_receipt "$f4/valid/receipt.json" "$f4/valid/campaign.json" '0.7.4' "$commit" "$digest" "$main" "$other_cid" "$now" >/dev/null 2>&1 && return 1
    for dir in "$f4"/invalid/*; do
      name="$(basename "$dir")"
      if validate_network_receipt "$dir/receipt.json" "$dir/campaign.json" '0.7.4' "$commit" "$digest" "$main" "$cid" "$now" >/dev/null 2>&1; then
        printf 'receipt validator accepted invalid case %s\n' "$name" >&2
        return 1
      fi
    done
    # (xiv) failed repeat network attempt invalidates a prior receipt.
    local xiv="$sandbox/f4/xiv"
    mkdir -p "$xiv"
    cp "$f4/valid/campaign.json" "$xiv/campaign.json"
    cp "$f4/valid/receipt.json" "$xiv/receipt.json"
    printf 'x' > "$xiv/mcp-adapter.php"
    (
      run_wp_get_version() { return 1; }
      verify_network_core "$xiv" "$xiv/receipt.json" "$xiv/campaign.json" "$xiv/mcp-adapter.php" /sites/wpnetwork "$core_file" "$commit" "$digest" ''
    ) >/dev/null 2>&1 && return 1
    [[ ! -e "$xiv/receipt.json" && ! -L "$xiv/receipt.json" ]] || return 1
    # (xviii) symlink main file guard
    ln -s "$xiv/mcp-adapter.php" "$xiv/link-main.php"
    main_file_sha256 "$xiv/link-main.php" >/dev/null 2>&1 && return 1
    printf 'f4 receipt cases passed: %s invalid\n' "$(find "$f4/invalid" -mindepth 1 -maxdepth 1 -type d | wc -l)"
  }

  # ---- F5 activation ownership/failure/late cases ----
  st_f5() {
    local base="$sandbox/f5"
    mkdir -p "$base"
    f5_stub_list_drop() {
      F5_LIST="$1" F5_DROP_LOG="$2" F5_DROP_FAIL="${3:-}"
      act_db_list() { cat "$F5_LIST"; }
      act_db_drop() {
        local state_path="$6"
        XNETVN_STATE="$state_path" F5_LIST="$F5_LIST" F5_DROP_LOG="$F5_DROP_LOG" F5_DROP_FAIL="$F5_DROP_FAIL" python3 - <<'PY'
import json
import os
state = json.load(open(os.environ['XNETVN_STATE'], encoding='utf-8'))
names = list(state.get('owned_tables', []))
if os.environ.get('F5_DROP_FAIL') and os.environ['F5_DROP_FAIL'] in names:
    raise SystemExit(1)
current = json.load(open(os.environ['F5_LIST'], encoding='utf-8'))
for name in names:
    with open(os.environ['F5_DROP_LOG'], 'a', encoding='utf-8') as handle:
        handle.write(name + '\n')
    current = [x for x in current if x != name]
json.dump(current, open(os.environ['F5_LIST'], 'w', encoding='utf-8'))
PY
      }
    }
    f5_setup() {
      local dir="$1" prefix="$2" list_json="$3"
      mkdir -p "$dir"
      F5_LIST="$dir/list.json"
      F5_DROP_LOG="$dir/drop.log"
      : > "$F5_DROP_LOG"
      printf '%s' "$list_json" > "$F5_LIST"
      act_root="$dir/compat-matrix-act-f5"
      mkdir -p "$act_root"
      act_core="$4"
      act_prefix="$prefix"
      act_binary=''
      act_php_ini=''
      act_phase=1
      act_result_file="$dir/result.json"
      act_activation_exit=''
      act_activation_attempted='false'
      act_activation_inactive_start='false'
      act_activation_active_after='false'
      act_activation_smoke_ok='false'
      act_cleanup_ok='false'
      act_cleanup_done='false'
      act_cleanup_armed='true'
      MATRIX_LOCK_HELD='1'
      act_state_init "$act_root/owned-state.json"
      f5_stub_list_drop "$F5_LIST" "$F5_DROP_LOG"
    }
    # (a1) preflight refuses present table
    local d="$base/a1"
    mkdir -p "$d"
    f5_stub_list_drop "$d/list.json" "$d/drop.log"
    printf '%s' '["p69a12345678_options"]' > "$d/list.json"
    act_preflight_tables "$d" '6.9' 'p69a12345678_' '' '' && return 1
    [[ ! -s "$d/drop.log" ]] || return 1

    # (a2) unexpected table preserved and cleanup fails
    d="$base/a2"
    f5_setup "$d" 'p69a12345678_' '["p69a12345678_options"]' '6.9' || return 1
    act_reconcile_phase "$act_root" '6.9' 'p69a12345678_' 1 '' '' >/dev/null || return 1
    printf '%s' '["p69a12345678_options","p69a12345678_foreign_extra"]' > "$F5_LIST"
    act_reconcile_phase "$act_root" '6.9' 'p69a12345678_' 1 '' '' >/dev/null || return 1
    [[ "$(act_state_flag "$act_root/owned-state.json" stop_mutations)" == 'true' ]] || return 1
    act_cleanup_once && return 1
    [[ "$act_cleanup_ok" == 'false' ]] || return 1
    grep -qx 'p69a12345678_options' "$F5_DROP_LOG" || return 1
    if grep -qx 'p69a12345678_foreign_extra' "$F5_DROP_LOG"; then return 1; fi
    python3 -c "import json,sys; d=json.load(open(sys.argv[1])); assert 'p69a12345678_foreign_extra' in d" "$F5_LIST" || return 1
    python3 -c "import json,sys; d=json.load(open(sys.argv[1])); assert d['activation_cleanup_ok'] is False" "$act_result_file" || return 1
    pair_pass_gate 0 0 0 0 0 0 true true true true false && return 1

    # (a3) plugin suffix at disallowed phase remains unexplained
    d="$base/a3"
    f5_setup "$d" 'p72a12345678_' '["p72a12345678_options","p72a12345678_xnetvn_agent_hub_wp_keys"]' '7.2' || return 1
    act_reconcile_phase "$act_root" '7.2' 'p72a12345678_' 1 '' '' >/dev/null || return 1
    act_reconcile_phase "$act_root" '7.2' 'p72a12345678_' 3 '' '' >/dev/null || return 1
    python3 -c "import json,sys; d=json.load(open(sys.argv[1])); assert d['owned_tables']==['p72a12345678_options']; assert 'p72a12345678_xnetvn_agent_hub_wp_keys' in d['unexplained_tables']" "$act_root/owned-state.json" || return 1
    act_cleanup_once && return 1
    if grep -qx 'p72a12345678_xnetvn_agent_hub_wp_keys' "$F5_DROP_LOG"; then return 1; fi
    python3 -c "import json,sys; d=json.load(open(sys.argv[1])); assert 'p72a12345678_xnetvn_agent_hub_wp_keys' in d" "$F5_LIST" || return 1

    # (d) simulated cleanup failure
    d="$base/d"
    f5_setup "$d" 'p69a12345678_' '["p69a12345678_options"]' '6.9' || return 1
    act_reconcile_phase "$act_root" '6.9' 'p69a12345678_' 1 '' '' >/dev/null || return 1
    f5_stub_list_drop "$F5_LIST" "$F5_DROP_LOG" 'p69a12345678_options'
    act_cleanup_once && return 1
    [[ "$act_cleanup_ok" == 'false' ]] || return 1
    python3 -c "import json,sys; d=json.load(open(sys.argv[1])); assert d['activation_cleanup_ok'] is False" "$act_result_file" || return 1

    # (late-a/b/c) late tables via real reconcile and cleanup
    f5_late() {
      local dir="$1" core="$2" prefix="$3" late="$4" act_exit="$5"
      f5_setup "$dir" "$prefix" "[\"${prefix}options\"]" "$core" || return 1
      act_reconcile_phase "$act_root" "$core" "$prefix" 1 '' '' >/dev/null || return 1
      printf '["%soptions","%s"]' "$prefix" "$late" > "$F5_LIST"
      act_activation_attempted='true'
      act_activation_exit="$act_exit"
      act_phase=3
      act_reconcile_phase "$act_root" "$core" "$prefix" 3 '' '' >/dev/null || return 1
      python3 -c "import json,sys; d=json.load(open(sys.argv[1])); assert d['stop_mutations'] is True; assert d['owned_tables']==['${prefix}options']; assert '${late}' in d['unexplained_tables']" "$act_root/owned-state.json" || return 1
      act_reconcile_phase "$act_root" "$core" "$prefix" 4 '' '' >/dev/null || return 1
      python3 -c "import json,sys; d=json.load(open(sys.argv[1])); assert '${late}' in d['unexplained_tables']; assert '${late}' not in d['owned_tables']" "$act_root/owned-state.json" || return 1
      act_cleanup_once && return 1
      [[ "$act_cleanup_ok" == 'false' ]] || return 1
      python3 -c "import json,sys; d=json.load(open(sys.argv[1])); assert '${late}' in d; assert '${prefix}options' not in d" "$F5_LIST" || return 1
      if grep -qx "$late" "$F5_DROP_LOG"; then return 1; fi
      [[ ! -e "$act_root" ]] || return 1
      python3 -c "import json,sys; d=json.load(open(sys.argv[1])); assert d['activation_cleanup_ok'] is False" "$act_result_file" || return 1
    }
    f5_late "$base/late-a" '6.9' 'p69a12345678_' 'p69a12345678_xnetvn_agent_hub_wp_site_keys' 0 || return 1
    f5_late "$base/late-b" '6.9' 'p69a12345678_' 'p69a12345678_xnetvn_agent_hub_wp_site_keys' 1 || return 1
    f5_late "$base/late-c" '6.9' 'p69a12345678_' 'p69a12345678_keys_extra' 0 || return 1

    # (c) simulated SIGTERM interruption writes result outside act_root.
    d="$base/sigterm"
    mkdir -p "$d"
    F5_LIST="$d/list.json"
    F5_DROP_LOG="$d/drop.log"
    : > "$F5_DROP_LOG"
    printf '%s' '["p69a12345678_options","p69a12345678_xnetvn_agent_hub_wp_keys"]' > "$F5_LIST"
    f5_stub_list_drop "$F5_LIST" "$F5_DROP_LOG"
    local pid_file="$d/pid"
    (
      trap act_on_exit EXIT
      trap 'exit 143' TERM
      act_root="$d/compat-matrix-act-f5"
      mkdir -p "$act_root"
      act_core='6.9'; act_prefix='p69a12345678_'; act_binary=''; act_php_ini=''
      act_phase=3; act_result_file="$d/result.json"
      act_activation_exit='0'; act_activation_attempted='true'
      act_activation_inactive_start='true'; act_activation_active_after='true'
      act_activation_smoke_ok='true'; act_cleanup_ok='false'; act_cleanup_done='false'
      act_cleanup_armed='true'; MATRIX_LOCK_HELD='1'
      act_state_init "$act_root/owned-state.json" || exit 1
      act_reconcile_phase "$act_root" '6.9' 'p69a12345678_' 3 '' '' >/dev/null || exit 1
      printf '%s' "$$" > "$pid_file"
      sleep 10
    ) &
    local child=$!
    local i=0
    while [[ ! -f "$pid_file" && "$i" -lt 100 ]]; do sleep 0.05; i=$(( i + 1 )); done
    [[ -f "$pid_file" ]] || return 1
    kill -TERM "$child" 2>/dev/null || true
    local rc=0
    wait "$child" || rc=$?
    [[ "$rc" -ne 0 ]] || return 1
    [[ -f "$d/result.json" && ! -e "$d/compat-matrix-act-f5" ]] || return 1
    grep -qx 'p69a12345678_options' "$F5_DROP_LOG" || return 1
  }

  # ---- F2-02 probe preflight ownership ----
  st_probe_preflight_preserves_existing() {
    local base="$sandbox/probe-preflight"
    probe_case_drop() {
      local state_path="$6"
      printf 'CALL\n' >> "${PROBE_DROP_LOG:?}"
      if [[ "${PROBE_DROP_FAIL:-0}" == '1' ]]; then
        return 1
      fi
      XNETVN_STATE="$state_path" PROBE_LIST="$PROBE_LIST" PROBE_DROP_LOG="$PROBE_DROP_LOG" python3 - <<'PY'
import json
import os
state = json.load(open(os.environ['XNETVN_STATE'], encoding='utf-8'))
names = list(state.get('owned_tables', []))
current = json.load(open(os.environ['PROBE_LIST'], encoding='utf-8'))
for name in names:
    with open(os.environ['PROBE_DROP_LOG'], 'a', encoding='utf-8') as handle:
        handle.write('DROP ' + name + '\n')
    current = [x for x in current if x != name]
json.dump(current, open(os.environ['PROBE_LIST'], 'w', encoding='utf-8'))
PY
    }
    act_db_list() {
      if [[ "${PROBE_LIST_FAIL:-0}" == '1' ]]; then
        return 1
      fi
      if [[ -f "${PROBE_LIST:?}" ]]; then
        cat "$PROBE_LIST"
      else
        printf '[]'
      fi
    }
    act_db_drop() {
      probe_case_drop "$@"
    }
    probe_case_setup() {
      local dir="$1" list_json="$2"
      mkdir -p "$dir" || return 1
      PROBE_LIST="$dir/list.json"
      PROBE_DROP_LOG="$dir/drop.log"
      PROBE_LIST_FAIL=0
      PROBE_DROP_FAIL=0
      printf '%s' "$list_json" > "$PROBE_LIST"
      : > "$PROBE_DROP_LOG"
      act_root="$dir/compat-matrix-act-probe"
      mkdir -p "$act_root"
      probe_core='7.2'
      probe_prefix='p72a12345678_'
      probe_binary=''
      probe_php_ini=''
      probe_phase=0
      probe_db_authorized='false'
      probe_stop='false'
      probe_cleanup_armed='true'
      probe_cleanup_done='false'
      probe_cleanup_ok='false'
      MATRIX_LOCK_HELD='1'
      act_state_init "$act_root/owned-state.json"
    }
    local d rc child pid_file i
    # Occupied core suffix: preflight refuses; EXIT stays filesystem-only.
    d="$base/occupied-core"
    probe_case_setup "$d" '["p72a12345678_options"]' || return 1
    rc=0
    ( trap probe_on_exit EXIT
      act_preflight_tables "$act_root" "$probe_core" "$probe_prefix" "$probe_binary" "$probe_php_ini" || exit 1
    ) || rc=$?
    [[ "$rc" -ne 0 ]] || return 1
    [[ ! -s "$PROBE_DROP_LOG" ]] || return 1
    [[ "$(cat "$PROBE_LIST")" == '["p72a12345678_options"]' ]] || return 1
    [[ ! -e "$act_root" && ! -L "$act_root" ]] || return 1
    # Occupied plugin suffix: same refusal and zero drops.
    d="$base/occupied-plugin"
    probe_case_setup "$d" '["p72a12345678_xnetvn_agent_hub_wp_keys"]' || return 1
    rc=0
    ( trap probe_on_exit EXIT
      act_preflight_tables "$act_root" "$probe_core" "$probe_prefix" "$probe_binary" "$probe_php_ini" || exit 1
    ) || rc=$?
    [[ "$rc" -ne 0 ]] || return 1
    [[ ! -s "$PROBE_DROP_LOG" ]] || return 1
    [[ "$(cat "$PROBE_LIST")" == '["p72a12345678_xnetvn_agent_hub_wp_keys"]' ]] || return 1
    [[ ! -e "$act_root" && ! -L "$act_root" ]] || return 1
    # Failed listing during preflight: refusal with zero drops.
    d="$base/failed-listing"
    probe_case_setup "$d" '[]' || return 1
    PROBE_LIST_FAIL=1
    rc=0
    ( trap probe_on_exit EXIT
      act_preflight_tables "$act_root" "$probe_core" "$probe_prefix" "$probe_binary" "$probe_php_ini" || exit 1
    ) || rc=$?
    [[ "$rc" -ne 0 ]] || return 1
    [[ ! -s "$PROBE_DROP_LOG" ]] || return 1
    [[ "$(cat "$PROBE_LIST")" == '[]' ]] || return 1
    [[ ! -e "$act_root" && ! -L "$act_root" ]] || return 1
    # Interruption before the first authorized mutation: zero drops.
    d="$base/interrupt-before-install"
    probe_case_setup "$d" '[]' || return 1
    pid_file="$d/pid"
    (
      trap probe_on_exit EXIT
      trap 'exit 143' TERM
      act_preflight_tables "$act_root" "$probe_core" "$probe_prefix" "$probe_binary" "$probe_php_ini" || exit 1
      printf '%s' "$$" > "$pid_file"
      sleep 10
    ) &
    child=$!
    i=0
    while [[ ! -f "$pid_file" && "$i" -lt 100 ]]; do sleep 0.05; i=$(( i + 1 )); done
    [[ -f "$pid_file" ]] || { kill "$child" 2>/dev/null || true; return 1; }
    kill -TERM "$child" 2>/dev/null || true
    rc=0
    wait "$child" || rc=$?
    [[ "$rc" -ne 0 ]] || return 1
    [[ ! -s "$PROBE_DROP_LOG" ]] || return 1
    [[ "$(cat "$PROBE_LIST")" == '[]' ]] || return 1
    [[ ! -e "$act_root" && ! -L "$act_root" ]] || return 1
    # Partial install after authorization: only owned allowlisted tables drop.
    d="$base/partial-install"
    probe_case_setup "$d" '[]' || return 1
    rc=0
    (
      trap probe_on_exit EXIT
      act_preflight_tables "$act_root" "$probe_core" "$probe_prefix" "$probe_binary" "$probe_php_ini" || exit 1
      probe_authorize_phase 1 || exit 1
      printf '%s' '["p72a12345678_options","p72a12345678_posts"]' > "$PROBE_LIST"
      exit 7
    ) || rc=$?
    [[ "$rc" -ne 0 ]] || return 1
    [[ ! -e "$act_root" && ! -L "$act_root" ]] || return 1
    [[ "$(cat "$PROBE_LIST")" == '[]' ]] || return 1
    grep '^DROP ' "$PROBE_DROP_LOG" | sort > "$d/dropped.sorted" || return 1
    printf 'DROP p72a12345678_options\nDROP p72a12345678_posts\n' | sort > "$d/expected.sorted"
    cmp -s "$d/dropped.sorted" "$d/expected.sorted" || return 1
    # Drop failure preserves the ledger and leaves the table untouched.
    d="$base/drop-failure"
    probe_case_setup "$d" '[]' || return 1
    rc=0
    (
      trap probe_on_exit EXIT
      act_preflight_tables "$act_root" "$probe_core" "$probe_prefix" "$probe_binary" "$probe_php_ini" || exit 1
      probe_authorize_phase 1 || exit 1
      printf '%s' '["p72a12345678_options"]' > "$PROBE_LIST"
      PROBE_DROP_FAIL=1
      exit 9
    ) || rc=$?
    [[ "$rc" -ne 0 ]] || return 1
    grep -qx 'CALL' "$PROBE_DROP_LOG" || return 1
    [[ -f "$act_root/owned-state.json" && ! -L "$act_root/owned-state.json" ]] || return 1
    python3 -c "import json,sys; d=json.load(open(sys.argv[1])); assert d['owned_tables']==['p72a12345678_options']" "$act_root/owned-state.json" || return 1
    [[ "$(cat "$PROBE_LIST")" == '["p72a12345678_options"]' ]] || return 1
  }

  # ---- F2-06 late verification failure prints no success line ----
  st_rejected_receipt_no_success() {
    local base="$sandbox/f6"
    local valid="$sandbox/f3/valid"
    [[ -d "$valid/matrix" ]] || return 1
    mkdir -p "$base/cwd/infra/remote" "$base/out"
    cat > "$base/cwd/infra/remote/run-wp.sh" <<'SH'
#!/usr/bin/env bash
printf '0.7.4\n'
SH
    chmod 0755 "$base/cwd/infra/remote/run-wp.sh"
    cat > "$base/mountinfo" <<'MI'
1 0 8:1 / / rw - ext4 /dev/sda1 rw
2 1 8:2 /wp72clean_data /var/www/html rw - ext4 /dev/sda2 rw
MI
    F6_COMMIT='0123456789abcdef0123456789abcdef01234567'
    F6_DIGEST='fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210'
    F6_MAIN_SHA='bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'
    F6_BASE="$base"
    F6_VALID="$valid"
    VERIFY_REJECT='0'
    verify_case() {
      local out_file="$1"
      local rc=0
      (
        cd "$F6_BASE/cwd" || exit 1
        source_digest() { printf '%s' "$F6_DIGEST"; }
        current_commit() { printf '%s' "$F6_COMMIT"; }
        main_file_sha256() { printf '%s' "$F6_MAIN_SHA"; }
        validate_network_receipt() {
          if [[ "${VERIFY_REJECT:-0}" == '1' ]]; then
            return 1
          fi
          return 0
        }
        curl() { printf '200'; }
        matrix_dir="$F6_VALID/matrix"
        plan_file="$F6_VALID/plan.json"
        core_file="$F6_VALID/core.json"
        php_manifest="$F6_VALID/php-matrix.json"
        campaign_file="$F6_VALID/campaign.json"
        receipt_file="$F6_BASE/receipt.json"
        clean_site_url='https://wp72clean/'
        clean_site_mountinfo="$F6_BASE/mountinfo"
        verify_only
      ) > "$out_file" 2>&1 || rc=$?
      return "$rc"
    }
    local rc=0
    VERIFY_REJECT='1'
    verify_case "$base/out/rejected.txt" || rc=$?
    [[ "$rc" -ne 0 ]] || return 1
    if grep -Fq 'summary verified' "$base/out/rejected.txt"; then return 1; fi
    if grep -Fq 'compat matrix verify-only: OK' "$base/out/rejected.txt"; then return 1; fi
    rc=0
    VERIFY_REJECT='0'
    verify_case "$base/out/positive.txt" || rc=$?
    [[ "$rc" -eq 0 ]] || return 1
    grep -Fq 'summary verified' "$base/out/positive.txt" || return 1
    grep -Fq 'compat matrix verify-only: OK' "$base/out/positive.txt" || return 1
  }

  st_case lock_contention st_lock_contention
  st_case init_campaign_lock_archive st_init_lock_archive
  st_case f2_smoke_parser_and_diagnostics st_f2
  st_case mixed_diagnostics st_mixed_diagnostics
  st_case f3_verifier_mutations st_f3
  st_case f4_network_receipt_mutations st_f4
  st_case f5_activation_ownership st_f5
  st_case probe_preflight_preserves_existing st_probe_preflight_preserves_existing
  st_case rejected_receipt_no_success st_rejected_receipt_no_success
  printf 'run-compat-matrix self-test: %s passed, %s failed.\n' "$passed" "$failed"
  [[ "$failed" -eq 0 ]]
}

matrix_run_self_test() {
  [[ $# -eq 0 ]] || { printf 'Usage: run-compat-matrix.sh --self-test\n' >&2; exit 2; }
  local tool
  for tool in bash python3 php; do
    if ! command -v "$tool" >/dev/null 2>&1 || [[ ! -x "$(command -v "$tool")" ]]; then
      printf 'self-test requires executable %s\n' "$tool" >&2
      exit 3
    fi
  done
  local sandbox
  sandbox="$(mktemp -d)" || exit 3
  chmod 0700 "$sandbox"
  trap 'rm -rf -- "$sandbox"' EXIT INT TERM
  local rc=0
  matrix_self_test_run "$sandbox" || rc=$?
  exit "$rc"
}

case "${1:-}" in
  --self-test)
    if [[ $# -ne 1 ]]; then
      printf 'Usage: run-compat-matrix.sh --self-test\n' >&2
      exit 2
    fi
    matrix_run_self_test
    ;;
esac

[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
cd /work
mode="${1:-}"
if [[ $# -gt 0 ]]; then shift; fi

need_matrix_dir() {
  [[ -d "$matrix_dir" && ! -L "$matrix_dir" ]] || { printf 'Compatibility matrix directory is unavailable.\n' >&2; exit 2; }
  [[ -d "$logs_dir" && ! -L "$logs_dir" ]] || { printf 'Compatibility matrix logs directory is unavailable.\n' >&2; exit 2; }
}

case "$mode" in
  --stamp-revision)
    [[ $# -eq 0 ]] || { printf 'Usage: run-compat-matrix.sh --stamp-revision\n' >&2; exit 2; }
    stamp_revision_body
    ;;
  --init-campaign)
    [[ $# -eq 0 ]] || { printf 'Usage: run-compat-matrix.sh --init-campaign\n' >&2; exit 2; }
    with_matrix_lock init_campaign_body
    ;;
  --run-baseline)
    [[ $# -eq 0 ]] || { printf 'Usage: run-compat-matrix.sh --run-baseline\n' >&2; exit 2; }
    need_matrix_dir
    with_matrix_lock run_baseline_body
    ;;
  --verify-network)
    [[ $# -eq 0 ]] || { printf 'Usage: run-compat-matrix.sh --verify-network\n' >&2; exit 2; }
    need_matrix_dir
    with_matrix_lock verify_network_body
    ;;
  --pair)
    [[ $# -eq 2 ]] || { printf 'Usage: run-compat-matrix.sh --pair <core> <php>\n' >&2; exit 2; }
    need_matrix_dir
    with_matrix_lock run_pair "$1" "$2"
    ;;
  --verify-only)
    [[ $# -eq 0 ]] || { printf 'Usage: run-compat-matrix.sh --verify-only\n' >&2; exit 2; }
    need_matrix_dir
    verify_only
    ;;
  --all)
    [[ $# -eq 0 ]] || { printf 'Usage: run-compat-matrix.sh --all\n' >&2; exit 2; }
    need_matrix_dir
    with_matrix_lock all_body
    ;;
  --probe-smoke-visibility)
    [[ $# -eq 0 ]] || { printf 'Usage: run-compat-matrix.sh --probe-smoke-visibility\n' >&2; exit 2; }
    need_matrix_dir
    with_matrix_lock probe_smoke_visibility_body
    ;;
  --probe-lifecycle)
    [[ $# -eq 0 ]] || { printf 'Usage: run-compat-matrix.sh --probe-lifecycle\n' >&2; exit 2; }
    need_matrix_dir
    with_matrix_lock probe_lifecycle_body
    ;;
  *)
    printf 'Usage: run-compat-matrix.sh --all | --pair <core> <php> | --verify-only | --verify-network | --stamp-revision | --init-campaign | --run-baseline | --probe-smoke-visibility | --probe-lifecycle | --self-test\n' >&2
    exit 2
    ;;
esac
