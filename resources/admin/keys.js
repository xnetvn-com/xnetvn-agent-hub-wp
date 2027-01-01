/**
 * Keys screen and profile keys section.
 *
 * Renders the owner-scoped key listing, the create form, the one-time key
 * dialog and the rotate/revoke confirmation dialog. Secrets exist only in the
 * key dialog state while it is open and are cleared on close, pagehide and
 * failure. They are never passed to a live region, notice, error or log.
 */
import { createElement as h, useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { Modal } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { announceMessage, config, isSessionError, request } from './client.js';
import { buildKeysQuery, defaultKeyExpiry, fieldErrorProps, fieldErrorText, focusableButtonProps, isCertainlyBadNetwork, isMalformedFilter, ownerErrorMessage, ownerFilterValue, splitListValue } from './helpers.js';
import { setRootBusy } from './shell.js';

/** Rows per listing page. */
export const PER_PAGE = 20;

/** Selectable key states in display order. */
export const KEY_STATES = [ 'all', 'active', 'expired', 'revoked' ];

/** Selectable risk tiers in display order. */
export const RISK_TIERS = [ 'read', 'write', 'destructive' ];

/**
 * Exact uncertain-result message shown when a create or rotate answer is lost.
 *
 * @return {string} Translated whole sentence.
 */
export function uncertainResultMessage() {
	return __( 'The result is uncertain: the request may have completed. Reload the list, and if the new key appears, revoke it. Do not create a replacement before checking.', 'xnetvn-agent-hub-wp' );
}

/**
 * Message shown when a mutation succeeded but the metadata refresh failed.
 *
 * @return {string} Translated whole sentence.
 */
export function refreshFailedMessage() {
	return __( 'Metadata refresh failed. The key change was saved; reload the page to see the current list.', 'xnetvn-agent-hub-wp' );
}

/**
 * Message shown when the cookie session expired or the screen is denied.
 *
 * @return {string} Translated whole sentence.
 */
function sessionFailureMessage() {
	return __( 'Your session may have expired. Reload the page and log in again.', 'xnetvn-agent-hub-wp' );
}

/**
 * Fixed message for a known failed operation without echoing response text.
 *
 * @return {string} Translated whole sentence.
 */
function operationFailureMessage() {
	return __( 'The operation could not complete. Check the fields and your permissions. Refresh the page if your session has expired.', 'xnetvn-agent-hub-wp' );
}

/** Common prefix of the machine-readable refusal codes of the key routes. */
const CODE_PREFIX = 'xnetvn_agent_hub_wp_';

/** The id of a control that can show an error is this prefix and the field name. */
const FIELD_ID_PREFIX = 'xnetvn-key-';

/**
 * Message for a network list that the server does not accept.
 *
 * @return {string} Translated sentence.
 */
function networkErrorMessage() {
	return __( 'Enter one network per line with its prefix length, for example 203.0.113.0/24.', 'xnetvn-agent-hub-wp' );
}

/**
 * Message for a refused mutation whose cause the response code names.
 *
 * @param {string} kind   Operation: create, rotate or revoke.
 * @param {string} code   Refusal code of the response.
 * @param {number} status HTTP status.
 * @return {string} Translated sentence, or an empty string for any other cause.
 */
function refusalMessage( kind, code, status ) {
	if ( code === CODE_PREFIX + 'rate_limited' ) {
		return __( 'Too many attempts. Wait two minutes and try again.', 'xnetvn-agent-hub-wp' );
	}
	if ( code === CODE_PREFIX + 'key_limit' ) {
		return __( 'This account already has the highest number of active keys allowed. Revoke a key first.', 'xnetvn-agent-hub-wp' );
	}
	if ( kind === 'rotate' && code === CODE_PREFIX + 'reauthentication_required' ) {
		return __( 'The key was not rotated because the current password is not correct. Choose Rotate key to try again.', 'xnetvn-agent-hub-wp' );
	}
	if ( kind === 'create' && status === 400 ) {
		return __( 'The key was not created. Check the key name, the expiry and the blocked abilities.', 'xnetvn-agent-hub-wp' );
	}
	return '';
}

/**
 * Render one key timestamp in the browser locale or Never.
 *
 * @param {any} value ISO timestamp or null.
 * @return {string} Localized timestamp or Never.
 */
function formatKeyDate( value ) {
	if ( ! value ) {
		return __( 'Never', 'xnetvn-agent-hub-wp' );
	}
	const moment = new Date( value );
	if ( Number.isNaN( moment.getTime() ) ) {
		return __( 'Never', 'xnetvn-agent-hub-wp' );
	}
	return moment.toLocaleString();
}

/**
 * Return the plain risk explanation for one tier.
 *
 * @param {string} tier Risk tier value.
 * @return {string} Translated explanation.
 */
function tierHelp( tier ) {
	if ( tier === 'write' ) {
		return __( 'Write: create or change content', 'xnetvn-agent-hub-wp' );
	}
	if ( tier === 'destructive' ) {
		return __( 'Destructive: permanently delete permitted data', 'xnetvn-agent-hub-wp' );
	}
	return __( 'Read: view permitted data', 'xnetvn-agent-hub-wp' );
}

/**
 * Render the fail-closed protected-account notice inside the management screen.
 *
 * @param {{keysConfig: Object}} props Localized keys configuration.
 * @return {Object} Notice element.
 */
function ProtectedNotice( { keysConfig } ) {
	const text = __( 'MCP keys are not available for this account. Administrators cannot hold a key: sign in with an account that has a role with fewer permissions, and create the key there.', 'xnetvn-agent-hub-wp' );
	const link = keysConfig.canCreateUsers === true && typeof keysConfig.userNewUrl === 'string' && keysConfig.userNewUrl !== '';
	return h(
		'div',
		{ className: 'notice notice-info inline', 'data-protected-personal-notice': '' },
		h(
			'p',
			null,
			text,
			link ? ' ' : null,
			link ? h( 'a', { href: keysConfig.userNewUrl }, __( 'Create a new account', 'xnetvn-agent-hub-wp' ) ) : null
		)
	);
}

/**
 * Render the one-time secret modal with only the explicit close control.
 *
 * The Modal is portalled to the body, so the `data-secret-dialog` marker sits
 * on the inner wrapper. Focus is placed on the key field by the parent once
 * the modal has mounted; closing unmounts the modal and removes the key from
 * both state and DOM.
 *
 * @param {{secret: string, inputRef: Object, onSaved: Function, onCopy: Function}} props Dialog props.
 * @return {Object} Modal element.
 */
function SecretDialog( { secret, inputRef, onSaved, onCopy } ) {
	return h(
		Modal,
		{
			onRequestClose: () => {},
			shouldCloseOnEsc: false,
			shouldCloseOnClickOutside: false,
			isDismissible: false,
			focusOnMount: false,
			__experimentalHideHeader: true,
			overlayClassName: 'xnetvn-secret-overlay',
			aria: { labelledby: 'xnetvn-secret-title', describedby: 'xnetvn-secret-help' },
		},
		h(
			'div',
			{ className: 'xnetvn-secret-dialog', 'data-secret-dialog': '' },
			h( 'h2', { id: 'xnetvn-secret-title' }, __( 'Save your new key now', 'xnetvn-agent-hub-wp' ) ),
			h(
				'p',
				{ id: 'xnetvn-secret-help' },
				__( 'This key is shown once. Closing this window clears it. Copy it now and store it securely.', 'xnetvn-agent-hub-wp' ),
				' ',
				__( 'This key cannot be shown again: the key is never shown again after the dialog closes.', 'xnetvn-agent-hub-wp' )
			),
			h( 'p', null, h( 'label', { htmlFor: 'xnetvn-secret' }, __( 'API key', 'xnetvn-agent-hub-wp' ) ) ),
			h( 'input', {
				id: 'xnetvn-secret',
				'data-secret': '',
				type: 'text',
				readOnly: true,
				autoComplete: 'off',
				spellCheck: false,
				ref: inputRef,
				value: secret,
			} ),
			h(
				'p',
				null,
				h(
					'button',
					{ type: 'button', className: 'button', 'data-copy': '', onClick: onCopy },
					__( 'Copy key', 'xnetvn-agent-hub-wp' )
				),
				' ',
				h(
					'button',
					{ type: 'button', className: 'button button-primary', 'data-saved': '', onClick: onSaved },
					__( 'I have saved the key', 'xnetvn-agent-hub-wp' )
				)
			)
		)
	);
}


/**
 * Render the Keys management view and the bare profile keys section.
 *
 * @param {{announce?: Function, standalone?: boolean, allOwners?: boolean, ownerId?: number}} props Screen props.
 * @return {Object} Element tree.
 */
export function Keys( { announce, standalone = false, allOwners = false, ownerId = 0 } ) {
	const keysConfig = config.keys && typeof config.keys === 'object' ? config.keys : {};
	const notifications = config.notifications && typeof config.notifications === 'object' ? config.notifications : null;
	const eligible = keysConfig.eligible === true;
	const canCreateUsers = keysConfig.canCreateUsers === true;
	const userNewUrl = typeof keysConfig.userNewUrl === 'string' ? keysConfig.userNewUrl : '';
	const allowedTiers = Array.isArray( keysConfig.allowedTiers )
		? keysConfig.allowedTiers.filter( tier => RISK_TIERS.includes( tier ) )
		: [];
	const allowedToolsets = Array.isArray( keysConfig.allowedToolsets ) && keysConfig.allowedToolsets.length > 0
		? keysConfig.allowedToolsets
		: [ 'system' ];
	const abilityNames = Array.isArray( keysConfig.abilityNames ) ? keysConfig.abilityNames : [];
	const maxDays = Number.isInteger( keysConfig.maxDays ) && keysConfig.maxDays > 0 ? keysConfig.maxDays : 365;
	const defaultDays = defaultKeyExpiry( maxDays, keysConfig.defaultDays );
	const self = Number( ownerId ) > 0 && Number( config.userId ) === Number( ownerId );
	const showCreate = eligible && self;
	const [ localMessage, setLocalMessage ] = useState( '' );
	const [ nameValue, setNameValue ] = useState( '' );
	const [ rows, setRows ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ total, setTotal ] = useState( 0 );
	const [ pending, setPending ] = useState( false );
	const [ secret, setSecret ] = useState( null );
	const [ action, setAction ] = useState( null );
	const [ tier, setTier ] = useState( allowedTiers[ 0 ] || 'read' );
	const [ fieldErrors, setFieldErrors ] = useState( {} );
	const focusErrorRef = useRef( '' );
	const [ notificationsEnabled, setNotificationsEnabled ] = useState( notifications ? notifications.enabled === true : false );
	const pageRef = useRef( 1 );
	const lastGoodPageRef = useRef( 1 );
	const failedPageRef = useRef( null );
	const totalRef = useRef( 0 );
	const seqRef = useRef( 0 );
	const filtersRef = useRef( { state: 'all', owner: '' } );
	const pendingRef = useRef( false );
	const loadedRef = useRef( false );
	const createGroupRef = useRef( null );
	const createButtonRef = useRef( null );
	const createPasswordRef = useRef( null );
	const secretRef = useRef( null );
	const secretOpenRef = useRef( false );
	const wasSecretOpenRef = useRef( false );
	const actionDialogRef = useRef( null );
	const actionPasswordRef = useRef( null );
	const actionRef = useRef( null );
	const confirmRef = useRef( null );
	const returnFocusRef = useRef( null );
	const actionSentRef = useRef( false );
	const tableRef = useRef( null );
	const stateSelectRef = useRef( null );
	const ownerInputRef = useRef( null );
	const announceRef = useRef( announce );
	announceRef.current = announce;

	const say = useCallback( message => {
		if ( typeof announceRef.current === 'function' ) {
			announceMessage( announceRef.current, message );
		} else {
			setLocalMessage( message );
			announceMessage( undefined, message );
		}
	}, [] );

	/** Empty the visible status line without announcing anything. */
	const clearStatus = () => {
		if ( typeof announceRef.current === 'function' ) {
			announceRef.current( '' );
		} else {
			setLocalMessage( '' );
		}
	};

	/**
	 * Show errors at their fields; each one is announced by its own alert only.
	 *
	 * @param {Object<string,string>} wrong     Error texts keyed by field, in screen order.
	 * @param {boolean}               moveFocus Whether the first field takes the focus.
	 */
	const showFieldErrors = ( wrong, moveFocus = true ) => {
		focusErrorRef.current = moveFocus ? Object.keys( wrong )[ 0 ] : '';
		clearStatus();
		setFieldErrors( wrong );
	};

	/**
	 * Remove the error of a field that the user changes.
	 *
	 * @param {string} name Field name.
	 */
	const clearFieldError = name => setFieldErrors( previous => ( previous[ name ] ? Object.assign( {}, previous, { [ name ]: '' } ) : previous ) );

	/**
	 * Put focus back on the control that opened the dialog, or on Create.
	 */
	const restoreFocus = () => {
		const preferred = returnFocusRef.current;
		if ( preferred && preferred.isConnected && ! preferred.disabled ) {
			preferred.focus();
			return;
		}
		const create = createButtonRef.current;
		if ( create && create.isConnected && ! create.disabled ) {
			create.focus();
			return;
		}
		const rootEl = document.querySelector( '.xnetvn-agent-hub[data-view="keys"]' );
		if ( rootEl ) {
			rootEl.setAttribute( 'tabindex', '-1' );
			rootEl.focus();
		}
	};

	/**
	 * Read one listing page with the current filters.
	 *
	 * @param {{quiet?: boolean, page?: number}} options quiet keeps mutation status, page overrides target page.
	 * @return {Promise<void>} Resolves after settle; rejects only on a quiet failure.
	 */
	const loadKeys = async ( options = {} ) => {
		const quiet = options.quiet === true;
		const wanted = Number.isInteger( options.page ) && options.page > 0 ? options.page : pageRef.current;
		const previous = lastGoodPageRef.current;
		const id = seqRef.current + 1;
		seqRef.current = id;
		setLoading( true );
		if ( ! quiet ) {
			setError( '' );
		}
		try {
			const url = '/keys?' + buildKeysQuery( {
				page: wanted,
				perPage: PER_PAGE,
				state: filtersRef.current.state,
				owner: filtersRef.current.owner,
				all: allOwners,
				ownerId,
			} );
			const response = await request( url, { parse: false } );
			if ( ! response || ! response.ok ) {
				const failure = new Error( 'keys_request_failed' );
				failure.status = response && typeof response.status === 'number' ? response.status : undefined;
				throw failure;
			}
			let list;
			try {
				list = await response.json();
			} catch ( parseError ) {
				throw Object.assign( new Error( 'invalid_keys_response' ), { status: undefined } );
			}
			if ( seqRef.current !== id ) {
				return;
			}
			if ( ! Array.isArray( list ) ) {
				throw Object.assign( new Error( 'invalid_keys_response' ), { status: undefined } );
			}
			const headerTotal = Number( response.headers && typeof response.headers.get === 'function' ? response.headers.get( 'X-WP-Total' ) : NaN );
			const totalCount = Number.isFinite( headerTotal ) ? headerTotal : Math.max( 0, ( wanted - 1 ) * PER_PAGE + list.length );
			pageRef.current = wanted;
			lastGoodPageRef.current = wanted;
			failedPageRef.current = null;
			totalRef.current = totalCount;
			setRows( list );
			setPage( wanted );
			setTotal( totalCount );
			setError( '' );
			setLoading( false );
		} catch ( requestError ) {
			if ( seqRef.current !== id ) {
				return;
			}
			setLoading( false );
			pageRef.current = previous;
			failedPageRef.current = wanted;
			setPage( previous );
			setTotal( totalRef.current );
			if ( quiet ) {
				throw requestError;
			}
			const message = isSessionError( requestError ) ? sessionFailureMessage() : operationFailureMessage();
			setError( message );
			say( message );
		}
	};

	/**
	 * Announce one failed mutation without guessing an unknown outcome.
	 *
	 * @param {any}    mutationError Rejected request value or null.
	 * @param {string} kind          Operation: create, rotate or revoke.
	 */
	const reportMutation = ( mutationError, kind ) => {
		const status = mutationError && typeof mutationError === 'object'
			? ( mutationError.status || ( mutationError.data && mutationError.data.status ) )
			: null;
		if ( typeof status === 'number' ) {
			const message = refusalMessage( kind, mutationError.code, status );
			if ( message !== '' ) {
				say( message );
				return;
			}
			say( status === 401 || status === 403 ? sessionFailureMessage() : operationFailureMessage() );
			return;
		}
		say( uncertainResultMessage() );
	};

	/** Show the one-time key dialog with the given secret value. */
	const showSecret = value => {
		secretOpenRef.current = true;
		setSecret( value );
		say( __( 'Your new key is shown once. Save it now.', 'xnetvn-agent-hub-wp' ) );
	};

	/** Close the one-time key dialog and drop the secret from state and DOM. */
	const closeSecret = () => {
		secretOpenRef.current = false;
		if ( secretRef.current ) {
			secretRef.current.value = '';
		}
		setSecret( null );
	};

	/** Copy the displayed key without announcing or logging its value. */
	const copySecret = async () => {
		const value = secretRef.current ? secretRef.current.value : '';
		if ( typeof value !== 'string' || value === '' ) {
			return;
		}
		try {
			if ( ! navigator.clipboard || typeof navigator.clipboard.writeText !== 'function' ) {
				throw new Error( 'clipboard_unavailable' );
			}
			await navigator.clipboard.writeText( value );
			say( __( 'Key copied. Store it securely before closing this window.', 'xnetvn-agent-hub-wp' ) );
		} catch ( copyError ) {
			if ( secretRef.current ) {
				secretRef.current.focus();
				secretRef.current.select();
			}
			say( __( 'Copy was unavailable. Use your keyboard copy command on the selected key.', 'xnetvn-agent-hub-wp' ) );
		}
	};

	/** Close the native action dialog and clear its transient state. */
	const closeAction = () => {
		actionRef.current = null;
		if ( actionPasswordRef.current ) {
			actionPasswordRef.current.value = '';
		}
		if ( actionDialogRef.current && actionDialogRef.current.open ) {
			try {
				actionDialogRef.current.close();
			} catch ( closeError ) {
				// The dialog was closed between the check and the call.
			}
		}
		setAction( null );
	};

	/**
	 * Ask for confirmation before a rotate or revoke request.
	 *
	 * @param {string} kind    Operation kind.
	 * @param {Object} keyRow  Key metadata.
	 * @param {any}    trigger Control that opened the dialog.
	 */
	const ask = ( kind, keyRow, trigger ) => {
		if ( pendingRef.current ) {
			return;
		}
		returnFocusRef.current = trigger || null;
		actionRef.current = { kind, key: keyRow };
		if ( actionPasswordRef.current ) {
			actionPasswordRef.current.value = '';
		}
		setAction( { kind, key: keyRow } );
	};

	/** Run one mutation at a time for this root. */
	const runMutation = async operation => {
		if ( pendingRef.current ) {
			return;
		}
		pendingRef.current = true;
		setPending( true );
		try {
			await operation();
		} finally {
			pendingRef.current = false;
			setPending( false );
			if ( actionPasswordRef.current ) {
				actionPasswordRef.current.value = '';
			}
		}
	};

	/**
	 * Apply the visible filter controls and return to the first page, or report a wrong owner.
	 *
	 * @param {boolean} moveFocus Whether a wrong owner field takes the focus.
	 */
	const applyFilters = moveFocus => {
		if ( isMalformedFilter( ownerInputRef.current, ownerFilterValue ) ) {
			showFieldErrors( { owner: ownerErrorMessage() }, moveFocus );
			return;
		}
		clearFieldError( 'owner' );
		const stateValue = stateSelectRef.current ? stateSelectRef.current.value : 'all';
		const ownerRaw = ownerInputRef.current ? ownerInputRef.current.value : '';
		filtersRef.current = {
			state: KEY_STATES.includes( stateValue ) ? stateValue : 'all',
			owner: ownerFilterValue( ownerRaw ),
		};
		failedPageRef.current = null;
		loadKeys( { page: 1 } ).catch( () => {} );
	};

	/** Reset all visible filters and reload the first page. */
	const clearFilters = () => {
		if ( stateSelectRef.current ) {
			stateSelectRef.current.value = 'all';
		}
		if ( ownerInputRef.current ) {
			ownerInputRef.current.value = '';
		}
		applyFilters( true );
	};

	/** Retry the failed page or the current page once. */
	const retryRead = () => {
		if ( loading ) {
			return;
		}
		const target = failedPageRef.current !== null ? failedPageRef.current : pageRef.current;
		failedPageRef.current = null;
		loadKeys( { page: target } ).catch( () => {} );
	};

	/** Navigate one page back. */
	const previousPage = () => {
		if ( loading || pageRef.current <= 1 ) {
			return;
		}
		failedPageRef.current = null;
		loadKeys( { page: pageRef.current - 1 } ).catch( () => {} );
	};

	/** Navigate one page forward. */
	const nextPage = () => {
		if ( loading || pageRef.current * PER_PAGE >= totalRef.current ) {
			return;
		}
		failedPageRef.current = null;
		loadKeys( { page: pageRef.current + 1 } ).catch( () => {} );
	};

	/** Create a key from the visible form fields without storing the password. */
	const handleCreate = () => {
		if ( pendingRef.current || ! showCreate ) {
			return;
		}
		const group = createGroupRef.current;
		const field = selector => ( group ? group.querySelector( selector ) : null );
		const nameNode = field( '#xnetvn-key-name' );
		const ipNode = field( '#xnetvn-key-ip' );
		const networks = splitListValue( ipNode ? ipNode.value : '' );
		const wrong = {};
		if ( ! nameNode || nameNode.value.trim() === '' ) {
			wrong.name = __( 'Enter a key name.', 'xnetvn-agent-hub-wp' );
		}
		if ( networks.some( isCertainlyBadNetwork ) ) {
			wrong.ip = networkErrorMessage();
		}
		if ( Object.keys( wrong ).length > 0 ) {
			showFieldErrors( wrong );
			return;
		}
		if ( group ) {
			const controls = Array.from( group.querySelectorAll( 'input, select, textarea' ) ).filter( control => ! control.disabled );
			if ( ! controls.every( control => control.reportValidity() ) ) {
				const invalid = controls.find( control => control.willValidate && ! control.checkValidity() );
				if ( invalid ) {
					invalid.focus();
				}
				return;
			}
		}
		const daysNode = field( '#xnetvn-key-days' );
		const tierNode = field( '#xnetvn-key-tier' );
		const denyNode = field( '#xnetvn-key-deny' );
		const tierValue = tierNode && tierNode.value ? tierNode.value : tier;
		const needsPassword = tierValue === 'destructive';
		const passwordNode = field( '#xnetvn-key-password' );
		const password = needsPassword && passwordNode ? passwordNode.value : '';
		if ( passwordNode ) {
			passwordNode.value = '';
		}
		const selectedToolsets = Array.from( group ? group.querySelectorAll( '[data-toolset]:checked' ) : [] ).map( input => input.value );
		if ( ! selectedToolsets.includes( 'system' ) ) {
			selectedToolsets.unshift( 'system' );
		}
		const data = {
			name: nameNode.value,
			expires_in_days: daysNode ? Number( daysNode.value ) : 0,
			tier_max: tierValue,
			toolsets: selectedToolsets,
			ip_allowlist: networks,
			ability_deny: denyNode ? Array.from( denyNode.selectedOptions ).map( option => option.value ) : [],
		};
		if ( needsPassword ) {
			data.current_password = password;
		}
		setFieldErrors( {} );
		returnFocusRef.current = createButtonRef.current;
		runMutation( async () => {
			try {
				let result;
				try {
					result = await request( '/keys', { method: 'POST', data } );
				} catch ( createError ) {
					setSecret( null );
					secretOpenRef.current = false;
					const status = createError && ( createError.status || ( createError.data && createError.data.status ) );
					if ( createError && createError.code === CODE_PREFIX + 'reauthentication_required' ) {
						showFieldErrors( { password: __( 'The current password is not correct. Enter it again.', 'xnetvn-agent-hub-wp' ) } );
					} else if ( status === 400 && networks.length > 0 ) {
						showFieldErrors( { ip: networkErrorMessage() } );
					} else {
						reportMutation( createError, 'create' );
					}
					loadKeys().catch( () => {} );
					return;
				}
				const createdSecret = result && typeof result.secret === 'string' ? result.secret : '';
				if ( result && typeof result === 'object' ) {
					try {
						delete result.secret;
					} catch ( deleteError ) {
						// A frozen response object cannot be modified; the value is never stored elsewhere.
					}
				}
				if ( createdSecret === '' ) {
					reportMutation( null );
					loadKeys().catch( () => {} );
					return;
				}
				showSecret( createdSecret );
				setNameValue( '' );
				try {
					await loadKeys( { quiet: true } );
				} catch ( refreshError ) {
					say( refreshFailedMessage() );
				}
			} finally {
				delete data.current_password;
				if ( createPasswordRef.current ) {
					createPasswordRef.current.value = '';
				}
			}
		} );
	};

	/** Confirm the pending rotate or revoke after reading any required password. */
	const confirmAction = () => {
		const operation = actionRef.current || action;
		if ( ! operation || pendingRef.current ) {
			return;
		}
		const needsPassword = operation.kind === 'rotate' && operation.key && operation.key.tier_max === 'destructive';
		if ( needsPassword && actionPasswordRef.current && ! actionPasswordRef.current.reportValidity() ) {
			return;
		}
		const password = needsPassword && actionPasswordRef.current ? actionPasswordRef.current.value : '';
		if ( actionPasswordRef.current ) {
			actionPasswordRef.current.value = '';
		}
		const kind = operation.kind;
		const keyRow = operation.key;
		closeAction();
		actionSentRef.current = true;
		const data = kind === 'rotate' && needsPassword ? { current_password: password } : {};
		runMutation( async () => {
			try {
				try {
					if ( kind === 'rotate' ) {
						const result = await request( '/keys/' + keyRow.id + '/rotate', { method: 'POST', data } );
						const rotatedSecret = result && typeof result.secret === 'string' ? result.secret : '';
						if ( result && typeof result === 'object' ) {
							try {
								delete result.secret;
							} catch ( deleteError ) {
								// A frozen response object cannot be modified; the value is never stored elsewhere.
							}
						}
						if ( rotatedSecret === '' ) {
							reportMutation( null );
							loadKeys().catch( () => {} );
							return;
						}
						showSecret( rotatedSecret );
					} else {
						await request( '/keys/' + keyRow.id, { method: 'DELETE' } );
						say( __( 'Key revoked.', 'xnetvn-agent-hub-wp' ) );
					}
				} catch ( mutationError ) {
					reportMutation( mutationError, kind );
					loadKeys().catch( () => {} );
					return;
				}
				try {
					await loadKeys( { quiet: true } );
				} catch ( refreshError ) {
					say( refreshFailedMessage() );
				}
			} finally {
				delete data.current_password;
				if ( actionPasswordRef.current ) {
					actionPasswordRef.current.value = '';
				}
			}
		} );
	};

	/** Change the create risk tier and clear the password when it is no longer needed. */
	const changeTier = event => {
		const next = event.target.value;
		setTier( next );
		if ( next !== 'destructive' ) {
			clearFieldError( 'password' );
			if ( createPasswordRef.current ) {
				createPasswordRef.current.value = '';
			}
		}
	};

	// Focus the first wrong field once its error is on the page and linked to it.
	useEffect( () => {
		const node = focusErrorRef.current ? document.getElementById( FIELD_ID_PREFIX + focusErrorRef.current ) : null;
		focusErrorRef.current = '';
		if ( ! node ) {
			return;
		}
		const disclosure = node.closest( 'details' );
		if ( disclosure ) {
			disclosure.open = true;
		}
		node.focus();
	}, [ fieldErrors ] );

	// Load the first page once on mount.
	useEffect( () => {
		if ( loadedRef.current ) {
			return undefined;
		}
		loadedRef.current = true;
		loadKeys().catch( () => {} );
		return undefined;
	}, [] );

	// Reflect loading and mutation activity on the mount root.
	useEffect( () => {
		setRootBusy( 'keys', loading || pending );
	}, [ loading, pending ] );

	// Focus the shown key once the modal has mounted and restore focus on close.
	useEffect( () => {
		if ( secret !== null ) {
			secretOpenRef.current = true;
			wasSecretOpenRef.current = true;
			if ( secretRef.current ) {
				secretRef.current.focus();
				secretRef.current.select();
			}
			return;
		}
		secretOpenRef.current = false;
		if ( wasSecretOpenRef.current ) {
			wasSecretOpenRef.current = false;
			restoreFocus();
		}
	}, [ secret ] );

	// Put the focus back after a confirmed rotate or revoke: its button was unavailable during the
	// request and may be gone after the list reload, so wait for both.
	useEffect( () => {
		if ( pending || loading || ! actionSentRef.current ) {
			return;
		}
		actionSentRef.current = false;
		const active = document.activeElement;
		if ( secretOpenRef.current || ( active && active !== document.body && ! active.disabled ) ) {
			return;
		}
		const opener = returnFocusRef.current;
		const target = opener && opener.isConnected && ! opener.disabled ? opener : tableRef.current;
		if ( target ) {
			target.focus();
		}
	}, [ pending, loading ] );

	// Drop credentials from state and the page on pagehide and restored Back pages.
	useEffect( () => {
		const clearCredentials = () => {
			secretOpenRef.current = false;
			setSecret( null );
			if ( secretRef.current ) {
				secretRef.current.value = '';
			}
			if ( createPasswordRef.current ) {
				createPasswordRef.current.value = '';
			}
			if ( actionPasswordRef.current ) {
				actionPasswordRef.current.value = '';
			}
			actionRef.current = null;
			setAction( null );
			if ( actionDialogRef.current && actionDialogRef.current.open ) {
				try {
					actionDialogRef.current.close();
				} catch ( closeError ) {
					// The dialog was already closed.
				}
			}
		};
		const handlePageShow = event => {
			if ( event && event.persisted ) {
				clearCredentials();
			}
		};
		window.addEventListener( 'pagehide', clearCredentials );
		window.addEventListener( 'pageshow', handlePageShow );
		return () => {
			window.removeEventListener( 'pagehide', clearCredentials );
			window.removeEventListener( 'pageshow', handlePageShow );
		};
	}, [] );

	// Open or close the native action dialog from the pending action state.
	useEffect( () => {
		const dialog = actionDialogRef.current;
		if ( ! dialog ) {
			return;
		}
		if ( action ) {
			const needsPassword = action.kind === 'rotate' && action.key && action.key.tier_max === 'destructive';
			if ( ! dialog.open ) {
				try {
					dialog.showModal();
				} catch ( openError ) {
					// A modal dialog can only be opened once per element.
				}
			}
			if ( needsPassword && actionPasswordRef.current ) {
				actionPasswordRef.current.focus();
			} else if ( confirmRef.current ) {
				confirmRef.current.focus();
			}
		} else if ( dialog.open ) {
			try {
				dialog.close();
			} catch ( closeError ) {
				// The dialog was closed between the check and the call.
			}
		}
	}, [ action ] );

	// Keep React state in sync when the native dialog closes through Escape or Cancel.
	useEffect( () => {
		const dialog = actionDialogRef.current;
		if ( ! dialog ) {
			return undefined;
		}
		const handleClose = () => {
			const hadAction = actionRef.current !== null;
			actionRef.current = null;
			setAction( null );
			if ( actionPasswordRef.current ) {
				actionPasswordRef.current.value = '';
			}
			if ( hadAction && ! secretOpenRef.current ) {
				restoreFocus();
			}
		};
		dialog.addEventListener( 'close', handleClose );
		return () => dialog.removeEventListener( 'close', handleClose );
	}, [] );

	const empty = rows !== null && ! loading && error === '' && rows.length === 0;
	const actionNeedsPassword = action !== null && action.kind === 'rotate' && action.key && action.key.tier_max === 'destructive';
	const rotateMessage = sprintf(
		/* translators: %s: key name. */
		__( 'Rotate "%s"? A new key inherits the same scope. The old key expires within 24 hours.', 'xnetvn-agent-hub-wp' ),
		action && action.key ? action.key.name : ''
	);
	const revokeMessage = sprintf(
		/* translators: %s: key name. */
		__( 'Revoke "%s"? Future requests with this key will be denied.', 'xnetvn-agent-hub-wp' ),
		action && action.key ? action.key.name : ''
	);
	const actionMessage = action === null ? '' : ( action.kind === 'rotate' ? rotateMessage : revokeMessage );

	/**
	 * Prevent Enter in the key fields from submitting the surrounding profile form.
	 *
	 * @param {Object} event Key event.
	 */
	const blockEnterSubmit = event => {
		if ( event.key !== 'Enter' ) {
			return;
		}
		const tag = event.target && event.target.tagName ? event.target.tagName : '';
		if ( tag === 'INPUT' || tag === 'SELECT' ) {
			event.preventDefault();
		}
	};

	/**
	 * Render manager-only listing filters.
	 *
	 * @return {Object|null} Filters element.
	 */
	const renderFilters = () => {
		if ( ! allOwners ) {
			return null;
		}
		const states = [
			[ 'all', __( 'All states', 'xnetvn-agent-hub-wp' ) ],
			[ 'active', __( 'Active', 'xnetvn-agent-hub-wp' ) ],
			[ 'expired', __( 'Expired', 'xnetvn-agent-hub-wp' ) ],
			[ 'revoked', __( 'Revoked', 'xnetvn-agent-hub-wp' ) ],
		];
		return h(
			'div',
			{
				className: 'xnetvn-filters',
				role: 'group',
				'aria-label': __( 'Agent Hub key filters', 'xnetvn-agent-hub-wp' ),
			},
			h(
				'p',
				null,
				h( 'label', { htmlFor: 'xnetvn-key-state' }, __( 'Key state', 'xnetvn-agent-hub-wp' ) ),
				h(
					'select',
					{
						id: 'xnetvn-key-state',
						'data-filter': 'state',
						ref: stateSelectRef,
						onChange: () => applyFilters( false ),
					},
					states.map( ( [ value, label ] ) => h( 'option', { key: value, value }, label ) )
				)
			),
			h(
				'p',
				null,
				h( 'label', { htmlFor: 'xnetvn-key-owner' }, __( 'Owner ID (optional)', 'xnetvn-agent-hub-wp' ) ),
				h( 'input', {
					id: 'xnetvn-key-owner',
					'data-filter': 'owner',
					type: 'number',
					min: '1',
					step: '1',
					inputMode: 'numeric',
					autoComplete: 'off',
					placeholder: __( 'All owners', 'xnetvn-agent-hub-wp' ),
					ref: ownerInputRef,
					onInput: () => clearFieldError( 'owner' ),
					...fieldErrorProps( fieldErrors.owner, 'xnetvn-key-owner-error' ),
				} )
			),
			fieldErrorText( fieldErrors.owner, 'xnetvn-key-owner-error' ),
			h(
				'p',
				null,
				h(
					'button',
					{ type: 'button', className: 'button', 'data-apply': '', onClick: () => applyFilters( true ) },
					__( 'Apply filters', 'xnetvn-agent-hub-wp' )
				),
				' ',
				h(
					'button',
					{ type: 'button', className: 'button', 'data-clear': '', onClick: clearFilters },
					__( 'Clear filters', 'xnetvn-agent-hub-wp' )
				)
			),
			h(
				'p',
				null,
				__( 'Filters only narrow this listing. Choosing an owner shows that owner’s keys; clearing shows every owner.', 'xnetvn-agent-hub-wp' )
			)
		);
	};

	/**
	 * Render the listing rows with safe text cells and row actions.
	 *
	 * @return {Object|Array} Table rows.
	 */
	const renderRows = () => {
		if ( ! Array.isArray( rows ) ) {
			return [];
		}
		if ( rows.length === 0 ) {
			return [ h( 'tr', { key: 'empty-row' }, h( 'td', { colSpan: 10 }, __( 'No keys found.', 'xnetvn-agent-hub-wp' ) ) ) ];
		}
		return rows.map( keyRow => {
			const ownKey = Number( keyRow.user_id ) === Number( config.userId );
			const active = keyRow.status === 'active';
			const toolsetsText = Array.isArray( keyRow.toolsets ) ? keyRow.toolsets.join( ', ' ) : '';
			return h(
				'tr',
				{ key: keyRow.id },
				h( 'td', null, keyRow.name ),
				h( 'td', null, keyRow.key_id ),
				h( 'td', null, keyRow.user_id ),
				h( 'td', null, keyRow.tier_max ),
				h( 'td', null, toolsetsText ),
				h( 'td', null, formatKeyDate( keyRow.created_at ) ),
				h( 'td', null, formatKeyDate( keyRow.last_used_at ) ),
				h( 'td', null, formatKeyDate( keyRow.expires_at ) ),
				h( 'td', null, keyRow.status ),
				h(
					'td',
					null,
					active && ownKey ? h(
						'button',
						{
							type: 'button',
							className: 'button',
							'data-mutation': 'rotate',
							disabled: pending,
							'aria-label': sprintf(
								/* translators: %s: key name. */
								__( 'Rotate key: %s', 'xnetvn-agent-hub-wp' ),
								keyRow.name
							),
							onClick: event => ask( 'rotate', keyRow, event.currentTarget ),
						},
						__( 'Rotate key', 'xnetvn-agent-hub-wp' )
					) : null,
					active && ownKey ? ' ' : null,
					active ? h(
						'button',
						{
							type: 'button',
							className: 'button',
							'data-mutation': 'revoke',
							disabled: pending,
							'aria-label': sprintf(
								/* translators: %s: key name. */
								__( 'Revoke key: %s', 'xnetvn-agent-hub-wp' ),
								keyRow.name
							),
							onClick: event => ask( 'revoke', keyRow, event.currentTarget ),
						},
						__( 'Revoke key', 'xnetvn-agent-hub-wp' )
					) : null
				)
			);
		} );
	};

	/**
	 * Render the listing table with caption and named scroll region.
	 *
	 * @return {Object} Table wrapper element.
	 */
	const renderTable = () => h(
		'div',
		{
			className: 'xnetvn-table-wrap',
			ref: tableRef,
			tabIndex: 0,
			role: 'region',
			'aria-label': __( 'Agent Hub API keys', 'xnetvn-agent-hub-wp' ),
		},
		h(
			'table',
			{ className: 'widefat striped' },
			h( 'caption', null, __( 'Agent Hub API keys', 'xnetvn-agent-hub-wp' ) ),
			h(
				'thead',
				null,
				h(
					'tr',
					null,
					[
						__( 'Name', 'xnetvn-agent-hub-wp' ),
						__( 'Key ID', 'xnetvn-agent-hub-wp' ),
						__( 'Owner', 'xnetvn-agent-hub-wp' ),
						__( 'Risk tier', 'xnetvn-agent-hub-wp' ),
						__( 'Toolsets', 'xnetvn-agent-hub-wp' ),
						__( 'Created', 'xnetvn-agent-hub-wp' ),
						__( 'Last used', 'xnetvn-agent-hub-wp' ),
						__( 'Expires', 'xnetvn-agent-hub-wp' ),
						__( 'Status', 'xnetvn-agent-hub-wp' ),
						__( 'Actions', 'xnetvn-agent-hub-wp' ),
					].map( label => h( 'th', { key: label, scope: 'col' }, label ) )
				)
			),
			h( 'tbody', { 'data-keys': '' }, renderRows() )
		)
	);

	/**
	 * Render the shared pagination controls.
	 *
	 * @return {Object} Pagination element.
	 */
	const renderPagination = () => h(
		'nav',
		{ className: 'xnetvn-pagination', 'aria-label': __( 'Result pages', 'xnetvn-agent-hub-wp' ) },
		h(
			'button',
			{ type: 'button', ...focusableButtonProps( 'button', loading || page <= 1 ), 'data-prev': '', onClick: previousPage },
			__( 'Previous page', 'xnetvn-agent-hub-wp' )
		),
		' ',
		h( 'span', { 'data-page': '' }, sprintf( __( 'Page %d', 'xnetvn-agent-hub-wp' ), page ) ),
		' ',
		h(
			'button',
			{ type: 'button', ...focusableButtonProps( 'button', loading || page * PER_PAGE >= total ), 'data-next': '', onClick: nextPage },
			__( 'Next page', 'xnetvn-agent-hub-wp' )
		)
	);

	/**
	 * Render the key creation form for an eligible owner.
	 *
	 * @return {Object|null} Creation form or protected notice.
	 */
	const renderCreate = () => {
		if ( ! eligible ) {
			return h( ProtectedNotice, { keysConfig: { canCreateUsers, userNewUrl } } );
		}
		if ( ! showCreate ) {
			return null;
		}
		const passwordRequired = tier === 'destructive';
		return h(
			'div',
			{
				'data-create-group': '',
				role: 'group',
				'aria-labelledby': 'xnetvn-create-title',
				ref: createGroupRef,
			},
			h( 'h3', { id: 'xnetvn-create-title' }, __( 'Create a key', 'xnetvn-agent-hub-wp' ) ),
			h(
				'fieldset',
				{ 'data-group-basic': '' },
				h( 'legend', null, __( 'Basic settings', 'xnetvn-agent-hub-wp' ) ),
				h(
					'p',
					null,
					h( 'label', { htmlFor: 'xnetvn-key-name' }, __( 'Key name', 'xnetvn-agent-hub-wp' ) ),
					h( 'input', {
						id: 'xnetvn-key-name',
						'data-field': 'name',
						type: 'text',
						maxLength: 100,
						required: true,
						value: nameValue,
						onChange: event => {
							setNameValue( event.target.value );
							clearFieldError( 'name' );
						},
						...fieldErrorProps( fieldErrors.name, 'xnetvn-key-name-error' ),
					} )
				),
				fieldErrorText( fieldErrors.name, 'xnetvn-key-name-error' ),
				h(
					'p',
					null,
					h( 'label', { htmlFor: 'xnetvn-key-days' }, __( 'Expires in days', 'xnetvn-agent-hub-wp' ) ),
					h( 'input', {
						id: 'xnetvn-key-days',
						'data-field': 'expires_in_days',
						type: 'number',
						min: '1',
						max: String( maxDays ),
						defaultValue: String( defaultDays ),
						required: true,
					} )
				),
				h(
					'p',
					null,
					h( 'label', { htmlFor: 'xnetvn-key-tier' }, __( 'Risk tier', 'xnetvn-agent-hub-wp' ) ),
					h(
						'select',
						{
							id: 'xnetvn-key-tier',
							'data-field': 'tier_max',
							'aria-describedby': 'xnetvn-tier-help',
							value: tier,
							onChange: changeTier,
						},
						allowedTiers.map( value => h( 'option', { key: value, value }, tierHelp( value ) ) )
					)
				),
				h(
					'p',
					{ id: 'xnetvn-tier-help' },
					__( 'Choose the lowest tier needed. Your current WordPress permissions still apply. Destructive keys require your current password.', 'xnetvn-agent-hub-wp' )
				),
				h(
					'p',
					{ 'data-default-expiry': '' },
					sprintf(
						/* translators: 1: default expiry in days, 2: maximum key lifetime in days. */
						__( 'Keys expire after %1$d days by default; the longest allowed lifetime is %2$d days.', 'xnetvn-agent-hub-wp' ),
						defaultDays,
						maxDays
					)
				),
				h(
					'p',
					{ 'data-password-group': '', hidden: ! passwordRequired },
					h( 'label', { htmlFor: 'xnetvn-key-password' }, __( 'Current password', 'xnetvn-agent-hub-wp' ) ),
					h( 'input', {
						id: 'xnetvn-key-password',
						'data-field': 'current_password',
						type: 'password',
						autoComplete: 'current-password',
						required: passwordRequired,
						ref: createPasswordRef,
						onInput: () => clearFieldError( 'password' ),
						...fieldErrorProps( fieldErrors.password, 'xnetvn-key-password-error' ),
					} )
				),
				fieldErrorText( fieldErrors.password, 'xnetvn-key-password-error' ),
				h(
					'fieldset',
					null,
					h( 'legend', null, __( 'Enabled toolsets', 'xnetvn-agent-hub-wp' ) ),
					allowedToolsets.map( set => h(
						'label',
						{ key: set, className: 'xnetvn-choice' },
						h( 'input', {
							type: 'checkbox',
							'data-toolset': '',
							value: set,
							defaultChecked: set === 'system',
							disabled: set === 'system',
						} ),
						' ',
						set
					) ),
					h( 'p', null, __( 'System is always enabled. Other toolsets limit which groups this key can use.', 'xnetvn-agent-hub-wp' ) )
				)
			),
			h(
				'details',
				{ 'data-group-advanced': '' },
				h( 'summary', null, __( 'Advanced settings', 'xnetvn-agent-hub-wp' ) ),
				h(
					'p',
					null,
					h( 'label', { htmlFor: 'xnetvn-key-ip' }, __( 'Allowed IP networks (optional)', 'xnetvn-agent-hub-wp' ) ),
					h( 'textarea', {
						id: 'xnetvn-key-ip',
						'data-field': 'ip_allowlist',
						rows: 3,
						onInput: () => clearFieldError( 'ip' ),
						...fieldErrorProps( fieldErrors.ip, 'xnetvn-key-ip-error', 'xnetvn-ip-help' ),
					} )
				),
				fieldErrorText( fieldErrors.ip, 'xnetvn-key-ip-error' ),
				h( 'p', { id: 'xnetvn-ip-help' }, __( 'One CIDR range per line, for example 203.0.113.0/24. Leave empty for no key-specific IP restriction.', 'xnetvn-agent-hub-wp' ) ),
				h(
					'p',
					null,
					h( 'label', { htmlFor: 'xnetvn-key-deny' }, __( 'Blocked abilities', 'xnetvn-agent-hub-wp' ) ),
					h(
						'select',
						{ id: 'xnetvn-key-deny', 'data-field': 'ability_deny', multiple: true, size: 5 },
						abilityNames.map( ability => h( 'option', { key: ability, value: ability }, ability ) )
					)
				)
			),
			h(
				'button',
				{
					type: 'button',
					className: 'button button-primary',
					'data-create': '',
					ref: createButtonRef,
					onClick: handleCreate,
				},
				__( 'Create key', 'xnetvn-agent-hub-wp' )
			)
		);
	};

	/**
	 * Render the native confirmation dialog for rotate and revoke.
	 *
	 * @return {Object} Dialog element.
	 */
	const renderActionDialog = () => h(
		'dialog',
		{ 'data-action-dialog': '', ref: actionDialogRef, 'aria-labelledby': 'xnetvn-action-title' },
		h( 'h3', { id: 'xnetvn-action-title' }, __( 'Confirm key operation', 'xnetvn-agent-hub-wp' ) ),
		h( 'p', { 'data-action-message': '' }, actionMessage ),
		h(
			'p',
			{ 'data-action-password-group': '', hidden: ! actionNeedsPassword },
			h( 'label', { htmlFor: 'xnetvn-action-password' }, __( 'Current password', 'xnetvn-agent-hub-wp' ) ),
			h( 'input', {
				id: 'xnetvn-action-password',
				type: 'password',
				autoComplete: 'current-password',
				required: actionNeedsPassword,
				ref: actionPasswordRef,
			} )
		),
		h(
			'p',
			null,
			h(
				'button',
				{ type: 'button', className: 'button button-primary', 'data-confirm': '', ref: confirmRef, disabled: pending, onClick: confirmAction },
				__( 'Confirm', 'xnetvn-agent-hub-wp' )
			),
			' ',
			h(
				'button',
				{ type: 'button', className: 'button', 'data-cancel': '', onClick: () => { closeAction(); if ( ! secretOpenRef.current ) { restoreFocus(); } } },
				__( 'Cancel', 'xnetvn-agent-hub-wp' )
			)
		)
	);

	/**
	 * Render the self-profile notification preference with its explicit nonce.
	 *
	 * @return {Object|null} Notification block.
	 */
	const renderNotifications = () => {
		if ( ! notifications ) {
			return null;
		}
		const nonceName = typeof notifications.nonceName === 'string' ? notifications.nonceName : 'xnetvn_agent_hub_wp_notifications_nonce';
		const fieldName = typeof notifications.name === 'string' ? notifications.name : 'xnetvn_agent_hub_wp_notifications';
		return h(
			'div',
			{ className: 'xnetvn-notifications', 'data-notifications': '' },
			h( 'input', { type: 'hidden', name: nonceName, value: typeof notifications.nonce === 'string' ? notifications.nonce : '' } ),
			h(
				'p',
				null,
				h(
					'label',
					null,
					h( 'input', {
						type: 'checkbox',
						name: fieldName,
						value: '1',
						checked: notificationsEnabled,
						onChange: event => setNotificationsEnabled( event.target.checked ),
					} ),
					' ',
					__( 'Email me about key creation, administrator revocation, expiry and unusual use.', 'xnetvn-agent-hub-wp' )
				)
			)
		);
	};

	return h(
		'div',
		{ className: 'xnetvn-keys', onKeyDown: blockEnterSubmit },
		standalone ? h( 'p', { className: 'xnetvn-status', role: 'status', 'aria-live': 'polite' }, localMessage ) : null,
		h(
			'p',
			{ className: 'xnetvn-loading', 'data-loading': '', role: 'status', 'aria-live': 'polite', hidden: ! loading },
			__( 'Loading…', 'xnetvn-agent-hub-wp' )
		),
		h(
			'div',
			{ className: 'xnetvn-error', 'data-error': '', role: 'alert', hidden: error === '' },
			h( 'p', { 'data-error-text': '' }, error ),
			h(
				'button',
				{ type: 'button', className: 'button', 'data-retry': '', disabled: loading, onClick: retryRead },
				__( 'Try again', 'xnetvn-agent-hub-wp' )
			)
		),
		h(
			'p',
			{
				className: 'xnetvn-empty',
				'data-empty': '',
				role: 'status',
			},
			// The region stays on the page, so a new text in it is announced.
			empty ? __( 'No keys found.', 'xnetvn-agent-hub-wp' ) : ''
		),
		renderFilters(),
		renderTable(),
		renderPagination(),
		renderCreate(),
		renderNotifications(),
		renderActionDialog(),
		secret !== null ? h( SecretDialog, { secret, inputRef: secretRef, onSaved: closeSecret, onCopy: copySecret } ) : null
	);
}
