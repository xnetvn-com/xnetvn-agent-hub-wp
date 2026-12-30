#!/usr/bin/env bash
# Cache concurrency wrapper: enable the owned cache fixture for both lab sites,
# run the reviewed counter/isolation workers, then always disable both sites
# and verify the object-cache drop-ins and owned state are gone.
#
# Usage: bash infra/remote/run-cached-concurrency.sh [wp69|wp71]
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
site="${1:-wp69}"
case "$site" in
  wp69|wp71) ;;
  *) printf 'Unsupported cached-concurrency site.\n' >&2; exit 2;;
esac
base_dir='/work/.local/cache-fixture'
lock_file="$base_dir/run.lock"
result_file="$base_dir/wrapper-$site.json"
mkdir -p "$base_dir"
exec 9>"$lock_file"
flock -n 9 || { printf 'Another cached-concurrency wrapper holds the lock.\n' >&2; exit 2; }
if [[ -L "$result_file" ]]; then
  printf 'The cached-concurrency result target is a symlink.\n' >&2
  exit 2
fi
# An old result must never stand in for a run that is refused below.
rm -f -- "$result_file"
revision=''
if [[ -f /work/.local/sync-revision && ! -L /work/.local/sync-revision ]]; then
  revision="$(tr -d '[:space:]' < /work/.local/sync-revision)"
fi
[[ "$revision" =~ ^[0-9a-f]{40}$ ]] || { printf 'The synced source revision stamp is unavailable.\n' >&2; exit 2; }
run_id="${XNETVN_CACHE_RUN:-run-$(date -u +%Y%m%d%H%M%S)-$$}"
[[ "$run_id" =~ ^[a-z0-9-]{1,32}$ ]] || { printf 'Select a valid cached-concurrency run id.\n' >&2; exit 2; }
for probe_site in wp69 wp71; do
  if [[ -e "$base_dir/$probe_site/owned-dropin.sha256" || -L "$base_dir/$probe_site/owned-dropin.sha256" || -e "/sites/$probe_site/wp-content/object-cache.php" || -L "/sites/$probe_site/wp-content/object-cache.php" ]]; then
    printf 'Reconcile the existing cache fixture before enabling.\n' >&2
    exit 2
  fi
done
if [[ -e "$base_dir/counter.json" || -L "$base_dir/counter.json" ]]; then
  printf 'Reconcile the existing concurrency counter before enabling.\n' >&2
  exit 2
fi

. /work/infra/remote/driver-group.sh
concurrency_code=2
trap cleanup_on_exit EXIT

cleanup_on_exit() {
  local status=$?
  trap - EXIT
  set +e
  local disable_ok=1
  stop_driver || disable_ok=0
  local site_check=''
  for site_check in wp69 wp71; do
    local dropin="/sites/$site_check/wp-content/object-cache.php"
    local state="$base_dir/$site_check/owned-dropin.sha256"
    if [[ -e "$state" || -L "$state" || -e "$dropin" || -L "$dropin" ]]; then
      bash /work/infra/remote/cache-fixture.sh disable "$site_check" >/dev/null 2>&1 || disable_ok=0
    fi
  done
  local restored=1
  for site_check in wp69 wp71; do
    local dropin="/sites/$site_check/wp-content/object-cache.php"
    local state="$base_dir/$site_check/owned-dropin.sha256"
    if [[ -e "$dropin" || -L "$dropin" || -e "$state" || -L "$state" ]]; then
      restored=0
    fi
  done
  if [[ -e "$base_dir/counter.json" || -L "$base_dir/counter.json" ]]; then
    restored=0
  fi
  local concurrency_ok=0
  [[ "$concurrency_code" == '0' ]] && concurrency_ok=1
  local final_status="$status"
  if [[ "$concurrency_code" != '0' && "$status" == '0' ]]; then
    final_status="$concurrency_code"
  fi
  if [[ "$disable_ok" != '1' || "$restored" != '1' ]]; then
    final_status=2
  fi
  XNETVN_RESULT_REVISION="$revision" XNETVN_RESULT_RUN="$run_id" XNETVN_RESULT_FILE="$result_file" XNETVN_RESULT_SITE="$site" XNETVN_RESULT_RESTORED="$restored" XNETVN_RESULT_CONCURRENCY="$concurrency_ok" XNETVN_RESULT_DISABLE="$disable_ok" python3 -I -B - <<'PY'
import json
import os

path = os.environ['XNETVN_RESULT_FILE']
data = {
    'suite': 'cached-concurrency',
    'site': os.environ['XNETVN_RESULT_SITE'],
    'sites': ['wp69', 'wp71'],
    'revision': os.environ['XNETVN_RESULT_REVISION'],
    'run_id': os.environ['XNETVN_RESULT_RUN'],
    'cache_fixture_restored': os.environ['XNETVN_RESULT_RESTORED'] == '1',
    'object_cache_removed': os.environ['XNETVN_RESULT_RESTORED'] == '1',
    'concurrency_ok': os.environ['XNETVN_RESULT_CONCURRENCY'] == '1',
    'disable_ok': os.environ['XNETVN_RESULT_DISABLE'] == '1',
}
if os.path.islink(path):
    raise SystemExit(2)
tmp = path + '.tmp'
fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
try:
    os.write(fd, (json.dumps(data, sort_keys=True) + '\n').encode('utf-8'))
    os.fsync(fd)
finally:
    os.close(fd)
os.replace(tmp, path)
os.chmod(path, 0o600)
PY
  local write_code=$?
  if [[ "$write_code" != '0' ]]; then
    final_status=2
  fi
  exit "$final_status"
}

bash /work/infra/remote/cache-fixture.sh enable wp69 >/dev/null
bash /work/infra/remote/cache-fixture.sh enable wp71 >/dev/null
concurrency_code=0
run_driver bash /work/infra/remote/run-cache-concurrency.sh || concurrency_code=$?
exit "$concurrency_code"
