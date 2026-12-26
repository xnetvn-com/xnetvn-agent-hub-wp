/**
 * Repository-owned admin bundle build (ADR 0023).
 *
 * - Bundles resources/admin/index.js to assets/admin/index.js with esbuild.
 * - Maps each @wordpress/* import to the WordPress script handle and global
 *   without bundling the library (externals).
 * - Rejects a direct react or react-dom import and any unmapped @wordpress/*
 *   specifier: @wordpress/element is the single React instance.
 * - Writes assets/admin/index.asset.php with the six WordPress handles and a
 *   content-derived version, and copies resources/admin/index.css to
 *   assets/admin/index.css byte for byte.
 *
 * Optional --root, --entry, --out and --name arguments build a temporary
 * fixture; the defaults build this repository.
 */
import { build } from 'esbuild';
import { createHash } from 'node:crypto';
import { copyFile, mkdir, readFile, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const REPOSITORY_ROOT = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );

/** WordPress-provided packages: import specifier -> script handle and global. */
export const WORDPRESS_EXTERNALS = {
	'@wordpress/a11y': { handle: 'wp-a11y', global: 'wp.a11y' },
	'@wordpress/api-fetch': { handle: 'wp-api-fetch', global: 'wp.apiFetch' },
	'@wordpress/components': { handle: 'wp-components', global: 'wp.components' },
	'@wordpress/element': { handle: 'wp-element', global: 'wp.element' },
	'@wordpress/i18n': { handle: 'wp-i18n', global: 'wp.i18n' },
	'@wordpress/notices': { handle: 'wp-notices', global: 'wp.notices' },
};

/** Direct React imports are forbidden; @wordpress/element is the only React instance. */
const FORBIDDEN_IMPORTS = [ 'react', 'react-dom' ];

/**
 * Read the optional fixture arguments.
 *
 * @param {string[]} argv Process arguments after the script path.
 * @return {{root: string, entry: string, out: string, name: string}} Resolved options.
 */
function parseArguments( argv ) {
	const options = { root: REPOSITORY_ROOT, entry: 'resources/admin/index.js', out: 'assets/admin', name: 'index' };
	for ( let index = 0; index < argv.length; index += 1 ) {
		const key = argv[ index ];
		const value = argv[ index + 1 ];
		if ( ! [ '--root', '--entry', '--out', '--name' ].includes( key ) || value === undefined ) {
			throw new Error( `Unsupported build argument: ${ key }` );
		}
		options[ key.slice( 2 ) ] = value;
		index += 1;
	}
	return {
		root: path.resolve( options.root ),
		entry: options.entry,
		out: path.resolve( options.root, options.out ),
		name: options.name,
	};
}

/**
 * Validate one import specifier and return its WordPress external, if any.
 *
 * @param {string} specifier Import specifier.
 * @return {{handle: string, global: string}|null} External map entry, or null for a local import.
 */
function checkImportAllowed( specifier ) {
	if ( FORBIDDEN_IMPORTS.some( name => specifier === name || specifier.startsWith( `${ name }/` ) ) ) {
		throw new Error( `Direct ${ specifier } import is not allowed: use @wordpress/element instead.` );
	}
	if ( specifier.startsWith( '@wordpress/' ) ) {
		const external = WORDPRESS_EXTERNALS[ specifier ];
		if ( ! external ) {
			throw new Error( `Unmapped @wordpress package: ${ specifier }` );
		}
		return external;
	}
	return null;
}

/**
 * Build one entry, its dependency file and the copied stylesheet.
 *
 * @param {{root: string, entry: string, out: string, name: string}} options Build options.
 */
async function buildProject( options ) {
	const externalsPlugin = {
		name: 'wordpress-externals',
		setup( buildApi ) {
			buildApi.onResolve( { filter: /^(?:@wordpress\/|react(?:\/|$)|react-dom(?:\/|$))/ }, args => {
				const external = checkImportAllowed( args.path );
				return { path: args.path, namespace: 'wordpress-external' };
			} );
			buildApi.onLoad( { filter: /.*/, namespace: 'wordpress-external' }, args => {
				const external = WORDPRESS_EXTERNALS[ args.path ];
				return {
					contents: `module.exports = window.${ external.global };`,
					loader: 'js',
				};
			} );
		},
	};

	await mkdir( options.out, { recursive: true } );
	const outfile = path.join( options.out, `${ options.name }.js` );
	await build( {
		entryPoints: [ path.resolve( options.root, options.entry ) ],
		bundle: true,
		format: 'iife',
		platform: 'browser',
		target: [ 'es2018' ],
		minify: true,
		sourcemap: false,
		legalComments: 'none',
		outfile,
		plugins: [ externalsPlugin ],
	} );

	const script = await readFile( outfile );
	const stylesheetSource = path.join( options.root, 'resources/admin/index.css' );
	const stylesheet = await readFile( stylesheetSource );
	await copyFile( stylesheetSource, path.join( options.out, `${ options.name }.css` ) );

	const version = createHash( 'sha256' ).update( script ).update( stylesheet ).digest( 'hex' ).slice( 0, 12 );
	const dependencies = Object.values( WORDPRESS_EXTERNALS )
		.map( external => external.handle )
		.sort();
	const php = [
		'<?php',
		'return array(',
		`\t'dependencies' => array(${ dependencies.map( name => `'${ name }'` ).join( ', ' ) }),`,
		`\t'version' => '${ version }',`,
		');',
		'',
	].join( '\n' );
	await writeFile( path.join( options.out, `${ options.name }.asset.php` ), php, 'utf8' );
	return { name: options.name, dependencies, version };
}

const result = await buildProject( parseArguments( process.argv.slice( 2 ) ) );
console.log( `${ result.name }: ${ result.dependencies.join( ' ' ) } version ${ result.version }` );
