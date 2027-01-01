/**
 * Accessibility evidence per screen: axe, zoom reflow, right-to-left and keyboard only.
 *
 * Needs the owned UI fixture (tests/E2E/ui-fixture.php snapshot, pagination 21, seed)
 * and runs through playwright.remote.config.js with --grep UI-A11Y. It changes no
 * setting. The dialog test creates one key for the fixture editor and revokes it;
 * the fixture restore removes it. Right-to-left needs the lab-only mu-plugin
 * tests/E2E/ui-a11y-rtl.php. Results are written to the artifacts directory as one
 * JSON file per screen and browser; texts of controls are not recorded, only tag,
 * type and data attributes. A11Y_BREAK_FOCUS is the negative control: `1` hides
 * every focus indicator, `transparent` leaves a focused control only a transparent
 * outline; the keyboard check must fail with both. On the multisite network set
 * A11Y_NETWORK=1 (the network fixture must be seeded) and A11Y_BLOG=/ui-second
 * for the child site.
 */

const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { test, expect } = require( '@playwright/test' );
const AxeBuilder = require( '@axe-core/playwright' ).default;
const { VIEWS, openLogin, loginAs, hubFor, installSecretCleanup, WCAG_TAGS } = require( './ui-helpers' );

const BASE = { width: 1280, height: 900 };
const NETWORK = process.env.A11Y_NETWORK === '1';
const BLOG = process.env.A11Y_BLOG || '';
// Browser zoom shrinks the CSS viewport: 200% of 1280 is 640, 400% is 320.
const ZOOMS = { 'zoom-200': { width: 640, height: 450 }, 'zoom-400': { width: 320, height: 256 } };
const SCREENS = [
	...[ 'overview', 'keys', 'activity', 'tools', 'settings', 'help' ].map( view => ( { view, role: 'administrator' } ) ),
	{ view: 'profile', role: 'editor' },
	// On a network only a super administrator may edit another user.
	{ view: 'user-edit', role: NETWORK ? 'super_admin' : 'administrator' },
];

async function settle( page, root ) {
	await expect( root.locator( '[data-loading]:visible' ) ).toHaveCount( 0, { timeout: 20000 } );
	await page.waitForLoadState( 'networkidle' );
	// Closed disclosures are invisible to axe and to Tab, so open every one first.
	await root.evaluate( node => node.querySelectorAll( 'details' ).forEach( item => {
		item.open = true;
	} ) );
}

async function signIn( page, role ) {
	if ( role !== 'super_admin' ) {
		await loginAs( page, role );
		return;
	}
	await openLogin( page );
	await page.locator( '#user_login' ).fill( 'xnetvn_ui_super_admin' );
	await page.locator( '#user_pass' ).fill( process.env.XNETVN_TEST_PASSWORD );
	await page.locator( '#wp-submit' ).click();
	await expect( page ).toHaveURL( /wp-admin/ );
}

async function open( page, view ) {
	let root;
	if ( view === 'user-edit' ) {
		await page.goto( `${ BLOG }/wp-admin/users.php?s=xnetvn_ui_editor` );
		const href = await page.getByRole( 'link', { name: 'xnetvn_ui_editor', exact: true } ).getAttribute( 'href' );
		await page.goto( href );
		root = page.locator( '.xnetvn-agent-hub[data-view="keys"]' );
		await expect( root ).toBeVisible();
	} else if ( BLOG ) {
		await page.goto( `${ BLOG }${ VIEWS[ view ].url }` );
		root = page.locator( VIEWS[ view ].root );
		await expect( root ).toBeVisible();
	} else {
		root = await hubFor( page, view );
	}
	await settle( page, root );
	return root;
}

function summarize( violations ) {
	return violations.map( violation => `${ violation.id }: ${ violation.nodes.map( node => node.target.join( ' ' ) ).join( ', ' ) }` );
}

async function scan( page, selector ) {
	const results = await new AxeBuilder( { page } ).include( selector ).withTags( WCAG_TAGS ).analyze();
	return { violations: summarize( results.violations ), incomplete: summarize( results.incomplete ) };
}

async function axe( page, root ) {
	const selector = await root.evaluate( node => ( node.dataset.view ? `.xnetvn-agent-hub[data-view="${ node.dataset.view }"]` : '.xnetvn-agent-hub' ) );
	return scan( page, selector );
}

// Horizontal page scrolling is a reflow failure; a scrolling table container is allowed.
function overflow( page ) {
	return page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth );
}

