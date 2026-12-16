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
const output = await fs.mkdtemp( path.join( os.tmpdir(), 'pandatask-ui-controls-' ) );
const compiler = webpack( {
	mode: 'development',
	devtool: false,
	entry: path.join( root, 'tests/fixtures/ui-controls.jsx' ),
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
	}, { test: /\.(scss|css)$/, type: 'asset/source' } ] },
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
	+ sass.compile( path.join( root, 'assets/scss/components/_notes.scss' ) ).css
	+ sass.compile( path.join( root, 'assets/scss/components/_work-reporting.scss' ) ).css
	+ sass.compile( path.join( root, 'assets/scss/components/_project-flow.scss' ) ).css
	+ sass.compile( path.join( root, 'assets/scss/components/_work-log.scss' ) ).css;
await fs.writeFile( path.join( output, 'fixture.css' ), mainCss );
await fs.writeFile( path.join( output, 'index.html' ), '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask UI controls acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px}</style><div id="root"></div><script src="fixture.js"></script></html>' );
const server = http.createServer( async ( request, response ) => {
	const pathname = new URL( request.url, 'http://localhost' ).pathname;
	const filename = pathname === '/' ? 'index.html' : path.basename( pathname );
	try {
		const content = await fs.readFile( path.join( output, filename ) );
		response.setHeader( 'Content-Type', filename.endsWith( '.js' ) ? 'text/javascript' : filename.endsWith( '.css' ) ? 'text/css' : 'text/html' );
		response.end( content );
	} catch {
		response.writeHead( 404 ).end();
	}
} );
await new Promise( ( resolve ) => server.listen( 0, '127.0.0.1', resolve ) );
const url = `http://127.0.0.1:${ server.address().port }`;
const browser = await chromium.launch( { headless: true, args: [ '--disable-gpu', '--disable-dev-shm-usage' ] } );
const page = await browser.newPage( { viewport: { width: 1200, height: 1000 } } );
const errors = [];
page.on( 'pageerror', ( error ) => errors.push( error.message ) );
const byId = ( id ) => page.locator( `#${ id }` );
const styleOf = ( locator, ...properties ) => locator.evaluate( ( element, props ) => {
	const style = getComputedStyle( element );
	return Object.fromEntries( props.map( ( prop ) => [ prop, style[ prop ] ] ) );
}, properties );

