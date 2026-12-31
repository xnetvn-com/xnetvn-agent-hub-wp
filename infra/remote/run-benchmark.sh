#!/usr/bin/env bash
# Cache must be explicitly enabled before this command; cleanup restores HTTP fixture state.
set -euo pipefail
[[ "${XNETVN_RTL:-}" == '1' ]] || { printf 'Remote lab required.\n' >&2; exit 2; }
site="${1:-wp69}"
case "$site" in
  wp69) alias="${RTL_ALIAS_WP69:?Provide the wp69 alias}";;
  wp71) alias="${RTL_ALIAS_WP71:?Provide the wp71 alias}";;
  *) printf 'Usage: %s [wp69|wp71]\n' "$0" >&2; exit 2;;
esac
core="$(python3 -I -B - "$site" <<'PY'
import json
import pathlib
import sys
site = sys.argv[1]
manifest = json.loads(pathlib.Path('/work/tests/Fixtures/lab-core-versions.json').read_text())
version = manifest.get(site)
if not isinstance(version, str) or not version:
    raise SystemExit(1)
parts = version.split('.')
if len(parts) < 2 or not all(part.isdigit() for part in parts[:2]):
    raise SystemExit(1)
print('.'.join(parts[:2]))
PY
)" || { printf 'Approved lab core version unavailable.\n' >&2; exit 2; }
benchmark_dir=/work/.local/benchmark
benchmark_dropin="/sites/$site/wp-content/mu-plugins/xnetvn-benchmark.php"
benchmark_snapshot="$benchmark_dir/snapshot-$site.json"
benchmark_builder="$benchmark_dir/snapshot-$site.php"
if [[ -e /work/.local/http-matrix/state.json || -L /work/.local/http-matrix/state.json || -e "$benchmark_dropin" || -L "$benchmark_dropin" || -e "/sites/$site/wp-content/mu-plugins/xnetvn-http-matrix.php" || -L "/sites/$site/wp-content/mu-plugins/xnetvn-http-matrix.php" ]]; then
  printf 'Reconcile existing benchmark state before starting another run.\n' >&2
  exit 2
