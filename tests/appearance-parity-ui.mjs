import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire( import.meta.url );
const webpack = require( 'webpack' );
const sass = require( 'sass' );
const { chromium } = require( 'playwright' );
const root = path.dirname( path.dirname( fileURLToPath( import.meta.url ) ) );
const output = await fs.mkdtemp( path.join( os.tmpdir(), 'pandatask-appearance-parity-' ) );

const normalize = ( value ) => String( value ).replace( /\s+/g, ' ' ).trim().toLowerCase();
const mixinDeclarations = ( source, mixin ) => {
	const start = source.indexOf( `@mixin ${ mixin } {` );
	assert.notEqual( start, -1, `${ mixin } mixin missing` );
	const body = source.slice( source.indexOf( '{', start ) + 1, source.indexOf( '}', start ) );
	const values = {};
	for ( const line of body.split( '\n' ) ) {
		const match = /^\s*(--pandatask-[a-z0-9-]+)\s*:\s*([^;]+);/.exec( line );
		if ( match ) values[ match[ 1 ] ] = normalize( match[ 2 ] );
	}
	return values;
};

// Expected public palette comes from Pandatask's own token declarations.
const tokensScss = await fs.readFile( path.join( root, 'assets/scss/base/_tokens.scss' ), 'utf8' );
const appearanceScss = await fs.readFile( path.join( root, 'assets/scss/base/_appearance.scss' ), 'utf8' );
const flow = { light: {}, dark: {} };
for ( const match of appearanceScss.matchAll( /(--pandatask-flow-[a-z0-9-]+)\s*:\s*([^;]+);/g ) ) {
	const property = match[ 1 ];
	const value = normalize( match[ 2 ] );
	if ( ! ( property in flow.light ) ) flow.light[ property ] = value;
	else if ( value !== flow.light[ property ] && ! ( property in flow.dark ) ) flow.dark[ property ] = value;
}
const expected = {
	light: {
		...mixinDeclarations( tokensScss, 'pandat69-colour-tokens-light' ),
		...mixinDeclarations( tokensScss, 'pandat69-light-tokens' ),
		...flow.light,
	},
	dark: {
		...mixinDeclarations( tokensScss, 'pandat69-colour-tokens-dark' ),
		...mixinDeclarations( tokensScss, 'pandat69-dark-tokens' ),
		...flow.light,
		...flow.dark,
	},
};
const properties = Object.keys( expected.light );
const colourRoles = properties.filter( ( property ) => property.startsWith( '--pandatask-color-' ) );
assert.equal( colourRoles.length, 27, 'Own light palette must declare 27 colour roles.' );
assert.ok( properties.some( ( property ) => property.startsWith( '--pandatask-shadow-' ) ), 'Shadow tokens are covered.' );
assert.ok( properties.some( ( property ) => property.startsWith( '--pandatask-status-' ) ), 'Status tokens are covered.' );
assert.ok( properties.some( ( property ) => property.startsWith( '--pandatask-kanban-' ) ), 'Kanban tokens are covered.' );
assert.ok( properties.some( ( property ) => property.startsWith( '--pandatask-gantt-' ) ), 'Gantt tokens are covered.' );
assert.ok( properties.some( ( property ) => property.startsWith( '--pandatask-flow-' ) ), 'Flow tokens are covered.' );
assert.deepEqual( Object.keys( expected.dark ).sort(), properties.slice().sort(), 'Light and dark cover the same token families.' );

const mainCss = sass.compile( path.join( root, 'assets/scss/main.scss' ), { silenceDeprecations: [ 'legacy-js-api' ] } ).css;
await fs.writeFile( path.join( output, 'main.css' ), mainCss );

const compiler = webpack( {
	mode: 'development',
	devtool: false,
	entry: { fixture: path.join( root, 'tests/fixtures/appearance-contract.jsx' ) },
	output: { path: output, filename: '[name].js' },
	resolve: { extensions: [ '.js', '.jsx', '.ts', '.tsx', '.mjs' ] },
	module: { rules: [
		{ test: /\.[jt]sx?$/, exclude: /node_modules/, use: { loader: require.resolve( 'babel-loader' ), options: {
			babelrc: false,
			configFile: false,
			presets: [ require.resolve( '@babel/preset-react' ), require.resolve( '@babel/preset-typescript' ) ],
		} } },
		{ test: /\.scss$/, type: 'asset/source' },
	] },
} );
await new Promise( ( resolve, reject ) => compiler.run( ( error, stats ) => {
	compiler.close( () => {} );
	if ( error || stats.hasErrors() ) reject( error || new Error( stats.toString( { all: false, errors: true } ) ) );
	else resolve();
} ) );

