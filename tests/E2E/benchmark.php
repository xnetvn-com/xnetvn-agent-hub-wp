<?php
/**
 * Real HTTPS samples and ten-worker load; never exports fixture credentials.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

use XNetVN\AgentHubWP\Tests\E2E\McpClient;
use XNetVN\AgentHubWP\Tests\Support\BenchmarkExpectedTools;
use XNetVN\AgentHubWP\Tests\Support\BenchmarkSummary;

if ( '1' !== getenv( 'XNETVN_RTL' ) ) {
	exit( 2 );
}
require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
// phpcs:disable WordPress.WP.AlternativeFunctions -- Real transport and bounded worker processes run only inside the remote toolbox.
$xnetvn_agent_hub_wp_benchmark_state         = json_decode( file_get_contents( '/work/.local/http-matrix/state.json' ), true, 64, JSON_THROW_ON_ERROR );
$xnetvn_agent_hub_wp_benchmark_site_env      = getenv( 'XNETVN_BENCHMARK_SITE' );
$xnetvn_agent_hub_wp_benchmark_alias_env     = getenv( 'XNETVN_BENCHMARK_ALIAS' );
$xnetvn_agent_hub_wp_benchmark_core_env      = getenv( 'XNETVN_BENCHMARK_WP' );
$xnetvn_agent_hub_wp_benchmark_adapter_env   = getenv( 'XNETVN_BENCHMARK_ADAPTER' );
$xnetvn_agent_hub_wp_benchmark_snapshot_path = getenv( 'XNETVN_BENCHMARK_SNAPSHOT' );
if ( ! is_string( $xnetvn_agent_hub_wp_benchmark_site_env ) || ! in_array( $xnetvn_agent_hub_wp_benchmark_site_env, array( 'wp69', 'wp71' ), true ) || ! is_string( $xnetvn_agent_hub_wp_benchmark_alias_env ) || '' === $xnetvn_agent_hub_wp_benchmark_alias_env || ! is_string( $xnetvn_agent_hub_wp_benchmark_core_env ) || ! in_array( $xnetvn_agent_hub_wp_benchmark_core_env, array( '6.9', '7.1', '7.2' ), true ) || ! is_string( $xnetvn_agent_hub_wp_benchmark_adapter_env ) || '' === $xnetvn_agent_hub_wp_benchmark_adapter_env || ! is_string( $xnetvn_agent_hub_wp_benchmark_snapshot_path ) || '' === $xnetvn_agent_hub_wp_benchmark_snapshot_path ) {
	fwrite( STDERR, "Benchmark configuration is unavailable.\n" );
	exit( 1 );
}
if ( is_link( $xnetvn_agent_hub_wp_benchmark_snapshot_path ) || ! is_file( $xnetvn_agent_hub_wp_benchmark_snapshot_path ) ) {
	fwrite( STDERR, "Benchmark configuration is unavailable.\n" );
	exit( 1 );
}
try {
	$xnetvn_agent_hub_wp_benchmark_snapshot_row   = json_decode( (string) file_get_contents( $xnetvn_agent_hub_wp_benchmark_snapshot_path ), true, 64, JSON_THROW_ON_ERROR );
	$xnetvn_agent_hub_wp_benchmark_expected_count = BenchmarkExpectedTools::count( $xnetvn_agent_hub_wp_benchmark_snapshot_row );
	$xnetvn_agent_hub_wp_benchmark_expected_src   = BenchmarkExpectedTools::source( $xnetvn_agent_hub_wp_benchmark_snapshot_row );
} catch ( Throwable ) {
	fwrite( STDERR, "Benchmark configuration is unavailable.\n" );
	exit( 1 );
}
// Expected visible tools come from the real key scope and policy snapshot, never a constant.
$GLOBALS['xnetvn_agent_hub_wp_benchmark_expected']       = array(
	'core'    => $xnetvn_agent_hub_wp_benchmark_core_env,
	'adapter' => $xnetvn_agent_hub_wp_benchmark_adapter_env,
	'tools'   => $xnetvn_agent_hub_wp_benchmark_expected_count,
	'source'  => $xnetvn_agent_hub_wp_benchmark_expected_src,
);
$GLOBALS['xnetvn_agent_hub_wp_benchmark_request_errors'] = 0;
$GLOBALS['xnetvn_agent_hub_wp_benchmark_runtime']        = array();
$xnetvn_agent_hub_wp_benchmark_host                      = $xnetvn_agent_hub_wp_benchmark_alias_env;
$xnetvn_agent_hub_wp_benchmark_http                      = new McpClient( 'https://' . $xnetvn_agent_hub_wp_benchmark_host, array( $xnetvn_agent_hub_wp_benchmark_host ), true );

/**
 * Measure a single request, validate its expected result, retain numeric evidence only.
 *
 * @param string $kind Valid, unknown, wrong or outage case.
 * @return array<string,float>|null Numeric sample, or null when the request counted as an error.
 * @throws RuntimeException For unavailable evidence or prerequisite mismatch.
 */
