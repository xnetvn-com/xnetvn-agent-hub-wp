<?php
/**
 * Sole facade for the separately installed official MCP Adapter.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

namespace XNetVN\AgentHubWP\Mcp;

use Closure;
use WP_Error;
use XNetVN\AgentHubWP\Abilities\Registry;
use XNetVN\AgentHubWP\Auth\HeaderExtractor;
use XNetVN\AgentHubWP\Auth\TokenParser;
use XNetVN\AgentHubWP\Bootstrap\Notice;
use XNetVN\AgentHubWP\Bootstrap\Requirements;
use XNetVN\AgentHubWP\Contracts\KeyRepository;
use XNetVN\AgentHubWP\Contracts\RequestContext;
use XNetVN\AgentHubWP\Contracts\ServiceProvider;
use XNetVN\AgentHubWP\Contracts\SiteSettings;
use XNetVN\AgentHubWP\Domain\AuthContext;
use XNetVN\AgentHubWP\Domain\Scope;
use XNetVN\AgentHubWP\Http\RouteMatcher;
use XNetVN\AgentHubWP\Policy\CapabilityMemo;

/** Validates dynamic calls at the external plugin boundary using verified 0.7 signatures. */
final class ServerGateway implements ServiceProvider {
	/** Stable server identity. */
	public const SERVER_ID = 'xnetvn-agent-hub-wp';
	/** Fixed STDIO refusal while the stored settings cannot be read. */
	private const STDIO_SETTINGS_ERROR = 'Agent Hub settings are unavailable, so the MCP server was not started. Repair the stored settings, then run this command again.';
	/** Bounded HTTP payload; media upload limits remain stricter in its pack. */
	private const MAX_INPUT_BYTES = 16777216;
	/** Runtime version reader.
	 *
	 * @var Closure():?string
	 */
	private Closure $version;
	/** Whether server creation succeeded.
	 *
	 * @var bool
	 */
	private bool $created = false;
	/** STDIO server instance for plugin STDIO boundary, or null.
	 *
	 * @var object|null
	 */
	private ?object $stdio_server = null;
	/** Adapter wire orchestrator retained for one STDIO session, or null.
	 *
	 * @var object|null
	 */
	private ?object $stdio_orchestrator = null;
	/** Retained 2025-11-25 initialize params for one STDIO session, or null.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $stdio_client_params = null;
	/**
	 * Bind the reviewed registry and current request boundary.
	 *
	 * @param Registry             $registry Authoritative definitions.
	 * @param RequestContext       $request Safe actor identity.
	 * @param SiteSettings         $settings Site policy.
	 * @param Closure|null         $version Version reader for isolated tests.
	 * @param KeyRepository|null   $keys Optional credential store for the scope hint.
	 * @param HeaderExtractor|null $headers Optional credential header reader for the scope hint.
	 * @phpstan-param Closure():?string|null $version
	 */
	public function __construct( private Registry $registry, private RequestContext $request, private SiteSettings $settings, ?Closure $version = null, private ?KeyRepository $keys = null, private ?HeaderExtractor $headers = null ) {
		$this->version = $version ?? static function (): ?string {
			return defined( 'WP_MCP_VERSION' ) && is_string( WP_MCP_VERSION ) ? WP_MCP_VERSION : null;
		};
	}
	/** Register only versioned facade hooks; other adapter servers remain unaffected. */
	public function register(): void {
		add_action( 'mcp_adapter_init', array( $this, 'create' ), 10, 1 );
		add_filter( 'mcp_adapter_tools_list', array( $this, 'tools_list' ), 10, 3 );
		add_filter( 'mcp_adapter_pre_tool_call', array( $this, 'pre_call' ), 10, 4 );
		add_filter( 'mcp_adapter_tool_call_result', array( $this, 'tool_result' ), 10, 5 );
		add_filter( 'mcp_adapter_create_default_server', array( $this, 'default_server' ) );
		add_filter( 'rest_pre_dispatch', array( $this, 'input_guard' ), 5, 3 );
		add_filter( 'rest_post_dispatch', array( $this, 'normalize_denied' ), 20, 3 );
		add_action( 'admin_init', array( $this, 'dependency_notice' ) );
		add_action( 'init', array( $this, 'wrap_stdio_command' ), 30 );
	}
	/**
	 * Read dependency status through the sole adapter boundary.
	 *
	 * @return array{version:?string,supported:bool,server_created:bool}
	 */
	public function diagnostics(): array {
		$version = ( $this->version )();
		return array(
			'version'        => $version,
			'supported'      => ! Requirements::adapter_failures( $version ),
			'server_created' => $this->created,
		);
	}
	/**
	 * Create the exact server only when the verified runtime is compatible.
	 *
	 * @param mixed $adapter Installed adapter registry, when the hook supplied one.
	 */
	public function create( mixed $adapter = null ): void {
		$failures = Requirements::adapter_failures( ( $this->version )() );
		if ( $failures || ! is_object( $adapter ) || ! is_callable( array( $adapter, 'create_server' ) ) ) {
			Notice::register(
				$failures ? $failures : array(
					array(
						'code'     => 'adapter_missing',
						'required' => 'verified MCP Adapter API',
						'actual'   => 'unavailable',
					),
				)
			);
			return;
		}
		try {
			if ( true !== $this->settings->get( 'enabled' ) ) {
				return;
			}
			$result             = call_user_func_array(
				array( $adapter, 'create_server' ),
				array(
					self::SERVER_ID,
					'xnetvn-agent-hub-wp',
					'mcp',
					'xNetVN Agent Hub WP',
					'Private WordPress abilities with user capability and delegated-key scope enforcement.',
					XNETVN_AGENT_HUB_WP_VERSION,
					array( 'WP\\MCP\\Transport\\HttpTransport' ),
					null,
					null,
					$this->tool_names(),
					array(),
					array(),
					fn(): bool => $this->admits_request(),
				)
			);
			$this->created      = ! is_wp_error( $result );
			$this->stdio_server = null;
			if ( $this->created ) {
				try {
					if ( is_callable( array( $adapter, 'get_server' ) ) ) {
						$server = call_user_func( array( $adapter, 'get_server' ), self::SERVER_ID );
						if ( is_object( $server ) && $this->owned( $server ) ) {
							$this->stdio_server = $server;
						}
					}
				} catch ( \Throwable ) {
					$this->stdio_server = null;
				}
			}
		} catch ( \Throwable ) {
			$this->created = false;
		}
	}

