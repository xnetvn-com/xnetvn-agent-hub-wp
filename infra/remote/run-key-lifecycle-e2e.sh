#!/usr/bin/env bash
# Key lifecycle HTTPS proof on one lab site (wp69 or wp71).
#
# Usage: XNETVN_REVISION=<tested 40-hex commit> bash infra/remote/run-key-lifecycle-e2e.sh <wp69|wp71>
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
site="${1:-}"
case "$site" in
  wp69) site_alias="${RTL_ALIAS_WP69:-}" ;;
  wp71) site_alias="${RTL_ALIAS_WP71:-}" ;;
  *) printf 'Usage: run-key-lifecycle-e2e.sh <wp69|wp71>\n' >&2; exit 2 ;;
esac
[[ -n "$site_alias" ]] || { printf 'Site alias is missing.\n' >&2; exit 2; }
[[ -d "/sites/$site/wp-content" ]] || { printf 'Site content directory is unavailable.\n' >&2; exit 2; }
# Evidence without the tested commit is worthless, so refuse to start.
revision="${XNETVN_REVISION:-}"
[[ "$revision" =~ ^[0-9a-f]{40}$ ]] || { printf 'Pass XNETVN_REVISION as the tested 40-hex commit.\n' >&2; exit 2; }
[[ ! -L /work/.local/sync-revision && -f /work/.local/sync-revision ]] || { printf 'The synced source revision stamp is unavailable.\n' >&2; exit 2; }
sync_stamp="$(tr -d '[:space:]' < /work/.local/sync-revision)"
[[ "$sync_stamp" == "$revision" ]] || { printf 'The tested commit does not match /work/.local/sync-revision.\n' >&2; exit 2; }
export XNETVN_REVISION="$revision"
base_url="https://$site_alias"
base_dir='/work/.local/key-lifecycle'
run_id="${XNETVN_KEY_RUN:-run-$(date -u +%Y%m%d%H%M%S)-$$}"
[[ "$run_id" =~ ^[a-z0-9-]{1,32}$ ]] || { printf 'Select a valid key lifecycle run id.\n' >&2; exit 2; }
private_parent="$base_dir/private/$site"
private_dir="$private_parent/$run_id"
state_file="$private_dir/state.json"
lock_file="$base_dir/$site.lock"
log_file="$base_dir/$site.log"
summary_file="$base_dir/$site.json"
mkdir -p "$base_dir" "$private_parent"
exec 9>"$lock_file"
flock -n 9 || { printf 'Another key lifecycle run holds this site.\n' >&2; exit 2; }
if [[ -e "$private_dir" || -L "$private_dir" || -e "$state_file" || -L "$state_file" ]]; then
  printf 'Reconcile the existing key lifecycle fixture first.\n' >&2
  exit 2
fi
if [[ -L "$base_dir" || -L "$private_parent" || -L "$log_file" || -L "$summary_file" ]]; then
  printf 'Key lifecycle output paths must not be links.\n' >&2
  exit 2
fi
# A state file of an older run means that the site was not restored.
for kept_state in "$private_parent"/*/state.json; do
  [[ -e "$kept_state" || -L "$kept_state" ]] || continue
  printf 'The %s run that left %s did not restore the site. Restore it first.\n' "$site" "$kept_state" >&2
  exit 2
done
# An old summary must never stand in for a run that dies before it writes one.
rm -f -- "$summary_file"
export XNETVN_KEY_SITE="$site"
export XNETVN_KEY_RUN="$run_id"
export XNETVN_KEY_PRIVATE_DIR="$private_dir"
export XNETVN_KEY_LOG="$log_file"
export XNETVN_CACHE_FIXTURE_RESULT="/work/.local/cache-fixture/wrapper-$site.json"
: > "$log_file"
chmod 0600 "$log_file"

fixture() {
  bash /work/infra/remote/run-wp.sh "$site" --url="$base_url" eval-file /work/tests/E2E/key-lifecycle-e2e.php "$@" --use-include
}

. /work/infra/remote/driver-group.sh
cleanup_runner() {
  local status=$?
  trap - EXIT
  stop_driver || status=2
  if [[ -e "$state_file" && ! -L "$state_file" ]]; then
    fixture cleanup >/dev/null 2>&1 || status=2
  fi
  if [[ -e "$state_file" || -L "$state_file" ]]; then
    printf 'The site was not restored; the state is kept in %s\n' "$state_file" >&2
    status=2
  fi
  exit "$status"
}
trap cleanup_runner EXIT

cache_log="$base_dir/cache-$site.log"
[[ ! -L "$cache_log" ]] || { printf 'Key lifecycle cache log must not be a link.\n' >&2; exit 2; }
: > "$cache_log"
chmod 0600 "$cache_log"
cache_code=0
# The cache runner may need its own full limit and then disables both fixtures.
driver_stop_seconds=240
XNETVN_CACHE_RUN="$run_id" run_driver bash /work/infra/remote/run-cached-concurrency.sh "$site" >"$cache_log" 2>&1 || cache_code=$?

# shellcheck disable=SC2034 # driver-group.sh reads it
driver_stop_seconds=60
driver_code=0
run_driver php /work/tests/E2E/key-lifecycle-e2e.php "$site" >"$log_file" 2>&1 || driver_code=$?

if [[ -e "$state_file" && ! -L "$state_file" ]]; then
  cleanup_code=0
  fixture cleanup >/dev/null 2>&1 || cleanup_code=$?
  [[ "$cleanup_code" == '0' ]] || driver_code=2
fi

if [[ -f "$summary_file" && ! -L "$summary_file" ]]; then
  cat "$summary_file"
else
  printf '{"suite":"key-lifecycle-e2e","site":"%s","ok":false}\n' "$site"
fi

if [[ "$driver_code" != '0' ]]; then
  exit "$driver_code"
fi
if [[ "$cache_code" != '0' ]]; then
  exit "$cache_code"
fi
exit 0
