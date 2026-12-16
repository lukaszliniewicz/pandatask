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
const output = await fs.mkdtemp( path.join( os.tmpdir(), 'pandatask-appearance-v02-' ) );
const compiler = webpack( {
	mode: 'development',
	devtool: false,
	entry: path.join( root, 'tests/fixtures/appearance-v02.jsx' ),
	output: { path: output, filename: 'fixture.js' },
	resolve: { extensions: [ '.js', '.jsx', '.ts', '.tsx', '.mjs' ] },
	module: { rules: [ {
		test: /\.[jt]sx?$/,
		exclude: /node_modules/,
		use: { loader: require.resolve( 'babel-loader' ), options: {
			babelrc: false,
			configFile: false,
			presets: [ require.resolve( '@babel/preset-react' ), require.resolve( '@babel/preset-typescript' ) ],
		} },
	}, { test: /\.scss$/, type: 'asset/source' }, { test: /node_modules[\\/]mermaid[\\/]dist[\\/]/, parser: { dynamicImportMode: 'eager' } } ] },
} );
await new Promise( ( resolve, reject ) => compiler.run( ( error, stats ) => {
	compiler.close( () => {} );
	if ( error || stats.hasErrors() ) {
		reject( error || new Error( stats.toString( { all: false, errors: true } ) ) );
	} else {
		resolve();
	}
} ) );
const mainCss = sass.compile( path.join( root, 'assets/scss/main.scss' ), { silenceDeprecations: [ 'legacy-js-api' ] } ).css
	+ sass.compile( path.join( root, 'assets/scss/components/_rich-content.scss' ), { silenceDeprecations: [ 'legacy-js-api' ] } ).css;
await fs.writeFile( path.join( output, 'fixture.css' ), mainCss );
await fs.writeFile( path.join( output, 'index.html' ), '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask appearance parity</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px}</style><div id="root"></div><script src="fixture.js"></script></html>' );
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
const open = async ( width = 1280, height = 900 ) => {
	const page = await browser.newPage( { viewport: { width, height } } );
	page.on( 'pageerror', ( error ) => errors.push( error.message ) );
	await page.goto( base );
	await page.getByRole( 'heading', { name: 'Appearance parity' } ).waitFor();
	await page.locator( '.pandat69-mermaid svg' ).waitFor( { timeout: 30000 } );
	return page;
};

// WCAG ratios from computed styles inside the page.
const measured = ( page ) => page.evaluate( () => {
	const parse = ( value ) => {
		const fromRgb = /rgba?\(([^)]+)\)/.exec( value || '' );
		if ( fromRgb ) {
			return fromRgb[ 1 ].split( '/' )[ 0 ].trim().split( /[\s,]+/ ).map( Number ).slice( 0, 3 );
		}
		const fromSrgb = /^color\(srgb\s+([^)]+)\)$/.exec( ( value || '' ).trim() );
		if ( fromSrgb ) {
			return fromSrgb[ 1 ].split( '/' )[ 0 ].trim().split( /\s+/ ).map( ( part ) =>
				part.endsWith( '%' ) ? parseFloat( part ) * 2.55 : Number( part ) * 255 );
		}
		const hex = /^#([0-9a-f]{6})$/i.exec( value || '' );
		if ( hex ) {
			return [ 0, 2, 4 ].map( ( offset ) => parseInt( hex[ 1 ].slice( offset, offset + 2 ), 16 ) );
		}
		return null;
	};
	const lum = ( [ r, g, b ] ) => [ r, g, b ].map( ( v ) => {
		const s = v / 255;
		return s <= 0.04045 ? s / 12.92 : ( ( s + 0.055 ) / 1.055 ) ** 2.4;
	} ).reduce( ( sum, c, i ) => sum + c * [ 0.2126, 0.7152, 0.0722 ][ i ], 0 );
	const ratio = ( a, b ) => {
		const first = parse( a );
		const second = parse( b );
		if ( ! first || ! second ) {
			return 0;
		}
		const l1 = lum( first );
		const l2 = lum( second );
		return ( Math.max( l1, l2 ) + 0.05 ) / ( Math.min( l1, l2 ) + 0.05 );
	};
	const boundary = document.getElementById( 'boundary' );
	const surfaceToken = getComputedStyle( boundary ).getPropertyValue( '--pandatask-color-surface' ).trim();
	const mode = boundary.dataset.pandataskMode === 'dark' ? 'dark' : 'light';
	const surface = parse( surfaceToken ) ? surfaceToken : ( mode === 'dark' ? '#18222e' : '#ffffff' );
	const styleOf = ( selector, property ) => {
		const element = document.querySelector( selector );
		return element ? getComputedStyle( element )[ property ] : '';
	};
	const pillInfo = ( pill ) => {
		const background = getComputedStyle( pill ).backgroundColor;
		const color = getComputedStyle( pill ).color;
		const dot = getComputedStyle( pill.querySelector( '.pandat69-ui-status-dot' ) ).backgroundColor;
		return { background, color, dot, dotRatio: ratio( dot, background ), textRatio: ratio( color, background ) };
	};
	const trackOf = ( id ) => getComputedStyle( document.querySelector( `#${ id } .pandat69-ui-switch-track` ) ).backgroundColor;
	const barBackground = styleOf( '#switch-bar', 'backgroundColor' );
	const trackOff = trackOf( 'switch-off' );
	const trackOn = trackOf( 'switch-on' );
	const pillCustom = pillInfo( document.getElementById( 'pill-custom' ) );
	const pillPale = pillInfo( document.getElementById( 'pill-custom-pale' ) );
	return {
		mode,
		surface,
		stageBackground: styleOf( '.pandat69-mermaid-stage', 'backgroundColor' ),
		stageMode: document.querySelector( '.pandat69-mermaid-stage' )?.dataset.pandataskMermaidMode || '',
		svg: document.querySelector( '.pandat69-mermaid-stage svg' )?.outerHTML || '',
		ratios: {
			dotCustom: ratio( styleOf( '#dot-custom', 'backgroundColor' ), surface ),
			dotPale: ratio( styleOf( '#dot-custom-pale', 'backgroundColor' ), surface ),
			trackOff: ratio( trackOff, barBackground ),
			trackOn: ratio( trackOn, barBackground ),
			pillCustomDot: pillCustom.dotRatio,
			pillCustomText: pillCustom.textRatio,
			pillPaleDot: pillPale.dotRatio,
		},
		tones: [ ...document.querySelectorAll( '.pandat69-ui-status-pill' ) ]
			.filter( ( pill ) => ! pill.id )
			.map( pillInfo ),
	};
} );

