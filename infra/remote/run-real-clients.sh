#!/usr/bin/env bash
# Exercise real MCP clients against the lab sites without reusing prior state.
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
site="${1:-wp69}"
case "$site" in
  wp69) alias="${RTL_ALIAS_WP69:?Provide the wp69 alias}";;
  wp71) alias="${RTL_ALIAS_WP71:?Provide the wp71 alias}";;
  *) printf 'Usage: %s [wp69|wp71]\n' "$0" >&2; exit 2;;
esac
export XNETVN_CLIENT_SITE="$site"
test ! -e /work/.local/mcp-clients-run
test ! -L /work/.local/mcp-clients-run
test ! -e /work/.local/http-matrix/state.json
test ! -e "/sites/$site/wp-content/mu-plugins/xnetvn-http-matrix.php"
# Missing trusted input must fail before creating any credential fixture.
trust_certificate='/work/.local/mcp-clients-trust/lab-public-cert.pem'
if [[ "$site" == 'wp71' ]]; then
  trust_certificate='/work/.local/mcp-clients-trust/lab-public-cert-wp71.pem'
fi
python3 -I -B - "$trust_certificate" <<'CHECK'
from pathlib import Path
import sys
path = Path(sys.argv[1])
for component in [*reversed(path.parents), path]:
    if component.is_symlink():
        raise SystemExit("Trusted certificate path contains a symlink")
if not path.is_file() or path.stat().st_mode & 0o777 != 0o600:
    raise SystemExit("Provision the trusted public lab certificate first")
CHECK
. /work/infra/remote/driver-group.sh
cleanup_clients() {
  client_status=$?
  trap - EXIT
  stop_driver || client_status=2
  set +e
  bash /work/infra/remote/run-wp.sh "$site" --url="https://$alias" eval-file /work/tests/E2E/http-fixture.php cleanup --use-include
  cleanup_status=$?
  [[ "$cleanup_status" -eq 0 ]] || { printf 'Client fixture cleanup failed; reconcile private state.\n' >&2; exit 2; }
  if [[ -d /work/.local/mcp-clients-run && ! -L /work/.local/mcp-clients-run ]]; then
    # Only this fresh fixed private directory is owned by the current lifecycle.
    rm -r -- /work/.local/mcp-clients-run || { printf 'Private client cleanup failed.\n' >&2; exit 2; }
  fi
  if [[ -e /work/.local/mcp-clients-run || -L /work/.local/mcp-clients-run ]]; then
    printf 'Private client files remain; reconcile before retry.\n' >&2; exit 2
  fi
  exit "$client_status"
}
trap cleanup_clients EXIT
bash /work/infra/remote/run-wp.sh "$site" --url="https://$alias" eval-file /work/tests/E2E/http-fixture.php setup --use-include
bash /work/infra/remote/run-wp.sh "$site" --url="https://$alias" eval-file /work/tests/E2E/http-fixture.php client-groups --use-include
bash /work/infra/remote/run-wp.sh "$site" eval-file /work/tests/E2E/client-config.php --use-include
run_driver python3 -I -B /work/tests/E2E/real-clients.py
