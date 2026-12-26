/**
 * Agent Hub admin application entry (P08).
 *
 * Mounts the shared shell and the screen for the view requested on the page.
 * The shell and the Overview share one /status read per page load.
 */
import { createElement as h, createRoot, useEffect, useState } from '@wordpress/element';
import { request } from './client.js';
import { Shell } from './shell.js';
import { Overview } from './overview.js';
import { Tools } from './tools.js';
import { Help } from './help.js';

/**
 * Load the shared status once and expose it to the shell and the screen.
 *
 * @return {{status: Object, reload: Function, message: string, announce: Function}} Shared state.
 */
function useStatus() {
	const [ status, setStatus ] = useState( { loading: true, data: null, error: null } );
	const [ message, setMessage ] = useState( '' );
	const [ generation, setGeneration ] = useState( 0 );

	useEffect( () => {
		let active = true;
		setStatus( { loading: true, data: null, error: null } );
		request( '/status' ).then( data => {
			if ( active ) {
				setStatus( { loading: false, data, error: null } );
			}
		} ).catch( error => {
			if ( active ) {
				setStatus( { loading: false, data: null, error } );
			}
		} );
		return () => {
			active = false;
		};
	}, [ generation ] );

	return {
		status,
		reload: () => setGeneration( value => value + 1 ),
		message,
		announce: setMessage,
	};
}

/**
 * Render the current view inside the shared shell.
 *
 * @param {{view: string}} props View name.
 * @return {Object} Element tree.
 */
function App( { view } ) {
	const { status, reload, message, announce } = useStatus();
	let content = null;
	if ( view === 'overview' ) {
		content = h( Overview, { status, onRetry: reload, announce } );
	} else if ( view === 'tools' ) {
		content = h( Tools, { status } );
	} else if ( view === 'help' ) {
		content = h( Help, { status } );
	}
	return h( Shell, { view, status, message }, content );
}

const root = document.querySelector( '.xnetvn-agent-hub[data-view]' );
if ( root ) {
	createRoot( root ).render( h( App, { view: root.dataset.view } ) );
}
