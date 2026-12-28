#!/usr/bin/env bash
# Compatibility matrix for WordPress 6.9 and 7.2 with PHP 8.2 to 8.6 and the
# newest official MCP Adapter 0.7.x, plus the WordPress 6.9 / PHP 8.2 /
# Adapter 0.7.0 baseline pair.
#
# Usage:
#   run-compat-matrix.sh --all
#   run-compat-matrix.sh --pair <6.9|7.2> <8.2|8.3|8.4|8.5|8.6>
#   run-compat-matrix.sh --verify-only
#
# Runs inside the lab toolbox (XNETVN_RTL=1). Results live under
# /work/.local/compat-matrix/. Never runs a pair whose official WordPress
# support table marks it unsupported.
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
cd /work

matrix_dir=/work/.local/compat-matrix
logs_dir="$matrix_dir/logs"
plan_file=tests/Fixtures/compat-matrix-plan.json
core_file=tests/Fixtures/wp72-core.json
php_manifest=tests/Fixtures/php-matrix.json

mkdir -p "$matrix_dir" "$logs_dir"
[[ ! -L "$matrix_dir" && ! -L "$logs_dir" ]] || { printf 'Compatibility matrix paths must not be links.\n' >&2; exit 2; }

mode="${1:-}"
if [[ $# -gt 0 ]]; then shift; fi
case "$mode" in
  --all|--pair|--verify-only) ;;
  *) printf 'Usage: run-compat-matrix.sh --all | --pair <core> <php> | --verify-only\n' >&2; exit 2 ;;
esac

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