await fs.writeFile(
	path.join( output, 'index.html' ),
	'<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Appearance parity</title><link rel="stylesheet" href="main.css"></head><body><div id="root"></div><script src="fixture.js"></script></body></html>'
);
const server = http.createServer( async ( request, response ) => {
	const pathname = new URL( request.url, 'http://localhost' ).pathname;
	const filename = pathname === '/' ? 'index.html' : path.basename( pathname );
	response.setHeader( 'Cache-Control', 'no-store' );
	response.setHeader( 'Content-Type', filename.endsWith( '.js' ) ? 'text/javascript' : filename.endsWith( '.css' ) ? 'text/css' : 'text/html' );
	try {
		response.end( await fs.readFile( path.join( output, filename ) ) );
	} catch {
		response.writeHead( 404 ).end();
	}
} );
await new Promise( ( resolve ) => server.listen( 0, '127.0.0.1', resolve ) );
const base = `http://127.0.0.1:${ server.address().port }/`;
const browser = await chromium.launch( { headless: true, args: [ '--disable-gpu', '--disable-dev-shm-usage' ] } );
const errors = [];

const open = async ( { colorScheme = 'light', storedOwnPreference = null } = {} ) => {
	const context = await browser.newContext( { viewport: { width: 900, height: 700 }, colorScheme } );
	const page = await context.newPage();
	page.on( 'pageerror', ( error ) => errors.push( error.message ) );
	if ( storedOwnPreference ) {
		await page.addInitScript( ( value ) => {
			try {
				window.localStorage.setItem( 'pandatask.appearance', value );
			} catch {
				// Ignored in this context.
			}
		}, storedOwnPreference );
	}
	await page.goto( base, { waitUntil: 'networkidle' } );
	await page.locator( '#boundary[data-pandatask-mode]' ).waitFor();
	await page.evaluate( () => document.fonts.ready );
	return { page, context };
};

const measured = ( page, propertyNames ) => page.evaluate( ( names ) => {
	const boundary = document.getElementById( 'boundary' );
	const nested = document.getElementById( 'nested-surface' );
	const valuesOf = ( element ) => Object.fromEntries( names.map( ( property ) => [ property, getComputedStyle( element ).getPropertyValue( property ).trim() ] ) );
	return {
		modeAttribute: boundary.dataset.pandataskMode || '',
		values: { boundary: valuesOf( boundary ), nested: valuesOf( nested ) },
		appearanceButtons: [ ...document.querySelectorAll( 'button[aria-label^="Appearance"]' ) ].map( ( button ) => button.getAttribute( 'aria-label' ) ),
	};
}, propertyNames );

const assertTokens = ( data, mode, label ) => {
	assert.equal( data.modeAttribute, mode, `${ label }: data-pandatask-mode is ${ mode }` );
	for ( const surface of [ 'boundary', 'nested' ] ) {
		const mismatches = properties.filter( ( property ) => normalize( data.values[ surface ][ property ] ) !== expected[ mode ][ property ] ).map(
			( property ) => `${ property }: ${ data.values[ surface ][ property ] } != ${ expected[ mode ][ property ] }`
		);
		assert.deepEqual( mismatches, [], `${ label }: ${ mode } ${ surface } tokens must match the declared values` );
	}
};

try {
	for ( const colorScheme of [ 'light', 'dark' ] ) {
		const { page, context } = await open( { colorScheme } );
		const data = await measured( page, properties );
		assertTokens( data, colorScheme, 'Own preference follows the system' );
		assert.deepEqual( data.appearanceButtons, [ 'Appearance: System' ], 'The own control shows the System preference.' );
		await context.close();
	}

	for ( const [ stored, colorScheme, expectedMode, label ] of [
		[ 'dark', 'light', 'dark', 'Appearance: Dark' ],
		[ 'light', 'dark', 'light', 'Appearance: Light' ],
	] ) {
		const { page, context } = await open( { colorScheme, storedOwnPreference: stored } );
		const data = await measured( page, properties );
		assertTokens( data, expectedMode, `Stored pandatask.appearance=${ stored } with OS ${ colorScheme }` );
		assert.deepEqual( data.appearanceButtons, [ label ], `The own control shows ${ label }.` );
		await context.close();
	}

	assert.deepEqual( errors, [] );
	console.log( 'Appearance parity: the public own control resolves all 27 colour roles, shadows, status, Kanban, Gantt and flow tokens from pandatask.appearance in light and dark, including nested surfaces without their own mode attribute.' );
} finally {
	await browser.close();
	server.close();
	await fs.rm( output, { recursive: true, force: true } );
}
