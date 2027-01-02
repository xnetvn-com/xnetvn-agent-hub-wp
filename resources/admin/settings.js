/**
 * Settings screen.
 *
 * Renders native labeled controls from server-provided metadata, validates
 * numeric bounds in the browser, and saves through the management REST route
 * with the cookie nonce. Server validation errors are keyed by setting name
 * and shown beside the matching field without echoing submitted values.
 */
import { createElement as h, useCallback, useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { config, request } from './client.js';
import { focusableButtonProps, splitListValue } from './helpers.js';

/** Draft key of the role list mode checkbox; never sent to the REST route. */
export const ROLE_MODE_KEY = 'allowed_roles_override_mode';

/**
 * Collect the settings metadata and initial values from the localized config.
 *
 * @return {{groups: Array<Object>, fields: Object, labels: Object}} Screen metadata.
 */
function readSettingsConfig() {
	const settings = config.settings && typeof config.settings === 'object' ? config.settings : {};
	const groups = Array.isArray( settings.groups ) ? settings.groups : [];
	const fields = settings.fields && typeof settings.fields === 'object' && ! Array.isArray( settings.fields ) ? settings.fields : {};
	return {
		groups,
		fields,
		labels: {
			roleModeLabel: typeof settings.roleModeLabel === 'string' ? settings.roleModeLabel : '',
			roleModeHelp: typeof settings.roleModeHelp === 'string' ? settings.roleModeHelp : '',
			listNote: typeof settings.listNote === 'string' ? settings.listNote : '',
			trashNote: typeof settings.trashNote === 'string' ? settings.trashNote : '',
		},
	};
}

/**
 * Return every field descriptor in group order.
 *
 * @param {Array<Object>} groups Settings groups.
 * @return {Array<Object>} Field descriptors.
 */
export function settingsFields( groups ) {
	const fields = [];
	( Array.isArray( groups ) ? groups : [] ).forEach( group => {
		if ( group && Array.isArray( group.fields ) ) {
			group.fields.forEach( field => {
				if ( field && typeof field.name === 'string' ) {
					fields.push( field );
				}
			} );
		}
	} );
	return fields;
}

/**
 * Convert stored settings into editable draft values.
 *
 * @param {Array<Object>} groups Settings groups.
 * @param {Object}        values Validated settings from the localized config or REST.
 * @return {Object} Draft map keyed by setting name and role mode.
 */
export function draftsFromSettings( groups, values ) {
	const source = values && typeof values === 'object' && ! Array.isArray( values ) ? values : {};
	const drafts = {};
	settingsFields( groups ).forEach( field => {
		const value = source[ field.name ];
		if ( field.type === 'boolean' ) {
			drafts[ field.name ] = value === true;
		} else if ( field.type === 'integer' ) {
			drafts[ field.name ] = value === null || value === undefined ? '' : String( value );
		} else if ( field.type === 'select' ) {
			drafts[ field.name ] = typeof value === 'string' ? value : '';
		} else {
			drafts[ field.name ] = Array.isArray( value ) ? value.join( '\n' ) : '';
		}
	} );
	drafts[ ROLE_MODE_KEY ] = source.allowed_roles_override !== null && source.allowed_roles_override !== undefined;
	return drafts;
}

/**
 * Convert draft values into the REST PUT payload for the 24 stored fields.
 *
 * @param {Array<Object>} groups Settings groups.
 * @param {Object}        drafts Draft map.
 * @return {Object} Settings payload.
 */
export function draftPayload( groups, drafts ) {
	const payload = {};
	const modeOn = drafts[ ROLE_MODE_KEY ] === true;
	settingsFields( groups ).forEach( field => {
		const draft = drafts[ field.name ];
		if ( field.type === 'boolean' ) {
			payload[ field.name ] = draft === true;
		} else if ( field.type === 'integer' ) {
			payload[ field.name ] = Number( draft );
		} else if ( field.type === 'select' ) {
			payload[ field.name ] = typeof draft === 'string' ? draft : '';
		} else if ( field.name === 'allowed_roles_override' ) {
			payload[ field.name ] = modeOn ? splitListValue( draft ) : null;
		} else {
			payload[ field.name ] = splitListValue( draft );
		}
	} );
	return payload;
}

/**
 * Validate numeric draft fields against the published bounds.
 *
 * @param {Array<Object>} groups Settings groups.
 * @param {Object}        drafts Draft map.
 * @return {{errors: Object, first: string}} Field errors and the first invalid field name.
 */
export function validateSettingsDrafts( groups, drafts ) {
	const errors = {};
	let first = '';
	settingsFields( groups ).forEach( field => {
		if ( field.type !== 'integer' ) {
			return;
		}
		const raw = typeof drafts[ field.name ] === 'string' ? drafts[ field.name ].trim() : '';
		const min = Number.isInteger( field.min ) ? field.min : 1;
		const max = Number.isInteger( field.max ) ? field.max : 4194304;
		const parsed = /^[0-9]+$/.test( raw ) ? Number( raw ) : Number.NaN;
		if ( Number.isNaN( parsed ) || parsed < min || parsed > max ) {
			errors[ field.name ] = sprintf(
				/* translators: 1: minimum allowed number, 2: maximum allowed number. */
				__( 'Enter a whole number from %1$d to %2$d.', 'xnetvn-agent-hub-wp' ),
				min,
				max
			);
			if ( first === '' ) {
				first = field.name;
			}
		}
	} );
	return { errors, first };
}

/**
 * Whether any draft differs from the last stored settings.
 *
 * @param {Array<Object>} groups Settings groups.
 * @param {Object}        drafts Draft map.
 * @param {Object}        stored Stored settings.
 * @return {boolean} True when a save is pending.
 */
export function settingsDirty( groups, drafts, stored ) {
	const base = draftsFromSettings( groups, stored );
	if ( drafts[ ROLE_MODE_KEY ] !== base[ ROLE_MODE_KEY ] ) {
		return true;
	}
	return settingsFields( groups ).some( field => drafts[ field.name ] !== base[ field.name ] );
}

/**
 * Translate one fixed English message of PUT /settings. The known texts are
 * those of WpSiteSettings::validated_field(); any other text, such as a schema
 * message of WordPress, gives one general sentence and is never repeated.
 *
 * @param {string} message Message from the REST answer.
 * @return {string} Translated message.
 */
function serverFieldMessage( message ) {
	const known = {
		'Invalid allowed origin.': __( 'Invalid allowed origin.', 'xnetvn-agent-hub-wp' ),
		'Invalid IP constraint.': __( 'Invalid IP constraint.', 'xnetvn-agent-hub-wp' ),
		'Invalid MIME restriction.': __( 'Invalid MIME restriction.', 'xnetvn-agent-hub-wp' ),
		'Unknown WordPress role.': __( 'Unknown WordPress role.', 'xnetvn-agent-hub-wp' ),
		'Unsupported trusted proxy header.': __( 'Unsupported trusted proxy header.', 'xnetvn-agent-hub-wp' ),
		'Invalid list item.': __( 'Invalid list item.', 'xnetvn-agent-hub-wp' ),
		'Invalid list setting.': __( 'Invalid list setting.', 'xnetvn-agent-hub-wp' ),
	};
	return Object.prototype.hasOwnProperty.call( known, message )
		? known[ message ]
		: __( 'The server did not accept this value. Check its format, its length and the number of entries, and save again.', 'xnetvn-agent-hub-wp' );
}

/**
 * Read translated validation messages from a REST error payload.
 *
 * @param {any}                 error   Rejected request value.
 * @param {Array<string>}       allowed Known setting names.
 * @return {Object} Messages keyed by known setting name.
 */
export function readSettingsErrorParams( error, allowed ) {
	const result = {};
	const data = error && typeof error === 'object' && error.data && typeof error.data === 'object' && ! Array.isArray( error.data ) ? error.data : null;
	const params = data && data.params && typeof data.params === 'object' && ! Array.isArray( data.params ) ? data.params : null;
	if ( params ) {
		Object.keys( params ).forEach( field => {
			if ( allowed.includes( field ) && typeof params[ field ] === 'string' && params[ field ] !== '' ) {
				result[ field ] = serverFieldMessage( params[ field ] );
			}
		} );
	}
	return result;
}

/**
 * Read the HTTP status carried by a rejected REST response.
 *
 * @param {any} error Rejected request value.
 * @return {number} Numeric status, or 0 when unknown.
 */
function errorStatus( error ) {
	if ( ! error || typeof error !== 'object' ) {
		return 0;
	}
	if ( error.data && typeof error.data === 'object' && typeof error.data.status === 'number' ) {
		return error.data.status;
	}
	return typeof error.status === 'number' ? error.status : 0;
}

/**
 * Fixed session-expired copy for management screens.
 *
 * @return {string} Translated sentence.
 */
function sessionMessage() {
	return __( 'Your session may have expired. Reload the page and log in again.', 'xnetvn-agent-hub-wp' );
}

/**
 * Fixed copy when the service cannot answer.
 *
 * @return {string} Translated sentence.
 */
function unavailableMessage() {
	return __( 'The settings could not be saved because the service is unavailable. Try again later.', 'xnetvn-agent-hub-wp' );
}

/**
 * Fixed copy when a save answer is lost or the response is malformed.
 *
 * @return {string} Translated sentence.
 */
function unknownResultMessage() {
	return __( 'The settings may not have been saved. Reload the page to check the stored values before trying again.', 'xnetvn-agent-hub-wp' );
}

/**
 * Fixed copy for a rejected save without a field-specific message.
 *
 * @return {string} Translated sentence.
 */
function invalidSaveMessage() {
	return __( 'The settings were not saved, and the server did not say which setting is wrong. Check your changes and try again.', 'xnetvn-agent-hub-wp' );
}

/**
 * Fixed copy above the fields when the server rejected named settings.
 *
 * @return {string} Translated sentence.
 */
function rejectedSaveMessage() {
	return __( 'Nothing was saved. Correct the marked fields and save again. Your other changes are still on this page.', 'xnetvn-agent-hub-wp' );
}

/**
 * Render one field error message.
 *
 * @param {string} name    Setting name, used for the id that the control refers to.
 * @param {string} message Fixed safe error message.
 * @return {Object} Alert paragraph.
 */
function fieldErrorNode( name, message ) {
	return h( 'p', { className: 'xnetvn-field-error', id: `xnetvn-error-${ name }`, 'data-field-error': '', role: 'alert', tabIndex: -1 }, message );
}

/**
 * Render the Settings screen inside the shared shell.
 *
 * @return {Object} Element tree.
 */
export function Settings() {
	const meta = useMemo( readSettingsConfig, [] );
	const { groups, fields, labels } = meta;
	const [ stored, setStored ] = useState( () => fields );
	const [ drafts, setDrafts ] = useState( () => draftsFromSettings( groups, fields ) );
	const [ fieldErrors, setFieldErrors ] = useState( {} );
	const [ generalError, setGeneralError ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	const rootRef = useRef( null );
	const savingRef = useRef( false );
	const dirty = useMemo( () => settingsDirty( groups, drafts, stored ), [ groups, drafts, stored ] );
	const dirtyRef = useRef( dirty );
	dirtyRef.current = dirty;
	const fieldNames = useMemo( () => settingsFields( groups ).map( field => field.name ), [ groups ] );

	// Warn before leaving only while unsaved edits exist.
	useEffect( () => {
		const handleBeforeUnload = event => {
			if ( ! dirtyRef.current ) {
				return undefined;
			}
			event.preventDefault();
			event.returnValue = true;
			return '';
		};
		window.addEventListener( 'beforeunload', handleBeforeUnload );
		return () => window.removeEventListener( 'beforeunload', handleBeforeUnload );
	}, [] );

	/**
	 * Update one draft and clear its visible error.
	 *
	 * @param {string} name  Setting name or role mode key.
	 * @param {any}    value Next draft value.
	 */
	const changeDraft = useCallback( ( name, value ) => {
		setDrafts( previous => Object.assign( {}, previous, { [ name ]: value } ) );
		const errorKey = name === ROLE_MODE_KEY ? 'allowed_roles_override' : name;
		setFieldErrors( previous => {
			if ( ! previous[ errorKey ] ) {
				return previous;
			}
			const next = Object.assign( {}, previous );
			delete next[ errorKey ];
			return next;
		} );
	}, [] );

	/**
	 * Focus the control of one field inside the current screen root.
	 *
	 * @param {string} name Setting name.
	 */
	const focusField = useCallback( name => {
		const root = rootRef.current;
		if ( ! root || ! name ) {
			return;
		}
		const control = root.querySelector( `#xnetvn-setting-${ name }` );
		if ( control && typeof control.focus === 'function' ) {
			control.focus();
			return;
		}
		const container = root.querySelector( `[data-field="${ name }"]` );
		const fallback = container ? container.querySelector( '[data-field-error]' ) : null;
		if ( fallback && typeof fallback.focus === 'function' ) {
			fallback.focus();
		}
	}, [] );

	/**
	 * Show field-keyed errors and keep every typed value. The stored values do
	 * not change, so the screen stays unsaved and still warns before leaving.
	 *
	 * @param {Object} params Fixed messages keyed by setting name.
	 */
	const applyServerErrors = useCallback( params => {
		setFieldErrors( params );
		setGeneralError( rejectedSaveMessage() );
		focusField( Object.keys( params )[ 0 ] );
	}, [ focusField ] );
	const draftsRef = useRef( drafts );
	draftsRef.current = drafts;

	/**
	 * Validate and submit every setting through the REST route.
	 */
	const save = useCallback( async () => {
		if ( savingRef.current ) {
			return;
		}
		setGeneralError( '' );
		const validation = validateSettingsDrafts( groups, draftsRef.current );
		if ( validation.first !== '' ) {
			setFieldErrors( validation.errors );
			focusField( validation.first );
			return;
		}
		const payload = draftPayload( groups, draftsRef.current );
		savingRef.current = true;
		setSaving( true );
		try {
			const result = await request( '/settings', { method: 'PUT', data: payload } );
			if ( ! result || typeof result !== 'object' || Array.isArray( result ) ) {
				const failure = new Error( 'invalid_settings_response' );
				failure.data = { status: 503 };
				throw failure;
			}
			setStored( result );
			setDrafts( draftsFromSettings( groups, result ) );
			setFieldErrors( {} );
			setGeneralError( '' );
		} catch ( requestError ) {
			const status = errorStatus( requestError );
			const params = readSettingsErrorParams( requestError, fieldNames );
			if ( status === 400 && Object.keys( params ).length > 0 ) {
				applyServerErrors( params );
			} else if ( status === 401 || status === 403 ) {
				const message = sessionMessage();
				setGeneralError( message );
			} else if ( status === 400 ) {
				setGeneralError( invalidSaveMessage() );
			} else if ( status === 503 ) {
				setGeneralError( unavailableMessage() );
			} else {
				setGeneralError( unknownResultMessage() );
			}
		} finally {
			savingRef.current = false;
			setSaving( false );
		}
	}, [ groups, fieldNames, applyServerErrors, focusField ] );

	/**
	 * Render one stored setting control with its label, help, warning and error.
	 *
	 * @param {Object} field Field descriptor.
	 * @return {Object} Field element.
	 */
	const renderField = field => {
		const { name, type } = field;
		const id = `xnetvn-setting-${ name }`;
		const helpId = `xnetvn-help-${ name }`;
		const warningId = `xnetvn-warning-${ name }`;
		const error = fieldErrors[ name ];
		const describedBy = [
			helpId,
			field.warning ? warningId : '',
			name === 'tier_ceiling' ? 'xnetvn-tier-trash' : '',
			error ? `xnetvn-error-${ name }` : '',
		].filter( Boolean ).join( ' ' );
		const invalid = error ? true : undefined;
		const warningNode = field.warning
			? h( 'p', { className: 'xnetvn-warning', id: warningId }, field.warning )
			: null;
		const errorNode = error ? fieldErrorNode( name, error ) : null;

		if ( type === 'boolean' ) {
			return h(
				'div',
				{ key: name, className: 'xnetvn-field xnetvn-field-boolean', 'data-field': name },
				h( 'p', { className: 'xnetvn-choice' },
					h( 'input', {
						id,
						type: 'checkbox',
						checked: drafts[ name ] === true,
						onChange: event => changeDraft( name, event.target.checked ),
						'aria-describedby': describedBy,
						'aria-invalid': invalid,
					} ),
					h( 'label', { htmlFor: id }, field.label )
				),
				h( 'p', { className: 'xnetvn-help', id: helpId }, field.help ),
				warningNode,
				errorNode
			);
		}

		if ( type === 'integer' ) {
			return h(
				'div',
				{ key: name, className: 'xnetvn-field', 'data-field': name },
				h( 'label', { htmlFor: id }, field.label ),
				h( 'input', {
					id,
					type: 'number',
					min: String( field.min ),
					max: String( field.max ),
					value: typeof drafts[ name ] === 'string' ? drafts[ name ] : '',
					required: true,
					onChange: event => changeDraft( name, event.target.value ),
					'aria-describedby': describedBy,
					'aria-invalid': invalid,
				} ),
				h( 'p', { className: 'xnetvn-help', id: helpId }, field.help ),
				warningNode,
				errorNode
			);
		}

		if ( type === 'select' ) {
			const options = Array.isArray( field.options ) && field.options.length > 0
				? field.options
				: [ 'read', 'write', 'destructive' ];
			const select = h(
				'select',
				{
					id,
					value: typeof drafts[ name ] === 'string' ? drafts[ name ] : '',
					onChange: event => changeDraft( name, event.target.value ),
					'aria-describedby': describedBy,
					'aria-invalid': invalid,
				},
				options.map( option => h( 'option', { key: option, value: option }, option ) )
			);
			return h(
				'div',
				{ key: name, className: 'xnetvn-field', 'data-field': name },
				h( 'label', { htmlFor: id }, field.label ),
				select,
				h( 'p', { className: 'xnetvn-help', id: helpId }, field.help ),
				name === 'tier_ceiling'
					? h( 'p', { className: 'xnetvn-help xnetvn-tier-trash', id: 'xnetvn-tier-trash' }, labels.trashNote )
					: null,
				warningNode,
				errorNode
			);
		}

		const textarea = h( 'textarea', {
			id,
			rows: 3,
			value: typeof drafts[ name ] === 'string' ? drafts[ name ] : '',
			spellCheck: false,
			onChange: event => changeDraft( name, event.target.value ),
			'aria-describedby': describedBy,
			'aria-invalid': invalid,
		} );
		if ( name === 'allowed_roles_override' ) {
			const modeId = `xnetvn-setting-${ ROLE_MODE_KEY }`;
			return h(
				'div',
				{ key: name, className: 'xnetvn-field', 'data-field': name },
				h(
					'div',
					{ className: 'xnetvn-field xnetvn-role-mode', 'data-field': ROLE_MODE_KEY },
					h( 'p', { className: 'xnetvn-choice' },
						h( 'input', {
							id: modeId,
							type: 'checkbox',
							checked: drafts[ ROLE_MODE_KEY ] === true,
							onChange: event => changeDraft( ROLE_MODE_KEY, event.target.checked ),
							'aria-describedby': 'xnetvn-help-allowed_roles_override-mode',
						} ),
						h( 'label', { htmlFor: modeId }, labels.roleModeLabel )
					),
					h( 'p', { className: 'xnetvn-help', id: 'xnetvn-help-allowed_roles_override-mode' }, labels.roleModeHelp )
				),
				h( 'label', { htmlFor: id }, field.label ),
				textarea,
				h( 'p', { className: 'xnetvn-help', id: helpId }, field.help ),
				warningNode,
				errorNode
			);
		}
		return h(
			'div',
			{ key: name, className: 'xnetvn-field', 'data-field': name },
			h( 'label', { htmlFor: id }, field.label ),
			textarea,
			h( 'p', { className: 'xnetvn-help', id: helpId }, field.help ),
			warningNode,
			errorNode
		);
	};

	if ( groups.length === 0 ) {
		return h( 'p', { className: 'xnetvn-error', role: 'alert' }, __( 'Settings metadata is unavailable. Reload the page.', 'xnetvn-agent-hub-wp' ) );
	}

	return h(
		'div',
		{ className: 'xnetvn-settings', ref: rootRef },
		generalError
			? h( 'p', { className: 'xnetvn-error xnetvn-settings-error', 'data-settings-error': '', role: 'alert' }, generalError )
			: null,
		groups.map( group => h(
			'section',
			{
				key: group.id,
				className: 'xnetvn-settings-group',
				'data-group': group.id,
				'aria-labelledby': `xnetvn-group-${ group.id }`,
			},
			h( 'h2', { id: `xnetvn-group-${ group.id }` }, group.title ),
			h( 'p', { className: 'xnetvn-help' }, group.help ),
			( Array.isArray( group.fields ) ? group.fields : [] ).map( renderField )
		) ),
		labels.listNote ? h( 'p', { className: 'xnetvn-help' }, labels.listNote ) : null,
		h(
			'p',
			{ className: 'xnetvn-settings-actions' },
			h(
				'button',
				{
					type: 'button',
					...focusableButtonProps( 'button button-primary', saving ),
					'data-save': '',
					onClick: save,
				},
				__( 'Save settings', 'xnetvn-agent-hub-wp' )
			)
		)
	);
}
