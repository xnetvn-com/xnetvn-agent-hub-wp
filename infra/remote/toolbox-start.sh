#!/usr/bin/env bash
# Bootstrap the lab toolbox: install Composer dependencies and provision both sites.
set -euo pipefail
cd /work
composer install --prefer-dist --no-interaction --no-progress
for site in wp69 wp71; do
  case "$site" in
    wp69) version='6.9'; prefix='integration69_'; export WORDPRESS_TABLE_PREFIX=site69_; export XNETVN_RTL_DOMAIN="$RTL_DOMAIN_WP69" XNETVN_RTL_ALIAS="$RTL_ALIAS_WP69";;
    wp71) version='7.1.2'; prefix='integration71_'; export WORDPRESS_TABLE_PREFIX=site71_; export XNETVN_RTL_DOMAIN="$RTL_DOMAIN_WP71" XNETVN_RTL_ALIAS="$RTL_ALIAS_WP71";;
  esac
  site_path="/sites/$site"
  if ! wp --allow-root --path="$site_path" core is-installed >/dev/null 2>&1; then
    wp --allow-root --path="$site_path" core install --url="https://$XNETVN_RTL_DOMAIN" --title="Agent Hub WordPress $version Test" --admin_user=admin --admin_password="$RTL_ADMIN_PASSWORD" --admin_email=admin@example.test --skip-email
  fi
  if ! wp --allow-root --path="$site_path" plugin is-installed mcp-adapter; then
    # The dependency directory is a named volume: an upgrader cannot remove its mount point.
    adapter_stage="$(mktemp -d)"
    curl --fail --location --output "$adapter_stage/adapter.zip" https://downloads.wordpress.org/plugin/mcp-adapter.0.7.4.zip
    printf '%s  %s\n' '60d0b724a97690823324cb2251259dfa855bfeb51edc3f97c8a4e2eefc310cc9' "$adapter_stage/adapter.zip" | sha256sum --check
    unzip -q "$adapter_stage/adapter.zip" -d "$adapter_stage/unpacked"
    cp -a "$adapter_stage/unpacked/mcp-adapter/." "$site_path/wp-content/plugins/mcp-adapter/"
    rm -rf -- "$adapter_stage"
  fi
  wp --allow-root --path="$site_path" plugin activate mcp-adapter xnetvn-agent-hub-wp
  wp --allow-root --path="$site_path" option update permalink_structure '/%postname%/'
  wp --allow-root --path="$site_path" eval-file /work/tests/E2E/prepare.php --use-include
  # Core installs/uploads made by root WP-CLI must remain writable to Apache.
  install -d -o www-data -g www-data -m 0755 "$site_path/wp-content/uploads"
  chown -R www-data:www-data "$site_path/wp-content/uploads"
  XNETVN_RTL_SITE_PATH="$site_path" XNETVN_RTL_TABLE_PREFIX="$prefix" php /work/infra/remote/write-test-config.php "$version"
done
# Initialize the WordPress 7.2 integration config so the default invocation
# path (run-integration.sh 7.2 and run-coverage.sh) has its canonical guard
# config before the toolbox reports ready. write-test-config.php maps 7.2 to
# /opt/wp-core/7.2/ and the integration72_ disposable prefix.
XNETVN_RTL_SITE_PATH='/opt/wp-core/7.2' XNETVN_RTL_TABLE_PREFIX='integration72_' \
  php /work/infra/remote/write-test-config.php '7.2'
bash /work/infra/remote/assert-disposable-prefix.sh --version 7.2 --config /opt/wp-tests/7.2/wp-tests-config.php
# Disposable clean WordPress 7.2 site for downstream reviewer flows. It has its
# own volume, no repository plugin mount, and its own table prefix.
clean_site_path='/sites/wp72clean'
if [ -d "$clean_site_path/wp-content" ]; then
  export WORDPRESS_TABLE_PREFIX=site72_
  export XNETVN_RTL_DOMAIN=wp72clean
  export XNETVN_RTL_ALIAS=wp72clean
  if ! wp --allow-root --path="$clean_site_path" core is-installed >/dev/null 2>&1; then
    wp --allow-root --path="$clean_site_path" core install --url="https://$XNETVN_RTL_DOMAIN" --title='Agent Hub WordPress 7.2 Clean Test' --admin_user=admin --admin_password="$RTL_ADMIN_PASSWORD" --admin_email=admin@example.test --skip-email
  fi
  if ! wp --allow-root --path="$clean_site_path" plugin is-installed mcp-adapter; then
    adapter_stage="$(mktemp -d)"
    curl --fail --location --output "$adapter_stage/adapter.zip" https://downloads.wordpress.org/plugin/mcp-adapter.0.7.4.zip
    printf '%s  %s\n' '60d0b724a97690823324cb2251259dfa855bfeb51edc3f97c8a4e2eefc310cc9' "$adapter_stage/adapter.zip" | sha256sum --check
    unzip -q "$adapter_stage/adapter.zip" -d "$adapter_stage/unpacked"
    cp -a "$adapter_stage/unpacked/mcp-adapter/." "$clean_site_path/wp-content/plugins/mcp-adapter/"
    rm -rf -- "$adapter_stage"
  fi
  wp --allow-root --path="$clean_site_path" plugin activate mcp-adapter
  wp --allow-root --path="$clean_site_path" option update permalink_structure '/%postname%/'
  install -d -o www-data -g www-data -m 0755 "$clean_site_path/wp-content/uploads"
  chown -R www-data:www-data "$clean_site_path/wp-content/uploads"
fi
# Idempotent wp72clean name resolution for toolbox tooling; Docker's service DNS
# supplies the address and this only adds it once to the container hosts file.
if ! grep -qE '(^|[[:space:]])wp72clean([[:space:]]|$)' /etc/hosts; then
  wp72clean_ip="$(getent hosts wp72clean | awk 'NR == 1 { print $1 }')"
  if [ -z "$wp72clean_ip" ]; then
    printf 'wp72clean resolution is unavailable.\n' >&2
    exit 2
  fi
  printf '%s wp72clean\n' "$wp72clean_ip" >> /etc/hosts
fi
touch /tmp/xnetvn-toolbox-ready
exec sleep infinity
