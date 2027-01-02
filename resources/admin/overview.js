/**
 * Overview screen: five-item checklist, endpoint copy, status facts and header diagnostic.
 */
import { createElement as h, createInterpolateElement, useEffect, useRef, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { announceMessage, config, copyReadonlyValue, isSessionError, request } from './client.js';
import { checklistState, formatCleanup, formatFact, statusFacts } from './helpers.js';
import { pageUrl, setRootBusy } from './shell.js';

/** Copy for the five checklist items with their real state. */
const CHECKLIST = {
	adapter: {
		title: __( 'MCP Adapter', 'xnetvn-agent-hub-wp' ),
		open: __( 'Install a supported MCP Adapter for this site.', 'xnetvn-agent-hub-wp' ),
		done: __( 'The MCP Adapter is installed and supported.', 'xnetvn-agent-hub-wp' ),
	},
	server: {
		title: __( 'Server switch', 'xnetvn-agent-hub-wp' ),
		open: __( 'Enable the MCP endpoint in Settings.', 'xnetvn-agent-hub-wp' ),
		done: __( 'The MCP endpoint is enabled.', 'xnetvn-agent-hub-wp' ),
	},
	account: {
		title: __( 'Editor account', 'xnetvn-agent-hub-wp' ),
		open: __( 'An account with fewer permissions can hold a key. Find it in the <a>Users list</a>, then sign in with that account and create the key on its own profile page.', 'xnetvn-agent-hub-wp' ),
		done: __( 'An account with fewer permissions can hold a key. Find it in the <a>Users list</a>, then sign in with that account and create the key on its own profile page.', 'xnetvn-agent-hub-wp' ),
	},
	key: {
		title: __( 'Key', 'xnetvn-agent-hub-wp' ),
		open: __( 'On the profile page of an account with fewer permissions, create a key. It then appears on the <a>Keys</a> page.', 'xnetvn-agent-hub-wp' ),
		done: __( 'An active key exists. Manage keys on the <a>Keys</a> page.', 'xnetvn-agent-hub-wp' ),
	},
	application: {
		title: __( 'Application', 'xnetvn-agent-hub-wp' ),
		open: __( 'Connect an application and read the <a>Help</a> page.', 'xnetvn-agent-hub-wp' ),
		done: __( 'An active key has been used. Read the <a>Help</a> page.', 'xnetvn-agent-hub-wp' ),
	},
};

/** Link targets used by the whole-sentence checklist strings; the Users list is empty without the capability. */
const CHECKLIST_LINKS = {
	account: typeof config.usersUrl === 'string' ? config.usersUrl : '',
	key: pageUrl( 'keys' ),
	application: pageUrl( 'help' ),
};

/**
 * Return one checklist item with its state label and safe link.
 *
 * @param {{id: string, done: boolean}} state Checklist state.
 * @return {Object} List item element.
 */
function checklistItem( state ) {
	const copy = CHECKLIST[ state.id ];
	const label = state.done
		? __( 'Done', 'xnetvn-agent-hub-wp' )
		: __( 'Open', 'xnetvn-agent-hub-wp' );
	const text = state.done ? copy.done : copy.open;
	const target = CHECKLIST_LINKS[ state.id ];
	// Without a target the marked words stay plain text, so no raw tag is shown.
	const description = text.includes( '<a>' )
		? createInterpolateElement( text, { a: target ? h( 'a', { href: target } ) : h( 'span' ) } )
		: text;
	const children = [
		h( 'span', { key: 'state', className: 'xnetvn-step-state' }, label ),
		' ',
		h( 'strong', { key: 'title' }, copy.title ),
		' ',
		h( 'span', { key: 'description' }, description ),
	];
	return h(
		'li',
		{
			key: state.id,
			'data-checklist-item': state.id,
			'data-state': state.done ? 'done' : 'open',
		},
		children
	);
}

/**
 * Render one definition list from label and value pairs.
 *
 * @param {string} attribute Data attribute name.
 * @param {Array<Array<any>>} rows Label and value pairs.
 * @return {Object} Definition list element.
 */
function factList( attribute, rows ) {
	const children = [];
	rows.forEach( ( [ label, value ], index ) => {
		children.push( h( 'dt', { key: `dt-${ index }` }, label ) );
		children.push( h( 'dd', { key: `dd-${ index }` }, formatFact( value ) ) );
	} );
	return h( 'dl', { [ attribute ]: '' }, children );
}

/**
 * Render the Overview view.
 *
 * @param {{status: Object, onRetry: Function, announce: Function}} props Overview props.
 * @return {Object} Element tree.
 */
export function Overview( { status, onRetry, announce } ) {
	const endpointInput = useRef( null );
	const [ headerPending, setHeaderPending ] = useState( false );
	const [ headerText, setHeaderText ] = useState( '' );
	useEffect( () => {
		setRootBusy( 'overview', status.loading );
	}, [ status.loading ] );
	const data = status.data && typeof status.data === 'object' ? status.data : null;
	const derived = statusFacts( data );
	const items = checklistState( data );
	const empty = ! status.loading && ! status.error && data === null;
	const endpoint = typeof config.endpoint === 'string' ? config.endpoint : '';
	const errorText = status.error
		? ( isSessionError( status.error )
			? __( 'Your session may have expired. Reload the page and log in again.', 'xnetvn-agent-hub-wp' )
			: __( 'The operation could not complete. Check the fields and your permissions. Refresh the page if your session has expired.', 'xnetvn-agent-hub-wp' ) )
		: '';

	const checkHeader = () => {
		if ( headerPending ) {
			return;
		}
		setHeaderPending( true );
		request( '/diagnostics/auth-header', { headers: { Authorization: 'Bearer redacted' } } )
			.then( result => {
				const message = result && ( result.authorization_present || result.redirect_authorization_present )
					? __( 'Authorization header received by this host.', 'xnetvn-agent-hub-wp' )
					: __( 'Authorization header was not received. Check your web server or proxy configuration.', 'xnetvn-agent-hub-wp' );
				setHeaderText( message );
				announceMessage( announce, message );
			} )
			.catch( () => {
				announceMessage( announce, __( 'The operation could not complete. Check the fields and your permissions. Refresh the page if your session has expired.', 'xnetvn-agent-hub-wp' ) );
			} )
			.finally( () => setHeaderPending( false ) );
	};

	const siteRows = derived.site.concat( [ [ __( 'Next audit cleanup', 'xnetvn-agent-hub-wp' ), formatCleanup( derived.cleanup ) ] ] );

	return h(
		'div',
		{ className: 'xnetvn-overview' },
		h(
			'p',
			{
				className: 'xnetvn-loading',
				'data-loading': '',
				role: 'status',
				'aria-live': 'polite',
				hidden: ! status.loading,
			},
			__( 'Loading…', 'xnetvn-agent-hub-wp' )
		),
		h(
			'div',
			{
				className: 'xnetvn-error',
				'data-error': '',
				role: 'alert',
				hidden: ! status.error,
			},
			h( 'p', { 'data-error-text': '' }, errorText ),
			h(
				Button,
				{
					type: 'button',
					className: 'button',
					'data-retry': '',
					disabled: status.loading,
					onClick: onRetry,
				},
				__( 'Try again', 'xnetvn-agent-hub-wp' )
			)
		),
		h(
			'p',
			{ className: 'xnetvn-empty', 'data-empty': '', hidden: ! empty },
			__( 'No status data available.', 'xnetvn-agent-hub-wp' )
		),
		h( 'h2', null, __( 'Getting started', 'xnetvn-agent-hub-wp' ) ),
		h(
			'ol',
			{ className: 'xnetvn-steps', 'data-getting-started': '' },
			items.map( checklistItem )
		),
		h(
			'p',
			{ className: 'xnetvn-endpoint-field' },
			h( 'label', { htmlFor: 'xnetvn-endpoint' }, __( 'MCP endpoint', 'xnetvn-agent-hub-wp' ) ),
			h( 'input', {
				id: 'xnetvn-endpoint',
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
					onClick: () => copyReadonlyValue( endpointInput.current, announce ),
				},
				__( 'Copy endpoint', 'xnetvn-agent-hub-wp' )
			)
		),
		h(
			'div',
			{ 'data-status': '' },
			h( 'h2', null, __( 'Connection', 'xnetvn-agent-hub-wp' ) ),
			factList( 'data-status-connection', derived.connection ),
			h(
				'p',
				{ 'data-connection-help': '', hidden: derived.ready && ! status.error },
				h( 'a', { href: pageUrl( 'help' ) }, __( 'Read the connection help', 'xnetvn-agent-hub-wp' ) )
			),
			h( 'h2', null, __( 'Site', 'xnetvn-agent-hub-wp' ) ),
			factList( 'data-status-site', siteRows )
		),
		h(
			'p',
			null,
			h(
				Button,
				{
					type: 'button',
					className: 'button',
					'data-check-header': '',
					disabled: headerPending,
					onClick: checkHeader,
				},
				__( 'Check Authorization header', 'xnetvn-agent-hub-wp' )
			)
		),
		h( 'p', { 'data-header-result': '' }, headerText )
	);
}
