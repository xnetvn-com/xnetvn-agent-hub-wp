/**
 * DOM tests for the React admin shell entry (`resources/admin/index.js`).
 *
 * The WordPress packages render in jsdom, `@wordpress/api-fetch` is replaced
 * by a stateful mock and the bundled entry is required after the mount root is
 * in place. No React package is imported directly.
 */
const mockApiFetch = jest.fn();

jest.mock( '@wordpress/api-fetch', () => ( ...args ) => mockApiFetch( ...args ) );

const STATUS = {
	endpoint: 'http://example.test/wp-json/xnetvn-agent-hub-wp/mcp',
	https: true,
	transport_allowed: true,
	adapter: { version: '1.0.0', supported: true, server_created: true },
	ability_count: 50,
	key_count: 0,
	db_version: 4,
	audit_cron_next: '2026-11-01T00:00:00+00:00',
	enabled: true,
	has_eligible_account: true,
	active_key_count: 2,
	has_used_key: true,
};

const CATALOG = [
	{ name: 'content/read-post', tool_name: 'read_post', label: 'Read post', description: 'Read a published post.', tier: 'read', toolset: 'content', visibility_cap: 'read' },
	{ name: 'content/publish-post', tool_name: 'publish_post', label: 'Publish post', description: 'Create or change content.', tier: 'write', toolset: 'content', visibility_cap: 'edit_posts' },
	{ name: 'media/delete-asset', tool_name: 'delete_asset', label: 'Delete media', description: 'Permanently delete media.', tier: 'destructive', toolset: 'media', visibility_cap: 'delete_posts' },
];

const ACCOUNT_SENTENCE = 'An account with fewer permissions can hold a key. Find it in the Users list, then sign in with that account and create the key on its own profile page.';

/**
 * Let React commit effects, promises and state updates.
 *
 * @param {number} ms Delay.
 * @return {Promise<void>} Resolves after the delay.
 */
function settle( ms = 500 ) {
	return new Promise( resolve => setTimeout( resolve, ms ) );
}

/**
 * Answer one apiFetch call with the status object or the given catalog.
 *
 * @param {Object} handlers Per-path overrides.
 * @return {void}
 */
function respondWith( handlers = {} ) {
	mockApiFetch.mockImplementation( ( { path } ) => {
		if ( handlers[ path ] ) {
			return handlers[ path ]();
		}
		if ( path.endsWith( '/status' ) ) {
			return Promise.resolve( STATUS );
		}
		if ( path.endsWith( '/tools' ) ) {
			return Promise.resolve( CATALOG );
		}
		return Promise.reject( new Error( `unexpected ${ path }` ) );
	} );
}

/**
 * Mount one view into the server-rendered root.
 *
 * @param {string} view View name.
 * @return {HTMLElement} Mount root.
 */
function mount( view ) {
	document.body.innerHTML = `<div class="wrap"><div class="xnetvn-agent-hub" data-view="${ view }" aria-busy="false"></div></div>`;
	jest.resetModules();
	require( './index.js' );
	return document.querySelector( `.xnetvn-agent-hub[data-view="${ view }"]` );
}

beforeEach( () => {
	document.body.innerHTML = '';
	mockApiFetch.mockReset();
	window.xnetvnAgentHubConfig = {
		namespace: '/xnetvn-agent-hub-wp/v1',
		nonce: 'test-nonce',
		userId: 1,
		adminUrl: 'http://example.test/wp-admin/',
		endpoint: 'http://example.test/wp-json/xnetvn-agent-hub-wp/mcp',
		usersUrl: 'http://example.test/wp-admin/users.php',
	};
	respondWith();
} );

afterEach( () => {
	document.body.innerHTML = '';
	delete navigator.clipboard;
} );

