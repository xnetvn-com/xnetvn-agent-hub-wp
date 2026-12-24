<?php
/**
 * Disposable local-environment HTTP instrumentation, never distributed in a release.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! get_option( 'xnetvn_agent_hub_wp_http_fixture', false ) ) {
	return;
}

use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Abilities\DefinitionFactory;
use XNetVN\AgentHubWP\Abilities\SchemaFactory;
use XNetVN\AgentHubWP\Domain\RiskTier;
use XNetVN\AgentHubWP\Http\RequestScope;

/** Validate an ephemeral test-control header without logging its value. */
function xnetvn_agent_hub_wp_http_fixture_control(): bool {
	$state = get_option( 'xnetvn_agent_hub_wp_http_fixture', array() );
	$input = $_SERVER['HTTP_X_XNETVN_TEST_CONTROL'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Exact constant-time test marker validation below.
	return is_array( $state ) && isset( $state['control'] ) && is_string( $state['control'] ) && is_string( $input ) && hash_equals( $state['control'], $input );
}

/**
 * Compare two response structures without depending on associative key order.
 *
 * @param mixed $actual Actual value.
 * @param mixed $expected Expected value.
 * @return bool
 */
function xnetvn_agent_hub_wp_http_fixture_same_shape( mixed $actual, mixed $expected ): bool {
	if ( is_array( $expected ) ) {
		if ( ! is_array( $actual ) || count( $actual ) !== count( $expected ) ) {
			return false;
		}
		if ( array_is_list( $expected ) ) {
			if ( ! array_is_list( $actual ) ) {
				return false;
			}
			foreach ( $expected as $index => $value ) {
				if ( ! array_key_exists( $index, $actual ) || ! xnetvn_agent_hub_wp_http_fixture_same_shape( $actual[ $index ], $value ) ) {
					return false;
				}
			}
			return true;
		}
		if ( array_is_list( $actual ) ) {
			return false;
		}
		$actual_keys   = array_map( 'strval', array_keys( $actual ) );
		$expected_keys = array_map( 'strval', array_keys( $expected ) );
		sort( $actual_keys, SORT_STRING );
		sort( $expected_keys, SORT_STRING );
		if ( $actual_keys !== $expected_keys ) {
			return false;
		}
		foreach ( $expected as $key => $value ) {
			if ( ! array_key_exists( $key, $actual ) || ! xnetvn_agent_hub_wp_http_fixture_same_shape( $actual[ $key ], $value ) ) {
				return false;
			}
		}
		return true;
	}
	return $actual === $expected;
}

/**
 * Match only the reviewed uniform unavailable result envelope.
 *
 * @param mixed $result Candidate JSON-RPC result payload.
 * @return bool
 */
function xnetvn_agent_hub_wp_http_fixture_uniform( mixed $result ): bool {
	return xnetvn_agent_hub_wp_http_fixture_same_shape( $result, \XNetVN\AgentHubWP\Mcp\ErrorMapper::unavailable() );
}

/**
 * Match only the refusal of a listed tool whose target is hidden from the key.
 *
 * The ability layer prefixes its reason code, the envelope refusal does not.
 *
 * @param mixed $result Candidate JSON-RPC result payload.
 * @return bool
 */
function xnetvn_agent_hub_wp_http_fixture_coded( mixed $result ): bool {
	$expected                       = \XNetVN\AgentHubWP\Mcp\ErrorMapper::unavailable();
	$expected['content'][0]['text'] = 'tool_unavailable: ' . $expected['content'][0]['text'];
	return xnetvn_agent_hub_wp_http_fixture_same_shape( $result, $expected );
}

/**
 * Drop the two fixed fields that the protocol adds to every tool result.
 *
 * A field with any other value stays, so the exact comparison refuses it.
 *
 * @param mixed $result Candidate JSON-RPC result payload.
 * @return mixed
 */
function xnetvn_agent_hub_wp_http_fixture_tool_result( mixed $result ): mixed {
	if ( ! is_array( $result ) ) {
		return $result;
	}
	$fixed = array(
		'resultType' => 'complete',
		'_meta'      => array(
			'io.modelcontextprotocol/serverInfo' => array(
				'name'    => 'xNetVN Agent Hub WP',
				'version' => XNETVN_AGENT_HUB_WP_VERSION,
			),
		),
	);
	foreach ( $fixed as $key => $value ) {
		if ( array_key_exists( $key, $result ) && xnetvn_agent_hub_wp_http_fixture_same_shape( $result[ $key ], $value ) ) {
			unset( $result[ $key ] );
		}
	}
	return $result;
}

/**
 * Validate one exact bounded denial record shape and value type.
 *
 * @param mixed $record Candidate record.
 * @return bool
 */
function xnetvn_agent_hub_wp_http_fixture_valid_record( mixed $record ): bool {
	if ( ! is_array( $record ) || array_is_list( $record ) ) {
		return false;
	}
	$expected_keys = array(
		'anonymous',
		'human_user',
		'method',
		'response',
		'revoked',
		'site_blog',
		'site_unbound',
		'status',
		'tool',
	);
	$actual_keys   = array_map( 'strval', array_keys( $record ) );
	sort( $actual_keys, SORT_STRING );
	if ( $actual_keys !== $expected_keys ) {
		return false;
	}
	if ( ! in_array( $record['method'], array( 'tools/call', 'tools/list', 'other' ), true ) || ! is_string( $record['tool'] ) ) {
		return false;
	}
	if ( '' !== $record['tool'] && 1 !== preg_match( '/\A(?:agent_)?xnetvn-(?:delete-user|create-user|get-ability-info|get-site-info)\z/', $record['tool'] ) ) {
		return false;
	}
	if ( ! is_int( $record['status'] ) || ! in_array( $record['response'], array( 'uniform_unavailable', 'coded_unavailable', 'jsonrpc_error', 'result', 'other' ), true ) ) {
		return false;
	}
	foreach ( array( 'revoked', 'anonymous', 'site_unbound' ) as $key ) {
		if ( ! is_bool( $record[ $key ] ) ) {
			return false;
		}
	}
	return is_int( $record['human_user'] ) && is_int( $record['site_blog'] );
}

/**
 * Validate the complete append-only denial option before any mutation.
 *
 * @param mixed $evidence Existing option value.
 * @return bool
 */
function xnetvn_agent_hub_wp_http_fixture_valid_denials( mixed $evidence ): bool {
	if ( ! is_array( $evidence ) || array_is_list( $evidence ) ) {
		return false;
	}
	foreach ( $evidence as $client => $bucket ) {
		if ( ! is_string( $client ) || ! in_array( $client, array( 'inspector', 'fastmcp' ), true ) || ! is_array( $bucket ) || array_is_list( $bucket ) ) {
			return false;
		}
		if ( array( 'overflow', 'phases' ) !== xnetvn_agent_hub_wp_http_fixture_sorted_keys( $bucket ) || ! is_bool( $bucket['overflow'] ) || ! is_array( $bucket['phases'] ) ) {
			return false;
		}
		$phases = $bucket['phases'];
		if ( ( array_is_list( $phases ) && array() !== $phases ) || count( $phases ) > 64 ) {
			return false;
		}
		foreach ( $phases as $phase => $phase_bucket ) {
			if ( ! is_string( $phase ) || 1 !== preg_match( '/\A[a-f0-9]{32}\z/', $phase ) || ! is_array( $phase_bucket ) || array_is_list( $phase_bucket ) ) {
				return false;
			}
			if ( array( 'overflow', 'records' ) !== xnetvn_agent_hub_wp_http_fixture_sorted_keys( $phase_bucket ) || ! is_bool( $phase_bucket['overflow'] ) || ! is_array( $phase_bucket['records'] ) || ! array_is_list( $phase_bucket['records'] ) || count( $phase_bucket['records'] ) > 8 ) {
				return false;
			}
			foreach ( $phase_bucket['records'] as $record ) {
				if ( ! xnetvn_agent_hub_wp_http_fixture_valid_record( $record ) ) {
					return false;
				}
			}
		}
	}
	return true;
}

/**
 * Return sorted string keys for exact-shape validation.
 *
 * @param array<mixed> $value Associative bucket.
 * @return array<int,string>
 */
function xnetvn_agent_hub_wp_http_fixture_sorted_keys( array $value ): array {
	$keys = array_map( 'strval', array_keys( $value ) );
	sort( $keys, SORT_STRING );
	return $keys;
}

if ( xnetvn_agent_hub_wp_http_fixture_control() && 'unsupported' === ( $_SERVER['HTTP_X_XNETVN_TEST_ADAPTER'] ?? '' ) ) {
	define( 'WP_MCP_VERSION', '0.8.0' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Test-only dependency version before ordinary plugins load.
	add_filter( 'option_active_plugins', static fn( array $plugins ): array => array_values( array_diff( $plugins, array( 'mcp-adapter/mcp-adapter.php' ) ) ) );
}

$GLOBALS['xnetvn_agent_hub_wp_http_key_lookups'] = 0;
add_filter(
	'query',
	static function ( string $sql ): string {
		if ( 0 === stripos( ltrim( $sql ), 'SELECT ' ) && str_contains( $sql, 'xnetvn_agent_hub_wp_keys' ) && str_contains( $sql, 'key_id' ) ) {
			++$GLOBALS['xnetvn_agent_hub_wp_http_key_lookups'];
		}
		return $sql;
	}
);

add_action(
	'xnetvn_agent_hub_wp_loaded',
	static function ( object $kernel ): void {
		// Test-only inspection preserves the production kernel's private API until the extension milestone.
		$providers = ( new ReflectionProperty( $kernel, 'providers' ) )->getValue( $kernel );
		$registry  = null;
		$request   = null;
		$gateway   = null;
		foreach ( $providers as $provider ) {
			if ( $provider instanceof Registry ) {
				$registry = $provider;
			}
			if ( $provider instanceof \XNetVN\AgentHubWP\Auth\Authenticator ) {
				$request = ( new ReflectionProperty( $provider, 'request' ) )->getValue( $provider );
			}
			if ( $provider instanceof \XNetVN\AgentHubWP\Mcp\ServerGateway ) {
				$gateway = $provider;
			}
		}
		if ( ! $registry instanceof Registry || ! $request instanceof RequestScope ) {
			return;
		}
		add_action(
			'rest_api_init',
			static function () use ( $gateway ): void {
				register_rest_route(
					'xnetvn-agent-hub-wp-test/v1',
					'/adapter',
					array(
						'methods'             => 'POST',
						'permission_callback' => static function ( WP_REST_Request $http ): bool {
							return xnetvn_agent_hub_wp_http_fixture_control() && true === ( new \XNetVN\AgentHubWP\Rest\ManagementGate() )->check( $http ) && current_user_can( 'manage_options' );
						},
						'callback'            => static function () use ( $gateway ): array {
							if ( $gateway instanceof \XNetVN\AgentHubWP\Mcp\ServerGateway ) {
								$gateway->dependency_notice(); }
							// This controlled REST diagnostic exercises admin notices; load the core
							// screen helpers that real wp-admin normally provides to all listeners.
							require_once ABSPATH . 'wp-admin/includes/screen.php';
							ob_start();
							try {
								do_action( 'admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise real core notice lifecycle.
								$notice = (string) ob_get_contents();
							} finally {
								ob_end_clean(); }
							return array(
								'base_loaded'        => did_action( 'xnetvn_agent_hub_wp_loaded' ) > 0,
								'mcp_present'        => isset( rest_get_server()->get_routes()['/xnetvn-agent-hub-wp/mcp'] ),
								'unsupported_notice' => str_contains( $notice, 'MCP is disabled' ) && str_contains( $notice, '0.8.0' ),
							);
						},
					)
				);
			}
		);
		add_action(
			'xnetvn_agent_hub_wp_tool_started',
			static function ( string $name ): void {
				$counts          = get_option( 'xnetvn_agent_hub_wp_http_execution_counts', array() );
				$counts          = is_array( $counts ) ? $counts : array();
				$counts[ $name ] = (int) ( $counts[ $name ] ?? 0 ) + 1;
				update_option( 'xnetvn_agent_hub_wp_http_execution_counts', $counts, false );
			},
			10,
			1
		);
		add_filter(
			'rest_post_dispatch',
			static function ( WP_REST_Response $response, WP_REST_Server $server, WP_REST_Request $http ) use ( $request ): WP_REST_Response {
				$case = $_SERVER['HTTP_X_XNETVN_TEST_CLIENT'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Fixed allowlist and ephemeral control below.
				if ( '/xnetvn-agent-hub-wp/mcp' !== $http->get_route() || ! xnetvn_agent_hub_wp_http_fixture_control() || ! is_string( $case ) || ! in_array( $case, array( 'inspector', 'fastmcp' ), true ) ) {
					return $response;
				}
				$phase = $_SERVER['HTTP_X_XNETVN_TEST_PHASE'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Exact lowercase hex-only bound below.
				if ( ! is_string( $phase ) || 1 !== preg_match( '/\A[a-f0-9]{32}\z/', $phase ) ) {
					return $response;
				}
				$body   = json_decode( (string) $http->get_body(), true, 32 );
				$method = 'other';
				$tool   = '';
				if ( is_array( $body ) && is_string( $body['method'] ?? null ) ) {
					if ( in_array( $body['method'], array( 'tools/call', 'tools/list' ), true ) ) {
						$method = $body['method'];
					}
					$params    = is_array( $body['params'] ?? null ) ? $body['params'] : array();
					$requested = $params['name'] ?? null;
					if ( 'tools/call' === $method && is_string( $requested ) && 1 === preg_match( '/\A(?:agent_)?xnetvn-(?:delete-user|create-user|get-ability-info|get-site-info)\z/', $requested ) ) {
						$tool = $requested;
					}
				}
				$data = json_decode( (string) wp_json_encode( $response->get_data() ), true );
				$kind = 'other';
				if ( is_array( $data ) ) {
					if ( array_key_exists( 'error', $data ) && is_array( $data['error'] ) ) {
						$kind = 'jsonrpc_error';
					} elseif ( array_key_exists( 'result', $data ) ) {
						$kind   = 'result';
						$result = xnetvn_agent_hub_wp_http_fixture_tool_result( $data['result'] );
						if ( xnetvn_agent_hub_wp_http_fixture_uniform( $result ) ) {
							$kind = 'uniform_unavailable';
						} elseif ( xnetvn_agent_hub_wp_http_fixture_coded( $result ) ) {
							$kind = 'coded_unavailable';
						}
					}
				}
				$human = $request->current();
				$site  = $request->site_current();
				// Recorded evidence states both safe identities: the delegated user principal and
				// the website principal, never a token, hash or cookie.
				$record   = array(
					'method'       => $method,
					'tool'         => $tool,
					'status'       => (int) $response->get_status(),
					'response'     => $kind,
					'revoked'      => \XNetVN\AgentHubWP\Auth\FailureReason::Revoked === $request->failure,
					'anonymous'    => null === $human && null === $site && 0 === get_current_user_id(),
					'site_unbound' => null === $site && 0 === get_current_user_id(),
					'human_user'   => null === $human ? 0 : (int) $human->user_id,
					'site_blog'    => null === $site ? 0 : (int) $site->blog_id(),
				);
				$evidence = get_option( 'xnetvn_agent_hub_wp_http_client_denials', array() );
				if ( ! is_array( $evidence ) || ( array() !== $evidence && ! xnetvn_agent_hub_wp_http_fixture_valid_denials( $evidence ) ) ) {
					return $response;
				}
				if ( ! isset( $evidence[ $case ] ) ) {
					$evidence[ $case ] = array(
						'phases'   => array(),
						'overflow' => false,
					);
				}
				if ( true === $evidence[ $case ]['overflow'] ) {
					return $response;
				}
				if ( ! array_key_exists( $phase, $evidence[ $case ]['phases'] ) ) {
					if ( count( $evidence[ $case ]['phases'] ) >= 64 ) {
						$evidence[ $case ]['overflow'] = true;
						update_option( 'xnetvn_agent_hub_wp_http_client_denials', $evidence, false );
						return $response;
					}
					$evidence[ $case ]['phases'][ $phase ] = array(
						'records'  => array(),
						'overflow' => false,
					);
				}
				if ( true === $evidence[ $case ]['phases'][ $phase ]['overflow'] ) {
					return $response;
				}
				if ( count( $evidence[ $case ]['phases'][ $phase ]['records'] ) >= 8 ) {
					$evidence[ $case ]['phases'][ $phase ]['overflow'] = true;
					update_option( 'xnetvn_agent_hub_wp_http_client_denials', $evidence, false );
					return $response;
				}
				$evidence[ $case ]['phases'][ $phase ]['records'][] = $record;
				update_option( 'xnetvn_agent_hub_wp_http_client_denials', $evidence, false );
				return $response;
			},
			100,
			3
		);
		$factory = new DefinitionFactory();
		// delete-user squats a reviewed ADMIN name with no real pack yet (D4 deferred) so the fixture passes AbilityDefinition checks without colliding.
		foreach ( array(
			'fixture-read'  => RiskTier::Read,
			'fixture-write' => RiskTier::Write,
			'fixture-bulk'  => RiskTier::Write,
			'delete-user'   => RiskTier::Admin,
		) as $name => $tier ) {
			$properties = 'fixture-bulk' === $name ? array(
				'items' => array(
					'type'     => 'array',
					'maxItems' => 20,
					'items'    => array( 'type' => 'integer' ),
				),
			) : array(
				'message' => array(
					'type'      => 'string',
					'maxLength' => 1024,
				),
			);
			$registry->add(
				$factory->create(
					array(
						'name'          => 'xnetvn/' . $name,
						'label'         => 'HTTP matrix fixture',
						'description'   => 'Use only to verify HTTP permission and schema boundaries in the disposable test lab.',
						'inputSchema'   => SchemaFactory::object( $properties ),
						'outputSchema'  => SchemaFactory::object( array( 'ok' => array( 'type' => 'boolean' ) ), array( 'ok' ), true ),
						'tier'          => $tier,
						'toolset'       => 'fixture',
						'costly'        => 'fixture-bulk' === $name,
						'visibilityCap' => RiskTier::Admin === $tier ? 'manage_options' : 'use_xnetvn_agent_hub_wp',
						'annotations'   => array(
							'readonly'    => RiskTier::Read === $tier,
							'destructive' => RiskTier::Admin === $tier,
							'idempotent'  => true,
						),
						'handler'       => static function () use ( $name ): array {
							$counts = get_option( 'xnetvn_agent_hub_wp_http_execution_counts', array() );
							$counts[ $name ] = ( $counts[ $name ] ?? 0 ) + 1;
							update_option( 'xnetvn_agent_hub_wp_http_execution_counts', $counts, false );
							return array( 'ok' => true );
						},
						'example'       => array( 'ok' => true ),
					)
				)
			);
		}
		add_filter(
			'rest_pre_dispatch',
			static function ( mixed $result ) use ( $request ): mixed {
				if ( xnetvn_agent_hub_wp_http_fixture_control() && '1' === ( $_SERVER['HTTP_X_XNETVN_TEST_NO_CONTEXT'] ?? '' ) ) {
					$request->context = null;
				}
				return $result;
			},
			6
		);
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( xnetvn_agent_hub_wp_http_fixture_control() && '1' === ( $_SERVER['HTTP_X_XNETVN_TEST_CACHE_COOKIE'] ?? '' ) ) {
			$GLOBALS['xnetvn_agent_hub_wp_http_cached_user'] = wp_get_current_user()->ID;
		}
	},
	0
);

add_filter(
	'rest_post_dispatch',
	static function ( WP_REST_Response $response ): WP_REST_Response {
		if ( xnetvn_agent_hub_wp_http_fixture_control() ) {
			$response->header( 'X-Xnetvn-Test-Authorization-Present', isset( $_SERVER['HTTP_AUTHORIZATION'] ) ? '1' : '0' );
			$response->header( 'X-Xnetvn-Test-Authorization-Empty', '' === ( $_SERVER['HTTP_AUTHORIZATION'] ?? null ) ? '1' : '0' );
			$response->header( 'X-Xnetvn-Test-Fallback-Present', isset( $_SERVER['HTTP_X_XNETVN_API_KEY'] ) ? '1' : '0' );
			$response->header( 'X-Xnetvn-Test-Cached-Cookie-User', (string) ( $GLOBALS['xnetvn_agent_hub_wp_http_cached_user'] ?? 0 ) );
			$response->header( 'X-Xnetvn-Test-Key-Lookups', (string) $GLOBALS['xnetvn_agent_hub_wp_http_key_lookups'] );
		}
		return $response;
	}
);
