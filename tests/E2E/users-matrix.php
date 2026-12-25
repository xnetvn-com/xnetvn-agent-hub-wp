<?php
/**
 * Real HTTPS users round trips with role-scoped keys.
 *
 * @package XNetVN\AgentHubWP
 */

declare(strict_types=1);

use XNetVN\AgentHubWP\Tests\E2E\McpClient;

if ( '1' !== getenv( 'XNETVN_RTL' ) ) {
	exit( 2 ); }
require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
// phpcs:disable WordPress.WP.AlternativeFunctions -- Standalone owned HTTP test client.
$xnetvn_agent_hub_wp_state  = json_decode( file_get_contents( '/work/.local/http-matrix/state.json' ), true, 64, JSON_THROW_ON_ERROR );
$xnetvn_agent_hub_wp_host   = getenv( 'wp71' === getenv( 'XNETVN_MATRIX_SITE' ) ? 'RTL_ALIAS_WP71' : 'RTL_ALIAS_WP69' );
$xnetvn_agent_hub_wp_client = new McpClient( 'https://' . $xnetvn_agent_hub_wp_host, array( $xnetvn_agent_hub_wp_host ), true );
/**
 * Send through real TLS and the installed MCP adapter.
 *
 * @param string              $kind Verified fixture key kind.
 * @param string              $method MCP method.
 * @param array<string,mixed> $params Parameters.
 * @return array<string,mixed>
 */
function xnetvn_agent_hub_wp_users_send( string $kind, string $method, array $params = array() ): array {
	global $xnetvn_agent_hub_wp_client, $xnetvn_agent_hub_wp_state;
	$params['_meta'] = array(
		'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
		'io.modelcontextprotocol/clientCapabilities' => (object) array(),
		'io.modelcontextprotocol/clientInfo'         => array(
			'name'    => 'users-acceptance',
			'version' => '1',
		),
	);
	$headers         = array(
		'MCP-Protocol-Version' => '2026-07-28',
		'Mcp-Method'           => $method,
	);
	if ( isset( $params['name'] ) ) {
		$headers['Mcp-Name'] = $params['name'];
	}
	return $xnetvn_agent_hub_wp_client->request(
		'/wp-json/xnetvn-agent-hub-wp/mcp',
		json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => $method,
				'params'  => $params,
			),
			JSON_THROW_ON_ERROR
		),
		$xnetvn_agent_hub_wp_state['keys'][ $kind ]['token'],
		$headers
	);
}
/**
 * Require successful structured data.
 *
 * @param string              $kind Key kind.
 * @param string              $tool Tool name.
 * @param array<string,mixed> $args Tool args.
 * @return array<string,mixed>
 * @throws \RuntimeException When structured content is missing.
 */
function xnetvn_agent_hub_wp_users_call( string $kind, string $tool, array $args = array() ): array {
	$res = xnetvn_agent_hub_wp_users_send(
		$kind,
		'tools/call',
		array(
			'name'      => $tool,
			'arguments' => (object) $args,
		)
	);
	if ( ! isset( $res['body']['result']['structuredContent'] ) || ! is_array( $res['body']['result']['structuredContent'] ) ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed CLI-only message.
		throw new RuntimeException( 'Users matrix missing structured content for ' . $tool );
	}
	return $res['body']['result']['structuredContent'];
}

/**
 * Require HTTP 403 without any tool result.
 *
 * @param string              $kind Key kind.
 * @param string              $tool Tool name.
 * @param array<string,mixed> $args Tool args.
 * @throws \RuntimeException When the request is not refused at the key.
 */
function xnetvn_agent_hub_wp_users_forbidden( string $kind, string $tool, array $args = array() ): void {
	$res = xnetvn_agent_hub_wp_users_send(
		$kind,
		'tools/call',
		array(
			'name'      => $tool,
			'arguments' => (object) $args,
		)
	);
	if ( 403 !== $res['status'] || isset( $res['body']['result'] ) ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed CLI-only message.
		throw new RuntimeException( 'Users matrix expected a refused administrator key for ' . $tool );
	}
}

// DelegationEligibility refuses the key of an administrator before any tool is resolved. The same
// self-profile request with the key of a contributor is the positive control of that refusal.
xnetvn_agent_hub_wp_users_forbidden( 'users_admin', 'xnetvn-list-users' );
xnetvn_agent_hub_wp_users_forbidden( 'users_admin', 'xnetvn-list-roles' );
xnetvn_agent_hub_wp_users_forbidden( 'users_admin', 'xnetvn-get-my-profile' );
$xnetvn_agent_hub_wp_me = xnetvn_agent_hub_wp_users_call( 'users_contributor', 'xnetvn-get-my-profile', array() );
if ( ( $xnetvn_agent_hub_wp_me['id'] ?? null ) !== $xnetvn_agent_hub_wp_state['users']['users_contributor'] ) {
	// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed CLI-only message.
	throw new RuntimeException( 'My profile contract failed.' ); }
// SafeMcpEnvelope keeps user administration away from every personal key; a
// removed name and an invented name give the same answer.
$xnetvn_agent_hub_wp_answers = array();
foreach ( array( 'xnetvn-list-users', 'xnetvn-list-roles', 'xnetvn-invented-removed-tool' ) as $xnetvn_agent_hub_wp_tool ) {
	$xnetvn_agent_hub_wp_answers[ $xnetvn_agent_hub_wp_tool ] = xnetvn_agent_hub_wp_users_send(
		'users_contributor',
		'tools/call',
		array(
			'name'      => $xnetvn_agent_hub_wp_tool,
			'arguments' => (object) array(),
		)
	);
}
$xnetvn_agent_hub_wp_hidden = $xnetvn_agent_hub_wp_answers['xnetvn-list-users'];
if ( 200 !== $xnetvn_agent_hub_wp_hidden['status'] || true !== ( $xnetvn_agent_hub_wp_hidden['body']['result']['isError'] ?? false ) || 'The tool is unavailable.' !== ( $xnetvn_agent_hub_wp_hidden['body']['result']['content'][0]['text'] ?? null ) ) {
	// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed CLI-only message.
	throw new RuntimeException( 'Users administration must stay unavailable.' ); }
foreach ( array( 'xnetvn-list-roles', 'xnetvn-invented-removed-tool' ) as $xnetvn_agent_hub_wp_tool ) {
	$xnetvn_agent_hub_wp_answer = $xnetvn_agent_hub_wp_answers[ $xnetvn_agent_hub_wp_tool ];
	if ( $xnetvn_agent_hub_wp_answer['status'] !== $xnetvn_agent_hub_wp_hidden['status'] || $xnetvn_agent_hub_wp_answer['body'] !== $xnetvn_agent_hub_wp_hidden['body'] ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed CLI-only message.
		throw new RuntimeException( 'A removed user tool must answer like an invented name.' ); }
}
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI-only success marker.
echo "users-matrix ok\n";
