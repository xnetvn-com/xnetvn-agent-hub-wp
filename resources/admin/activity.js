/**
 * Activity audit screen.
 *
 * Renders the read-only audit listing with the published filters, server
 * paging and safe text cells. Payload content is always untrusted data: every
 * cell is rendered as text and markup never becomes an element.
 */
import { createElement as h, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { announceMessage, isSessionError, request } from './client.js';
import { fieldErrorProps, fieldErrorText, focusableButtonProps, isMalformedFilter, ownerErrorMessage, ownerFilterValue } from './helpers.js';
import { setRootBusy } from './shell.js';

/** Rows per activity page. */
export const PER_PAGE = 20;

/** Allowed audit outcome filter values in display order. */
export const OUTCOMES = [ 'all', 'success', 'denied', 'error', 'invalid_input', 'rate_limited', 'auth_failed' ];

/**
 * Convert one local datetime-local value to a UTC ISO string.
 *
 * @param {string} value Local datetime without a zone.
 * @return {string} UTC ISO string, or an empty string when unreadable.
 */
export function toUtcIso( value ) {
	if ( ! value ) {
		return '';
	}
	const moment = new Date( value );
	if ( Number.isNaN( moment.getTime() ) ) {
		return '';
	}
	return moment.toISOString();
}

/**
 * Format one audit timestamp in the browser locale with its zone.
 *
 * @param {string} value UTC timestamp text.
 * @return {string} Localized timestamp or Unavailable.
 */
export function formatActivityDate( value ) {
	if ( value === null || value === undefined || value === '' ) {
		return __( 'Unavailable', 'xnetvn-agent-hub-wp' );
	}
	const moment = new Date( String( value ).replace( ' ', 'T' ) + 'Z' );
	if ( Number.isNaN( moment.getTime() ) ) {
		return __( 'Unavailable', 'xnetvn-agent-hub-wp' );
	}
	return moment.toLocaleString( undefined, { timeZoneName: 'short' } );
}

/**
 * Describe the viewer's browser time zone for the filter hint.
 *
 * @return {string} Time-zone sentence.
 */
function timezoneText() {
	try {
		const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
		if ( zone ) {
			return __( 'Times use your browser time zone:', 'xnetvn-agent-hub-wp' ) + ' ' + zone;
		}
	} catch ( error ) {
		// Fall through to the UTC hint.
	}
	return __( 'Times are converted to UTC before the request.', 'xnetvn-agent-hub-wp' );
}

/**
 * Accept one trimmed key ID.
 *
 * @param {string} value Typed value.
 * @return {string} The key ID, or an empty string when malformed.
 */
function keyFilterValue( value ) {
	return /^[a-z2-7]{12}$/.test( value ) ? value : '';
}

/**
 * Accept one trimmed full tool name.
 *
 * @param {string} value Typed value.
 * @return {string} The tool name, or an empty string when malformed.
 */
function abilityFilterValue( value ) {
	return /^xnetvn\/[a-z][a-z0-9-]{0,120}$/.test( value ) ? value : '';
}

/**
 * Find the filters that the listing cannot use, in the order of the screen.
 *
 * @param {Object} refs Filter control refs.
 * @return {Object<string,string>} Error texts keyed by filter name.
 */
function filterErrors( refs ) {
	const checks = [
		[ 'owner', ownerFilterValue, ownerErrorMessage() ],
		[ 'key_id', keyFilterValue, __( 'Enter the 12 characters of the key ID: letters a to z and digits 2 to 7.', 'xnetvn-agent-hub-wp' ) ],
		[ 'ability', abilityFilterValue, __( 'Enter the full tool name, for example xnetvn/get-post.', 'xnetvn-agent-hub-wp' ) ],
		[ 'after', toUtcIso, __( 'Enter a complete date and time.', 'xnetvn-agent-hub-wp' ) ],
		[ 'before', toUtcIso, __( 'Enter a complete date and time.', 'xnetvn-agent-hub-wp' ) ],
	];
	const errors = {};
	checks.forEach( ( [ name, parse, message ] ) => {
		if ( isMalformedFilter( refs[ name ].current, parse ) ) {
			errors[ name ] = message;
		}
	} );
	return errors;
}

/**
 * Read one filter value from the visible controls without widening access.
 *
 * @param {Object} refs Filter control refs.
 * @return {{owner: string, key_id: string, ability: string, outcome: string, after: string, before: string}} Filters.
 */
export function readFilters( refs ) {
	const raw = name => ( refs[ name ] && refs[ name ].current ? String( refs[ name ].current.value ).trim() : '' );
	const outcomeRaw = refs.outcome && refs.outcome.current ? refs.outcome.current.value : 'all';
	return {
		owner: ownerFilterValue( raw( 'owner' ) ),
		key_id: keyFilterValue( raw( 'key_id' ) ),
		ability: abilityFilterValue( raw( 'ability' ) ),
		outcome: OUTCOMES.includes( outcomeRaw ) ? outcomeRaw : 'all',
		after: refs.after && refs.after.current ? toUtcIso( refs.after.current.value ) : '',
		before: refs.before && refs.before.current ? toUtcIso( refs.before.current.value ) : '',
	};
}

/**
 * Build one audit REST query from the published filters and page.
 *
 * @param {Object} filters Filter values.
 * @param {number} page    Requested page.
 * @return {string} Query string without a leading question mark.
 */
export function buildActivityQuery( filters, page ) {
	const wanted = Number.isInteger( page ) && page > 0 ? page : 1;
	const query = new URLSearchParams( { page: String( wanted ), per_page: String( PER_PAGE ) } );
	if ( filters.owner ) {
		query.set( 'user_id', filters.owner );
	} else {
		query.set( 'all', 'true' );
	}
	if ( filters.key_id ) {
		query.set( 'key_id', filters.key_id );
	}
	if ( filters.ability ) {
		query.set( 'ability', filters.ability );
	}
	if ( filters.outcome && filters.outcome !== 'all' ) {
		query.set( 'outcome', filters.outcome );
	}
	if ( filters.after ) {
		query.set( 'after', filters.after );
	}
	if ( filters.before ) {
		query.set( 'before', filters.before );
	}
	return query.toString();
}

/**
 * Render the Activity management view inside the shared shell.
 *
 * @param {{announce?: Function}} props Screen props.
 * @return {Object} Element tree.
 */
export function Activity( { announce } ) {
	const announceRef = useRef( announce );
	announceRef.current = announce;
	const [ rows, setRows ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ fieldErrors, setFieldErrors ] = useState( {} );
	const focusErrorRef = useRef( '' );
	const [ page, setPage ] = useState( 1 );
	const [ total, setTotal ] = useState( 0 );
	const [ perPage, setPerPage ] = useState( PER_PAGE );
	const loadingRef = useRef( false );
	const seqRef = useRef( 0 );
	const pageRef = useRef( 1 );
	const lastGoodPageRef = useRef( 1 );
	const failedPageRef = useRef( null );
	const totalRef = useRef( 0 );
	const perPageRef = useRef( PER_PAGE );
	const loadedRef = useRef( false );
	const filtersRef = useRef( { owner: '', key_id: '', ability: '', outcome: 'all', after: '', before: '' } );
	const ownerRef = useRef( null );
	const keyRef = useRef( null );
	const abilityRef = useRef( null );
	const outcomeRef = useRef( null );
	const afterRef = useRef( null );
	const beforeRef = useRef( null );
	const refs = { owner: ownerRef, key_id: keyRef, ability: abilityRef, outcome: outcomeRef, after: afterRef, before: beforeRef };

	/**
	 * Write one status message to the shared shell live region.
	 *
	 * @param {string} message Message text, or empty to clear.
	 */
	const say = message => {
		if ( typeof announceRef.current !== 'function' ) {
			return;
		}
		if ( message === '' ) {
			announceRef.current( '' );
		} else {
			announceMessage( announceRef.current, message );
		}
	};

	/**
	 * Load one page of audit records.
	 *
	 * @param {number} wanted Page number to request.
	 * @return {Promise<void>} Resolves when the request settles.
	 */
	const loadAudit = async wanted => {
		const requestPage = Number.isInteger( wanted ) && wanted > 0 ? wanted : 1;
		const previous = lastGoodPageRef.current;
		const id = seqRef.current + 1;
		seqRef.current = id;
		loadingRef.current = true;
		pageRef.current = requestPage;
		setLoading( true );
		setError( '' );
		try {
			const response = await request( '/audit?' + buildActivityQuery( filtersRef.current, requestPage ) );
			if ( seqRef.current !== id ) {
				return;
			}
			if ( ! response || ! Array.isArray( response.items ) || typeof response.total !== 'number' || typeof response.per_page !== 'number' ) {
				throw new Error( 'invalid_activity_response' );
			}
			const size = response.per_page > 0 ? response.per_page : PER_PAGE;
			const totalPages = Math.max( 1, Math.ceil( response.total / size ) );
			if ( requestPage > totalPages && response.total > 0 ) {
				loadingRef.current = false;
				lastGoodPageRef.current = totalPages;
				pageRef.current = totalPages;
				setPage( totalPages );
				loadAudit( totalPages );
				return;
			}
			totalRef.current = response.total;
			perPageRef.current = size;
			lastGoodPageRef.current = requestPage;
			pageRef.current = requestPage;
			failedPageRef.current = null;
			loadingRef.current = false;
			setRows( response.items );
			setTotal( response.total );
			setPerPage( size );
			setPage( requestPage );
			setError( '' );
			setLoading( false );
			say( '' );
		} catch ( requestError ) {
			if ( seqRef.current !== id ) {
				return;
			}
			loadingRef.current = false;
			pageRef.current = previous;
			failedPageRef.current = requestPage;
			setPage( previous );
			setTotal( totalRef.current );
			setPerPage( perPageRef.current );
			setLoading( false );
			const message = isSessionError( requestError )
				? __( 'Your session may have expired. Reload the page and log in again.', 'xnetvn-agent-hub-wp' )
				: __( 'The operation could not complete. Check the fields and your permissions. Refresh the page if your session has expired.', 'xnetvn-agent-hub-wp' );
			setError( message );
			say( message );
		}
	};

	/**
	 * Apply the visible filters to a new first page, or report the wrong ones.
	 *
	 * @param {boolean} moveFocus Whether the first wrong field takes the focus.
	 */
	const applyFilters = moveFocus => {
		const wrong = filterErrors( refs );
		const [ first ] = Object.keys( wrong );
		focusErrorRef.current = moveFocus && first ? first : '';
		setFieldErrors( wrong );
		if ( first ) {
			say( '' );
			return;
		}
		const candidate = readFilters( refs );
		if ( candidate.after && candidate.before && new Date( candidate.after ) > new Date( candidate.before ) ) {
			say( __( 'The From time must be before the To time. Adjust the range and try again.', 'xnetvn-agent-hub-wp' ) );
			return;
		}
		filtersRef.current = candidate;
		failedPageRef.current = null;
		pageRef.current = 1;
		say( '' );
		loadAudit( 1 ).catch( () => {} );
	};

	/** Reset the visible filters and load the all-owner first page. */
	const clearFilters = () => {
		Object.keys( refs ).forEach( key => {
			const node = refs[ key ].current;
			if ( node ) {
				node.value = key === 'outcome' ? 'all' : '';
			}
		} );
		applyFilters( true );
	};

	/**
	 * Remove the error of a filter that the user changes.
	 *
	 * @param {string} name Filter name.
	 */
	const clearFieldError = name => setFieldErrors( previous => ( previous[ name ] ? Object.assign( {}, previous, { [ name ]: '' } ) : previous ) );

	// Focus the first wrong field once its error is on the page and linked to it.
	useEffect( () => {
		const node = focusErrorRef.current ? refs[ focusErrorRef.current ].current : null;
		focusErrorRef.current = '';
		if ( node ) {
			node.focus();
		}
	}, [ fieldErrors ] );

	/** Navigate one page back. */
	const previousPage = () => {
		if ( loadingRef.current || pageRef.current <= 1 ) {
			return;
		}
		failedPageRef.current = null;
		loadAudit( pageRef.current - 1 ).catch( () => {} );
	};

	/** Navigate one page forward. */
	const nextPage = () => {
		if ( loadingRef.current || pageRef.current * perPageRef.current >= totalRef.current ) {
			return;
		}
		failedPageRef.current = null;
		loadAudit( pageRef.current + 1 ).catch( () => {} );
	};

	/** Retry the failed page or the current page once. */
	const retryRead = () => {
		if ( loadingRef.current ) {
			return;
		}
		const target = failedPageRef.current !== null ? failedPageRef.current : pageRef.current;
		failedPageRef.current = null;
		loadAudit( target ).catch( () => {} );
	};

	// Load the first page once on mount.
	useEffect( () => {
		if ( loadedRef.current ) {
			return undefined;
		}
		loadedRef.current = true;
		loadAudit( 1 ).catch( () => {} );
		return undefined;
	}, [] );

	// Reflect loading activity on the mount root.
	useEffect( () => {
		setRootBusy( 'activity', loading );
	}, [ loading ] );

	const empty = rows !== null && ! loading && error === '' && rows.length === 0;
	const outcomeOptions = [
		[ 'all', __( 'All outcomes', 'xnetvn-agent-hub-wp' ) ],
		[ 'success', __( 'success', 'xnetvn-agent-hub-wp' ) ],
		[ 'denied', __( 'denied', 'xnetvn-agent-hub-wp' ) ],
		[ 'error', __( 'error', 'xnetvn-agent-hub-wp' ) ],
		[ 'invalid_input', __( 'invalid_input', 'xnetvn-agent-hub-wp' ) ],
		[ 'rate_limited', __( 'rate_limited', 'xnetvn-agent-hub-wp' ) ],
		[ 'auth_failed', __( 'auth_failed', 'xnetvn-agent-hub-wp' ) ],
	];

	const renderRows = () => {
		if ( ! Array.isArray( rows ) || rows.length === 0 ) {
			if ( rows !== null && rows.length === 0 ) {
				return [ h( 'tr', { key: 'empty-row' }, h( 'td', { colSpan: 5 }, __( 'No activity found.', 'xnetvn-agent-hub-wp' ) ) ) ];
			}
			return [];
		}
		return rows.map( ( item, index ) => {
			const outcome = item && item.outcome !== undefined && item.outcome !== null ? String( item.outcome ) : '';
			const user = item && item.user_id ? String( item.user_id ) : __( 'Anonymous', 'xnetvn-agent-hub-wp' );
			const ability = item && item.ability ? item.ability : __( 'Unavailable', 'xnetvn-agent-hub-wp' );
			return h(
				'tr',
				{ key: index },
				h( 'td', null, formatActivityDate( item ? item.occurred_at : null ) ),
				h( 'td', null, user ),
				h( 'td', null, ability ),
				h( 'td', null, h( 'span', { className: 'xnetvn-outcome xnetvn-outcome-' + outcome.replace( /[^a-z_]/g, '' ) }, outcome ) ),
				h( 'td', null, item && item.transport !== undefined && item.transport !== null ? String( item.transport ) : '' )
			);
		} );
	};

	return h(
		'div',
		{ className: 'xnetvn-activity' },
		h( 'p', { className: 'xnetvn-loading', 'data-loading': '', role: 'status', 'aria-live': 'polite', hidden: ! loading }, __( 'Loading…', 'xnetvn-agent-hub-wp' ) ),
		h(
			'div',
			{ className: 'xnetvn-error', 'data-error': '', role: 'alert', hidden: error === '' },
			h( 'p', { 'data-error-text': '' }, error ),
			h( 'button', { type: 'button', className: 'button', 'data-retry': '', disabled: loading, onClick: retryRead }, __( 'Try again', 'xnetvn-agent-hub-wp' ) )
		),
		// The region stays on the page, so a new text in it is announced.
		h( 'p', { className: 'xnetvn-empty', 'data-empty': '', role: 'status' }, empty ? __( 'No activity found.', 'xnetvn-agent-hub-wp' ) : '' ),
		h(
			'div',
			{ className: 'xnetvn-filters xnetvn-activity-filters', role: 'group', 'aria-label': __( 'Agent Hub activity filters', 'xnetvn-agent-hub-wp' ) },
			h(
				'div',
				{ className: 'xnetvn-filter' },
				h( 'label', { htmlFor: 'xnetvn-activity-owner' }, __( 'Owner ID (optional)', 'xnetvn-agent-hub-wp' ) ),
				h( 'input', {
					id: 'xnetvn-activity-owner',
					'data-filter': 'owner',
					type: 'number',
					min: '1',
					step: '1',
					inputMode: 'numeric',
					autoComplete: 'off',
					placeholder: __( 'All owners', 'xnetvn-agent-hub-wp' ),
					ref: ownerRef,
					defaultValue: '',
					onInput: () => clearFieldError( 'owner' ),
					...fieldErrorProps( fieldErrors.owner, 'xnetvn-activity-owner-error' ),
				} ),
				fieldErrorText( fieldErrors.owner, 'xnetvn-activity-owner-error' )
			),
			h(
				'div',
				{ className: 'xnetvn-filter' },
				h( 'label', { htmlFor: 'xnetvn-activity-key' }, __( 'Key ID', 'xnetvn-agent-hub-wp' ) ),
				h( 'input', {
					id: 'xnetvn-activity-key',
					'data-filter': 'key_id',
					type: 'text',
					pattern: '[a-z2-7]{12}',
					maxLength: 12,
					autoComplete: 'off',
					spellCheck: false,
					placeholder: __( 'All keys', 'xnetvn-agent-hub-wp' ),
					ref: keyRef,
					defaultValue: '',
					onInput: () => clearFieldError( 'key_id' ),
					...fieldErrorProps( fieldErrors.key_id, 'xnetvn-activity-key-error' ),
				} ),
				fieldErrorText( fieldErrors.key_id, 'xnetvn-activity-key-error' )
			),
			h(
				'div',
				{ className: 'xnetvn-filter' },
				h( 'label', { htmlFor: 'xnetvn-activity-ability' }, __( 'Ability', 'xnetvn-agent-hub-wp' ) ),
				h( 'input', {
					id: 'xnetvn-activity-ability',
					'data-filter': 'ability',
					type: 'text',
					maxLength: 128,
					autoComplete: 'off',
					spellCheck: false,
					placeholder: __( 'All abilities', 'xnetvn-agent-hub-wp' ),
					ref: abilityRef,
					defaultValue: '',
					onInput: () => clearFieldError( 'ability' ),
					...fieldErrorProps( fieldErrors.ability, 'xnetvn-activity-ability-error' ),
				} ),
				fieldErrorText( fieldErrors.ability, 'xnetvn-activity-ability-error' )
			),
			h(
				'p',
				{ className: 'xnetvn-filter' },
				h( 'label', { htmlFor: 'xnetvn-activity-outcome' }, __( 'Outcome', 'xnetvn-agent-hub-wp' ) ),
				h(
					'select',
					{
						id: 'xnetvn-activity-outcome',
						'data-filter': 'outcome',
						ref: outcomeRef,
						defaultValue: 'all',
						onChange: () => applyFilters( false ),
					},
					outcomeOptions.map( ( [ value, label ] ) => h( 'option', { key: value, value }, label ) )
				)
			),
			h(
				'div',
				{ className: 'xnetvn-filter' },
				h( 'label', { htmlFor: 'xnetvn-activity-after' }, __( 'From', 'xnetvn-agent-hub-wp' ) ),
				h( 'input', {
					id: 'xnetvn-activity-after',
					'data-filter': 'after',
					type: 'datetime-local',
					autoComplete: 'off',
					ref: afterRef,
					defaultValue: '',
					onInput: () => clearFieldError( 'after' ),
					...fieldErrorProps( fieldErrors.after, 'xnetvn-activity-after-error' ),
				} ),
				fieldErrorText( fieldErrors.after, 'xnetvn-activity-after-error' )
			),
			h(
				'div',
				{ className: 'xnetvn-filter' },
				h( 'label', { htmlFor: 'xnetvn-activity-before' }, __( 'To', 'xnetvn-agent-hub-wp' ) ),
				h( 'input', {
					id: 'xnetvn-activity-before',
					'data-filter': 'before',
					type: 'datetime-local',
					autoComplete: 'off',
					ref: beforeRef,
					defaultValue: '',
					onInput: () => clearFieldError( 'before' ),
					...fieldErrorProps( fieldErrors.before, 'xnetvn-activity-before-error' ),
				} ),
				fieldErrorText( fieldErrors.before, 'xnetvn-activity-before-error' )
			),
			h( 'p', { className: 'xnetvn-help', 'data-timezone': '' }, timezoneText() ),
			h(
				'p',
				{ className: 'xnetvn-filter xnetvn-filter-actions' },
				h( 'button', { type: 'button', className: 'button', 'data-apply': '', onClick: () => applyFilters( true ) }, __( 'Apply filters', 'xnetvn-agent-hub-wp' ) ),
				h( 'button', { type: 'button', className: 'button', 'data-clear': '', onClick: clearFilters }, __( 'Clear filters', 'xnetvn-agent-hub-wp' ) )
			),
			h( 'p', { className: 'xnetvn-help' }, __( 'Filters only narrow this listing. Choosing an owner shows that owner’s activity; clearing shows every owner. Times are converted to UTC before the request.', 'xnetvn-agent-hub-wp' ) )
		),
		h(
			'div',
			{ className: 'xnetvn-table-wrap', tabIndex: 0, role: 'region', 'aria-label': __( 'Agent Hub activity', 'xnetvn-agent-hub-wp' ) },
			h(
				'table',
				{ className: 'widefat striped' },
				h( 'caption', null, __( 'Agent Hub activity', 'xnetvn-agent-hub-wp' ) ),
				h(
					'thead',
					null,
					h(
						'tr',
						null,
						[
							__( 'Time', 'xnetvn-agent-hub-wp' ),
							__( 'User', 'xnetvn-agent-hub-wp' ),
							__( 'Ability', 'xnetvn-agent-hub-wp' ),
							__( 'Outcome', 'xnetvn-agent-hub-wp' ),
							__( 'Transport', 'xnetvn-agent-hub-wp' ),
						].map( label => h( 'th', { key: label, scope: 'col' }, label ) )
					)
				),
				h( 'tbody', { 'data-activity': '' }, renderRows() )
			)
		),
		h(
			'nav',
			{ className: 'xnetvn-pagination', 'aria-label': __( 'Result pages', 'xnetvn-agent-hub-wp' ) },
			h( 'button', { type: 'button', ...focusableButtonProps( 'button', loading || page <= 1 ), 'data-prev': '', onClick: previousPage }, __( 'Previous page', 'xnetvn-agent-hub-wp' ) ),
			' ',
			h( 'span', { 'data-page': '' }, sprintf(
				/* translators: %d: page number. */
				__( 'Page %d', 'xnetvn-agent-hub-wp' ),
				page
			) ),
			' ',
			h( 'button', { type: 'button', ...focusableButtonProps( 'button', loading || page * perPage >= total ), 'data-next': '', onClick: nextPage }, __( 'Next page', 'xnetvn-agent-hub-wp' ) )
		)
	);
}
