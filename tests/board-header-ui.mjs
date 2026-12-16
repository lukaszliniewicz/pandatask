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
const output = await fs.mkdtemp( path.join( os.tmpdir(), 'pandatask-board-header-ui-' ) );
const compiler = webpack( {
	mode: 'development',
	devtool: false,
	entry: path.join( root, 'tests/fixtures/task-details.jsx' ),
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
const css = sass.compile( path.join( root, 'assets/scss/main.scss' ), { silenceDeprecations: [ 'legacy-js-api' ] } ).css;
await fs.writeFile( path.join( output, 'fixture.css' ), css );
await fs.writeFile( path.join( output, 'index.html' ), '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask board header acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px;font-family:system-ui}</style><div id="root"></div><script src="fixture.js"></script></html>' );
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
const url = `http://127.0.0.1:${ server.address().port }/?mode=board`;

const browser = await chromium.launch( { headless: true, args: [ '--disable-gpu', '--disable-dev-shm-usage' ] } );
const errors = [];
const open = async ( width, mode = 'board' ) => {
	const page = await browser.newPage( { viewport: { width, height: 800 } } );
	page.on( 'pageerror', ( error ) => errors.push( error.message ) );
	await page.goto( url.replace( 'mode=board', `mode=${ mode }` ) );
	await page.locator( '.pandat69-header' ).waitFor();
	return page;
};
const box = ( locator ) => locator.evaluate( ( element ) => {
	const rect = element.getBoundingClientRect();
	return { top: rect.top, bottom: rect.bottom, left: rect.left, right: rect.right, width: rect.width, height: rect.height };
} );

try {
	// Narrow: two rows, a native view select, touch-sized targets, nothing overflowing.
	const phone = await open( 360 );
	const header = phone.locator( '.pandat69-header' );
	const headerBox = await box( phone.locator( '.pandat69-header-layout' ) );
	assert.ok( headerBox.height <= 100, `The phone header should take two rows, not ${ headerBox.height }px.` );
	assert.equal( await header.evaluate( ( element ) => element.scrollWidth <= element.clientWidth ), true, 'The phone header must not overflow sideways.' );
	assert.equal( await phone.locator( '.pandat69-header-view-switcher' ).isVisible(), false, 'The segmented views give way to the select on a phone.' );
	const viewSelect = phone.getByRole( 'combobox', { name: 'Board view' } );
	assert.equal( await viewSelect.isVisible(), true );
	const title = await box( phone.locator( '.pandat69-header-title' ) );
	const newButton = phone.getByRole( 'button', { name: 'New', exact: true } );
	const newBox = await box( newButton );
	assert.ok( Math.abs( newBox.top - title.top ) < 24, 'New shares the first row with the title.' );
	assert.ok( headerBox.right - newBox.right < 2, 'New sits at the right edge.' );
	for ( const button of await phone.locator( '.pandat69-header button' ).all() ) {
		if ( ! await button.isVisible() ) {
			continue;
		}
		const size = await box( button );
		assert.ok( size.height >= 44 && size.width >= 44, `Header targets are 44 px on a phone (${ await button.getAttribute( 'aria-label' ) || await button.textContent() }: ${ size.width }x${ size.height }).` );
	}
	await viewSelect.selectOption( 'kanban' );
	assert.equal( await viewSelect.inputValue(), 'kanban' );

	// The appearance control is an icon button with a labelled menu.
	const appearance = phone.getByRole( 'button', { name: 'Appearance: System', exact: true } );
	await appearance.click();
	const menu = phone.getByRole( 'menu', { name: 'Appearance' } );
	await menu.waitFor();
	assert.deepEqual( await menu.getByRole( 'menuitemradio' ).allTextContents(), [ 'System', 'Light', 'Dark' ] );
	assert.equal( await menu.getByRole( 'menuitemradio', { name: 'System' } ).getAttribute( 'aria-checked' ), 'true' );
	assert.equal( await phone.evaluate( () => document.activeElement?.textContent ), 'System', 'Opening moves focus to the checked choice.' );
	assert.doesNotMatch( await menu.textContent(), /For this visit/, 'Own preference needs no consent note.' );
	await phone.keyboard.press( 'ArrowDown' );
	assert.equal( await phone.evaluate( () => document.activeElement?.textContent ), 'Light' );
	await phone.keyboard.press( 'Escape' );
	assert.equal( await menu.count(), 0 );
	assert.equal( await phone.evaluate( () => document.activeElement?.getAttribute( 'aria-label' ) ), 'Appearance: System', 'Escape returns focus to the trigger.' );
	await appearance.click();
	await phone.getByRole( 'menuitemradio', { name: 'Dark' } ).click();
	await phone.getByRole( 'button', { name: 'Appearance: Dark', exact: true } ).waitFor();
	assert.equal( await phone.evaluate( () => window.localStorage.getItem( 'pandatask.appearance' ) ), 'dark' );
	assert.equal( await phone.getByRole( 'button', { name: 'Appearance: Dark', exact: true } ).count(), 1 );
	await phone.close();

	// Wide: one row with labelled views, and no select.
	const desktop = await open( 1280 );
	const wide = await box( desktop.locator( '.pandat69-header-layout' ) );
	assert.ok( wide.height <= 56, `The desktop header is one row, not ${ wide.height }px.` );
	assert.equal( await desktop.getByRole( 'combobox', { name: 'Board view', includeHidden: true } ).isVisible(), false );
	const views = desktop.getByRole( 'radiogroup', { name: 'Board view' } );
	assert.deepEqual( await views.getByRole( 'radio' ).allTextContents(), [ 'Compact', 'List', 'Kanban', 'Calendar', 'Gantt' ] );
	assert.equal( await views.getByRole( 'radio', { name: 'Compact' } ).getAttribute( 'aria-checked' ), 'true' );
	await views.getByRole( 'radio', { name: 'Kanban' } ).click();
	assert.equal( await views.getByRole( 'radio', { name: 'Kanban' } ).getAttribute( 'aria-checked' ), 'true' );
	assert.equal( await views.getByRole( 'radio', { name: 'Compact' } ).getAttribute( 'aria-checked' ), 'false' );
	assert.equal( await desktop.getByRole( 'button', { name: 'Board settings', exact: true } ).count(), 1 );
	assert.equal( await desktop.getByRole( 'button', { name: 'Focus mode', exact: true } ).getAttribute( 'aria-pressed' ), 'false' );
	await desktop.getByRole( 'button', { name: 'New', exact: true } ).click();
	const created = await desktop.getByRole( 'menu', { name: 'New' } ).getByRole( 'menuitem' ).allTextContents();
	assert.ok( created.length >= 3 && created[ 0 ].startsWith( 'Create task' ), 'New opens the menu of things to create.' );
	assert.equal( await desktop.evaluate( () => document.activeElement?.getAttribute( 'role' ) ), 'menuitem' );
	await desktop.close();

	// Medium: icons only, each still named.
	const tablet = await open( 768 );
	const option = tablet.getByRole( 'radiogroup', { name: 'Board view' } ).getByRole( 'radio', { name: 'Calendar' } );
	assert.equal( await option.isVisible(), true );
	assert.ok( ( await box( option ) ).width <= 40, 'Views show icons only in a medium container.' );
	await tablet.close();

	// The Kanban toolbar stays on one line on a phone, with named icon tools.
	const kanban = await open( 360, 'workflow' );
	const toolbar = await box( kanban.locator( '.pandat69-kanban-toolbar' ) );
	assert.ok( toolbar.height <= 60, `The phone Kanban toolbar is one row, not ${ toolbar.height }px.` );
	for ( const name of [ 'Columns', 'Kanban focus mode' ] ) {
		const tool = await box( kanban.getByRole( 'button', { name, exact: true } ) );
		assert.ok( tool.width >= 44 && tool.width <= 48 && tool.height >= 44, `${ name } is a 44 px icon tool on a phone (${ tool.width }x${ tool.height }).` );
	}
	await kanban.close();

	assert.deepEqual( errors, [] );
	console.log( 'Board header UI: two rows on a phone with a view select and 44 px targets, one row on desktop with labelled views, icon-only views on a tablet, an appearance menu with focus, Escape and choice handling, and a one-row Kanban toolbar on a phone passed.' );
} finally {
	await browser.close();
	server.close();
	await fs.rm( output, { recursive: true, force: true } );
}