// axe lets a small target pass when it has enough space, so measure the check boxes too.
function smallCheckboxes( root ) {
	return root.evaluate( node => [ ...node.querySelectorAll( 'input[type="checkbox"]' ) ].filter( element => element.checkVisibility() ).map( element => {
		const box = element.getBoundingClientRect();
		return { value: element.value, width: Math.round( box.width * 10 ) / 10, height: Math.round( box.height * 10 ) / 10, names: element.getAttributeNames().filter( name => name.startsWith( 'data-' ) ) };
	} ).filter( box => box.width < 24 || box.height < 24 ) );
}

/** Tab from the start of the hub and compare what got focus with what can take it. */
async function keyboard( page, root ) {
	await page.addStyleTag( { content: '.xnetvn-agent-hub, .xnetvn-agent-hub * { transition: none !important; }' } );
	if ( process.env.A11Y_BREAK_FOCUS ) {
		const outline = process.env.A11Y_BREAK_FOCUS === 'transparent' ? 'kept' : 'none';
		// The transparent outline appears on focus only, like a broken focus style would. It also
		// covers the sibling backdrop on which WordPress components draw the ring of a select.
		const target = process.env.A11Y_BREAK_FOCUS === 'transparent' ? '.xnetvn-agent-hub *:focus, .xnetvn-agent-hub *:focus ~ .components-input-control__backdrop { outline: 2px solid transparent !important; } .xnetvn-agent-hub *' : '.xnetvn-agent-hub *';
		await page.addStyleTag( { content: `${ target } { ${ outline === 'none' ? 'outline: none !important;' : '' } box-shadow: none !important; border-color: #000 !important; background-color: #fff !important; text-decoration: none !important; color: #000 !important; }` } );
	}
	await page.evaluate( () => {
		document.activeElement?.blur();
		window.a11yStyle = element => {
			const style = window.getComputedStyle( element );
			// An outline or shadow that cannot be seen is the same as none.
			const clear = /rgba\([^)]*, 0\)|transparent/;
			const outlined = style.outlineStyle !== 'none' && parseFloat( style.outlineWidth ) > 0 && ! clear.test( style.outlineColor );
			const shadowed = style.boxShadow.split( /,(?![^(]*\))/ ).some( part => part !== 'none' && ! clear.test( part ) );
			const own = [ outlined ? `${ style.outlineWidth } ${ style.outlineColor }` : '', shadowed ? style.boxShadow : '', style.borderColor, style.backgroundColor, style.color, style.textDecorationLine ].join( '|' );
			// WordPress components draw the ring of a select on a sibling backdrop.
			const backdrop = element.parentElement?.querySelector( ':scope > .components-input-control__backdrop' );
			return backdrop && backdrop !== element ? `${ own }|${ window.a11yStyle( backdrop ) }` : own;
		};
	} );
	const expected = await root.evaluate( node => {
		const radios = new Set();
		const list = [ ...node.querySelectorAll( 'a[href], button, input, select, textarea, summary, [tabindex]' ) ].filter( element => {
			if ( element.disabled || element.type === 'hidden' || element.tabIndex < 0 || element.closest( '[inert], details:not([open]) > :not(summary)' ) ) {
				return false;
			}
			if ( element.type === 'radio' ) {
				if ( radios.has( element.name ) ) {
					return false;
				}
				radios.add( element.name );
			}
			return element.checkVisibility( { checkVisibilityCSS: true } );
		} );
		list.forEach( ( element, index ) => {
			element.setAttribute( 'data-a11y-stop', String( index ) );
			element.setAttribute( 'data-a11y-rest', window.a11yStyle( element ) );
		} );
		node.setAttribute( 'tabindex', '-1' );
		node.focus();
		return list.length;
	} );
	const reached = new Set();
	const noRing = [];
	let left = false;
	for ( let presses = 0; presses < expected * 2 + 10 && ! left; presses++ ) {
		await page.keyboard.press( 'Tab' );
		const focus = await root.evaluate( node => {
			const active = document.activeElement;
			if ( ! active || ! node.contains( active ) ) {
				return { inside: false };
			}
			const label = [ active.tagName.toLowerCase(), active.getAttribute( 'type' ) || '', ...active.getAttributeNames().filter( name => name.startsWith( 'data-' ) && ! name.startsWith( 'data-a11y-' ) ) ].join( ' ' ).trim();
			// On the picker button inside a native date field the host stops matching
			// :focus-visible and the browser draws its own ring (checked by screenshot).
			const nativePart = active.type === 'datetime-local' && ! active.matches( ':focus-visible' );
			return { inside: true, stop: active.getAttribute( 'data-a11y-stop' ), label, ring: nativePart || ( active.hasAttribute( 'data-a11y-rest' ) && active.getAttribute( 'data-a11y-rest' ) !== window.a11yStyle( active ) ) };
		} );
		if ( ! focus.inside ) {
			left = true;
			break;
		}
		if ( focus.stop !== null ) {
			reached.add( focus.stop );
		}
		// A control that was not listed has no resting style, so it is reported too.
		if ( ! focus.ring && ! noRing.includes( focus.label ) ) {
			noRing.push( focus.label );
		}
	}
	// WebKit skips links on Tab unless the user turns that on, so links are reported apart.
	const missed = await root.evaluate( ( node, seen ) => [ ...node.querySelectorAll( '[data-a11y-stop]' ) ].filter( element => ! seen.includes( element.getAttribute( 'data-a11y-stop' ) ) ).map( element => element.tagName.toLowerCase() ), [ ...reached ] );
	return { controls: expected, reached: reached.size, missed, noRing, leftTheHub: left };
}

