#!/usr/bin/env bash
# Fixture: copy of infra/remote/run-network.sh at 9a3fc6287f581b2273ea333d928bb18f73aed011 with only this header added.
# Negative control for tests/Tooling/check-runner-prefix-guard.py; never run untransformed.
# Core-library network acceptance runs only in the guarded owned remote toolbox.
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
version="${1:-6.9}"
[[ $# -eq 0 ]] || shift
case "$version" in 6.9|7.1.2) ;; *) exit 2;; esac
export WP_TESTS_DIR="/opt/wp-tests/$version"
export WP_TESTS_CONFIG_FILE_PATH="$WP_TESTS_DIR/wp-tests-config.php"
cd /work
exec vendor/bin/phpunit -c phpunit.network.xml.dist "$@"
