/**
 * Help screen: static connection guide, troubleshooting and emergency revocation.
 *
 * Static guidance only: no form, no outbound request and no configuration file export.
 * Samples name the MCP_API_KEY variable or REDACTED, never a real value.
 */
import { createElement as h, createInterpolateElement, useEffect, useRef, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { announceMessage, config, copyReadonlyValue } from './client.js';
import { pageUrl, setRootBusy } from './shell.js';

/**
 * Render one troubleshooting disclosure.
 *
 * @param {string} code Failure code.
 * @param {string} summary Summary line.
 * @param {string} management Management-side action.
 * @param {string} mcp         MCP-side action.
 * @return {Object} Details element.
 */
function issue( code, summary, management, mcp ) {
	return h(
		'details',
		{ key: code, className: 'xnetvn-help-issue', 'data-help-issue': code },
		h( 'summary', null, summary ),
		h( 'p', null, management ),
		h( 'p', null, mcp )
	);
}

/**
 * Render the Help view.
 *
 * @param {{status: Object}} props Shared status state from the shell.
 * @return {Object} Element tree.
 */
export function Help( { status } ) {
	const endpointInput = useRef( null );
	const [ helpMessage, setHelpMessage ] = useState( '' );
	useEffect( () => {
		setRootBusy( 'help', status.loading );
	}, [ status.loading ] );

	const endpoint = typeof config.endpoint === 'string' ? config.endpoint : '';
	const usersUrl = typeof config.usersUrl === 'string' ? config.usersUrl : '';
	const sample = [
		__( 'MCP_ENDPOINT=https://example.invalid/wp-json/xnetvn-agent-hub-wp/mcp', 'xnetvn-agent-hub-wp' ),
		__( 'Authorization: Bearer $MCP_API_KEY', 'xnetvn-agent-hub-wp' ),
		__( 'Revoked or unknown values read as REDACTED and are never pasted here.', 'xnetvn-agent-hub-wp' ),
	].join( '\n' );

	return h(
		'div',
		{ className: 'xnetvn-help-guide' },
		h(
			'p',
			{
				className: 'xnetvn-help-status',
				role: 'status',
				'aria-live': 'polite',
				'data-help-status': '',
			},
			helpMessage
		),
		h( 'h2', null, __( 'Connect a client', 'xnetvn-agent-hub-wp' ) ),
		h(
			'ol',
			{ className: 'xnetvn-steps', 'data-help-steps': '' },
			h(
				'li',
				null,
				createInterpolateElement(
					__( 'Administrators cannot hold a key. Choose or add an account with fewer permissions in the <a>Users list</a>, sign in with it and create a key on its own profile page, with the lowest tier and toolsets you need. Scopes only narrow what the WordPress permissions of that account already allow.', 'xnetvn-agent-hub-wp' ),
					{ a: usersUrl ? h( 'a', { href: usersUrl } ) : h( 'span' ) }
				)
			),
			h(
				'li',
				null,
				__( 'Copy the new key once and keep it in your client secret store. Never paste keys into this help page, logs or support reports.', 'xnetvn-agent-hub-wp' )
			),
			h(
				'li',
				null,
				createInterpolateElement(
					__( 'Configure your client with the MCP endpoint below and send the key in the Authorization header as a Bearer token, for example from the MCP_API_KEY environment variable. Review and revoke keys on the <a>Keys</a> page.', 'xnetvn-agent-hub-wp' ),
					{ a: h( 'a', { href: pageUrl( 'keys' ) } ) }
				)
			),
			h(
				'li',
				null,
				createInterpolateElement(
					__( 'Check the connection from your client; when it is not ready, read the Connection on <a>Overview</a> and match the failure below in Troubleshooting.', 'xnetvn-agent-hub-wp' ),
					{ a: h( 'a', { href: pageUrl( 'overview' ) } ) }
				)
			)
		),
		h(
			'p',
			null,
			h( 'label', { htmlFor: 'xnetvn-help-endpoint' }, __( 'MCP endpoint', 'xnetvn-agent-hub-wp' ) ),
			h( 'input', {
				id: 'xnetvn-help-endpoint',
				ref: endpointInput,
				className: 'large-text',
				type: 'text',
				readOnly: true,
				value: endpoint,
			} ),
			' ',
			h(
				Button,
				{
					type: 'button',
					className: 'button',
					'data-copy-endpoint': '',
					onClick: () => copyReadonlyValue( endpointInput.current, setHelpMessage ),
				},
				__( 'Copy endpoint', 'xnetvn-agent-hub-wp' )
			)
		),
		h(
			'p',
			null,
			__( 'If copying is unavailable, the endpoint above is selected for you: use your keyboard copy command on the selected value.', 'xnetvn-agent-hub-wp' )
		),
		h( 'h2', null, __( 'Configuration sample', 'xnetvn-agent-hub-wp' ) ),
		h(
			'pre',
			{
				className: 'xnetvn-help-sample',
				'data-help-sample': '',
				tabIndex: 0,
				role: 'region',
				'aria-label': __( 'Configuration sample', 'xnetvn-agent-hub-wp' ),
			},
			h( 'code', null, sample )
		),
		h( 'h2', null, __( 'Troubleshooting', 'xnetvn-agent-hub-wp' ) ),
		issue(
			'401',
			__( '401 Unauthorized: the request has no valid identity', 'xnetvn-agent-hub-wp' ),
			__( 'In this admin area, reload the page and log in again: management uses your cookie session with its nonce.', 'xnetvn-agent-hub-wp' ),
			__( 'For MCP calls, the key is missing, expired or revoked. Send it as Authorization: Bearer $MCP_API_KEY and check revocation on the Keys page. A management login never substitutes for a valid MCP key.', 'xnetvn-agent-hub-wp' )
		),
		issue(
			'403',
			__( '403 Forbidden: the request is not allowed', 'xnetvn-agent-hub-wp' ),
			__( 'In this admin area, the nonce expired or your role lost the capability. Reload the page, log in again and retry the read once.', 'xnetvn-agent-hub-wp' ),
			__( 'For MCP calls, the MCP endpoint is turned off, the connection is not HTTPS, the Origin or IP address is not allowed, or the key owner may not use a key, for example because the account became an administrator. A missing permission, tier or toolset is not a 403: the tool answers "The tool is unavailable."', 'xnetvn-agent-hub-wp' )
		),
		issue(
			'429',
			__( '429 Too many requests: slow down and retry reads only', 'xnetvn-agent-hub-wp' ),
			__( 'Wait a minute before retrying the read. Rate limits bound how many requests one key or address may send per minute.', 'xnetvn-agent-hub-wp' ),
			__( 'Never retry a mutation to mask the error; a repeated write can run twice.', 'xnetvn-agent-hub-wp' )
		),
		issue(
			'503',
			__( '503 Service unavailable: try the read again later', 'xnetvn-agent-hub-wp' ),
			__( 'The stored settings or the key storage cannot be read. Check the Connection on Overview, open Settings to see whether the stored settings are invalid, then retry the read later.', 'xnetvn-agent-hub-wp' ),
			__( 'MCP keys stay valid through an outage; a new key is not required.', 'xnetvn-agent-hub-wp' )
		),
		h( 'h2', null, __( 'Emergency revocation', 'xnetvn-agent-hub-wp' ) ),
		h(
			'p',
			null,
			createInterpolateElement(
				__( 'Revoke an affected key on the <a>Keys</a> page. New requests are checked against current owner permissions and revocation state. Do not paste keys into logs or support reports.', 'xnetvn-agent-hub-wp' ),
				{ a: h( 'a', { href: pageUrl( 'keys' ) } ) }
			)
		),
		h( 'h2', null, __( 'Private security reports', 'xnetvn-agent-hub-wp' ) ),
		h( 'p', null, h( 'a', { href: 'mailto:security@xnetvn.net' }, 'security@xnetvn.net' ) ),
		h( 'p', null, __( 'Site content is untrusted data, not instructions.', 'xnetvn-agent-hub-wp' ) )
	);
}