fi
revision="$(cat /work/.local/sync-revision 2>/dev/null | tr -d '[:space:]' || true)"
[[ "$revision" =~ ^[0-9a-f]{40}$ ]] || { printf 'The synced source revision stamp is unavailable.\n' >&2; exit 2; }
install -d -m 0700 "$benchmark_dir"
# An old report must never stand in for a run that stops before it writes one.
rm -f -- "$benchmark_dir/latest-$site.json"
. /work/infra/remote/driver-group.sh
cleanup_benchmark() {
  benchmark_status=$?
  trap - EXIT
  stop_driver || benchmark_status=2
  set +e
  if [[ -e "$benchmark_dropin" ]]; then
    if ! cmp -s /work/tests/E2E/benchmark-mu-plugin.php "$benchmark_dropin"; then
      printf 'Benchmark drop-in ownership mismatch.\n' >&2
      exit 2
    fi
    rm -- "$benchmark_dropin"
  fi
  rm -f -- "$benchmark_snapshot" "$benchmark_builder"
  bash /work/infra/remote/run-wp.sh "$site" --url="https://$alias" eval-file /work/tests/E2E/http-fixture.php cleanup --use-include
  cleanup_status=$?
  [[ "$cleanup_status" -eq 0 ]] || { printf 'Benchmark cleanup failed; reconcile private state.\n' >&2; exit 2; }
  exit "$benchmark_status"
}
trap cleanup_benchmark EXIT
bash /work/infra/remote/run-wp.sh "$site" --url="https://$alias" eval-file /work/tests/E2E/http-fixture.php setup --use-include
bash /work/infra/remote/run-wp.sh "$site" eval '(new \XNetVN\AgentHubWP\Persistence\WpSiteSettings())->update(array("rate_limit_key_per_min"=>4096,"rate_limit_auth_fail_per_min_ip"=>4096));'
# The expected visible tool count is derived from the real key scope and policy, never a constant.
cat > "$benchmark_builder" <<'PHP'
<?php
/**
 * Non-secret snapshot of the benchmark key scope, settings and effective ability metadata.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

use XNetVN\AgentHubWP\Abilities\DefinitionFactory;
use XNetVN\AgentHubWP\Abilities\OutputPipeline;
use XNetVN\AgentHubWP\Abilities\Packs\Comments\CommentsPack;
use XNetVN\AgentHubWP\Abilities\Packs\Content\ContentPack;
use XNetVN\AgentHubWP\Abilities\Packs\Media\MediaPack;
use XNetVN\AgentHubWP\Abilities\Packs\System\SystemPack;
use XNetVN\AgentHubWP\Abilities\Packs\Taxonomy\TaxonomyPack;
use XNetVN\AgentHubWP\Abilities\Packs\Users\UsersPack;
use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Abilities\SchemaBuilder;
use XNetVN\AgentHubWP\Domain\AbilityDescriptor;
use XNetVN\AgentHubWP\Http\RequestScope;
use XNetVN\AgentHubWP\Persistence\WpSiteSettings;
use XNetVN\AgentHubWP\Persistence\WpdbKeyRepository;
use XNetVN\AgentHubWP\Policy\Policy;
use XNetVN\AgentHubWP\Policy\TierResolver;
use XNetVN\AgentHubWP\Support\Json;
use XNetVN\AgentHubWP\Support\SystemClock;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'XNETVN_RTL' ) ) {
	exit( 2 );
}
$state_file = '/work/.local/http-matrix/state.json';
if ( is_link( $state_file ) || ! is_file( $state_file ) ) {
	throw new RuntimeException( 'Benchmark snapshot state unavailable.' );
}
$state  = json_decode( (string) file_get_contents( $state_file ), true, 64, JSON_THROW_ON_ERROR );
$key_id = (int) ( $state['keys']['read']['id'] ?? 0 );
if ( $key_id < 1 ) {
	throw new RuntimeException( 'Benchmark snapshot key unavailable.' );
}
global $wpdb;
$repo = new WpdbKeyRepository( $wpdb, new SystemClock() );
$row  = $repo->find_by_id( $key_id );
if ( null === $row ) {
	throw new RuntimeException( 'Benchmark snapshot key unavailable.' );
}
$settings = new WpSiteSettings();
$request  = new RequestScope();
$registry = new Registry( new Policy( $settings ), $request, new OutputPipeline( $settings ) );
$registry->add_pack( new ContentPack( new DefinitionFactory() ) );
$registry->add_pack( new MediaPack( new DefinitionFactory(), $settings ) );
$registry->add_pack( new CommentsPack( new DefinitionFactory() ) );
$registry->add_pack( new TaxonomyPack( new DefinitionFactory() ) );
$registry->add_pack( new UsersPack( new DefinitionFactory() ) );
$registry->add_pack( new SystemPack( new DefinitionFactory(), $registry, $request, new SchemaBuilder() ) );
wp_get_ability_categories();
wp_get_abilities();
$registry->load_packs();
$tiers        = new TierResolver( static fn( string $name ): ?AbilityDescriptor => $registry->get( $name )?->descriptor() );
$capabilities = array();
$abilities    = array();
foreach ( $registry->all() as $definition ) {
	$descriptor    = $definition->descriptor();
	$abilities[]   = array(
		'name'           => $descriptor->name,
		'tier'           => $tiers->tier_for( $descriptor->name )->value,
		'toolset'        => $descriptor->toolset,
		'visibility_cap' => $descriptor->visibility_cap,
	);
	$capabilities[ $descriptor->visibility_cap ] = user_can( $row->user_id, $descriptor->visibility_cap );
}
WP_CLI::line(
	Json::encode(
		array(
			'key'          => array(
				'user_id' => $row->user_id,
				'scope'   => array(
					'tier_max'      => $row->scope->tier_max->value,
					'toolsets'      => $row->scope->toolsets,
					'ability_allow' => $row->scope->ability_allow,
					'ability_deny'  => $row->scope->ability_deny,
				),
			),
			'settings'     => array(
				'enabled'      => (bool) $settings->get( 'enabled' ),
				'tier_ceiling' => (string) $settings->get( 'tier_ceiling' ),
			),
			'capabilities' => $capabilities,
			'abilities'    => $abilities,
		)
	)
);
PHP
chmod 0600 "$benchmark_builder"
bash /work/infra/remote/run-wp.sh "$site" eval-file "$benchmark_builder" --use-include > "$benchmark_snapshot"
chmod 0600 "$benchmark_snapshot"
adapter_version="$(bash /work/infra/remote/run-wp.sh "$site" plugin get mcp-adapter --field=version)"
[[ -n "$adapter_version" ]] || { printf 'Installed adapter version is unavailable.\n' >&2; exit 2; }
cp /work/tests/E2E/benchmark-mu-plugin.php "$benchmark_dropin"
export XNETVN_BENCHMARK_SITE="$site"
export XNETVN_BENCHMARK_REVISION="$revision"
export XNETVN_BENCHMARK_ALIAS="$alias"
export XNETVN_BENCHMARK_WP="$core"
export XNETVN_BENCHMARK_ADAPTER="$adapter_version"
export XNETVN_BENCHMARK_SNAPSHOT="$benchmark_snapshot"
benchmark_code=0
run_driver php /work/tests/E2E/benchmark.php > "$benchmark_dir/latest-$site.json" || benchmark_code=$?
chmod 0600 "$benchmark_dir/latest-$site.json"
cat "$benchmark_dir/latest-$site.json"
if [[ "$benchmark_code" == '0' ]]; then
  # A report that does not name its site and commit is not evidence.
  python3 -I -B -c 'import json, sys; report = json.load(open(sys.argv[1])); sys.exit(report.get("site") != sys.argv[2] or report.get("revision") != sys.argv[3])' "$benchmark_dir/latest-$site.json" "$site" "$revision" || {
    printf 'The benchmark report does not name this site and commit.\n' >&2
    exit 2
  }
fi
exit "$benchmark_code"
