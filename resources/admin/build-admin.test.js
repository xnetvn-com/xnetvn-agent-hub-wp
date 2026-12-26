/**
 * Build-guard tests for bin/build-admin.mjs (AC-008).
 *
 * Rejection cases feed a temporary fixture to the real build script and expect
 * a non-zero exit with a clear message. Temporary directories are removed.
 */
const { spawnSync } = require( 'node:child_process' );
const fs = require( 'node:fs' );
const os = require( 'node:os' );
const path = require( 'node:path' );

const REPOSITORY_ROOT = path.resolve( __dirname, '../..' );
const BUILD_SCRIPT = path.join( REPOSITORY_ROOT, 'bin/build-admin.mjs' );

const EXPECTED_EXTERNALS = {
	'@wordpress/a11y': { handle: 'wp-a11y', global: 'wp.a11y' },
	'@wordpress/api-fetch': { handle: 'wp-api-fetch', global: 'wp.apiFetch' },
	'@wordpress/components': { handle: 'wp-components', global: 'wp.components' },
	'@wordpress/element': { handle: 'wp-element', global: 'wp.element' },
	'@wordpress/i18n': { handle: 'wp-i18n', global: 'wp.i18n' },
	'@wordpress/notices': { handle: 'wp-notices', global: 'wp.notices' },
};

/**
 * Build one temporary fixture with the given entry source.
 *
 * @param {string} source Entry source written to resources/admin/index.js.
 * @return {{result: object, root: string}} Build result and fixture root.
 */
function runFixture( source ) {
	const root = fs.mkdtempSync( path.join( os.tmpdir(), 'xnetvn-build-guard-' ) );
	fs.mkdirSync( path.join( root, 'resources/admin' ), { recursive: true } );
	fs.writeFileSync( path.join( root, 'resources/admin/index.js' ), source );
	fs.writeFileSync( path.join( root, 'resources/admin/index.css' ), '.xnetvn-agent-hub { display: block; }\n' );
	const result = spawnSync( process.execPath, [ BUILD_SCRIPT, '--root', root ], { encoding: 'utf8' } );
	return { result, root };
}

/**
 * Remove one temporary fixture directory.
 *
 * @param {string} root Fixture root.
 */
function cleanup( root ) {
	fs.rmSync( root, { recursive: true, force: true } );
}

test( 'test_externals_map_lists_the_six_wordpress_specifiers', () => {
	const source = fs.readFileSync( BUILD_SCRIPT, 'utf8' );
	const map = /const WORDPRESS_EXTERNALS = \{([\s\S]*?)\n\};/.exec( source );
	expect( map ).not.toBeNull();
	const entries = [ ...map[ 1 ].matchAll( /'(@wordpress\/[^']+)': \{ handle: '([^']+)', global: '([^']+)' \}/g ) ]
		.map( match => ( { specifier: match[ 1 ], handle: match[ 2 ], global: match[ 3 ] } ) );
	expect( entries ).toHaveLength( 6 );
	for ( const [ specifier, expected ] of Object.entries( EXPECTED_EXTERNALS ) ) {
		expect( entries ).toContainEqual( { specifier, ...expected } );
	}
	expect( map[ 1 ] ).not.toMatch( /'react'|'react-dom'/ );
} );

test( 'test_build_rejects_a_react_import', () => {
	const { result, root } = runFixture( "import value from 'react';\nwindow.xnetvnTest = value;\n" );
	try {
		expect( result.status ).not.toBe( 0 );
		expect( result.stderr ).toMatch( /react/i );
		expect( result.stderr ).toMatch( /@wordpress\/element/ );
	} finally {
		cleanup( root );
	}
} );

test( 'test_build_rejects_a_react_dom_import', () => {
	const { result, root } = runFixture( "import value from 'react-dom';\nwindow.xnetvnTest = value;\n" );
	try {
		expect( result.status ).not.toBe( 0 );
		expect( result.stderr ).toMatch( /react-dom/i );
		expect( result.stderr ).toMatch( /@wordpress\/element/ );
	} finally {
		cleanup( root );
	}
} );

test( 'test_build_rejects_an_unmapped_wordpress_specifier', () => {
	const { result, root } = runFixture( "import value from '@wordpress/data';\nwindow.xnetvnTest = value;\n" );
	try {
		expect( result.status ).not.toBe( 0 );
		expect( result.stderr ).toMatch( /Unmapped @wordpress package: @wordpress\/data/ );
	} finally {
		cleanup( root );
	}
} );

test( 'build emits the six dependencies and copies the stylesheet for a mapped import', () => {
	const { result, root } = runFixture( "import { createElement } from '@wordpress/element';\nwindow.xnetvnTest = createElement;\n" );
	try {
		expect( result.stderr ).not.toContain( 'Error' );
		expect( result.status ).toBe( 0 );
		const asset = fs.readFileSync( path.join( root, 'assets/admin/index.asset.php' ), 'utf8' );
		expect( asset ).toContain( "'dependencies' => array('wp-a11y', 'wp-api-fetch', 'wp-components', 'wp-element', 'wp-i18n', 'wp-notices')" );
		expect( asset ).toMatch( /'version' => '[a-f0-9]{12}'/ );
		expect( fs.existsSync( path.join( root, 'assets/admin/index.js' ) ) ).toBe( true );
		expect( fs.readFileSync( path.join( root, 'assets/admin/index.css' ), 'utf8' ) ).toBe( '.xnetvn-agent-hub { display: block; }\n' );
	} finally {
		cleanup( root );
	}
} );