test( 'overview renders the shell, five checklist items and status facts', async () => {
	mount( 'overview' );
	await settle();
	const root = document.querySelector( '.xnetvn-agent-hub[data-view="overview"]' );
	expect( root.querySelectorAll( 'h1' ) ).toHaveLength( 1 );
	expect( root.querySelector( 'h1' ).textContent ).toBe( 'Overview' );
	const nav = root.querySelector( 'nav.xnetvn-tabs' );
	expect( nav ).not.toBeNull();
	expect( nav.getAttribute( 'aria-label' ) ).toBe( 'Agent Hub sections' );
	expect( nav.querySelectorAll( 'a' ) ).toHaveLength( 6 );
	expect( root.querySelectorAll( '[role="tablist"], [role="tab"], [aria-selected]' ) ).toHaveLength( 0 );
	const current = nav.querySelector( 'a[aria-current="page"]' );
	expect( current ).not.toBeNull();
	expect( current.textContent ).toBe( 'Overview' );
	expect( current.getAttribute( 'href' ) ).toBe( 'http://example.test/wp-admin/admin.php?page=xnetvn-agent-hub-wp' );
	expect( root.querySelector( '.xnetvn-server-state' ).textContent ).toBe( 'Server is enabled.' );
	const steps = root.querySelectorAll( '[data-getting-started] > li' );
	expect( steps ).toHaveLength( 5 );
	for ( const id of [ 'adapter', 'server', 'account', 'key', 'application' ] ) {
		expect( root.querySelector( `[data-checklist-item="${ id }"]` ).getAttribute( 'data-state' ) ).toBe( 'done' );
	}
	expect( root.querySelector( '[data-checklist-item="account"]' ).textContent ).toContain( ACCOUNT_SENTENCE );
	expect( root.querySelector( '[data-checklist-item="account"] a' ).textContent ).toBe( 'Users list' );
	expect( root.querySelector( '[data-checklist-item="account"] a' ).getAttribute( 'href' ) ).toMatch( /\/users\.php$/ );
	expect( root.querySelector( '[data-checklist-item="key"]' ).textContent ).toContain( 'Manage keys on the Keys page.' );
	expect( root.querySelector( '[data-checklist-item="application"]' ).textContent ).toContain( 'Read the Help page.' );
	expect( root.querySelector( '[data-status-connection]' ).textContent ).toContain( 'HTTPS' );
	expect( root.querySelector( '[data-status-site]' ).textContent ).toContain( 'Registered abilities' );
	expect( root.querySelector( '#xnetvn-endpoint' ).value ).toContain( '/xnetvn-agent-hub-wp/mcp' );
	expect( root.getAttribute( 'aria-busy' ) ).toBe( 'false' );
} );

test( 'overview shows the account sentence without a link when the user cannot list users', async () => {
	window.xnetvnAgentHubConfig.usersUrl = '';
	mount( 'overview' );
	await settle();
	const item = document.querySelector( '[data-checklist-item="account"]' );
	expect( item.textContent ).toContain( ACCOUNT_SENTENCE );
	expect( item.textContent ).not.toContain( '<a>' );
	expect( item.querySelector( 'a' ) ).toBeNull();
} );

test( 'overview shows open checklist items and connection help when not ready', async () => {
	respondWith( {
		'/xnetvn-agent-hub-wp/v1/status': () => Promise.resolve( Object.assign( {}, STATUS, {
			adapter: { supported: false },
			enabled: false,
			has_eligible_account: false,
			active_key_count: 0,
			has_used_key: false,
			https: false,
			transport_allowed: false,
		} ) ),
	} );
	mount( 'overview' );
	await settle();
	const root = document.querySelector( '.xnetvn-agent-hub[data-view="overview"]' );
	for ( const id of [ 'adapter', 'server', 'account', 'key', 'application' ] ) {
		expect( root.querySelector( `[data-checklist-item="${ id }"]` ).getAttribute( 'data-state' ) ).toBe( 'open' );
	}
	expect( root.querySelector( '.xnetvn-server-state' ).textContent ).toBe( 'Server is disabled.' );
	expect( root.querySelector( '[data-connection-help]' ).hidden ).toBe( false );
	expect( root.querySelector( '[data-status-connection]' ).textContent ).toContain( 'Unavailable' );
	expect( document.querySelector( '[data-checklist-item="key"]' ).textContent ).toContain( 'On the profile page of an account with fewer permissions, create a key. It then appears on the Keys page.' );
} );

