#!/usr/bin/env bash
# Regenerate the POT translation template from the plugin sources.
#
# WP-CLI scans the runtime tree and writes languages/xnetvn-agent-hub-wp.pot.
# assets/ is scanned on purpose: WordPress finds script translations by the path
# of the enqueued bundle, so the template must reference assets/admin/index.js.
set -euo pipefail
cd "$(dirname "$0")/.."
wp i18n make-pot . languages/xnetvn-agent-hub-wp.pot --slug=xnetvn-agent-hub-wp --domain=xnetvn-agent-hub-wp --exclude=vendor,node_modules,tests,bin,.local,docs,resources/admin/**/*.test.js