function xnetvn_agent_hub_wp_benchmark_sample( string $kind ): ?array {
	global $xnetvn_agent_hub_wp_benchmark_state, $xnetvn_agent_hub_wp_benchmark_http;
	$token = $xnetvn_agent_hub_wp_benchmark_state['keys']['read']['token'];
	if ( 'unknown' === $kind ) {
		$token = 'xnv_aaaaaaaaaaaa_' . str_repeat( 'A', 43 );
	} elseif ( 'wrong' === $kind ) {
		$token = substr( $token, 0, 17 ) . str_repeat( 'A', 43 );
	}
	$body  = json_encode(
		array(
			'jsonrpc' => '2.0',
			'id'      => 1,
			'method'  => 'tools/list',
			'params'  => array(
				'_meta' => array(
					'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
					'io.modelcontextprotocol/clientCapabilities' => (object) array(),
					'io.modelcontextprotocol/clientInfo' => array(
						'name'    => 'agent-hub-benchmark',
						'version' => '1.0',
					),
				),
			),
		),
		JSON_THROW_ON_ERROR
	);
	$start = hrtime( true );
	try {
		$result = $xnetvn_agent_hub_wp_benchmark_http->request(
			'/wp-json/xnetvn-agent-hub-wp/mcp',
			$body,
			$token,
			array(
				'MCP-Protocol-Version'  => '2026-07-28',
				'Mcp-Method'            => 'tools/list',
				'X-Xnetvn-Test-Control' => $xnetvn_agent_hub_wp_benchmark_state['control'],
			)
		);
	} catch ( RuntimeException ) {
		++$GLOBALS['xnetvn_agent_hub_wp_benchmark_request_errors'];
		fwrite( STDERR, sprintf( "Unexpected benchmark transport case=%s.\n", $kind ) );
		return null;
	}
	$elapsed = ( hrtime( true ) - $start ) / 1000000;
	if ( 'outage' === $kind ) {
		// A global cache drop-in can abort WordPress before this plugin loads (core500);
		// an unavailable request inside this plugin is503. Neither may expose a result.
		if ( ! in_array( $result['status'], array( 500, 503 ), true ) || isset( $result['body']['result'] ) ) {
			++$GLOBALS['xnetvn_agent_hub_wp_benchmark_request_errors'];
			fwrite( STDERR, sprintf( "Unexpected outage status=%d.\n", (int) $result['status'] ) );
			return null;
		}
		return array(
			'status'  => (float) $result['status'],
			'http_ms' => $elapsed,
		);
	}
	$expected_status = in_array( $kind, array( 'unknown', 'wrong' ), true ) ? 401 : 200;
	if ( $result['status'] !== $expected_status ) {
		++$GLOBALS['xnetvn_agent_hub_wp_benchmark_request_errors'];
		fwrite( STDERR, sprintf( "Unexpected benchmark case=%s status=%d.\n", $kind, (int) $result['status'] ) );
		return null;
	}
	if ( 200 === $expected_status && count( $result['body']['result']['tools'] ?? array() ) !== $GLOBALS['xnetvn_agent_hub_wp_benchmark_expected']['tools'] ) {
		++$GLOBALS['xnetvn_agent_hub_wp_benchmark_request_errors'];
		fwrite( STDERR, sprintf( "Unexpected benchmark case=%s tool_count=%d.\n", $kind, count( $result['body']['result']['tools'] ?? array() ) ) );
		return null;
	}
	if ( 401 === $expected_status && 'Authentication required.' !== ( $result['body']['message'] ?? null ) ) {
		++$GLOBALS['xnetvn_agent_hub_wp_benchmark_request_errors'];
		fwrite( STDERR, sprintf( "Unexpected benchmark refusal case=%s.\n", $kind ) );
		return null;
	}
	if ( '1' !== ( $result['headers']['x-xnetvn-benchmark-persistent-cache'] ?? '' ) ) {
		throw new RuntimeException( 'Persistent cache benchmark prerequisite failed.' );
	}
	$runtime_wp      = $result['headers']['x-xnetvn-benchmark-wordpress'] ?? null;
	$runtime_adapter = $result['headers']['x-xnetvn-benchmark-adapter'] ?? null;
	$runtime_php     = $result['headers']['x-xnetvn-benchmark-php'] ?? null;
	if ( ! is_string( $runtime_wp ) || '' === $runtime_wp || ! is_string( $runtime_adapter ) || '' === $runtime_adapter || ! is_string( $runtime_php ) || '' === $runtime_php ) {
		throw new RuntimeException( 'Benchmark runtime versions are unavailable or unsupported.' );
	}
	$expected_runtime = $GLOBALS['xnetvn_agent_hub_wp_benchmark_expected'];
	if ( version_compare( $runtime_wp, '6.9', '<' ) || implode( '.', array_slice( explode( '.', $runtime_wp ), 0, 2 ) ) !== $expected_runtime['core'] ) {
		throw new RuntimeException( 'Benchmark runtime versions are unavailable or unsupported.' );
	}
	if ( version_compare( $runtime_adapter, '0.7.0', '<' ) || version_compare( $runtime_adapter, '0.8.0', '>=' ) || $runtime_adapter !== $expected_runtime['adapter'] ) {
		throw new RuntimeException( 'Benchmark runtime versions are unavailable or unsupported.' );
	}
	if ( 200 === $expected_status ) {
		$GLOBALS['xnetvn_agent_hub_wp_benchmark_runtime'] = array(
			'wordpress' => $runtime_wp,
			'adapter'   => $runtime_adapter,
			'php'       => $runtime_php,
		);
	}
	$metrics = array(
		'http_ms'            => $elapsed,
		'logical_json_bytes' => (float) strlen( json_encode( $result['body'], JSON_THROW_ON_ERROR ) ),
	);
	foreach ( $result['transport'] as $name => $measurement ) {
		$metrics[ $name ] = $measurement;
	}
	$phase_headers = array(
		'auth_ms'      => 'auth-ms',
		'memory_bytes' => 'memory-bytes',
	);
	if ( 200 === $expected_status ) {
		$phase_headers['policy_ms'] = 'policy-ms';
	}
	foreach ( $phase_headers as $name => $header ) {
		$value = $result['headers'][ 'x-xnetvn-benchmark-' . $header ] ?? null;
		if ( ! is_string( $value ) || ! is_numeric( $value ) ) {
			throw new RuntimeException( 'Benchmark metric is unavailable.' );
		}
		$metrics[ $name ] = (float) $value;
	}
	// Analysis-only split of the same request; these values never feed a gate.
	$analysis_headers = array(
		'bootstrap_ms'                   => 'bootstrap-ms',
		'init_ms'                        => 'init-ms',
		'pre_dispatch_ms'                => 'pre-dispatch-ms',
		'mu_load_ms'                     => 'mu-load-ms',
		'memory_baseline_bytes'          => 'memory-baseline-bytes',
		'memory_plugins_bytes'           => 'memory-plugins-bytes',
		'peak_plugins_bytes'             => 'peak-plugins-bytes',
		'memory_init_bytes'              => 'memory-init-bytes',
		'peak_init_bytes'                => 'peak-init-bytes',
		'memory_request_bytes'           => 'memory-request-bytes',
		'peak_request_bytes'             => 'peak-request-bytes',
		'declared_classes'               => 'declared-classes',
		'declared_classes_init'          => 'declared-classes-init',
		'declared_classes_request'       => 'declared-classes-request',
		'phase_rest_api_init_ms'         => 'phase-rest-api-init-ms',
		'phase_mcp_adapter_init_ms'      => 'phase-mcp-adapter-init-ms',
		'phase_wp_abilities_api_init_ms' => 'phase-wp-abilities-api-init-ms',
		'phase_categories_init_ms'       => 'phase-wp-abilities-api-categories-init-ms',
		'probe_abilities_total'          => 'probe-abilities-total',
		'probe_abilities_ours'           => 'probe-abilities-ours',
		'probe_user_during_rest_init'    => 'probe-user-during-rest-init',
	);
	foreach ( $analysis_headers as $name => $header ) {
		$value = $result['headers'][ 'x-xnetvn-benchmark-' . $header ] ?? null;
		if ( ! is_string( $value ) || ! is_numeric( $value ) ) {
			throw new RuntimeException( 'Benchmark analysis metric is unavailable.' );
		}
		$metrics[ $name ] = (float) $value;
	}
	if ( 200 === $expected_status ) {
		$value = $result['headers']['x-xnetvn-benchmark-dispatch-ms'] ?? null;
		if ( ! is_string( $value ) || ! is_numeric( $value ) ) {
			throw new RuntimeException( 'Dispatch timing is unavailable.' );
		}
		$metrics['dispatch_ms']    = (float) $value;
		$metrics['auth_policy_ms'] = $metrics['auth_ms'] + $metrics['policy_ms'];
	}
	return $metrics;
}