test( 'overview copies the endpoint and announces the fallback without a script error', async () => {
	const writeText = jest.fn().mockResolvedValue( undefined );
	Object.defineProperty( navigator, 'clipboard', { value: { writeText }, configurable: true } );
	mount( 'overview' );
	await settle();
	let root = document.querySelector( '.xnetvn-agent-hub[data-view="overview"]' );
	const endpoint = root.querySelector( '#xnetvn-endpoint' );
	root.querySelector( '[data-copy-endpoint]' ).click();
	await settle();
	expect( writeText ).toHaveBeenCalledWith( endpoint.value );
	expect( root.querySelector( '.xnetvn-status' ).textContent ).toBe( 'Copied.' );

	delete navigator.clipboard;
	document.body.innerHTML = '';
	root = mount( 'overview' );
	await settle();
	root.querySelector( '[data-copy-endpoint]' ).click();
	await settle();
	expect( root.querySelector( '.xnetvn-status' ).textContent ).toContain( 'Copy was unavailable' );
	const fallback = root.querySelector( '#xnetvn-endpoint' );
	expect( document.activeElement ).toBe( fallback );
	expect( fallback.selectionStart ).toBe( 0 );
	expect( fallback.selectionEnd ).toBe( fallback.value.length );
} );

test( 'overview reports an error and recovers with Try again', async () => {
	let calls = 0;
	respondWith( {
		'/xnetvn-agent-hub-wp/v1/status': () => {
			calls += 1;
			return calls === 1 ? Promise.reject( { status: 401 } ) : Promise.resolve( STATUS );
		},
	} );
	mount( 'overview' );
	await settle();
	const root = document.querySelector( '.xnetvn-agent-hub[data-view="overview"]' );
	expect( root.querySelector( '[data-error]' ).hidden ).toBe( false );
	expect( root.querySelector( '[data-error-text]' ).textContent ).toMatch( /session may have expired/i );
	root.querySelector( '[data-retry]' ).click();
	await settle();
	expect( root.querySelector( '[data-error]' ).hidden ).toBe( true );
	expect( root.querySelector( '[data-status-connection]' ).textContent ).toContain( 'HTTPS' );
	expect( calls ).toBe( 2 );
} );

test( 'tools renders accessible filters, the catalog count and collapsed details', async () => {
	mount( 'tools' );
	await settle();
	const root = document.querySelector( '.xnetvn-agent-hub[data-view="tools"]' );
	expect( root.querySelector( 'h1' ).textContent ).toBe( 'Tools' );
	expect( root.querySelectorAll( '[data-tools] article' ) ).toHaveLength( 3 );
	expect( root.querySelector( '[data-tools-count]' ).textContent ).toBe( '3 of 3 tools' );
	const search = root.querySelector( '#xnetvn-tool-search' );
	expect( search.getAttribute( 'type' ) ).toBe( 'search' );
	expect( root.querySelector( 'label[for="xnetvn-tool-search"]' ).textContent ).toBe( 'Search tools' );
	const toolset = root.querySelector( '#xnetvn-tool-toolset' );
	const tier = root.querySelector( '#xnetvn-tool-tier' );
	expect( toolset.tagName ).toBe( 'SELECT' );
	expect( tier.tagName ).toBe( 'SELECT' );
	expect( root.querySelector( 'label[for="xnetvn-tool-toolset"]' ).textContent ).toBe( 'Toolset' );
	expect( root.querySelector( 'label[for="xnetvn-tool-tier"]' ).textContent ).toBe( 'Risk level' );
	expect( root.querySelector( '#xnetvn-tool-tier option[value="admin"]' ) ).toBeNull();
	expect( root.querySelector( '[data-tools] article details' ).open ).toBe( false );
	expect( root.querySelector( '[data-tools] article code' ).textContent ).toBe( 'content/publish-post' );
	for ( const article of root.querySelectorAll( '[data-tools] article' ) ) {
		const [ description, risk ] = article.querySelectorAll( ':scope > p' );
		expect( article.querySelector( 'h2' ).getAttribute( 'lang' ) ).toBe( 'en' );
		expect( description.getAttribute( 'lang' ) ).toBe( 'en' );
		expect( risk.hasAttribute( 'lang' ) ).toBe( false );
	}
	expect( root.querySelector( '[data-tools-no-results]' ).hidden ).toBe( true );
} );