const errors = [];

test.beforeEach( async ( { page, browserName }, testInfo ) => {
	// A project that only has a browser's name would silently run in Chromium.
	expect( browserName, 'the project runs its own engine' ).toBe( testInfo.project.name );
	errors.length = 0;
	page.on( 'pageerror', error => errors.push( `pageerror ${ error.name }` ) );
	// Core wp-admin turns on view transitions; Firefox reports a skipped one for a hidden
	// document as an error. The plugin has no view transition code.
	const skippedTransition = message => browserName === 'firefox' && message.text().includes( 'Skipped ViewTransition due to document being hidden' );
	page.on( 'console', message => message.type() === 'error' && ! skippedTransition( message ) && errors.push( `console ${ message.text().slice( 0, 120 ) }` ) );
} );

test.afterEach( async ( { page } ) => {
	await installSecretCleanup( page );
} );

function save( testInfo, name, result ) {
	const directory = process.env.RTL_ARTIFACTS_DIR || testInfo.outputDir;
	fs.mkdirSync( directory, { recursive: true } );
	fs.writeFileSync( path.join( directory, `a11y-${ testInfo.project.name }-${ name }.json` ), `${ JSON.stringify( result ) }\n` );
}

for ( const { view, role } of SCREENS ) {
	test( `UI-A11Y ${ view }`, { tag: '@ui-a11y' }, async ( { page, context }, testInfo ) => {
		test.slow();
		const result = { screen: view, browser: testInfo.project.name };
		await page.setViewportSize( BASE );
		await signIn( page, role );
		let root = await open( page, view );
		// Proof of the active script mode: unminified core scripts mean SCRIPT_DEBUG is on.
		result.scriptDebug = await page.evaluate( () => [ ...document.scripts ].some( script => /\/wp-includes\/js\/dist\/element\.js/.test( script.src ) ) );
		result.lang = await page.evaluate( () => document.documentElement.lang );
		result.axe = await axe( page, root );
		result.keyboard = await keyboard( page, root );
		for ( const [ name, size ] of Object.entries( ZOOMS ) ) {
			await page.setViewportSize( size );
			root = await open( page, view );
			result[ name ] = { overflow: await overflow( page ), small: await smallCheckboxes( root ), ...await axe( page, root ) };
		}
		await page.setViewportSize( BASE );
		await context.addCookies( [ { name: 'xnetvn_a11y_rtl', value: '1', url: page.url() } ] );
		root = await open( page, view );
		await expect( page.locator( 'body' ), 'the RTL mu-plugin is installed' ).toHaveClass( /(^| )rtl( |$)/ );
		result.rtl = { overflow: await overflow( page ), ...await axe( page, root ) };
		result.errors = errors;
		save( testInfo, view, result );

		expect.soft( result.axe.violations, 'axe violations' ).toEqual( [] );
		expect.soft( result.keyboard.controls, 'the screen has controls' ).toBeGreaterThan( 0 );
		expect.soft( result.keyboard.reached + result.keyboard.missed.length, 'no control was replaced during the Tab walk' ).toBe( result.keyboard.controls );
		expect.soft( testInfo.project.name === 'webkit' ? result.keyboard.missed.filter( tag => tag !== 'a' ) : result.keyboard.missed, 'controls Tab never reached' ).toEqual( [] );
		expect.soft( result.keyboard.noRing, 'focused controls without a visible indicator' ).toEqual( [] );
		expect.soft( result.keyboard.leftTheHub, 'Tab leaves the hub, so there is no trap' ).toBe( true );
		for ( const name of [ 'zoom-200', 'zoom-400', 'rtl' ] ) {
			expect.soft( result[ name ].overflow, `${ name } horizontal overflow` ).toBeLessThanOrEqual( 1 );
			expect.soft( result[ name ].violations, `${ name } axe violations` ).toEqual( [] );
			expect.soft( result[ name ].small ?? [], `${ name } check boxes under 24 px` ).toEqual( [] );
		}
		expect.soft( errors, 'console and page errors' ).toEqual( [] );
	} );
}