/**
 * Reduce complete numeric samples to declared percentiles.
 *
 * @param array<array<string,float>> $samples Samples.
 * @return array<string,array<string,int|float>>
 * @throws RuntimeException For an empty sample set.
 */
function xnetvn_agent_hub_wp_benchmark_reduce( array $samples ): array {
	if ( array() === $samples ) {
		throw new RuntimeException( 'Benchmark samples are incomplete.' );
	}
	$metrics = array();
	foreach ( array_keys( $samples[0] ) as $name ) {
		$metrics[ $name ] = BenchmarkSummary::summarize( array_column( $samples, $name ) );
	}
	return $metrics;
}

/**
 * Run the bounded benchmark command and report only numeric evidence.
 *
 * @param array<string> $arguments Command arguments, without credentials.
 * @throws RuntimeException For incomplete evidence, caught and reported as a failure exit.
 */
function xnetvn_agent_hub_wp_benchmark_main( array $arguments ): void {
	try {
		$mode = $arguments[1] ?? 'all';
		if ( 'outage' === $mode ) {
			$result = xnetvn_agent_hub_wp_benchmark_sample( 'outage' );
			if ( null === $result ) {
				exit( 1 );
			}
			echo json_encode(
				array(
					'outage_denied' => true,
					'evidence'      => $result,
				),
				JSON_THROW_ON_ERROR
			) . "\n";
			exit( 0 );
		}
		if ( 'positive' === $mode ) {
			$result = xnetvn_agent_hub_wp_benchmark_sample( 'valid' );
			if ( null === $result ) {
				exit( 1 );
			}
			echo json_encode( array( 'positive_control' => $result ), JSON_THROW_ON_ERROR ) . "\n";
			exit( 0 );
		}
		if ( 'worker' === $mode ) {
			$samples = array();
			for ( $i = 0; $i < 10; ++$i ) {
				$sample = xnetvn_agent_hub_wp_benchmark_sample( 'valid' );
				if ( null !== $sample ) {
					$samples[] = $sample;
				}
			}
			echo json_encode(
				array(
					'samples'        => $samples,
					'request_errors' => $GLOBALS['xnetvn_agent_hub_wp_benchmark_request_errors'],
				),
				JSON_THROW_ON_ERROR
			) . "\n";
			exit( 0 );
		}
		if ( 'all' !== $mode ) {
			throw new RuntimeException( 'Unsupported benchmark mode.' );
		}
		$results = array();
		foreach ( array( 'valid', 'unknown', 'wrong' ) as $kind ) {
			for ( $i = 0; $i < 10; ++$i ) {
				xnetvn_agent_hub_wp_benchmark_sample( $kind );
			}
		}
		$samples = array(
			'valid'   => array(),
			'unknown' => array(),
			'wrong'   => array(),
		);
		// Alternate failure classes to reduce clock/load drift in the comparison.
		for ( $i = 0; $i < 100; ++$i ) {
			foreach ( array( 'valid', 'unknown', 'wrong' ) as $kind ) {
				$sample = xnetvn_agent_hub_wp_benchmark_sample( $kind );
				if ( null !== $sample ) {
					$samples[ $kind ][] = $sample;
				}
			}
		}
		foreach ( $samples as $kind => $measurements ) {
			$results[ $kind ] = xnetvn_agent_hub_wp_benchmark_reduce( $measurements );
		}
		$workers = array();
		for ( $i = 0; $i < 10; ++$i ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Fixed test-only worker argv, no credentials.
			$process = proc_open(
				array( PHP_BINARY, __FILE__, 'worker' ),
				array(
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes
			);
			if ( ! is_resource( $process ) ) {
				throw new RuntimeException( 'Benchmark worker is unavailable.' );
			}
			$workers[] = array( $process, $pipes );
		}
		$concurrent = array();
		foreach ( $workers as list($process, $pipes) ) {
			$output = stream_get_contents( $pipes[1] );
			$errors = stream_get_contents( $pipes[2] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			if ( 0 !== proc_close( $process ) || '' !== $errors ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_close -- Bound test-only worker lifecycle.
				throw new RuntimeException( 'Concurrent benchmark did not complete.' );
			}
			$worker_samples = json_decode( $output, true, 64, JSON_THROW_ON_ERROR );
			if ( ! is_array( $worker_samples ) || ! is_array( $worker_samples['samples'] ?? null ) || ! is_int( $worker_samples['request_errors'] ?? null ) ) {
				throw new RuntimeException( 'Concurrent benchmark did not complete.' );
			}
			$concurrent = array_merge( $concurrent, $worker_samples['samples'] );
			$GLOBALS['xnetvn_agent_hub_wp_benchmark_request_errors'] += $worker_samples['request_errors'];
		}
		$results['concurrent_10'] = xnetvn_agent_hub_wp_benchmark_reduce( $concurrent );
		$ratio                    = $results['wrong']['auth_ms']['p50'] / max( 0.000001, $results['unknown']['auth_ms']['p50'] );
		$runtime                  = $GLOBALS['xnetvn_agent_hub_wp_benchmark_runtime'];
		if ( ! isset( $runtime['wordpress'], $runtime['adapter'], $runtime['php'] ) ) {
			throw new RuntimeException( 'Benchmark runtime versions are unavailable or unsupported.' );
		}
		$report = array(
			'format'                  => 1,
			'site'                    => (string) getenv( 'XNETVN_BENCHMARK_SITE' ),
			'revision'                => (string) getenv( 'XNETVN_BENCHMARK_REVISION' ),
			'run_id'                  => false !== getenv( 'XNETVN_RTL_RUN_ID' ) && '' !== getenv( 'XNETVN_RTL_RUN_ID' ) ? (string) getenv( 'XNETVN_RTL_RUN_ID' ) : ( 'local-' . gmdate( 'Ymd\THis\Z' ) ),
			'wordpress'               => $runtime['wordpress'],
			'client_php'              => PHP_VERSION,
			'adapter'                 => $runtime['adapter'],
			'php'                     => $runtime['php'],
			'pinned_cache'            => 'Redis 8.10.2 / Redis Object Cache 3.0.0 / Predis',
			'visible_tools'           => $GLOBALS['xnetvn_agent_hub_wp_benchmark_expected']['tools'],
			'expected_tools_source'   => $GLOBALS['xnetvn_agent_hub_wp_benchmark_expected']['source'],
			'warmup_per_case'         => 10,
			'http_connection_policy'  => 'Reuse connection and DNS caches; reset credential/body/header options after every request.',
			'request_errors'          => $GLOBALS['xnetvn_agent_hub_wp_benchmark_request_errors'],
			'memory_scope'            => 'Peak minus MU-plugin baseline; includes ordinary plugins, core dispatch, adapter and the HTTP fixture instrumentation.',
			'analysis_scope'          => 'Analysis only, no gate reads it: bootstrap_ms is request start to plugins_loaded; init_ms is request start to the init mark; pre_dispatch_ms is request start to rest_pre_dispatch; memory_baseline_bytes is the MU-plugin baseline; memory_plugins_bytes is the plugins_loaded mark minus the MU-plugin baseline; peak_plugins_bytes is the absolute peak at plugins_loaded; memory_init_bytes is the init mark minus the plugins_loaded mark; peak_init_bytes is the absolute peak at init; memory_request_bytes is the request peak minus the init mark; peak_request_bytes is the request peak minus the init peak; phase_rest_api_init_ms is the rest_api_init action; phase_mcp_adapter_init_ms is the mcp_adapter_init action; phase_wp_abilities_api_init_ms is the wp_abilities_api_init action; phase_categories_init_ms is the wp_abilities_api_categories_init action; probe_abilities_total is the number of abilities known to core; probe_abilities_ours is the number of xnetvn abilities known to core; probe_user_during_rest_init is 1 when the current user was already resolved inside rest_api_init.',
			'latencies'               => $results,
			'wrong_unknown_p50_ratio' => $ratio,
			'targets'                 => array(
				'auth_median_lt_5_ms'        => $results['valid']['auth_ms']['p50'] < 5,
				'policy_median_lt_5_ms'      => $results['valid']['policy_ms']['p50'] < 5,
				'auth_policy_median_lt_5_ms' => $results['valid']['auth_policy_ms']['p50'] < 5,
				'list_dispatch_p50_lt_50_ms' => $results['valid']['dispatch_ms']['p50'] < 50,
				'list_http_p50_lt_55_ms'     => $results['valid']['http_ms']['p50'] < 55,
				'memory_max_lt_8_mib'        => $results['valid']['memory_bytes']['max'] < 8 * 1024 * 1024,
			),
		);
		echo json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n";
		exit( 0 === $report['request_errors'] && ! in_array( false, $report['targets'], true ) ? 0 : 1 );
	} catch ( Throwable $exception ) {
		// Static messages only; no exception trace can expose credential-bearing locals.
		$reason = in_array( $exception->getMessage(), array( 'Unexpected benchmark response.', 'Persistent cache benchmark prerequisite failed.', 'Benchmark metric is unavailable.', 'Benchmark analysis metric is unavailable.', 'Dispatch timing is unavailable.', 'Concurrent benchmark did not complete.', 'Test HTTP request did not complete.' ), true ) ? $exception->getMessage() : 'Benchmark did not produce complete validated evidence.';
		fwrite( STDERR, $reason . "\n" );
		exit( 1 );
	}
}

xnetvn_agent_hub_wp_benchmark_main( $argv );
