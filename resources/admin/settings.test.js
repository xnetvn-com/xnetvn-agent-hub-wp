/**
 * Pure tests for the Settings screen payload and error helpers.
 */
import {
	draftPayload,
	draftsFromSettings,
	readSettingsErrorParams,
	settingsDirty,
	validateSettingsDrafts,
} from './settings.js';
import { resetLocaleData, setLocaleData } from '@wordpress/i18n';

const GROUPS = [
	{
		id: 'access',
		title: 'Access',
		fields: [
			{ name: 'enabled', type: 'boolean', label: 'Enabled', help: 'Help' },
			{ name: 'allowed_roles_override', type: 'list', label: 'Roles', help: 'Help' },
			{ name: 'tier_ceiling', type: 'select', label: 'Tier', help: 'Help', options: [ 'read', 'write', 'destructive' ] },
		],
	},
	{
		id: 'limits',
		title: 'Limits',
		fields: [
			{ name: 'max_keys_per_user', type: 'integer', label: 'Keys', help: 'Help', min: 1, max: 10 },
		],
	},
	{
		id: 'network',
		title: 'Network',
		fields: [
			{ name: 'allowed_origins', type: 'list', label: 'Origins', help: 'Help' },
		],
	},
];

const STORED = {
	enabled: false,
	allowed_roles_override: null,
	tier_ceiling: 'write',
	max_keys_per_user: 5,
	allowed_origins: [],
};

test( 'drafts and payload keep role override off as null and on as a list', () => {
	const off = draftsFromSettings( GROUPS, STORED );
	expect( off.allowed_roles_override_mode ).toBe( false );
	expect( draftPayload( GROUPS, off ).allowed_roles_override ).toBeNull();

	const on = Object.assign( {}, off, { allowed_roles_override_mode: true } );
	expect( draftPayload( GROUPS, on ).allowed_roles_override ).toEqual( [] );

	const listed = Object.assign( {}, on, { allowed_roles_override: 'editor\nauthor' } );
	expect( draftPayload( GROUPS, listed ).allowed_roles_override ).toEqual( [ 'editor', 'author' ] );
	expect( Object.prototype.hasOwnProperty.call( draftPayload( GROUPS, listed ), 'allowed_roles_override_mode' ) ).toBe( false );
	expect( draftPayload( GROUPS, listed ).allowed_origins ).toEqual( [] );
} );

test( 'validation accepts bounded integers and rejects out-of-range values without echoing them', () => {
	const drafts = draftsFromSettings( GROUPS, STORED );
	expect( validateSettingsDrafts( GROUPS, drafts ) ).toEqual( { errors: {}, first: '' } );

	const invalid = Object.assign( {}, drafts, { max_keys_per_user: '999' } );
	const result = validateSettingsDrafts( GROUPS, invalid );
	expect( result.first ).toBe( 'max_keys_per_user' );
	expect( result.errors.max_keys_per_user ).toContain( '1' );
	expect( result.errors.max_keys_per_user ).toContain( '10' );
	expect( result.errors.max_keys_per_user ).not.toContain( '999' );
	const blank = validateSettingsDrafts( GROUPS, Object.assign( {}, drafts, { max_keys_per_user: '' } ) );
	expect( blank.first ).toBe( 'max_keys_per_user' );
	expect( blank.errors.max_keys_per_user ).not.toBe( '' );
} );

test( 'dirty state compares visible drafts with stored values', () => {
	const drafts = draftsFromSettings( GROUPS, STORED );
	expect( settingsDirty( GROUPS, drafts, STORED ) ).toBe( false );
	expect( settingsDirty( GROUPS, Object.assign( {}, drafts, { max_keys_per_user: '6' } ), STORED ) ).toBe( true );
	expect( settingsDirty( GROUPS, Object.assign( {}, drafts, { allowed_roles_override: 'editor' } ), STORED ) ).toBe( true );
} );

test( 'field-keyed server errors keep fixed messages only for known fields', () => {
	const error = {
		code: 'xnetvn_agent_hub_wp_invalid_settings',
		message: 'One or more settings are invalid.',
		data: { status: 400, params: { allowed_origins: 'Invalid allowed origin.', unknown: 'Ignored', empty: '' } },
	};
	const fields = readSettingsErrorParams( error, [ 'allowed_origins', 'empty' ] );
	expect( fields ).toEqual( { allowed_origins: 'Invalid allowed origin.' } );
	expect( readSettingsErrorParams( { data: { status: 503 } }, [ 'allowed_origins' ] ) ).toEqual( {} );
} );

test( 'known server messages are shown translated', () => {
	const known = [
		'Invalid allowed origin.',
		'Invalid IP constraint.',
		'Invalid MIME restriction.',
		'Unknown WordPress role.',
		'Unsupported trusted proxy header.',
		'Invalid list item.',
		'Invalid list setting.',
	];
	setLocaleData( Object.fromEntries( known.map( text => [ text, [ `Việt ${ text }` ] ] ) ), 'xnetvn-agent-hub-wp' );
	try {
		known.forEach( text => {
			expect( readSettingsErrorParams( { data: { status: 400, params: { allowed_origins: text } } }, [ 'allowed_origins' ] ) ).toEqual( { allowed_origins: `Việt ${ text }` } );
		} );
	} finally {
		resetLocaleData( {}, 'xnetvn-agent-hub-wp' );
	}
} );

test( 'an unknown server message gives the fixed fallback and is never repeated', () => {
	[ 'allowed_origins[0] must be at most 191 characters long.', 'constructor' ].forEach( text => {
		expect( readSettingsErrorParams( { data: { status: 400, params: { allowed_origins: text } } }, [ 'allowed_origins' ] ) ).toEqual( {
			allowed_origins: 'The server did not accept this value. Check its format, its length and the number of entries, and save again.',
		} );
	} );
} );
