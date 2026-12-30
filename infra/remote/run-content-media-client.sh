#!/usr/bin/env bash
# Published client test through verified TLS; credentials remain inside the owned lab.
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || exit 2
site="${1:-wp69}"
case "$site" in
  wp69) alias="${RTL_ALIAS_WP69:?Provide the wp69 alias}";;
  wp71) alias="${RTL_ALIAS_WP71:?Provide the wp71 alias}";;
  *) printf 'Usage: %s [wp69|wp71]\n' "$0" >&2; exit 2;;
esac
export XNETVN_CLIENT_SITE="$site"
[[ ! -e /work/.local/http-matrix/state.json && ! -e /work/.local/mcp-clients-run && ! -L /work/.local/mcp-clients-run ]] || { printf 'Reconcile existing client fixture first.\n' >&2; exit 2; }
trust_certificate='/work/.local/mcp-clients-trust/lab-public-cert.pem'
if [[ "$site" == 'wp71' ]]; then
  trust_certificate='/work/.local/mcp-clients-trust/lab-public-cert-wp71.pem'
fi
test -f "$trust_certificate"
revision=''
if [[ -f /work/.local/sync-revision && ! -L /work/.local/sync-revision ]]; then
  revision="$(tr -d '[:space:]' < /work/.local/sync-revision)"
fi
[[ "$revision" =~ ^[0-9a-f]{40}$ ]] || { printf 'The synced source revision stamp is unavailable.\n' >&2; exit 2; }
export XNETVN_CLIENT_REVISION="$revision"
# An old report must never stand in for a run that dies before it writes one.
rm -f -- /work/.local/http-matrix/real-content-media-results.json
. /work/infra/remote/driver-group.sh
cleanup_content_client() {
  client_status=$?
  trap - EXIT
  stop_driver || client_status=2
  bash /work/infra/remote/run-wp.sh "$site" --url="https://$alias" eval-file /work/tests/E2E/http-fixture.php cleanup --use-include || exit 2
  if [[ -d /work/.local/mcp-clients-run && ! -L /work/.local/mcp-clients-run ]]; then
    rm -r -- /work/.local/mcp-clients-run || exit 2
  fi
  exit "$client_status"
}
trap cleanup_content_client EXIT
bash /work/infra/remote/run-wp.sh "$site" --url="https://$alias" eval-file /work/tests/E2E/http-fixture.php setup --use-include
bash /work/infra/remote/run-wp.sh "$site" eval-file /work/tests/E2E/content-media-fixture.php setup --use-include
bash /work/infra/remote/run-wp.sh "$site" eval-file /work/tests/E2E/client-config.php --use-include
run_driver python3 -I -B /work/tests/E2E/content-media-real-client.py