write_summary() {
  local commit="$1" digest="$2"
  XNETVN_SUMMARY_COMMIT="$commit" XNETVN_SUMMARY_DIGEST="$digest" python3 - "$matrix_dir" "$plan_file" "$core_file" <<'PY'
import datetime
import glob
import json
import os
import sys

matrix_dir, plan_file, core_file = sys.argv[1:4]
commit = os.environ['XNETVN_SUMMARY_COMMIT']
digest = os.environ['XNETVN_SUMMARY_DIGEST']
plan = json.load(open(plan_file, encoding='utf-8'))
core = json.load(open(core_file, encoding='utf-8'))
final = core['adapter_version_final']
rows = []
for entry in plan['pairs']:
    core_version = entry['core']
    php_line = entry['php']
    if entry['status'] == 'unsupported-by-core':
        rows.append({
            'core': core_version,
            'php': php_line,
            'adapter': final,
            'single_exit': None,
            'multisite_exit': None,
            'status': 'unsupported-by-core',
            'source_url': entry['source_url'],
            'checked_date': entry['checked_date'],
            'wordpress': core_version,
            'php_version': None,
            'adapter_version': final,
            'tested_commit': commit,
            'reason': entry.get('quote', ''),
        })
        continue
    expected_adapter = final if entry['adapter'] == 'newest' else entry['adapter']
    pair_file = os.path.join(matrix_dir, f'{core_version}-{php_line}-{expected_adapter}.json')
    if os.path.isfile(pair_file):
        row = json.load(open(pair_file, encoding='utf-8'))
        if row.get('tested_commit') == commit and row.get('source_digest') == digest:
            rows.append(row)
        else:
            rows.append({
                'core': core_version,
                'php': php_line,
                'adapter': expected_adapter,
                'single_exit': None,
                'multisite_exit': None,
                'status': 'stale',
                'source_url': entry['source_url'],
                'checked_date': entry['checked_date'],
                'wordpress': core_version,
                'php_version': None,
                'adapter_version': expected_adapter,
                'tested_commit': commit,
            })
    else:
        rows.append({
            'core': core_version,
            'php': php_line,
            'adapter': expected_adapter,
            'single_exit': None,
            'multisite_exit': None,
            'status': 'missing',
            'source_url': entry['source_url'],
            'checked_date': entry['checked_date'],
            'wordpress': core_version,
            'php_version': None,
            'adapter_version': expected_adapter,
            'tested_commit': commit,
        })
summary = {
    'tested_commit': commit,
    'adapter_version': final,
    'source_digest': digest,
    'generated_at': datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'),
    'rows': rows,
}
tmp = os.path.join(matrix_dir, 'summary.json.tmp')
with open(tmp, 'w', encoding='utf-8') as handle:
    json.dump(summary, handle, indent=2, sort_keys=True)
    handle.write('\n')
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
  local core_version="$1" php_line="$2"
  local digest commit adapter_version
  digest="$(source_digest)"
  commit="$(current_commit)"
  [[ "$commit" =~ ^[0-9a-f]{40}$ ]] || { printf 'A tested git commit is required (pass XNETVN_REVISION or run inside a git checkout).\n' >&2; exit 2; }
  core_version="${core_version%.0}" 2>/dev/null || true
  case "$core_version" in
    6.9|6.9.0) core_version='6.9' ;;
    7.2|7.2.0) core_version='7.2' ;;
  esac
  case "$core_version" in
    6.9|7.2) ;;
    *) printf 'Unsupported core version: %s\n' "$core_version" >&2; exit 2 ;;
  esac
  case "$php_line" in
    8.2|8.3|8.4|8.5|8.6) ;;
    *) printf 'Unsupported PHP line: %s\n' "$php_line" >&2; exit 2 ;;
  esac

  # Never run an unsupported pair.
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

  local adapter_version
  adapter_version="$(current_adapter_version)"
  [[ -n "$adapter_version" ]] || { printf 'Could not read the installed adapter version.\n' >&2; exit 1; }
  local final_adapter
  final_adapter="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["adapter_version_final"])' "$core_file")"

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

  local site site_path prefix site_prefix site_domain
  if [[ "$core_version" == '6.9' ]]; then
    site='wp69'; site_path='/sites/wp69'; prefix='integration69_'; site_prefix='site69_'; site_domain="${RTL_DOMAIN_WP69:?}"
  else
    site='wp71'; site_path='/sites/wp71'; prefix='integration71_'; site_prefix='site71_'; site_domain="${RTL_DOMAIN_WP71:?}"
  fi
  local alias
  if [[ "$site" == 'wp69' ]]; then alias="${RTL_ALIAS_WP69:?}"; else alias="${RTL_ALIAS_WP71:?}"; fi

  local single_log="$logs_dir/$core_version-$php_line-$plan_adapter-single.log"
  local multi_log="$logs_dir/$core_version-$php_line-$plan_adapter-multisite.log"
  local smoke_log="$logs_dir/$core_version-$php_line-$plan_adapter-smoke.log"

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
  env WORDPRESS_TABLE_PREFIX="$site_prefix" XNETVN_RTL_DOMAIN="$site_domain" XNETVN_RTL_ALIAS="$alias" \
    XNETVN_PHP_BINARY="$binary" \
    "$binary" -d error_reporting='E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED' \
    /usr/local/bin/wp --allow-root --path="$site_path" --url="https://$alias" eval \
    'echo get_bloginfo("version")."|".PHP_VERSION."|".(wp_has_ability("xnetvn/get-site-info")?"ok":"missing");' \
    > "$smoke_log" 2>&1
  smoke_exit=$?
  set -e

  local smoke_output smoke_wordpress smoke_php smoke_ability
  smoke_output="$(tr -d '\r\n' < "$smoke_log")"
  smoke_wordpress="$(printf '%s' "$smoke_output" | cut -d'|' -f1)"
  smoke_php="$(printf '%s' "$smoke_output" | cut -d'|' -f2)"
  smoke_ability="$(printf '%s' "$smoke_output" | cut -d'|' -f3)"
  local php_actual
  php_actual="$("$binary" -n -r 'echo PHP_VERSION;')"
  local status='pass'
  if [[ "$single_exit" -ne 0 || "$multi_exit" -ne 0 || "$smoke_exit" -ne 0 || "$smoke_ability" != 'ok' || "$smoke_wordpress" != "$core_version" || "$smoke_php" != "$php_actual" ]]; then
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
  XNETVN_PAIR_FILE="$pair_file" XNETVN_PAIR_CORE="$core_version" XNETVN_PAIR_PHP="$php_line" \
  XNETVN_PAIR_ADAPTER="$plan_adapter" XNETVN_PAIR_SINGLE="$single_exit" XNETVN_PAIR_MULTI="$multi_exit" \
  XNETVN_PAIR_SMOKE="$smoke_exit" XNETVN_PAIR_STATUS="$status" XNETVN_PAIR_SOURCE="$plan_source" \
  XNETVN_PAIR_DATE="$plan_date" XNETVN_PAIR_COMMIT="$commit" XNETVN_PAIR_DIGEST="$digest" \
  XNETVN_PAIR_VERSION="$version" XNETVN_PAIR_PHP_ACTUAL="$php_actual" XNETVN_PAIR_WP="$smoke_wordpress" \
  XNETVN_PAIR_ABILITY="$smoke_ability" \
  python3 - <<'PY'
