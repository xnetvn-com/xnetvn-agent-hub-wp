/**
 * Agent Hub admin application entry (P08 seed; the React shell arrives in step 3).
 */
import { createElement } from '@wordpress/element';

const mount = document.querySelector( '.xnetvn-agent-hub[data-view]' );
if ( mount ) {
	mount.appendChild( createElement( 'p', { className: 'xnetvn-status' } ) );
}
