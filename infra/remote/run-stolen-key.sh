#!/usr/bin/env bash
# What a stolen key can and cannot do, over real HTTPS on one lab target.
#
# Usage: XNETVN_REVISION=<tested 40-hex commit> bash infra/remote/run-stolen-key.sh <wp69|wp71|network-main|network-child>
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
target="${1:-}"
case "$target" in
  wp69) base_url="https://${RTL_ALIAS_WP69:?Provide the wp69 alias}"; other_url="https://${RTL_ALIAS_WP71:?Provide the wp71 alias}" ;;
  wp71) base_url="https://${RTL_ALIAS_WP71:?Provide the wp71 alias}"; other_url="https://${RTL_ALIAS_WP69:?Provide the wp69 alias}" ;;
  network-main) base_url="https://${RTL_DOMAIN_WPNETWORK:?Provide the test network domain}/"; other_url="${base_url}ui-second/" ;;
  network-child) base_url="https://${RTL_DOMAIN_WPNETWORK:?Provide the test network domain}/ui-second/"; other_url="https://${RTL_DOMAIN_WPNETWORK}/" ;;
  *) printf 'Usage: run-stolen-key.sh <wp69|wp71|network-main|network-child>\n' >&2; exit 2 ;;
esac
# Evidence without the tested commit is worthless, so refuse to start.
revision="${XNETVN_REVISION:-}"
[[ "$revision" =~ ^[0-9a-f]{40}$ ]] || { printf 'Pass XNETVN_REVISION as the tested 40-hex commit.\n' >&2; exit 2; }
[[ ! -L /work/.local/sync-revision && -f /work/.local/sync-revision ]] || { printf 'The synced source revision stamp is unavailable.\n' >&2; exit 2; }
[[ "$(tr -d '[:space:]' < /work/.local/sync-revision)" == "$revision" ]] || { printf 'The tested commit does not match /work/.local/sync-revision.\n' >&2; exit 2; }

# The canonical network domain has no DNS record inside the toolbox.
if [[ "$target" == network-* ]] && ! getent hosts "$RTL_DOMAIN_WPNETWORK" >/dev/null 2>&1; then
  ip="$(getent hosts "${RTL_ALIAS_WPNETWORK:?Provide the test network alias}" | awk 'NR==1{print $1}')"
  [[ -n "$ip" ]] || { printf 'The network alias does not resolve.\n' >&2; exit 2; }
  printf '%s %s\n' "$ip" "$RTL_DOMAIN_WPNETWORK" >>/etc/hosts
fi

base_dir='/work/.local/stolen-key'
private_parent="$base_dir/private/$target"
run_id="${XNETVN_SK_RUN:-run-$(date -u +%Y%m%d%H%M%S)-$$}"
[[ "$run_id" =~ ^[a-z0-9-]{1,32}$ ]] || { printf 'Select a valid stolen-key run id.\n' >&2; exit 2; }
private_dir="$private_parent/$run_id"
state_file="$private_dir/state.json"
log_file="$base_dir/$target.log"
summary_file="$base_dir/$target.json"
[[ ! -L "$base_dir" && ! -L "$private_parent" && ! -L "$log_file" && ! -L "$summary_file" ]] || { printf 'Stolen-key output paths must not be links.\n' >&2; exit 2; }
mkdir -p "$base_dir" "$private_parent"
chmod 0700 "$base_dir/private" "$private_parent"
exec 9>"$base_dir/$target.lock"
flock -n 9 || { printf 'Another stolen-key run holds this target.\n' >&2; exit 2; }
for kept_state in "$private_parent"/*/state.json; do
  [[ -e "$kept_state" || -L "$kept_state" ]] || continue
  printf 'An earlier %s run left %s. Restore the site first.\n' "$target" "$kept_state" >&2
  exit 2
done
rm -f -- "$summary_file"
export XNETVN_SK_TARGET="$target" XNETVN_SK_URL="$base_url" XNETVN_SK_OTHER_URL="$other_url" XNETVN_SK_PRIVATE_DIR="$private_dir" XNETVN_SK_REVISION="$revision"
: > "$log_file"
chmod 0600 "$log_file"

. /work/infra/remote/driver-group.sh
cleanup_runner() {
  local status=$?
  trap - EXIT
  stop_driver || status=2
  if [[ -e "$state_file" && ! -L "$state_file" ]]; then
    php /work/tests/E2E/stolen-key-e2e.php cleanup >>"$log_file" 2>&1 || status=2
  fi
  if [[ -e "$state_file" || -L "$state_file" ]]; then
    printf 'The site was not restored; the state is kept in %s\n' "$state_file" >&2
    status=2
  fi
  exit "$status"
}
trap cleanup_runner EXIT

driver_code=0
run_driver php /work/tests/E2E/stolen-key-e2e.php run >>"$log_file" 2>&1 || driver_code=$?
if [[ -f "$summary_file" && ! -L "$summary_file" ]]; then
  cat "$summary_file"
else
  printf '{"suite":"stolen-key","target":"%s","failed":-1}\n' "$target"
  [[ "$driver_code" != '0' ]] || driver_code=1
fi
tail -c 2000 "$log_file" >&2
exit "$driver_code"
