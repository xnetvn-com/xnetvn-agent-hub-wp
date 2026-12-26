import { checklistState, formatCleanup, formatFact, statusFacts } from './helpers.js';

test( 'checklistState maps the five Overview items to real status fields', () => {
	expect( checklistState( {} ).map( item => [ item.id, item.done ] ) ).toEqual( [
		[ 'adapter', false ],
		[ 'server', false ],
		[ 'account', false ],
		[ 'key', false ],
		[ 'application', false ],
	] );
	expect( checklistState( {
		adapter: { supported: true },
		enabled: true,
		has_eligible_account: true,
		active_key_count: 2,
		has_used_key: true,
	} ).map( item => [ item.id, item.done ] ) ).toEqual( [
		[ 'adapter', true ],
		[ 'server', true ],
		[ 'account', true ],
		[ 'key', true ],
		[ 'application', true ],
	] );
} );

test( 'checklistState ignores non-boolean or negative values', () => {
	const states = checklistState( {
		adapter: { supported: 'yes' },
		enabled: 1,
		has_eligible_account: 'true',
		active_key_count: '2',
		has_used_key: 1,
	} );
	expect( states.every( item => item.done === false ) ).toBe( true );
	expect( checklistState( { active_key_count: 0 } ).find( item => item.id === 'key' ).done ).toBe( false );
} );

test( 'formatFact never invents a missing value', () => {
	expect( formatFact( null ) ).toBe( 'Unavailable' );
	expect( formatFact( undefined ) ).toBe( 'Unavailable' );
	expect( formatFact( '' ) ).toBe( 'Unavailable' );
	expect( formatFact( true ) ).toBe( 'Yes' );
	expect( formatFact( false ) ).toBe( 'No' );
	expect( formatFact( 50 ) ).toBe( '50' );
} );

test( 'formatCleanup localizes a timestamp and refuses an unreadable one', () => {
	expect( formatCleanup( null ) ).toBe( 'Unavailable' );
	expect( formatCleanup( 'not-a-date' ) ).toBe( 'Unavailable' );
	const formatted = formatCleanup( '2026-11-01T00:00:00+00:00' );
	expect( formatted ).toContain( '2026' );
	expect( formatted ).not.toContain( '2026-11-01T00:00:00' );
} );

test( 'statusFacts keeps connection, site and readiness facts separate', () => {
	const facts = statusFacts( {
		https: true,
		transport_allowed: true,
		adapter: { version: '0.7.0' },
		ability_count: 50,
		key_count: 2,
		db_version: 3,
		audit_cron_next: null,
	} );
	expect( facts.ready ).toBe( true );
	expect( facts.connection ).toHaveLength( 3 );
	expect( facts.site ).toHaveLength( 3 );
	expect( statusFacts( { https: true, transport_allowed: false } ).ready ).toBe( false );
} );
