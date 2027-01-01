/**
 * Shared shell of the Agent Hub admin React screens.
 *
 * Renders one title, the server state line and the horizontal section navigation.
 */
import { createElement as h } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { config } from './client.js';

/** Base admin URL with one trailing slash. */
export function adminBase() {
	const base = typeof config.adminUrl === 'string' && config.adminUrl !== '' ? config.adminUrl : '/wp-admin/';
	return base.endsWith( '/' ) ? base : `${ base }/`;
}

/**
 * Build one plugin page URL.
 *
 * @param {string} slug Page slug without the plugin prefix for overview.
 * @return {string} Full admin URL.
 */
export function pageUrl( slug ) {
	const page = slug === 'overview' ? 'xnetvn-agent-hub-wp' : `xnetvn-agent-hub-wp-${ slug }`;
	return `${ adminBase() }admin.php?page=${ page }`;
}

/** Build the profile URL. */
export function profileUrl() {
	return `${ adminBase() }profile.php`;
}

/**
 * The six shell sections in display order.
 *
 * @return {Array<{view: string, title: string, url: string}>} Sections.
 */
export function sectionItems() {
	return [
		{ view: 'overview', title: __( 'Overview', 'xnetvn-agent-hub-wp' ) },
		{ view: 'keys', title: __( 'Keys', 'xnetvn-agent-hub-wp' ) },
		{ view: 'activity', title: __( 'Activity', 'xnetvn-agent-hub-wp' ) },
		{ view: 'tools', title: __( 'Tools', 'xnetvn-agent-hub-wp' ) },
		{ view: 'settings', title: __( 'Settings', 'xnetvn-agent-hub-wp' ) },
		{ view: 'help', title: __( 'Help', 'xnetvn-agent-hub-wp' ) },
	].map( item => Object.assign( {}, item, { url: pageUrl( item.view ) } ) );
}

/**
 * Return the title of one view.
 *
 * @param {string} view View name.
 * @return {string} Translated title.
 */
export function viewTitle( view ) {
	const section = sectionItems().find( item => item.view === view );
	return section ? section.title : __( 'Agent Hub', 'xnetvn-agent-hub-wp' );
}

/**
 * Describe the current server state from the shared status read.
 *
 * @param {{loading: boolean, data: any, error: any}} status Shared status state.
 * @return {string} Plain sentence naming the state.
 */
function serverStateText( status ) {
	if ( status.loading ) {
		return __( 'Checking the server state…', 'xnetvn-agent-hub-wp' );
	}
	if ( status.error || ! status.data || typeof status.data !== 'object' ) {
		return __( 'Server state unavailable.', 'xnetvn-agent-hub-wp' );
	}
	if ( status.data.enabled === true ) {
		return __( 'Server is enabled.', 'xnetvn-agent-hub-wp' );
	}
	if ( status.data.enabled === false ) {
		return __( 'Server is disabled.', 'xnetvn-agent-hub-wp' );
	}
	return __( 'Server state unavailable.', 'xnetvn-agent-hub-wp' );
}

/**
 * Mark the mounted view root busy or settled.
 *
 * @param {string}  view View name.
 * @param {boolean} busy Busy flag.
 */
export function setRootBusy( view, busy ) {
	const root = document.querySelector( `.xnetvn-agent-hub[data-view="${ view }"]` );
	if ( root ) {
		root.setAttribute( 'aria-busy', busy ? 'true' : 'false' );
	}
}

/**
 * Render the shell with the view content below the section navigation.
 *
 * @param {{view: string, status: Object, message: string, children: any}} props Shell props.
 * @return {Object} Element tree.
 */
export function Shell( { view, status, message, children } ) {
	const sections = sectionItems();
	return h(
		'div',
		{ className: 'xnetvn-shell' },
		h( 'h1', null, viewTitle( view ) ),
		h( 'p', { className: 'xnetvn-server-state', 'data-server-state': '', role: 'status' }, serverStateText( status ) ),
		h(
			'nav',
			{
				className: 'xnetvn-tabs',
				'aria-label': __( 'Agent Hub sections', 'xnetvn-agent-hub-wp' ),
			},
			sections.map( section => h(
				'a',
				{
					key: section.view,
					className: 'xnetvn-tab',
					href: section.url,
					'aria-current': section.view === view ? 'page' : undefined,
				},
				section.title
			) )
		),
		h( 'p', { className: 'xnetvn-status', role: 'status', 'aria-live': 'polite' }, message ),
		children
	);
}
