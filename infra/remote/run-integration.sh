#!/usr/bin/env bash
# Run the WordPress 6.9 / 7.1.2 / 7.2 integration matrix inside the lab toolbox.
set -euo pipefail
cd /work
version="${1:-6.9}"
if [[ $# -gt 0 ]]; then shift; fi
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
  *)
    printf 'Unsupported integration version.\n' >&2
    exit 2
    ;;
esac
# The stability class maps the integration core pin to the matrix target and
# requires a bounded run id. These values are process environment only.
export XNETVN_MATRIX_SITE="$matrix_site"
export XNETVN_ROLE_SEO_RUN_ID="${XNETVN_ROLE_SEO_RUN_ID:-it-$(date -u +%y%m%d%H%M%S)-$$}"
export WP_TESTS_DIR="/opt/wp-tests/$version"
export WP_TESTS_CONFIG_FILE_PATH="$WP_TESTS_DIR/wp-tests-config.php"
php_binary="${XNETVN_PHP_BINARY:-php}"
if [[ -n "${XNETVN_PHP_BINARY:-}" && -f infra/remote/write-test-config.php ]]; then
  "$php_binary" infra/remote/write-test-config.php "$version"
fi
bash infra/remote/assert-disposable-prefix.sh --version "$version" --config "$WP_TESTS_DIR/wp-tests-config.php"
if [[ -n "${XNETVN_PHP_BINARY:-}" && -f /work/.local/php-matrix/php.ini && ! -L /work/.local/php-matrix/php.ini ]]; then
  export PHPRC=/work/.local/php-matrix/php.ini
fi
exec "$php_binary" vendor/bin/phpunit -c phpunit.integration.xml.dist "$@"
