#!/usr/bin/env bash
# Run the single-site integration matrix locally in CI or through the lab.
#
# XNETVN_TEST_MULTISITE=1 switches the harness to the multisite matrix; the lab
# wrapper owns the WordPress sites and database.
set -euo pipefail
case "${XNETVN_TEST_MULTISITE:-0}" in
  0|1) ;;
  *) printf 'XNETVN_TEST_MULTISITE must be 0 or 1.\n' >&2; exit 2;;
esac
harness_env=(env "WP_MULTISITE=${XNETVN_TEST_MULTISITE:-0}")
if [[ "${CI:-}" == 'true' ]]; then
  exec npx --no-install wp-env run tests-cli --env-cwd=wp-content/plugins/xnetvn-agent-hub-wp -- "${harness_env[@]}" vendor/bin/phpunit -c phpunit.integration.xml.dist "$@"
fi
exec python3 -I -B "$HOME/.agents/skills/lc-udev-remote-test-lab/scripts/rtl.py" exec toolbox -- "${harness_env[@]}" bash /work/infra/remote/run-integration.sh "$@"