import datetime
import json
import os

row = {
    'core': os.environ['XNETVN_PAIR_CORE'],
    'php': os.environ['XNETVN_PAIR_PHP'],
    'adapter': os.environ['XNETVN_PAIR_ADAPTER'],
    'single_exit': int(os.environ['XNETVN_PAIR_SINGLE']),
    'multisite_exit': int(os.environ['XNETVN_PAIR_MULTI']),
    'smoke_exit': int(os.environ['XNETVN_PAIR_SMOKE']),
    'status': os.environ['XNETVN_PAIR_STATUS'],
    'source_url': os.environ['XNETVN_PAIR_SOURCE'],
    'checked_date': os.environ['XNETVN_PAIR_DATE'],
    'wordpress': os.environ['XNETVN_PAIR_WP'],
    'php_version': os.environ['XNETVN_PAIR_PHP_ACTUAL'],
    'php_release': os.environ['XNETVN_PAIR_VERSION'],
    'adapter_version': os.environ['XNETVN_PAIR_ADAPTER'],
    'ability_smoke': os.environ['XNETVN_PAIR_ABILITY'],
    'tested_commit': os.environ['XNETVN_PAIR_COMMIT'],
    'source_digest': os.environ['XNETVN_PAIR_DIGEST'],
    'checked_at': datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'),
}
with open(os.environ['XNETVN_PAIR_FILE'], 'w', encoding='utf-8') as handle:
    json.dump(row, handle, indent=2, sort_keys=True)
    handle.write('\n')
PY
  write_summary "$commit" "$digest"
  printf 'Pair %s / PHP %s / adapter %s: single=%s multisite=%s smoke=%s status=%s\n' "$core_version" "$php_line" "$plan_adapter" "$single_exit" "$multi_exit" "$smoke_exit" "$status"
  if [[ "$status" != 'pass' ]]; then
    printf 'Pair logs: %s %s %s\n' "$single_log" "$multi_log" "$smoke_log" >&2
    return 1
  fi
  return 0
}