test( 'UI-A11Y key dialogs by keyboard', { tag: '@ui-a11y' }, async ( { page }, testInfo ) => {
	test.slow();
	const name = `a11y-${ testInfo.project.name }-${ Date.now() }`;
	const inside = selector => page.evaluate( wanted => Boolean( document.activeElement?.closest( wanted ) ), selector );
	const result = { screen: 'key-dialogs', browser: testInfo.project.name };
	await page.setViewportSize( BASE );
	await loginAs( page, 'editor' );
	const root = await open( page, 'profile' );

	await root.locator( '[data-field="name"]' ).focus();
	await page.keyboard.type( name );
	await root.locator( '[data-create]' ).focus();
	await page.keyboard.press( 'Enter' );
	await expect( page.locator( '[data-secret-dialog]' ) ).toBeVisible();
	// The dialog takes the focus one tick after it appears.
	await expect.poll( () => inside( '[data-secret-dialog]' ) ).toBe( true ).catch( () => {} );
	result.secretFocusInside = await inside( '[data-secret-dialog]' );
	result.secretAxe = await scan( page, '[data-secret-dialog]' );
	for ( const key of [ 'Tab', 'Tab', 'Tab', 'Tab', 'Shift+Tab', 'Shift+Tab' ] ) {
		await page.keyboard.press( key );
		expect.soft( await inside( '[role="dialog"]' ), `${ key } stays in the secret dialog` ).toBe( true );
	}
	await page.keyboard.press( 'Escape' );
	// Esc is ignored on purpose: the key is shown once.
	await expect.soft( page.locator( '[data-secret-dialog]' ) ).toBeVisible();
	await page.locator( '[data-saved]' ).focus();
	await page.keyboard.press( 'Enter' );
	await expect( page.locator( '[data-secret-dialog]' ) ).toHaveCount( 0 );
	result.secretFocusReturned = await page.evaluate( () => document.activeElement?.tagName.toLowerCase() );

	const row = root.locator( '[data-keys] tr', { hasText: name } );
	const revoke = row.locator( '[data-mutation="revoke"]' );
	const dialog = page.locator( 'dialog[data-action-dialog]' );
	await revoke.focus();
	await page.keyboard.press( 'Enter' );
	await expect( dialog ).toBeVisible();
	result.revokeFocusInside = await inside( '[data-action-dialog]' );
	result.revokeAxe = await scan( page, '[data-action-dialog]' );
	await page.keyboard.press( 'Escape' );
	await expect( dialog ).toBeHidden();
	result.escapeReturnsFocus = await revoke.evaluate( node => node === document.activeElement );
	await page.keyboard.press( 'Enter' );
	await expect( dialog ).toBeVisible();
	await dialog.locator( '[data-cancel]' ).focus();
	await page.keyboard.press( 'Space' );
	await expect( dialog ).toBeHidden();
	result.cancelReturnsFocus = await revoke.evaluate( node => node === document.activeElement );
	await page.keyboard.press( 'Enter' );
	await expect( dialog ).toBeVisible();
	await page.keyboard.press( 'Enter' );
	await expect( dialog ).toBeHidden();
	await expect( revoke ).toHaveCount( 0 );
	await expect( row, 'the revoked key stays listed' ).toHaveCount( 1 );
	result.errors = errors;
	save( testInfo, 'key-dialogs', result );

	expect.soft( result.secretFocusInside, 'focus moves into the secret dialog' ).toBe( true );
	expect.soft( result.secretAxe.violations ).toEqual( [] );
	expect.soft( result.secretFocusReturned, 'focus is not lost after the secret dialog' ).not.toBe( 'body' );
	expect.soft( result.revokeFocusInside, 'focus moves into the confirm dialog' ).toBe( true );
	expect.soft( result.revokeAxe.violations ).toEqual( [] );
	expect.soft( result.escapeReturnsFocus, 'Esc returns focus to the trigger' ).toBe( true );
	expect.soft( result.cancelReturnsFocus, 'Cancel returns focus to the trigger' ).toBe( true );
	expect.soft( errors, 'console and page errors' ).toEqual( [] );
} );
