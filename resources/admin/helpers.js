/**
 * Helpers of the Agent Hub admin React screens without state or requests.
 */
import { createElement as h } from '@wordpress/element';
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
 * Check one catalog entry against a trimmed lowercase query.
 *
 * The query is a plain substring over the stable text fields, never a regular
 * expression, so catalog text cannot become code.
 *
 * @param {Object} item  Catalog entry.
 * @param {string} query Trimmed lowercase search text.
 * @return {boolean} Whether the entry matches.
 */
export function matchesQuery( item, query ) {
	if ( query === '' ) {
		return true;
	}
	return [ item.name, item.tool_name, item.label, item.description ]
		.some( field => typeof field === 'string' && field.toLowerCase().includes( query ) );
}

/**
 * Filter and sort the in-memory tool catalog without any request.
 *
 * @param {Array<Object>} catalog  Tool metadata.
 * @param {string}        search   Search text.
 * @param {string}        toolset  Toolset filter value.
 * @param {string}        tier     Risk tier filter value.
 * @return {Array<Object>} Matching tools sorted by name.
 */
export function filterTools( catalog, search, toolset, tier ) {
	const query = typeof search === 'string' ? search.trim().toLowerCase() : '';
	return ( Array.isArray( catalog ) ? catalog : [] )
		.filter( item => item
			&& ( toolset === 'all' || item.toolset === toolset )
			&& ( tier === 'all' || item.tier === tier )
			&& matchesQuery( item, query ) )
		.sort( ( left, right ) => String( left.name ).localeCompare( String( right.name ) ) );
}

/**
 * Return the unique toolsets of a catalog in stable order.
 *
 * @param {Array<Object>} catalog Tool metadata.
 * @return {Array<string>} Sorted toolset values.
 */
export function catalogToolsets( catalog ) {
	const sets = new Set();
	( Array.isArray( catalog ) ? catalog : [] ).forEach( item => {
		if ( item && typeof item.toolset === 'string' && item.toolset !== '' ) {
			sets.add( item.toolset );
		}
	} );
	return Array.from( sets ).sort();
}

/**
 * Normalize one owner id filter value to digits only.
 *
 * @param {any} value Raw input value.
 * @return {string} Positive integer string, or an empty string when malformed.
 */
export function ownerFilterValue( value ) {
	const trimmed = typeof value === 'string' || typeof value === 'number' ? String( value ).trim() : '';
	return /^[1-9][0-9]*$/.test( trimmed ) ? trimmed : '';
}

/**
 * Decide whether one trimmed network line is surely refused by the server.
 *
 * The server stays the judge (`src/Support/Cidr.php`): a value that is only
 * doubtful returns false and is sent.
 *
 * @param {string} value One network in CIDR form.
 * @return {boolean} True only when the server cannot accept the value.
 */
export function isCertainlyBadNetwork( value ) {
	const parts = /^([^\/]+)\/(0|[1-9][0-9]{0,2})$/.exec( value );
	if ( ! parts ) {
		return true;
	}
	const [ , address, prefix ] = parts;
	if ( address.includes( ':' ) ) {
		return /[^0-9a-fA-F:.]/.test( address ) || Number( prefix ) > 128;
	}
	const numbers = address.split( '.' );
	return numbers.length !== 4
		|| numbers.some( number => ! /^(0|[1-9][0-9]{0,2})$/.test( number ) || Number( number ) > 255 )
		|| Number( prefix ) > 32;
}

/**
 * Fixed text for an owner filter that is not a positive whole number.
 *
 * @return {string} Translated sentence.
 */
export function ownerErrorMessage() {
	return __( 'Enter a whole number of 1 or more.', 'xnetvn-agent-hub-wp' );
}

/**
 * Whether one filter control holds text that the listing cannot use.
 *
 * A half-typed number or date reads as an empty string, so the browser flag
 * `validity.badInput` is checked as well. An empty control is valid.
 *
 * @param {HTMLInputElement|null} node  Filter control.
 * @param {Function}              parse Returns the accepted value, or an empty string.
 * @return {boolean} True when the control must be corrected.
 */