verify_only() {
  local digest commit adapter_version
  digest="$(source_digest)"
  commit="$(current_commit)"
  [[ "$commit" =~ ^[0-9a-f]{40}$ ]] || commit='unavailable'
  adapter_version="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["adapter_version_final"])' "$core_file")"
  if ! XNETVN_VERIFY_DIGEST="$digest" XNETVN_VERIFY_COMMIT="$commit" python3 - "$matrix_dir" "$plan_file" "$core_file" <<'PY'
import json
import os
import sys

matrix_dir, plan_file, core_file = sys.argv[1:4]
digest = os.environ['XNETVN_VERIFY_DIGEST']
commit = os.environ['XNETVN_VERIFY_COMMIT']
plan = json.load(open(plan_file, encoding='utf-8'))
core = json.load(open(core_file, encoding='utf-8'))
final = core['adapter_version_final']
summary_path = os.path.join(matrix_dir, 'summary.json')
if not os.path.isfile(summary_path):
    raise SystemExit('summary.json is missing')
summary = json.load(open(summary_path, encoding='utf-8'))
if summary.get('source_digest') != digest:
    raise SystemExit('summary.json source_digest does not match the current checkout')
if summary.get('adapter_version') != final:
    raise SystemExit('summary.json adapter_version does not match wp72-core.json')
if commit != 'unavailable' and summary.get('tested_commit') != commit:
    raise SystemExit('summary.json tested_commit does not match the current commit')
tested = summary.get('tested_commit', '')
if not (isinstance(tested, str) and len(tested) == 40 and all(c in '0123456789abcdef' for c in tested)):
    raise SystemExit('summary.json tested_commit is not a commit sha')
rows = summary.get('rows', [])
by_key = {(row.get('core'), row.get('php'), row.get('adapter')): row for row in rows}
for entry in plan['pairs']:
    if entry['status'] == 'unsupported-by-core':
        row = None
        for candidate in rows:
            if candidate.get('core') == entry['core'] and candidate.get('php') == entry['php']:
                row = candidate
                break
        if row is None:
            raise SystemExit(f"missing unsupported row {entry['core']}/{entry['php']}")
        if row.get('status') != 'unsupported-by-core':
            raise SystemExit(f"unsupported pair {entry['core']}/{entry['php']} must not be reported as {row.get('status')}")
        if not str(row.get('source_url', '')).startswith('https://') or len(str(row.get('checked_date', ''))) != 10:
            raise SystemExit(f"unsupported row {entry['core']}/{entry['php']} lacks source_url or checked_date")
        continue
    expected_adapter = final if entry['adapter'] == 'newest' else entry['adapter']
    row = by_key.get((entry['core'], entry['php'], expected_adapter))
    if row is None:
        raise SystemExit(f"missing row {entry['core']}/{entry['php']}/{expected_adapter}")
    if row.get('status') != 'pass':
        raise SystemExit(f"pair {entry['core']}/{entry['php']}/{expected_adapter} is {row.get('status')}")
    if row.get('single_exit') != 0 or row.get('multisite_exit') != 0:
        raise SystemExit(f"pair {entry['core']}/{entry['php']}/{expected_adapter} has non-zero integration exit")
    if not str(row.get('adapter', '')).startswith('0.7.'):
        raise SystemExit(f"pair {entry['core']}/{entry['php']} has unexpected adapter {row.get('adapter')}")
    if row.get('tested_commit') != tested:
        raise SystemExit(f"pair {entry['core']}/{entry['php']} tested_commit differs from summary")
    pair_path = os.path.join(matrix_dir, f"{entry['core']}-{entry['php']}-{expected_adapter}.json")
    if not os.path.isfile(pair_path):
        raise SystemExit(f"pair file missing for {entry['core']}/{entry['php']}/{expected_adapter}")
    pair = json.load(open(pair_path, encoding='utf-8'))
    if pair.get('tested_commit') != tested or pair.get('status') != 'pass':
        raise SystemExit(f"pair file does not match summary for {entry['core']}/{entry['php']}/{expected_adapter}")
print('summary verified')
PY
  then
    return 1
  fi

  local site version expected
  for site in wp69 wp71; do
    version="$(bash infra/remote/run-wp.sh "$site" plugin get mcp-adapter --field=version 2>/dev/null | tr -d '[:space:]')"
    if [[ "$version" != "$adapter_version" ]]; then
      printf 'Adapter version mismatch on %s: %s != %s\n' "$site" "${version:-unavailable}" "$adapter_version" >&2
      return 1
    fi
    printf 'adapter %s on %s: %s\n' "$site" "$adapter_version" "$version"
  done

  local network_live='false'
  if [[ -f /sites/wpnetwork/wp-content/plugins/mcp-adapter/mcp-adapter.php ]]; then
    network_live='true'
    version="$(WORDPRESS_TABLE_PREFIX=ui_network_ XNETVN_RTL_DOMAIN="${RTL_DOMAIN_WPNETWORK:-}" XNETVN_RTL_ALIAS="${RTL_ALIAS_WPNETWORK:-}" \
      wp --allow-root --path=/sites/wpnetwork plugin get mcp-adapter --field=version 2>/dev/null | tr -d '[:space:]')"
  else
    if [[ ! -f "$matrix_dir/wpnetwork-adapter.json" ]]; then
      printf 'No live network stack and no recorded wpnetwork adapter check.\n' >&2
      return 1
    fi
    version="$(python3 - "$matrix_dir/wpnetwork-adapter.json" <<'PY'
import json
import sys
print(json.load(open(sys.argv[1], encoding='utf-8')).get('version', ''))
PY
)"
  fi
  if [[ "$version" != "$adapter_version" ]]; then
    printf 'Adapter version mismatch on wpnetwork (%s): %s != %s\n' "$network_live" "${version:-unavailable}" "$adapter_version" >&2
    return 1
  fi
  if [[ "$network_live" == 'true' ]]; then
    printf 'adapter wpnetwork: %s (live)\n' "$version"
  else
    local single_sha recorded_sha
    single_sha="$(sha256sum /sites/wp71/wp-content/plugins/mcp-adapter/mcp-adapter.php | awk '{print $1}')"
    recorded_sha="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get("adapter_main_sha256",""))' "$matrix_dir/wpnetwork-adapter.json")"
    if [[ -n "$recorded_sha" && "$recorded_sha" != "$single_sha" ]]; then
      printf 'Recorded wpnetwork adapter file hash differs from the shared single-site adapter file.\n' >&2
      return 1
    fi
    printf 'adapter wpnetwork: %s (recorded from live network phase; adapter main sha256 %s)\n' "$version" "$single_sha"
    cat "$matrix_dir/wpnetwork-adapter.json"
  fi

  local clean_code
  clean_code="$(curl --silent --insecure --noproxy '*' --connect-timeout 5 --max-time 20 --output /dev/null --write-out '%{http_code}' https://wp72clean/ || true)"
  if [[ "$clean_code" != '200' ]]; then
    printf 'Clean site https://wp72clean/ returned HTTP %s\n' "${clean_code:-000}" >&2
    return 1
  fi
  printf 'clean site https://wp72clean/: HTTP %s\n' "$clean_code"

  if [[ ! -f /sites/wp72clean/.wp72clean-mountinfo ]]; then
    printf 'Clean site mount inspection file is missing.\n' >&2
    return 1
  fi
  if ! python3 - /sites/wp72clean/.wp72clean-mountinfo <<'PY'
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
  printf 'compat matrix verify-only: OK\n'
  return 0
}

case "$mode" in
  --verify-only)
    if [[ $# -ne 0 ]]; then printf 'Usage: run-compat-matrix.sh --verify-only\n' >&2; exit 2; fi
    verify_only
    ;;
  --pair)
    if [[ $# -ne 2 ]]; then printf 'Usage: run-compat-matrix.sh --pair <core> <php>\n' >&2; exit 2; fi
    run_pair "$1" "$2"
    ;;
  --all)
    bash infra/remote/build-php-matrix.sh
    digest="$(source_digest)"
    commit="$(current_commit)"
    [[ "$commit" =~ ^[0-9a-f]{40}$ ]] || { printf 'A tested git commit is required.\n' >&2; exit 2; }
    current_adapter="$(current_adapter_version)"
    final_adapter="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["adapter_version_final"])' "$core_file")"
    status=0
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
    write_summary "$(source_digest >/dev/null; current_commit)" "$(source_digest)"
    exit "$status"
    ;;
esac
