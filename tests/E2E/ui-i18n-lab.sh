#!/usr/bin/env bash
# Lab-only: install or remove a temporary Vietnamese translation on one lab site.
# Takes a PO made by ui-i18n-po.py (check it with msgfmt first) and compiles it
# to MO and script JSON with WP-CLI, the way a translator would.
# usage: ui-i18n-lab.sh <site> install <po> | ui-i18n-lab.sh <site> remove
set -euo pipefail
site=$1 action=$2
[[ $site == wp69 || $site == wp71 ]] || { echo "unknown site" >&2; exit 2; }
if [[ $action != install && $action != remove ]]; then echo "unknown action" >&2; exit 2; fi
dir=/sites/$site/wp-content/languages/plugins
wp=(bash /work/infra/remote/run-wp.sh "$site")
if [[ $action == remove ]]; then
	find "$dir" -maxdepth 1 -name 'xnetvn-agent-hub-wp-vi*' -type f -delete
	users=$("${wp[@]}" user list --field=user_login)
	for user in $(grep '^xnetvn_ui_' <<<"$users" || true); do "${wp[@]}" user meta delete "$user" locale >/dev/null || true; done
	echo "removed; left: $(find "$dir" -name 'xnetvn-agent-hub-wp-vi*' | wc -l)"
	exit 0
fi
work=$(mktemp -d)
trap 'find "$work" -type f -delete; rmdir "$work"' EXIT
cp "$3" "$work/xnetvn-agent-hub-wp-vi.po"
"${wp[@]}" i18n make-mo "$work/xnetvn-agent-hub-wp-vi.po" "$work/xnetvn-agent-hub-wp-vi.mo"
"${wp[@]}" i18n make-json "$work/xnetvn-agent-hub-wp-vi.po" "$work" --no-purge
mkdir -p "$dir"
cp "$work"/xnetvn-agent-hub-wp-vi.mo "$work"/*.json "$dir"/
users=$("${wp[@]}" user list --field=user_login)
for user in $(grep '^xnetvn_ui_' <<<"$users"); do "${wp[@]}" user meta update "$user" locale vi >/dev/null; done
echo "installed: $(find "$dir" -name 'xnetvn-agent-hub-wp-vi*' | wc -l) files; md5(assets/admin/index.js)=$(printf %s assets/admin/index.js | md5sum | cut -d' ' -f1)"
