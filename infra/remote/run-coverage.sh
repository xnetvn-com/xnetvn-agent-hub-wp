#!/usr/bin/env bash
# Fresh private artifacts only; never merge data from a previous source revision.
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
cd /work
test ! -e /sites/wp69/wp-content/object-cache.php
test ! -e /sites/wp71/wp-content/object-cache.php
php -r 'if (!extension_loaded("xdebug") || "3.5.3" !== phpversion("xdebug") || array() !== xdebug_info("mode")) { fwrite(STDERR, "Unsupported coverage driver configuration.\n"); exit(2); }'
# The coverage directory is created with mode 0700 by mktemp and each
# artifact is restricted to 0600 after its run. Keep the normal umask while
# running so the lab mu-plugin copied by the integration fixture stays readable
# to the web server.
umask 022
export XNETVN_COVERAGE_DIR
XNETVN_COVERAGE_DIR="$(mktemp -d /work/.local/coverage-XXXXXX)"
export XDEBUG_MODE=coverage
php -d memory_limit=768M vendor/bin/phpunit -c phpunit.xml.dist --coverage-php "$XNETVN_COVERAGE_DIR/unit.php" > "$XNETVN_COVERAGE_DIR/unit.log" 2>&1
if [ -f "$XNETVN_COVERAGE_DIR/unit.php" ]; then
  chmod 600 "$XNETVN_COVERAGE_DIR/unit.php" "$XNETVN_COVERAGE_DIR/unit.log"
fi
coverage_run=0
for version in 6.9 7.1.2 7.2; do
  case "$version" in
    6.9)
      matrix_site='wp69'
      ;;
    7.1.2)
      matrix_site='wp71'
      ;;
    7.2)
      matrix_site='wp71'
      ;;
  esac
  # The stability class maps the core pin to the matrix target and requires a
  # bounded run id. These values are process environment only. Every single and
  # multisite run gets a fresh id, because the stability fixture keeps the
  # empty run directories and its guard refuses a reused run id.
  export XNETVN_MATRIX_SITE="$matrix_site"
  for mode in single multisite; do
    coverage_run=$(( coverage_run + 1 ))
    export XNETVN_ROLE_SEO_RUN_ID="it-$(date -u +%y%m%d%H%M%S)-$$-$coverage_run"
    export WP_TESTS_DIR="/opt/wp-tests/$version"
    export WP_TESTS_CONFIG_FILE_PATH="$WP_TESTS_DIR/wp-tests-config.php"
    bash infra/remote/assert-disposable-prefix.sh --version "$version" --config "$WP_TESTS_DIR/wp-tests-config.php"
    if [[ "$mode" == 'multisite' ]]; then export WP_MULTISITE=1; else export WP_MULTISITE=0; fi
    php -d memory_limit=768M vendor/bin/phpunit -c phpunit.integration.xml.dist --coverage-php "$XNETVN_COVERAGE_DIR/$mode-$version.php" > "$XNETVN_COVERAGE_DIR/$mode-$version.log" 2>&1
    if [ -f "$XNETVN_COVERAGE_DIR/$mode-$version.php" ]; then
      chmod 600 "$XNETVN_COVERAGE_DIR/$mode-$version.php" "$XNETVN_COVERAGE_DIR/$mode-$version.log"
    fi
  done
done
XDEBUG_MODE=off php -d memory_limit=768M tests/Support/coverage-report.php
