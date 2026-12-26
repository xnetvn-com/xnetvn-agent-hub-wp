#!/usr/bin/env bash
# Regenerate the POT translation template from the plugin sources.
#
# WP-CLI scans the runtime tree and writes languages/xnetvn-agent-hub-wp.pot.
set -euo pipefail
cd "$(dirname "$0")/.."
wp i18n make-pot . languages/xnetvn-agent-hub-wp.pot --slug=xnetvn-agent-hub-wp --domain=xnetvn-agent-hub-wp --exclude=vendor,node_modules,assets,tests,bin,.local,docs,resources/admin/**/*.test.js