	/**
	 * Replace the adapter STDIO serve leaf command for this plugin's server only.
	 *
	 * Unreadable settings still register the wrapper, because the server can already
	 * exist and the adapter's own command would serve it without the refusal audit.
	 */
	public function wrap_stdio_command(): void {
		if ( ! defined( 'WP_CLI' ) || ! constant( 'WP_CLI' ) || 'stdio' !== $this->request->transport() || array() !== Requirements::adapter_failures( ( $this->version )() ) || false === $this->enabled_or_null() ) {
			return;
		}
		$wp_cli = 'WP_CLI';
		if ( ! class_exists( $wp_cli ) || ! is_callable( array( $wp_cli, 'add_command' ) ) ) {
			return;
		}
		call_user_func(
			array( $wp_cli, 'add_command' ),
			'mcp-adapter serve',
			array( $this, 'stdio_serve_command' ),
			array(
				'shortdesc' => 'Serve the xNetVN MCP server over STDIO.',
				'synopsis'  => '[--server=<server-id>]',
			)
		);
	}

	/**
	 * Serve the scoped MCP server over STDIO.
	 *
	 * ## OPTIONS
	 *
	 * [--server=<server-id>]
	 * : The ID of the MCP server to serve.
	 *
	 * @when after_wp_load
	 * @synopsis [--server=<server-id>]
	 *
	 * @param array<string, mixed> $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Named options.
	 */
	public function stdio_serve_command( array $args, array $assoc_args ): void {
		$server_id = $assoc_args['server'] ?? null;
		$server    = null;
		$enabled   = false;
		if ( self::SERVER_ID === $server_id ) {
			$enabled = $this->enabled_or_null();
			if ( null === $enabled ) {
				self::call_static( 'WP_CLI', 'error', array( self::STDIO_SETTINGS_ERROR ) );
				return;
			}
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Adapter STDIO enable filter parity.
		$stdio_enabled = (bool) apply_filters( 'mcp_adapter_enable_stdio_transport', true );
		if ( is_string( $server_id ) && self::SERVER_ID === $server_id && 'stdio' === $this->request->transport() && $stdio_enabled && $enabled && Requirements::adapter_failures( ( $this->version )() ) === array() ) {
			$adapter_class = 'WP\\MCP\\Core\\McpAdapter';
			if ( class_exists( $adapter_class ) && is_callable( array( $adapter_class, 'instance' ) ) ) {
				$registry = call_user_func( array( $adapter_class, 'instance' ) );
				if ( is_object( $registry ) && is_callable( array( $registry, 'get_server' ) ) ) {
					$candidate = call_user_func( array( $registry, 'get_server' ), $server_id );
					if ( is_object( $candidate ) && $this->owned( $candidate ) ) {
						$server = $candidate;
					}
				}
			}
		}
		if ( null === $server ) {
			$cmd_class = 'WP\\MCP\\Cli\\McpCommand';
			if ( class_exists( $cmd_class ) ) {
				$cmd = new $cmd_class();
				if ( is_callable( array( $cmd, 'serve' ) ) ) {
					call_user_func( array( $cmd, 'serve' ), $args, $assoc_args );
				}
			}
			return;
		}
		$this->stdio_server        = $server;
		$this->stdio_orchestrator  = null;
		$this->stdio_client_params = null;

		while ( true ) {
			$line = fgets( STDIN );
			if ( false === $line ) {
				break;
			}
			$line = rtrim( $line, "\r\n" );
			if ( '' === $line ) {
				continue;
			}
			try {
				$out = $this->handle_stdio_line( $line );
			} catch ( \Throwable ) {
				$out = $this->encode_stdio_response( self::call_static( $this->error_factory_class(), 'internal_error', array( null, 'Internal error' ) ) );
			}
			if ( '' === $out ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- STDIO is the protocol transport.
			fwrite( STDOUT, $out . "\n" );
			fflush( STDOUT );
		}
	}

	/**
	 * Read the stored enable choice without letting an unavailable read escape.
	 *
	 * @return bool|null Stored choice, or null when the settings cannot be read.
	 */
	private function enabled_or_null(): ?bool {
		try {
			return true === $this->settings->get( 'enabled' );
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * Handle one newline-delimited STDIO JSON-RPC message at the plugin boundary.
	 *
	 * @param string $json_input Raw JSON message line.
	 * @return string Encoded response JSON, or empty for notifications.
	 */
	public function handle_stdio_line( string $json_input ): string {
		if ( 'stdio' !== $this->request->transport() ) {
			return '';
		}
		$orchestrator = $this->stdio_orchestrator();
		if ( null === $orchestrator ) {
			return '';
		}
		$refusal = null;
		// Match adapter JsonRpcRequestDecoder MAX_DEPTH (512) so accepted deep calls still snapshot policy refusal.
		$generic = json_decode( $json_input, true, 512 );
		if ( is_array( $generic ) && ( $generic['method'] ?? null ) === 'tools/call' ) {
			$params    = is_array( $generic['params'] ?? null ) ? $generic['params'] : array();
			$tool_name = is_string( $params['name'] ?? null ) ? $params['name'] : '';
			$def       = '' !== $tool_name ? $this->registry->for_tool( $tool_name ) : null;
			if ( null !== $def && ! $this->registry->allowed( $def ) ) {
				$refusal = array(
					'tool_name' => $tool_name,
					'ability'   => $def->descriptor()->name,
					'arg_keys'  => is_array( $params['arguments'] ?? null ) ? array_keys( $params['arguments'] ) : array(),
				);
			}
		}

		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
		do_action( 'xnetvn_agent_hub_wp_stdio_call_prepare' );

		$decode_cb = array( $orchestrator, 'decode' );
		if ( ! is_callable( $decode_cb ) ) {
			return '';
		}
		try {
			$message = call_user_func( $decode_cb, $json_input );
		} catch ( \UnexpectedValueException | \RangeException $e ) {
			return $this->encode_stdio_response( self::call_static( $this->error_factory_class(), 'invalid_request', array( null, $e->getMessage() ) ) );
		} catch ( \Throwable $e ) {
			return $this->encode_stdio_response( self::call_static( $this->error_factory_class(), 'parse_error', array( null, $e->getMessage() ) ) );
		}

		$process_cb = array( $orchestrator, 'process' );
		if ( ! is_callable( $process_cb ) ) {
			return '';
		}
		$processed = call_user_func( $process_cb, $message, 'STDIO', array(), $this->stdio_client_params );
		if ( ! is_array( $processed ) || ! empty( $processed['notification'] ) ) {
			return '';
		}
		if ( is_array( $processed['initializeParams'] ?? null ) ) {
			$this->stdio_client_params = $processed['initializeParams'];
		}
		$response = $processed['response'] ?? null;
		if ( null === $response ) {
			return '';
		}
		if ( null !== $refusal ) {
			$id       = $processed['id'] ?? null;
			$response = self::call_static( $this->error_factory_class(), 'tool_not_found', array( $id, $refusal['tool_name'] ) );
			do_action( 'xnetvn_agent_hub_wp_stdio_tool_refused', $refusal['ability'], $refusal['arg_keys'] );
		}
		return $this->encode_stdio_response( $response );
	}

	/**
	 * Build or reuse the adapter protocol session for one STDIO process.
	 *
	 * @return object|null
	 */
	private function stdio_orchestrator(): ?object {
		if ( null !== $this->stdio_orchestrator ) {
			return $this->stdio_orchestrator;
		}
		if ( null === $this->stdio_server || ! is_callable( array( $this->stdio_server, 'create_transport_context' ) ) ) {
			return null;
		}
		$orch_class = 'WP\\MCP\\Transport\\Infrastructure\\McpWireOrchestrator';
		if ( ! class_exists( $orch_class ) ) {
			return null;
		}
		$context                  = call_user_func( array( $this->stdio_server, 'create_transport_context' ) );
		$orch                     = new $orch_class( $context );
		$this->stdio_orchestrator = $orch;
		return $orch;
	}

	/**
	 * Return the adapter JSON-RPC error factory name.
	 *
	 * @return string
	 */
	private function error_factory_class(): string {
		return 'WP\\MCP\\Infrastructure\\ErrorHandling\\McpErrorFactory';
	}

	/**
	 * Encode one STDIO response JSON string.
	 *
	 * @param mixed $response Response payload.
	 * @return string
	 */
	private function encode_stdio_response( mixed $response ): string {
		$json = wp_json_encode( $response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return is_string( $json ) ? $json : '{"jsonrpc":"2.0","error":{"code":-32603,"message":"Internal error"},"id":null}';
	}

	/**
	 * Call a static method by string names without static adapter symbol references.
	 *
	 * @param string            $class_name  Class name.
	 * @param string            $method_name Method name.
	 * @param array<int, mixed> $args        Call arguments.
	 * @return mixed
	 */
	private static function call_static( string $class_name, string $method_name, array $args ): mixed {
		$cb = array( $class_name, $method_name );
		if ( ! is_callable( $cb ) ) {
			return null;
		}
		return call_user_func_array( $cb, $args );
	}
	/**
	 * Admit only the verified owner of the presented key.
	 *
	 * @return bool
	 */
	private function admits_request(): bool {
		$context = $this->request->current();
		return $context instanceof AuthContext && get_current_user_id() === $context->user_id;
	}

	/**
	 * Advertise only the tool objects the current request can use.
	 *
	 * The server itself is created for every REST request so the route stays published,
	 * but the tool objects are only useful on the exact MCP route. Outside that route the
	 * list stays empty; on it the list is narrowed to the presented delegation scope. A
	 * STDIO server has no route at all and keeps the complete catalog.
	 *
	 * @return array<string>
	 */
	private function tool_names(): array {
		if ( 'http' !== $this->request->transport() ) {
			return $this->registry->names();
		}
		if ( ! RouteMatcher::is_mcp_route() ) {
			return array();
		}
		$scope = $this->scope_hint();
		return null === $scope ? $this->registry->names() : $this->registry->names_for_scope( $scope );
	}
	/**
	 * Read the delegation scope of the presented credential without authorizing it.
	 *
	 * The hint only narrows the advertised tool list, so an unknown, malformed or
	 * unauthorized credential falls back to the complete catalog. The authoritative
	 * decision stays in {@see Registry::allowed()} for every advertised tool.
	 *
	 * @return Scope|null
	 */
	private function scope_hint(): ?Scope {
		if ( null === $this->keys || null === $this->headers ) {
			return null;
		}
		$token = $this->headers->bearer();
		if ( null === $token ) {
			return null;
		}
		$parsed = TokenParser::parse( $token );
		if ( null === $parsed ) {
			return null;
		}
		$stored = $this->keys->find_by_key_id( $parsed->id );
		return null === $stored ? null : $stored->key->scope;
	}
	/** Emit a deferred diagnostic when the separate dependency is unavailable. */
	public function dependency_notice(): void {
		$failures = Requirements::adapter_failures( ( $this->version )() );
		if ( $failures ) {
			Notice::register( $failures );
		}
	}
	/**
	 * Report definite server creation status.
	 *
	 * @return bool
	 */
	public function ready(): bool {
		return $this->created;
	}
	/**
	 * Filter only this server's schema Tool records and sort by exact wire name.
	 *
	 * One advertised list round uses one request-local capability memo, so a repeated
	 * capability is checked live once for its user, capability and object. The memo never
	 * leaves this call: a later round, a tool call and every other decision path check the
	 * capability live again.
	 *
	 * @param array<mixed> $tools Tool records.
	 * @param object       $server Adapter server.
	 * @param object       $schema Selected protocol schema.
	 * @return array<mixed>
	 */
	public function tools_list( array $tools, object $server, object $schema ): array {
		if ( ! $this->owned( $server ) ) {
			return $tools;
		}
		$memo   = new CapabilityMemo();
		$result = array();
		foreach ( $tools as $tool ) {
			if ( ! is_object( $tool ) || ! is_callable( array( $tool, 'getName' ) ) ) {
				continue;
			}
			$name       = call_user_func( array( $tool, 'getName' ) );
			$definition = is_string( $name ) ? $this->registry->for_tool( $name ) : null;
			if ( null !== $definition && $this->registry->allowed( $definition, $memo ) ) {
				$result[ $name ] = $tool;
			}
		}
		ksort( $result, SORT_STRING );
		return array_values( $result );
	}
	/**
	 * Recheck scoped access immediately before a direct tool call.
	 *
	 * @param mixed  $arguments Validated arguments or prior denial.
	 * @param string $name Tool name.
	 * @param object $tool Tool object.
	 * @param object $server Adapter server.
	 * @return mixed
	 */
	public function pre_call( mixed $arguments, string $name, object $tool, object $server ): mixed {
		if ( ! $this->owned( $server ) || is_wp_error( $arguments ) ) {
			return $arguments;
		}
		$definition = $this->registry->for_tool( $name );
		if ( null === $definition || ! $this->registry->allowed( $definition ) || ! is_array( $arguments ) ) {
			do_action( 'xnetvn_agent_hub_wp_tool_denied', $definition?->descriptor()->name, is_array( $arguments ) ? array_keys( $arguments ) : array() );
			return new WP_Error( 'xnetvn_agent_hub_wp_tool_unavailable', 'The tool is unavailable.' );
		}
		do_action( 'xnetvn_agent_hub_wp_tool_started', $definition->descriptor()->name, array_keys( $arguments ) );
		return $arguments;
	}
	/**
	 * Keep the verified adapter raw-result contract and finalize safe audit metadata.
	 *
	 * @param mixed               $result Logical result.
	 * @param array<string,mixed> $arguments Arguments, values never logged.
	 * @param string              $name Tool name.
	 * @param object              $tool Adapter tool.
	 * @param object              $server Adapter server.
	 * @return mixed
	 */
	public function tool_result( mixed $result, array $arguments, string $name, object $tool, object $server ): mixed {
		if ( ! $this->owned( $server ) ) {
			return $result;
		}
		$definition = $this->registry->for_tool( $name );
		do_action( 'xnetvn_agent_hub_wp_tool_finished', null === $definition ? null : $definition->descriptor()->name, is_wp_error( $result ) ? 'error' : 'success' );
		return is_wp_error( $result ) ? \XNetVN\AgentHubWP\Abilities\ReasonMapper::sanitize( $result ) : $result;
	}
	/**
	 * Preserve the default server unless explicitly disabled by site policy.
	 *
	 * @param bool $enabled Upstream default.
	 * @return bool
	 */
	public function default_server( bool $enabled ): bool {
		try {
			return $enabled && true !== $this->settings->get( 'disable_adapter_default_server' );
		} catch ( \Throwable ) {
			return $enabled;
		}
	}
	/**
	 * Bound request bytes/depth before adapter execution without interpreting credentials.
	 *
	 * @param mixed            $result Prior dispatch result.
	 * @param \WP_REST_Server  $server REST server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public function input_guard( mixed $result, \WP_REST_Server $server, \WP_REST_Request $request ): mixed {
		if ( ! RouteMatcher::matches( $request->get_route(), true ) || null !== $result ) {
			return $result;
		}
		$body = $request->get_body() ?? '';
		if ( strlen( $body ) > self::MAX_INPUT_BYTES ) {
			return new WP_Error( 'xnetvn_agent_hub_wp_payload_limit', 'Request payload exceeds the limit.', array( 'status' => 413 ) );
		}
		if ( '' !== $body ) {
			try {
				json_decode( $body, false, 32, JSON_THROW_ON_ERROR );
			} catch ( \JsonException ) {
				return new WP_Error( 'xnetvn_agent_hub_wp_invalid_payload', 'Request payload is invalid.', array( 'status' => 400 ) );
			}
		}
		return $result;
	}
	/**
	 * Normalize hidden/unknown tool outcomes after upstream wire validation.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @param \WP_REST_Server   $server REST server.
	 * @param \WP_REST_Request  $request Request.
	 * @return \WP_REST_Response
	 */
	public function normalize_denied( \WP_REST_Response $response, \WP_REST_Server $server, \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! RouteMatcher::matches( $request->get_route(), true ) || ! in_array( $response->get_status(), array( 200, 400 ), true ) ) {
			return $response;
		}
		$body = json_decode( $request->get_body() ?? '', true, 32 );
		if ( ! is_array( $body ) || 'tools/call' !== ( $body['method'] ?? null ) || ! isset( $body['params']['name'] ) || ! is_string( $body['params']['name'] ) ) {
			return $response;
		}
		$definition = $this->registry->for_tool( $body['params']['name'] );
		if ( null === $definition || ! $this->registry->allowed( $definition ) ) {
			$data = $response->get_data();
			if ( ! is_array( $data ) ) {
				$encoded = wp_json_encode( $data );
				$data    = is_string( $encoded ) ? json_decode( $encoded, true, 32 ) : null;
			}
			if ( is_array( $data ) && isset( $data['id'] ) && ( $this->unavailable_wire_error( $data, $body['params']['name'] ) || isset( $data['result'] ) ) ) {
				$response->set_status( 200 );
				$response->set_data(
					array(
						'jsonrpc' => '2.0',
						'id'      => $data['id'],
						'result'  => ErrorMapper::unavailable(),
					)
				);
			}
		} elseif ( null !== $definition ) {
			$data = $response->get_data();
			if ( ! is_array( $data ) ) {
				$encoded = wp_json_encode( $data );
				$data    = is_string( $encoded ) ? json_decode( $encoded, true, 32 ) : null;
			}
			if ( is_array( $data ) && isset( $data['id'] ) && ! isset( $data['error'] ) && isset( $data['result'] ) && is_array( $data['result'] ) && ErrorMapper::is_adapter_invalid_input( $data['result'], $definition->descriptor()->name ) ) {
				$response->set_status( 200 );
				$response->set_data(
					array(
						'jsonrpc' => '2.0',
						'id'      => $data['id'],
						'result'  => ErrorMapper::invalid_input(),
					)
				);
			}
		}
		return $response;
	}
	/**
	 * Match only the installed adapter's translated unavailable-tool envelope.
	 *
	 * @param array<string,mixed> $data Wire response.
	 * @param string              $name Requested tool.
	 * @return bool
	 */
	private function unavailable_wire_error( array $data, string $name ): bool {
		$factory = 'WP\\MCP\\Infrastructure\\ErrorHandling\\McpErrorFactory';
		if ( ! is_callable( array( $factory, 'tool_not_found' ) ) || ! isset( $data['error'] ) || ! is_array( $data['error'] ) ) {
			return false;
		}
		try {
			$expected = call_user_func( array( $factory, 'tool_not_found' ), $data['id'], $name );
			return is_array( $expected ) && ( $expected['error']['code'] ?? null ) === ( $data['error']['code'] ?? null ) && ( $expected['error']['message'] ?? null ) === ( $data['error']['message'] ?? null );
		} catch ( \Throwable ) {
			return false;
		}
	}
	/**
	 * Identify this facade's server without importing adapter types elsewhere.
	 *
	 * @param object $server Adapter server.
	 * @return bool
	 */
	private function owned( object $server ): bool {
		return is_callable( array( $server, 'get_server_id' ) ) && self::SERVER_ID === call_user_func( array( $server, 'get_server_id' ) );
	}
}
