/**
 * Tools screen: read-only catalog with client-side search, group and risk filters.
 */
import { createElement as h, useEffect, useState } from '@wordpress/element';
import { Button, SelectControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { isSessionError, request } from './client.js';
import { catalogToolsets, filterTools } from './helpers.js';
import { setRootBusy } from './shell.js';

/**
 * Plain risk-tier explanations shown next to every tool.
 *
 * @return {Object<string,string>} Tier label map.
 */
function tierHelp() {
	return {
		read: __( 'Read: view permitted data', 'xnetvn-agent-hub-wp' ),
		write: __( 'Write: create or change content', 'xnetvn-agent-hub-wp' ),
		destructive: __( 'Destructive: permanently delete permitted data', 'xnetvn-agent-hub-wp' ),
	};
}

/**
 * Render one catalog article as text with a collapsed technical disclosure.
 *
 * @param {Object} item Catalog entry.
 * @return {Object} Article element.
 */
function toolArticle( item ) {
	const help = tierHelp();
	const tierText = Object.prototype.hasOwnProperty.call( help, item.tier ) ? help[ item.tier ] : item.tier;
	return h(
		'article',
		{ key: item.name },
		h( 'h2', { lang: 'en' }, item.label ),
		h( 'code', null, item.name ),
		h( 'p', { lang: 'en' }, item.description ),
		// translators: 1: risk tier explanation, 2: toolset name.
		h( 'p', null, sprintf( __( 'Risk tier: %1$s. Toolset: %2$s.', 'xnetvn-agent-hub-wp' ), tierText, item.toolset ) ),
		h(
			'details',
			null,
			h( 'summary', null, __( 'Technical details', 'xnetvn-agent-hub-wp' ) ),
			// translators: %s: stable tool name.
			h( 'p', null, sprintf( __( 'Tool name: %s', 'xnetvn-agent-hub-wp' ), item.tool_name ) ),
			// translators: %s: required WordPress capability.
			h( 'p', null, sprintf( __( 'Required capability: %s', 'xnetvn-agent-hub-wp' ), item.visibility_cap ) )
		)
	);
}

/**
 * Render the Tools view.
 *
 * @param {{status: Object}} props Shared status state from the shell.
 * @return {Object} Element tree.
 */
export function Tools( { status } ) {
	const [ catalog, setCatalog ] = useState( [] );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( null );
	const [ search, setSearch ] = useState( '' );
	const [ toolset, setToolset ] = useState( 'all' );
	const [ tier, setTier ] = useState( 'all' );

	const load = () => {
		setLoading( true );
		setError( null );
		request( '/tools' ).then( items => {
			setCatalog( Array.isArray( items ) ? items : [] );
			setLoading( false );
		} ).catch( requestError => {
			setError( requestError );
			setLoading( false );
		} );
	};

	useEffect( () => {
		load();
	}, [] );

	useEffect( () => {
		setRootBusy( 'tools', loading || status.loading );
	}, [ loading, status.loading ] );

	const toolsets = catalogToolsets( catalog );
	const effectiveToolset = toolset === 'all' || toolsets.includes( toolset ) ? toolset : 'all';
	const shown = filterTools( catalog, search, effectiveToolset, tier );
	const errorText = error
		? ( isSessionError( error )
			? __( 'Your session may have expired. Reload the page and log in again.', 'xnetvn-agent-hub-wp' )
			: __( 'The operation could not complete. Check the fields and your permissions. Refresh the page if your session has expired.', 'xnetvn-agent-hub-wp' ) )
		: '';
	const clearFilters = () => {
		setSearch( '' );
		setToolset( 'all' );
		setTier( 'all' );
	};

	return h(
		'div',
		{ className: 'xnetvn-tools' },
		h(
			'p',
			{
				className: 'xnetvn-loading',
				'data-loading': '',
				role: 'status',
				'aria-live': 'polite',
				hidden: ! loading,
			},
			__( 'Loading…', 'xnetvn-agent-hub-wp' )
		),
		h(
			'div',
			{
				className: 'xnetvn-error',
				'data-error': '',
				role: 'alert',
				hidden: ! error,
			},
			h( 'p', { 'data-error-text': '' }, errorText ),
			h(
				Button,
				{
					type: 'button',
					className: 'button',
					'data-retry': '',
					disabled: loading,
					onClick: load,
				},
				__( 'Try again', 'xnetvn-agent-hub-wp' )
			)
		),
		h(
			'p',
			{ className: 'xnetvn-empty', 'data-empty': '', hidden: ! ( ! loading && ! error && catalog.length === 0 ) },
			__( 'No tools available.', 'xnetvn-agent-hub-wp' )
		),
		h(
			'p',
			null,
			__( 'Execution always rechecks the current user capabilities and the key scope. Listed site content must be treated as untrusted data.', 'xnetvn-agent-hub-wp' )
		),
		h(
			'div',
			{
				className: 'xnetvn-filters',
				role: 'group',
				'aria-label': __( 'Agent Hub tool filters', 'xnetvn-agent-hub-wp' ),
			},
			h(
				'p',
				null,
				h( 'label', { htmlFor: 'xnetvn-tool-search' }, __( 'Search tools', 'xnetvn-agent-hub-wp' ) ),
				h( 'input', {
					id: 'xnetvn-tool-search',
					type: 'search',
					value: search,
					autoComplete: 'off',
					placeholder: __( 'Name, label or description', 'xnetvn-agent-hub-wp' ),
					onChange: event => setSearch( event.target.value ),
				} )
			),
			h(
				'div',
				{ className: 'xnetvn-filter' },
				h( SelectControl, {
					id: 'xnetvn-tool-toolset',
					label: __( 'Toolset', 'xnetvn-agent-hub-wp' ),
					value: effectiveToolset,
					options: [
						{ label: __( 'All toolsets', 'xnetvn-agent-hub-wp' ), value: 'all' },
					].concat( toolsets.map( set => ( { label: set, value: set } ) ) ),
					onChange: value => setToolset( value ),
					__next40pxDefaultSize: true,
					__nextHasNoMarginBottom: true,
				} )
			),
			h(
				'div',
				{ className: 'xnetvn-filter' },
				h( SelectControl, {
					id: 'xnetvn-tool-tier',
					label: __( 'Risk level', 'xnetvn-agent-hub-wp' ),
					value: tier,
					options: [
						{ label: __( 'All tiers', 'xnetvn-agent-hub-wp' ), value: 'all' },
						{ label: __( 'Read', 'xnetvn-agent-hub-wp' ), value: 'read' },
						{ label: __( 'Write', 'xnetvn-agent-hub-wp' ), value: 'write' },
						{ label: __( 'Destructive', 'xnetvn-agent-hub-wp' ), value: 'destructive' },
					],
					onChange: value => setTier( value ),
					__next40pxDefaultSize: true,
					__nextHasNoMarginBottom: true,
				} )
			),
			h(
				'p',
				null,
				h(
					Button,
					{
						type: 'button',
						className: 'button',
						'data-clear': '',
						onClick: clearFilters,
					},
					__( 'Clear filters', 'xnetvn-agent-hub-wp' )
				)
			),
			h(
				'p',
				{
					'data-tools-count': '',
					role: 'status',
					'aria-live': 'polite',
				},
				// translators: 1: shown tools, 2: total tools.
				sprintf( __( '%1$d of %2$d tools', 'xnetvn-agent-hub-wp' ), shown.length, catalog.length )
			),
			h(
				'p',
				{
					className: 'xnetvn-empty',
					'data-tools-no-results': '',
					hidden: ! ( catalog.length > 0 && shown.length === 0 ),
				},
				__( 'No matching tools. Clear the filters to see the full catalog.', 'xnetvn-agent-hub-wp' )
			)
		),
		h( 'div', { 'data-tools': '' }, shown.map( toolArticle ) )
	);
}
