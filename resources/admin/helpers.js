/**
 * Pure helpers of the Agent Hub admin React screens.
 */
import { __ } from '@wordpress/i18n';

/**
 * Format one status fact without inventing a missing value.
 *
 * @param {any} value Status value.
 * @return {string} Unavailable, Yes, No or the value text.
 */
export function formatFact( value ) {
	if ( value === null || value === undefined || value === '' ) {
		return __( 'Unavailable', 'xnetvn-agent-hub-wp' );
	}
	if ( typeof value === 'boolean' ) {
		return value ? __( 'Yes', 'xnetvn-agent-hub-wp' ) : __( 'No', 'xnetvn-agent-hub-wp' );
	}
	return String( value );
}

/**
 * Format the next cleanup time in the browser locale with its zone.
 *
 * @param {any} value ISO timestamp or null.
 * @return {string} Localized date or Unavailable.
 */
export function formatCleanup( value ) {
	if ( value === null || value === undefined || value === '' ) {
		return __( 'Unavailable', 'xnetvn-agent-hub-wp' );
	}
	const moment = new Date( value );
	if ( Number.isNaN( moment.getTime() ) ) {
		return __( 'Unavailable', 'xnetvn-agent-hub-wp' );
	}
	return moment.toLocaleString( undefined, { timeZoneName: 'short' } );
}

/**
 * Compute the five Overview checklist item states from real status state.
 *
 * @param {Object} facts Status response object.
 * @return {Array<{id: string, done: boolean}>} The five checklist states in order.
 */
export function checklistState( facts ) {
	const data = facts && typeof facts === 'object' ? facts : {};
	const adapter = data.adapter && typeof data.adapter === 'object' ? data.adapter : {};
	return [
		{ id: 'adapter', done: adapter.supported === true },
		{ id: 'server', done: data.enabled === true },
		{ id: 'account', done: data.has_eligible_account === true },
		{ id: 'key', done: typeof data.active_key_count === 'number' && data.active_key_count > 0 },
		{ id: 'application', done: data.has_used_key === true },
	];
}

/**
 * Build the Overview connection and site fact rows.
 *
 * @param {Object} facts Status response object.
 * @return {{connection: Array<Array<any>>, site: Array<Array<any>>, cleanup: any, ready: boolean}} Overview facts.
 */
export function statusFacts( facts ) {
	const data = facts && typeof facts === 'object' ? facts : {};
	const adapter = data.adapter && typeof data.adapter === 'object' ? data.adapter : {};
	return {
		connection: [
			[ __( 'HTTPS', 'xnetvn-agent-hub-wp' ), data.https ],
			[ __( 'Transport permitted', 'xnetvn-agent-hub-wp' ), data.transport_allowed ],
			[ __( 'Adapter version', 'xnetvn-agent-hub-wp' ), adapter.version ],
		],
		site: [
			[ __( 'Registered abilities', 'xnetvn-agent-hub-wp' ), data.ability_count ],
			[ __( 'Stored keys', 'xnetvn-agent-hub-wp' ), data.key_count ],
			[ __( 'Database version', 'xnetvn-agent-hub-wp' ), data.db_version ],
		],
		cleanup: data.audit_cron_next,
		ready: data.https === true && data.transport_allowed === true,
	};
}
