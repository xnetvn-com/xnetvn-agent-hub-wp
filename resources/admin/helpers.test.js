import { catalogToolsets, checklistState, filterTools, focusableButtonProps, formatCleanup, formatFact, isCertainlyBadNetwork, matchesQuery, statusFacts } from './helpers.js';

const CATALOG = [
	{ name: 'content/read-post', tool_name: 'read_post', label: 'Read post', description: 'Read a published post.', tier: 'read', toolset: 'content', visibility_cap: 'read' },
	{ name: 'content/publish-post', tool_name: 'publish_post', label: 'Xuất bản bài viết 日本語', description: 'Create or change content.', tier: 'write', toolset: 'content', visibility_cap: 'edit_posts' },
	{ name: 'media/delete-asset', tool_name: 'delete_asset', label: 'Delete media', description: 'Permanently delete <img src="x"> permitted media.', tier: 'destructive', toolset: 'media', visibility_cap: 'delete_posts' },
	{ name: 'system/site-info', tool_name: 'site_info', label: 'Site info', description: 'View site facts.', tier: 'read', toolset: 'system', visibility_cap: 'manage_options' },
	{ name: 'users/suspend-user', tool_name: 'suspend_user', label: 'Suspend user', description: 'Manage accounts.', tier: 'destructive', toolset: 'users', visibility_cap: 'manage_options' },
];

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

test( 'filterTools combines text, toolset and risk filters and sorts by name', () => {
	expect( filterTools( CATALOG, '', 'all', 'all' ).map( item => item.name ) ).toEqual( [
		'content/publish-post',
		'content/read-post',
		'media/delete-asset',
		'system/site-info',
		'users/suspend-user',
	] );
	expect( filterTools( CATALOG, '  POST  ', 'all', 'all' ) ).toHaveLength( 2 );
	expect( filterTools( CATALOG, '日本語', 'all', 'all' ).map( item => item.name ) ).toEqual( [ 'content/publish-post' ] );
	expect( filterTools( CATALOG, 'post', 'content', 'write' ).map( item => item.name ) ).toEqual( [ 'content/publish-post' ] );
	expect( filterTools( CATALOG, '', 'media', 'destructive' ) ).toHaveLength( 1 );
	expect( filterTools( CATALOG, 'zzz', 'all', 'all' ) ).toEqual( [] );
	expect( matchesQuery( CATALOG[ 2 ], 'img' ) ).toBe( true );
	expect( catalogToolsets( CATALOG ) ).toEqual( [ 'content', 'media', 'system', 'users' ] );
} );

test( 'isCertainlyBadNetwork rejects only what the server surely rejects', () => {
	for ( const bad of [ 'not-a-network', '203.0.113.0', '203.0.113.0/33', '203.0.113.256/24', '203.0.113.01/24', '203.0.113/24', '203.0.113.0/024', '2001:db8::/129', '2001:db8::zz/32' ] ) {
		expect( [ bad, isCertainlyBadNetwork( bad ) ] ).toEqual( [ bad, true ] );
	}
	for ( const good of [ '203.0.113.0/24', '0.0.0.0/0', '255.255.255.255/32', '2001:db8::/32', '::/0', '::ffff:203.0.113.0/120' ] ) {
		expect( [ good, isCertainlyBadNetwork( good ) ] ).toEqual( [ good, false ] );
	}
} );

test( 'focusableButtonProps marks an unavailable button without the native attribute', () => {
	expect( focusableButtonProps( 'button', true ) ).toEqual( { className: 'button disabled', 'aria-disabled': true } );
	expect( focusableButtonProps( 'button', false ) ).toEqual( { className: 'button', 'aria-disabled': undefined } );
} );
