#!/usr/bin/env bash
# Real HTTP evidence with private fixture setup and guaranteed cleanup on normal process exits.
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
site="${1:-wp69}"
case "$site" in
  wp69) alias="${RTL_ALIAS_WP69:?Provide the wp69 alias}";;
  wp71) alias="${RTL_ALIAS_WP71:?Provide the wp71 alias}";;
  *) printf 'Usage: %s [wp69|wp71]\n' "$0" >&2; exit 2;;
esac
if [[ -e /work/.local/http-matrix/state.json || -L /work/.local/http-matrix/state.json || -e "/sites/$site/wp-content/mu-plugins/xnetvn-http-matrix.php" || -L "/sites/$site/wp-content/mu-plugins/xnetvn-http-matrix.php" ]]; then
  printf 'Reconcile the existing HTTP fixture before starting another run.\n' >&2
  exit 2
fi
revision="$(cat /work/.local/sync-revision 2>/dev/null | tr -d '[:space:]' || true)"
[[ "$revision" =~ ^[0-9a-f]{40}$ ]] || { printf 'The synced source revision stamp is unavailable.\n' >&2; exit 2; }
export XNETVN_HTTP_SITE="$site" XNETVN_HTTP_REVISION="$revision"
# Both sites share this report, so an old one must not outlive the start of a run.
rm -f -- /work/.local/http-matrix/results.json
. /work/infra/remote/driver-group.sh
cleanup_http_fixture() {
  matrix_status=$?
  trap - EXIT
  stop_driver || matrix_status=2
  set +e
  bash /work/infra/remote/run-wp.sh "$site" --url="https://$alias" eval-file /work/tests/E2E/http-fixture.php cleanup --use-include
  cleanup_status=$?
  if [[ "$cleanup_status" -ne 0 ]]; then
    printf 'HTTP fixture cleanup failed; reconcile private state before retrying.\n' >&2
    exit 2
  fi
  exit "$matrix_status"
}
trap cleanup_http_fixture EXIT
bash /work/infra/remote/run-wp.sh "$site" --url="https://$alias" eval-file /work/tests/E2E/http-fixture.php setup --use-include
run_driver php /work/tests/E2E/http-matrix.php "$site"