try {
	await page.goto( url );
	await page.getByRole( 'heading', { name: 'UI controls' } ).waitFor();

	// Buttons: variants, sizes, disabled tokens (never opacity), busy, icon only, link.
	assert.deepEqual( await styleOf( byId( 'btn-primary' ), 'backgroundColor', 'color', 'minHeight' ),
		{ backgroundColor: 'rgb(36, 111, 189)', color: 'rgb(255, 255, 255)', minHeight: '40px' } );
	assert.equal( ( await styleOf( byId( 'btn-primary-sm' ), 'minHeight' ) ).minHeight, '32px' );
	assert.deepEqual( await styleOf( byId( 'btn-primary-disabled' ), 'backgroundColor', 'color', 'opacity' ),
		{ backgroundColor: 'rgb(233, 236, 239)', color: 'rgb(95, 104, 114)', opacity: '1' } );
	assert.equal( await byId( 'btn-primary-disabled' ).isDisabled(), true );
	assert.equal( await byId( 'btn-busy' ).getAttribute( 'aria-busy' ), 'true' );
	assert.match( await byId( 'btn-busy' ).textContent(), /Saving/ );
	assert.equal( await byId( 'btn-busy' ).locator( '.pandat69-ui-button-spinner' ).count(), 1 );
	assert.equal( await byId( 'btn-icon-only' ).getAttribute( 'aria-label' ), 'Add task' );
	assert.equal( await byId( 'btn-icon-only' ).getAttribute( 'title' ), 'Add task' );
	assert.equal( await byId( 'btn-icon-props' ).getAttribute( 'aria-label' ), 'Settings' );
	assert.equal( await page.getByRole( 'link', { name: 'Open tasks' } ).count(), 1 );
	assert.equal( await byId( 'btn-danger-filled' ).evaluate( ( element ) => getComputedStyle( element ).backgroundColor ), 'rgb(155, 28, 28)' );

	// Focus ring from the focus token, reached by keyboard.
	await page.keyboard.press( 'Tab' );
	assert.equal( await page.evaluate( () => document.activeElement?.id ), 'btn-primary' );
	assert.deepEqual( await styleOf( byId( 'btn-primary' ), 'outlineWidth', 'outlineColor', 'outlineStyle' ),
		{ outlineWidth: '2px', outlineColor: 'rgb(26, 84, 148)', outlineStyle: 'solid' } );

	// Segmented control: radiogroup semantics, disabled option, arrow keys move and select.
	const views = page.getByRole( 'radiogroup', { name: 'Board view' } );
	assert.equal( await views.getByRole( 'radio', { name: 'Compact' } ).getAttribute( 'aria-checked' ), 'true' );
	assert.equal( await views.getByRole( 'radio', { name: 'Calendar' } ).isDisabled(), true );
	await views.getByRole( 'radio', { name: 'Kanban' } ).click();
	await page.getByText( 'View: kanban' ).waitFor();
	await page.keyboard.press( 'ArrowRight' );
	await page.getByText( 'View: gantt' ).waitFor();
	assert.equal( await views.getByRole( 'radio', { name: 'Gantt' } ).getAttribute( 'aria-checked' ), 'true' );
	await page.keyboard.press( 'Home' );
	await page.getByText( 'View: compact' ).waitFor();

	// Switch: role, checked state, click and Space.
	const doneSwitch = page.getByRole( 'switch', { name: 'Show done tasks' } );
	assert.equal( await doneSwitch.getAttribute( 'aria-checked' ), 'true' );
	await doneSwitch.click();
	await page.getByText( 'Done: off; Mine: off' ).waitFor();
	await doneSwitch.focus();
	await page.keyboard.press( 'Space' );
	await page.getByText( 'Done: on; Mine: off' ).waitFor();
	assert.equal( await page.getByRole( 'switch', { name: 'Show archived tasks' } ).isDisabled(), true );

	// Checkbox and radio through their labels.
	await page.getByRole( 'checkbox', { name: 'Include subtasks' } ).uncheck();
	assert.equal( await page.getByRole( 'checkbox', { name: 'Include subtasks' } ).isChecked(), false );
	await page.getByRole( 'checkbox', { name: 'Include subtasks' } ).check();
	await page.getByRole( 'radio', { name: 'Dynamic dates' } ).click();
	await page.getByText( 'Mode: dynamic' ).waitFor();
	assert.equal( await page.getByRole( 'radio', { name: 'Recurring (disabled)' } ).isDisabled(), true );

	// Chip remove action.
	await page.getByRole( 'button', { name: 'Remove Luke' } ).click();
	assert.equal( await page.getByRole( 'button', { name: 'Remove Luke' } ).count(), 0 );

	// Former bare-button rules now apply through classes (computed styles the
	// shell reset would otherwise win).
	assert.equal( ( await styleOf( page.getByRole( 'radiogroup', { name: 'Timeline scale' } ).getByRole( 'radio', { name: 'Week' } ), 'backgroundColor' ) ).backgroundColor, 'rgb(255, 255, 255)' );
	assert.equal( ( await styleOf( page.getByRole( 'button', { name: 'Earlier dates' } ), 'borderTopWidth' ) ).borderTopWidth, '1px' );
	assert.equal( ( await styleOf( page.locator( '.pandat69-note-list-button' ), 'paddingTop' ) ).paddingTop, '18px' );
	assert.deepEqual( await styleOf( page.locator( '.pandat69-flow-button' ), 'backgroundColor', 'borderTopWidth' ),
		{ backgroundColor: 'rgb(255, 255, 255)', borderTopWidth: '1px' } );
	assert.match( ( await styleOf( page.locator( '.pandat69-work-unresolved-link' ), 'textDecorationLine' ) ).textDecorationLine, /underline/ );
	assert.equal( ( await styleOf( page.locator( '.pandat69-note-reference-button' ), 'paddingTop' ) ).paddingTop, '8px' );

	// Touch target token through the data attribute the V-07 packet will drive.
	assert.equal( ( await styleOf( page.locator( '[data-pandatask-touch="true"] .pandat69-ui-segmented-option' ).first(), 'minHeight' ) ).minHeight, '44px' );

	// Narrow width: no horizontal overflow, checklist actions reach 44 px.
	await page.setViewportSize( { width: 360, height: 900 } );
	assert.equal( await page.evaluate( () => document.documentElement.scrollWidth <= innerWidth ), true, 'no horizontal overflow at 360 px' );
	assert.equal( ( await styleOf( page.locator( '.pandat69-checklist-actions .pandat69-ui-button' ), 'minHeight' ) ).minHeight, '44px' );
	await page.setViewportSize( { width: 1200, height: 1000 } );

	// Dark appearance: the same tokens resolve to their dark values.
	await page.evaluate( () => {
		document.documentElement.dataset.pandataskMode = 'dark';
	} );
	assert.equal( ( await styleOf( byId( 'btn-primary' ), 'backgroundColor', 'color' ) ).backgroundColor, 'rgb(158, 203, 255)' );
	assert.equal( ( await styleOf( byId( 'btn-primary' ), 'color' ) ).color, 'rgb(16, 35, 58)' );
	assert.equal( ( await styleOf( page.getByRole( 'radiogroup', { name: 'Board view' } ).getByRole( 'radio', { name: 'Compact' } ), 'backgroundColor' ) ).backgroundColor, 'rgb(34, 48, 65)' );
	await page.evaluate( () => {
		delete document.documentElement.dataset.pandataskMode;
	} );
	assert.equal( ( await styleOf( byId( 'btn-primary' ), 'backgroundColor' ) ).backgroundColor, 'rgb(36, 111, 189)' );

	assert.deepEqual( errors, [] );
	console.log( 'UI controls passed: button variants, sizes, busy, disabled colours, icon-only names and tooltips, focus ring, radiogroup keyboard behaviour, switch, checkbox, radio, chip remove, former bare-button computed styles, 360 px overflow and checklist touch targets, and light/dark token resolution.' );
} catch ( error ) {
	await page.screenshot( { path: path.join( output, 'failure.png' ), fullPage: true } ).catch( () => {} );
	console.error( `Failure screenshot: ${ output }/failure.png` );
	console.error( errors );
	throw error;
} finally {
	await browser.close();
	await new Promise( ( resolve ) => server.close( resolve ) );
}
