/**
 * Shared shell of the Agent Hub admin React screens.
 *
 * Renders one title, the server state line and the horizontal tab bar.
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
 * The six shell tabs in display order.
 *
 * @return {Array<{view: string, title: string, url: string}>} Tabs.
 */
export function tabItems() {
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
	const tab = tabItems().find( item => item.view === view );
	return tab ? tab.title : __( 'Agent Hub', 'xnetvn-agent-hub-wp' );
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
 * Render the shell with the view content below the tab bar.
 *
 * @param {{view: string, status: Object, message: string, children: any}} props Shell props.
 * @return {Object} Element tree.
 */
export function Shell( { view, status, message, children } ) {
	const tabs = tabItems();
	return h(
		'div',
		{ className: 'xnetvn-shell' },
		h( 'h1', null, viewTitle( view ) ),
		h( 'p', { className: 'xnetvn-server-state', 'data-server-state': '' }, serverStateText( status ) ),
		h(
			'nav',
			{
				className: 'xnetvn-tabs',
				role: 'tablist',
				'aria-label': __( 'Agent Hub sections', 'xnetvn-agent-hub-wp' ),
			},
			tabs.map( tab => h(
				'a',
				{
					key: tab.view,
					className: 'xnetvn-tab',
					role: 'tab',
					href: tab.url,
					'aria-selected': tab.view === view ? 'true' : 'false',
					'aria-current': tab.view === view ? 'page' : undefined,
				},
				tab.title
			) )
		),
		h( 'p', { className: 'xnetvn-status', role: 'status', 'aria-live': 'polite' }, message ),
		children
	);
}