const assertParity = ( data, label ) => {
	assert.ok( data.ratios.dotCustom >= 3, `${label}: custom dot on surface is ${data.ratios.dotCustom.toFixed( 2 )}:1` );
	assert.ok( data.ratios.dotPale >= 3, `${label}: pale dot on surface is ${data.ratios.dotPale.toFixed( 2 )}:1` );
	assert.ok( data.ratios.trackOff >= 3, `${label}: off switch track on bar is ${data.ratios.trackOff.toFixed( 2 )}:1` );
	assert.ok( data.ratios.trackOn >= 3, `${label}: on switch track on bar is ${data.ratios.trackOn.toFixed( 2 )}:1` );
	assert.ok( data.ratios.pillCustomDot >= 3, `${label}: pill dot on pill tint is ${data.ratios.pillCustomDot.toFixed( 2 )}:1` );
	assert.ok( data.ratios.pillCustomText >= 4.5, `${label}: pill text on pill tint is ${data.ratios.pillCustomText.toFixed( 2 )}:1` );
	assert.ok( data.ratios.pillPaleDot >= 3, `${label}: pale pill dot on tint is ${data.ratios.pillPaleDot.toFixed( 2 )}:1` );
	for ( const [ index, tone ] of data.tones.entries() ) {
		assert.ok( tone.dotRatio >= 3, `${label}: tone ${index} dot on pill is ${tone.dotRatio.toFixed( 2 )}:1` );
		assert.ok( tone.textRatio >= 4.5, `${label}: tone ${index} text on pill is ${tone.textRatio.toFixed( 2 )}:1` );
	}
};

try {
	const page = await open();
	await page.evaluate( () => {
		window.__v02Marker = 'still-here';
	} );
	const appearance = page.getByRole( 'button', { name: /^Appearance:/ } );
	assert.equal( await appearance.count(), 1, 'The public board shows its own Appearance control.' );
	assert.equal( await page.getByRole( 'button', { name: 'Appearance: System', exact: true } ).count(), 1, 'It starts on System.' );

	const light = await measured( page );
	assertParity( light, 'light' );
	assert.equal( light.mode, 'light' );
	assert.equal( light.stageBackground, 'rgb(255, 255, 255)', 'Light Mermaid stage is the surface.' );
	for ( const width of [ 360, 768, 1280 ] ) {
		await page.setViewportSize( { width, height: 900 } );
		assert.equal(
			await page.evaluate( () => document.documentElement.scrollWidth <= document.documentElement.clientWidth ),
			true,
			`No horizontal overflow at ${width}px.`,
		);
		await page.screenshot( { path: `/tmp/pandatask-v02-light-${width}.png` } );
	}
	await page.setViewportSize( { width: 1280, height: 900 } );

	// The own menu switches to Dark: the diagram redraws on the dark surface
	// and nothing on the board reloads.
	await appearance.click();
	await page.getByRole( 'menuitemradio', { name: 'Dark' } ).click();
	await page.waitForFunction( () => document.querySelector( '.pandat69-mermaid-stage' )?.dataset.pandataskMermaidMode === 'dark' );
	const dark = await measured( page );
	assertParity( dark, 'dark' );
	assert.equal( dark.mode, 'dark' );
	assert.notEqual( dark.stageBackground, 'rgb(255, 255, 255)', 'Dark Mermaid stage is not white.' );
	assert.notEqual( dark.svg, light.svg, 'Mermaid diagram re-rendered for dark.' );
	assert.equal( await page.evaluate( () => window.__v02Marker ), 'still-here', 'Changing appearance does not reload the board.' );
	assert.equal( await page.evaluate( () => window.localStorage.getItem( 'pandatask.appearance' ) ), 'dark', 'The own preference is stored under pandatask.appearance.' );
	assert.equal( await page.getByRole( 'button', { name: 'Appearance: Dark', exact: true } ).count(), 1, 'The control reports Dark.' );

	for ( const width of [ 360, 768, 1280 ] ) {
		await page.setViewportSize( { width, height: 900 } );
		await page.screenshot( { path: `/tmp/pandatask-v02-dark-${width}.png` } );
	}
	await page.setViewportSize( { width: 390, height: 340 } );
	await page.screenshot( { path: '/tmp/pandatask-v02-dark-390x340.png' } );
	await page.close();

	assert.deepEqual( errors, [] );
	console.log( 'Appearance V-02 UI: custom status colours and the switch track reach 3:1 (pill text 4.5:1) in light and dark, Mermaid follows the own System/Light/Dark control with no white stage, the own control stores pandatask.appearance and changing appearance never reloads the board. Screenshots: /tmp/pandatask-v02-*.png' );
} finally {
	await browser.close();
	server.close();
	await fs.rm( output, { recursive: true, force: true } );
}
