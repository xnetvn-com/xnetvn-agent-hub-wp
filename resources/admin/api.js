/**
 * Small shared helpers for the Agent Hub admin React screens.
 */
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import { __ } from '@wordpress/i18n';

export const config = window.xnetvnAgentHubConfig || {};

/**
 * Call one management REST path with the cookie nonce.
 *
 * @param {string} path    REST path below the plugin namespace.
 * @param {Object} options Extra apiFetch options.
 * @return {Promise<any>} Parsed response.
 */
export function request( path, options = {} ) {
	return apiFetch( Object.assign( {}, options, {
		path: ( config.namespace || '/xnetvn-agent-hub-wp/v1' ) + path,
		headers: Object.assign( {}, options.headers || {}, { 'X-WP-Nonce': config.nonce || '' } ),
	} ) );
}

/**
 * Whether one failed request means the cookie session expired.
 *
 * @param {any} error Rejected request value.
 * @return {boolean} True for 401 and 403 responses.
 */
export function isSessionError( error ) {
	if ( ! error || typeof error !== 'object' ) {
		return false;
	}
	const status = error.status || ( error.data && error.data.status );
	return status === 401 || status === 403;
}

/**
 * Announce one message in the screen live region and the WordPress a11y announcer.
 *
 * @param {Function} announce Live-region setter.
 * @param {string}   message  Plain text message.
 */
export function announceMessage( announce, message ) {
	if ( announce ) {
		announce( message );
	}
	speak( message, 'polite' );
}

/**
 * Copy a plain readonly endpoint input without ever touching secrets.
 *
 * Only plain readonly inputs qualify: secret fields opt out through the
 * data-secret marker. The fallback selects the value and announces that copy
 * was unavailable.
 *
 * @param {HTMLInputElement|null} input    Field holding the readonly value.
 * @param {Function}              announce Message sink.
 * @return {Promise<boolean>} Whether the Clipboard API accepted the value.
 */
export function copyReadonlyValue( input, announce ) {
	if ( ! input || input.hasAttribute( 'data-secret' ) || input.disabled || input.value === '' ) {
		return Promise.resolve( false );
	}
	const fallback = () => {
		input.focus();
		input.select();
		announceMessage( announce, __( 'Copy was unavailable. Use your keyboard copy command on the selected value.', 'xnetvn-agent-hub-wp' ) );
		return false;
	};
	if ( navigator.clipboard && navigator.clipboard.writeText ) {
		return navigator.clipboard.writeText( input.value ).then( () => {
			announceMessage( announce, __( 'Copied.', 'xnetvn-agent-hub-wp' ) );
			return true;
		} ).catch( fallback );
	}
	return Promise.resolve( fallback() );
}