test( 'tools shows the empty catalog message and the live count', async () => {
	respondWith( {
		'/xnetvn-agent-hub-wp/v1/tools': () => Promise.resolve( [] ),
	} );
	mount( 'tools' );
	await settle();
	const root = document.querySelector( '.xnetvn-agent-hub[data-view="tools"]' );
	expect( root.querySelector( '[data-empty]' ).hidden ).toBe( false );
	expect( root.querySelector( '[data-empty]' ).textContent ).toMatch( /No tools available/i );
	expect( root.querySelector( '[data-tools-count]' ).textContent ).toBe( '0 of 0 tools' );
	expect( root.querySelectorAll( '[data-tools] article' ) ).toHaveLength( 0 );
	expect( root.querySelector( '[data-tools-no-results]' ).hidden ).toBe( true );
} );

test( 'help renders four steps, the endpoint sample and troubleshooting without a form', async () => {
	mount( 'help' );
	await settle();
	const root = document.querySelector( '.xnetvn-agent-hub[data-view="help"]' );
	expect( root.querySelector( 'h1' ).textContent ).toBe( 'Help' );
	expect( root.querySelectorAll( '[data-help-steps] > li' ) ).toHaveLength( 4 );
	const stepText = [...root.querySelectorAll( '[data-help-steps] > li' )].map( item => item.textContent );
	expect( stepText[0] ).toContain( 'Administrators cannot hold a key.' );
	expect( root.querySelector( '[data-help-steps] > li:first-child a' ).getAttribute( 'href' ) ).toMatch( /\/users\.php$/ );
	expect( stepText[2] ).toContain( 'Review and revoke keys on the Keys page.' );
	expect( root.querySelector( '[data-help-issue="403"]' ).textContent ).toContain( 'the tool answers "The tool is unavailable."' );
	expect( root.querySelector( '[data-help-issue="503"]' ).textContent ).not.toContain( 'upstream' );
	expect( stepText[3] ).toContain( 'read the Connection on Overview and match the failure below in Troubleshooting.' );
	expect( root.querySelector( '.xnetvn-help-guide' ).textContent ).toContain( 'Revoke an affected key on the Keys page.' );
	expect( root.querySelector( '#xnetvn-help-endpoint' ).value ).toContain( '/xnetvn-agent-hub-wp/mcp' );
	const sampleNode = root.querySelector( '[data-help-sample]' );
	expect( sampleNode.getAttribute( 'tabindex' ) ).toBe( '0' );
	expect( sampleNode.getAttribute( 'role' ) ).toBe( 'region' );
	const sample = sampleNode.textContent;
	expect( sample ).toContain( 'MCP_API_KEY' );
	expect( sample ).toContain( 'REDACTED' );
	expect( sample ).not.toMatch( /Bearer\s+[A-Za-z0-9._~-]{8,}/ );
	expect( root.querySelectorAll( '[data-help-issue]' ) ).toHaveLength( 4 );
	expect( root.querySelector( 'form' ) ).toBeNull();
	expect( root.querySelector( 'a[href^="mailto:security@xnetvn.net"]' ) ).not.toBeNull();
} );