export function isMalformedFilter( node, parse ) {
	if ( ! node ) {
		return false;
	}
	const raw = String( node.value ).trim();
	return Boolean( node.validity && node.validity.badInput ) || ( raw !== '' && parse( raw ) === '' );
}

/**
 * Attributes that tie one control to its visible error.
 *
 * @param {string} message Error text, or an empty value without an error.
 * @param {string} errorId Id of the error paragraph.
 * @param {string} helpId  Id of a permanent description, if any.
 * @return {Object} ARIA attributes.
 */
export function fieldErrorProps( message, errorId, helpId = '' ) {
	const ids = [ helpId, message ? errorId : '' ].filter( Boolean ).join( ' ' );
	return { 'aria-describedby': ids || undefined, 'aria-invalid': message ? true : undefined };
}

/**
 * Attributes of a button that keeps the focus while it is unavailable.
 *
 * The native attribute would drop the focus to the page, so the handler of the
 * button must ignore a press instead.
 *
 * @param {string}  className   Classes of the button.
 * @param {boolean} unavailable Whether a press does nothing now.
 * @return {Object} Class and ARIA attributes.
 */
export function focusableButtonProps( className, unavailable ) {
	return { className: unavailable ? className + ' disabled' : className, 'aria-disabled': unavailable ? true : undefined };
}

/**
 * Render the error of one control, or nothing.
 *
 * @param {string} message Error text, or an empty value without an error.
 * @param {string} errorId Id of the error paragraph.
 * @return {Object|null} Alert paragraph.
 */
export function fieldErrorText( message, errorId ) {
	return message ? h( 'p', { className: 'xnetvn-field-error', id: errorId, role: 'alert' }, message ) : null;
}

/**
 * Build one keys listing REST query string from the visible filters.
 *
 * @param {{page: number, perPage?: number, state?: string, owner?: string, all?: boolean, ownerId?: number}} options Listing options.
 * @return {string} Query string without a leading question mark.
 */
export function buildKeysQuery( options ) {
	const page = Number.isInteger( options.page ) && options.page > 0 ? options.page : 1;
	const perPage = Number.isInteger( options.perPage ) && options.perPage > 0 ? options.perPage : 20;
	const state = typeof options.state === 'string' && options.state !== '' ? options.state : 'all';
	const owner = ownerFilterValue( options.owner );
	const query = new URLSearchParams();
	query.set( 'page', String( page ) );
	query.set( 'per_page', String( perPage ) );
	query.set( 'state', state );
	if ( options.all === true && owner === '' ) {
		query.set( 'all', 'true' );
	} else {
		const ownerId = options.all === true && owner !== '' ? owner : String( options.ownerId || 0 );
		query.set( 'user_id', ownerId );
	}
	return query.toString();
}

/**
 * Compute the baseline default expiry in days.
 *
 * @param {any} maxDays     Maximum key lifetime in days.
 * @param {any} defaultDays Optional server value; ignored when out of bounds.
 * @return {number} min(90, maxDays) unless a valid bounded default is given.
 */
export function defaultKeyExpiry( maxDays, defaultDays ) {
	const max = typeof maxDays === 'number' && Number.isInteger( maxDays ) && maxDays > 0 ? maxDays : 90;
	if ( typeof defaultDays === 'number' && Number.isInteger( defaultDays ) && defaultDays > 0 && defaultDays <= max ) {
		return defaultDays;
	}
	return Math.min( 90, max );
}

/**
 * Split one newline or comma delimited list field into trimmed values.
 *
 * @param {any} value Raw textarea value.
 * @return {Array<string>} Non-empty trimmed values.
 */
export function splitListValue( value ) {
	if ( typeof value !== 'string' ) {
		return [];
	}
	return value.split( /[\r\n,]+/ ).map( item => item.trim() ).filter( Boolean );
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
