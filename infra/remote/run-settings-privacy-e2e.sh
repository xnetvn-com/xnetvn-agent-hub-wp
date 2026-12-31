#!/usr/bin/env bash
# Settings, audit, privacy, notifications and isolated retention proof on one lab site.
#
# Usage: XNETVN_REVISION=<tested 40-hex commit> bash infra/remote/run-settings-privacy-e2e.sh <wp69|wp71>
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
site="${1:-}"
case "$site" in
  wp69) site_alias="${RTL_ALIAS_WP69:-}" ;;
  wp71) site_alias="${RTL_ALIAS_WP71:-}" ;;
  *) printf 'Usage: run-settings-privacy-e2e.sh <wp69|wp71>\n' >&2; exit 2 ;;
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
base_dir='/work/.local/settings-privacy'
run_id="${XNETVN_SP_RUN:-run-$(date -u +%Y%m%d%H%M%S)-$$}"
[[ "$run_id" =~ ^[a-z0-9-]{1,32}$ ]] || { printf 'Select a valid settings run id.\n' >&2; exit 2; }
private_parent="$base_dir/private/$site"
private_dir="$private_parent/$run_id"
state_file="$private_dir/state.json"
lock_file="$base_dir/$site.lock"
log_file="$base_dir/$site.log"
summary_file="$base_dir/$site.json"
mkdir -p "$base_dir" "$private_parent"
exec 9>"$lock_file"
flock -n 9 || { printf 'Another settings run holds this site.\n' >&2; exit 2; }
if [[ -e "$private_dir" || -L "$private_dir" || -e "$state_file" || -L "$state_file" ]]; then
  printf 'Reconcile the existing settings fixture first.\n' >&2
  exit 2
fi
if [[ -L "$base_dir" || -L "$private_parent" || -L "$log_file" || -L "$summary_file" ]]; then
  printf 'Settings output paths must not be links.\n' >&2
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
export XNETVN_SP_SITE="$site"
export XNETVN_SP_RUN="$run_id"
export XNETVN_SP_PRIVATE_DIR="$private_dir"
export XNETVN_SP_LOG="$log_file"
: > "$log_file"
chmod 0600 "$log_file"

fixture() {
  bash /work/infra/remote/run-wp.sh "$site" --url="$base_url" eval-file /work/tests/E2E/settings-privacy-e2e.php "$@" --use-include
}

. /work/infra/remote/driver-group.sh
cleanup_runner() {
  local status=$?
  trap - EXIT
  stop_driver || status=2
  if [[ -e "$state_file" && ! -L "$state_file" ]]; then
    # Restore with the plugin skipped first: a killed run may leave corrupt settings.
    fixture restore-settings --skip-plugins=xnetvn-agent-hub-wp >/dev/null 2>&1 || status=2
    fixture cleanup >/dev/null 2>&1 || status=2
  fi
  if [[ -d "$private_dir" && ! -L "$private_dir" ]]; then
    rmdir "$private_dir" 2>/dev/null || status=2
  fi
  if [[ -e "$state_file" || -L "$state_file" ]]; then
    printf 'The site was not restored; the state is kept in %s\n' "$state_file" >&2
    status=2
  fi
  exit "$status"
}
trap cleanup_runner EXIT

driver_code=0
run_driver php /work/tests/E2E/settings-privacy-e2e.php "$site" >"$log_file" 2>&1 || driver_code=$?

if [[ -e "$state_file" && ! -L "$state_file" ]]; then
  cleanup_code=0
  fixture cleanup >/dev/null 2>&1 || cleanup_code=$?
  [[ "$cleanup_code" == '0' ]] || driver_code=2
fi

if [[ -f "$summary_file" && ! -L "$summary_file" ]]; then
  cat "$summary_file"
else
  printf '{"suite":"settings-privacy-e2e","site":"%s","ok":false,"fatal":true}\n' "$site"
  [[ "$driver_code" != '0' ]] || driver_code=1
fi
exit "$driver_code"
