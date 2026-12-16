import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { createRequire } from 'node:module';
const require = createRequire( import.meta.url );
const webpack = require( 'webpack' );
const sass = require( 'sass' );
const { chromium } = require( 'playwright' );
const root = path.resolve( import.meta.dirname, '..' );
const output = await fs.mkdtemp( path.join( os.tmpdir(), 'pandatask-pagination-' ) );
const compiler = webpack( {
	mode: 'production', devtool: false,
	entry: path.join( root, 'tests/fixtures/task-pagination.jsx' ),
	output: { path: output, filename: 'fixture.js' },
	resolve: { extensions: [ '.js', '.jsx', '.ts', '.tsx', '.mjs' ] },
	module: { rules: [
		{ test: /\.[jt]sx?$/, exclude: /node_modules/, use: { loader: require.resolve( 'babel-loader' ), options: {
			babelrc: false, configFile: false,
			presets: [ require.resolve( '@babel/preset-react' ), require.resolve( '@babel/preset-typescript' ) ],
		} } },
		{ test: /\.scss$/, type: 'asset/source' },
		{ test: /mermaid\.min\.js$/, type: 'asset/resource' },
	] },
} );
await new Promise( ( resolve, reject ) => compiler.run( ( error, stats ) => {
	compiler.close( () => {} );
	error || stats.hasErrors() ? reject( error || Error( stats.toString( { all: false, errors: true } ) ) ) : resolve();
} ) );
const css = sass.compile( path.join( root, 'assets/scss/main.scss' ), { silenceDeprecations: [ 'legacy-js-api' ] } ).css;
const rows = Array.from( { length: 1023 }, ( _, index ) => ( {
	id: index + 1, name: `Task ${ String( index + 1 ).padStart( 4, '0' ) }`,
	board_name: 'user_8', board_display_name: 'My tasks', creator_id: 8,
	assigned_user_ids: [ 8 ], assigned_users: [], supervisor_users: [],
	description: `<p>Original task ${ index + 1 } export description.</p>`,
	has_description: true,
	status: 'pending', status_definition: { key: 'pending', label: 'Pending', color: '#38506b', is_active: true },
	can_edit: true, archived: 0, parent_task_id: index === 500 ? 500 : null,
	deadline: '2027-01-12', checklist: [], predecessors: [],
} ) );
const requests = [];
let releaseSecond;
const secondPageGate = new Promise( resolve => { releaseSecond = resolve; } );
const server = http.createServer( async ( request, response ) => {
	const url = new URL( request.url, 'http://localhost' );
	if ( url.pathname.startsWith( '/api/' ) ) {
		const taskMatch = url.pathname.match( /^\/api\/tasks\/(\d+)$/ );
		if ( taskMatch ) {
			response.setHeader( 'Content-Type', 'application/json' );
			response.end( JSON.stringify( { task: rows[ Number( taskMatch[ 1 ] ) - 1 ] } ) );
			return;
		}
		const scenario = url.searchParams.get( 'scenario' );
		const offset = Number( url.searchParams.get( 'offset' ) || 0 );
		const limit = Number( url.searchParams.get( 'limit' ) || 500 );
		const search = url.searchParams.get( 'search' );
		requests.push( { scenario, path: url.pathname, offset, limit, search } );
		if ( scenario === 'held' && offset === 500 && ! search ) await secondPageGate;
		if ( scenario === 'failure' && offset === 500 ) { response.writeHead( 503 ).end(); return; }
		let collection = rows.slice( 0, search ? 12 : scenario === 'exact' ? 500 : scenario === 'group' ? 501 : 1023 );
		if ( scenario === 'group' ) collection = collection.map( task => ( { ...task, board_name: 'group_10' } ) );
		const fields = url.searchParams.get( 'fields' )?.split( ',' );
		const selected = collection.slice( offset, offset + limit ).map( task => fields
			? Object.fromEntries( Object.entries( task ).filter( ( [ key ] ) => fields.includes( key ) ) ) : task );
		const hasMore = collection.length > offset + limit;
		response.setHeader( 'Content-Type', 'application/json' );
		response.end( JSON.stringify( { tasks: selected, pagination: {
			limit, offset, returned: selected.length, has_more: hasMore, next_offset: hasMore ? offset + limit : null,
		} } ) );
		return;
	}
	if ( url.pathname === '/fixture.js' ) { response.setHeader( 'Content-Type', 'text/javascript' ); response.end( await fs.readFile( path.join( output, 'fixture.js' ) ) ); return; }
	if ( url.pathname === '/fixture.css' ) { response.setHeader( 'Content-Type', 'text/css' ); response.end( css ); return; }
	response.setHeader( 'Content-Type', 'text/html' );
	response.end( '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/fixture.css"><style>body{font:16px system-ui;margin:8px}.pandat69-container{display:block;max-width:1100px;margin:auto;padding:12px}</style><div id="root"></div><script src="/fixture.js"></script></html>' );
} );
await new Promise( resolve => server.listen( 0, '127.0.0.1', resolve ) );
const origin = `http://127.0.0.1:${ server.address().port }`;
const browser = await chromium.launch( { headless: true } );
const errors = [];
const open = async ( scenario, beforeNavigate ) => {
	const page = await browser.newPage( { viewport: { width: 390, height: 844 } } );
	page.on( 'pageerror', error => errors.push( error.message ) );
	beforeNavigate?.( page );
	await page.goto( `${ origin }/?scenario=${ scenario }` );
	return page;
};
try {
	let secondRequested;
	const page = await open( 'held', current => {
		secondRequested = current.waitForRequest( request => new URL( request.url() ).searchParams.get( 'offset' ) === '500' );
	} );
	await page.waitForFunction( () => window.fixtureState?.isLoading );
	await secondRequested;
	assert.equal( await page.locator( '.pandat69-compact-item' ).count(), 0 );
	assert.equal( await page.evaluate( () => window.fixtureState.tasks.length ), 0 );
	releaseSecond();
	await page.waitForFunction( () => window.fixtureState.tasks.length === 1023 && ! window.fixtureState.isFetching );
	assert.deepEqual( requests.filter( request => request.scenario === 'held' ).map( request => request.offset ), [ 0, 500, 1000 ] );
	assert.equal( await page.locator( '.pandat69-compact-item' ).count(), 50 );
	await page.getByRole( 'button', { name: 'Show 50 more tasks' } ).click();
	assert.equal( await page.locator( '.pandat69-compact-item' ).count(), 100 );
	assert.match( await page.evaluate( () => document.activeElement.textContent ), /Task 0051/ );
	await page.getByRole( 'button', { name: 'Refresh tasks', exact: true } ).click();
	await page.waitForFunction( () => ! window.fixtureState.isFetching );
	assert.equal( await page.locator( '.pandat69-compact-item' ).count(), 100 );
	while ( ! await page.locator( '[data-task-id="500"]' ).count() ) await page.getByRole( 'button', { name: /Show \d+ more tasks/ } ).click();
	await page.locator( '[data-task-id="500"]' ).getByRole( 'button', { name: 'Expand subtasks' } ).click();
	await page.locator( '[data-task-id="501"]' ).waitFor();
	while ( await page.getByRole( 'button', { name: /Show \d+ more tasks/ } ).count() ) await page.getByRole( 'button', { name: /Show \d+ more tasks/ } ).click();
	assert.equal( await page.locator( '.pandat69-compact-item' ).count(), 1023 );
	await page.locator( '[data-task-id="1023"] button.pandat69-kebab-btn' ).click();
	await page.getByRole( 'menuitem', { name: 'Add to calendar' } ).click();
	const exportLink = page.getByRole( 'link', { name: 'Add to Google Calendar', exact: true } );
	await exportLink.waitFor();
	assert.equal( new URL( await exportLink.getAttribute( 'href' ) ).searchParams.get( 'details' ), 'Original task 1023 export description.' );
	assert.equal( await exportLink.getAttribute( 'rel' ), 'noopener noreferrer' );
	const downloadLink = page.getByRole( 'link', { name: /Download calendar file/ } );
	await downloadLink.waitFor();
	assert.equal( ( await downloadLink.textContent() ).trim(), 'Download calendar file (.ics)' );
	assert.match( await downloadLink.getAttribute( 'href' ), /tasks\/1023\/calendar(?:\?|$)/ );
	assert.equal( await downloadLink.getAttribute( 'download' ), 'pandatask-task-1023.ics' );
	await page.getByRole( 'button', { name: 'Toggle filter' } ).click();
	await page.waitForFunction( () => window.fixtureState.tasks.length === 12 && ! window.fixtureState.isFetching );
	assert.equal( await page.locator( '.pandat69-compact-item' ).count(), 12 );
	assert.equal( requests.filter( request => request.scenario === 'held' && request.search ).length, 1 );
	await page.getByRole( 'button', { name: 'Toggle filter' } ).click();
	await page.waitForFunction( () => window.fixtureState.tasks.length === 1023 );
	assert.equal( await page.locator( '.pandat69-compact-item' ).count(), 50 );
	assert.equal( await page.evaluate( () => document.documentElement.scrollWidth <= innerWidth ), true );
	await page.getByRole( 'button', { name: 'Show 50 more tasks' } ).scrollIntoViewIfNeeded();
	await page.screenshot( { path: path.join( output, 'phone.png' ) } );
	await page.setViewportSize( { width: 1280, height: 900 } );
	await page.screenshot( { path: path.join( output, 'desktop.png' ) } );
	await page.close();
	for ( const [ scenario, count, offsets ] of [ [ 'exact', 500, [ 0 ] ], [ 'group', 501, [ 0, 500 ] ] ] ) {
		const terminal = await open( scenario );
		await terminal.waitForFunction( expected => window.fixtureState.tasks.length === expected && ! window.fixtureState.isFetching, count );
		assert.equal( await terminal.locator( '.pandat69-compact-item' ).count(), 50 );
		assert.deepEqual( requests.filter( request => request.scenario === scenario ).map( request => request.offset ), offsets );
		await terminal.close();
	}
	const failure = await open( 'failure' );
	await failure.getByRole( 'alert' ).filter( { hasText: 'Task page unavailable' } ).waitFor();
	assert.equal( await failure.locator( '.pandat69-compact-item' ).count(), 0 );
	assert.equal( await failure.evaluate( () => window.fixtureState.tasks.length ), 0 );
	await failure.close();
	assert.deepEqual( errors, [] );
	await fs.writeFile( path.join( output, 'results.json' ), JSON.stringify( {
		accepted: true, scenarios: [ '1023 tasks in three pages', 'held second page', 'cross-page hierarchy', 'display window and focus', 'refresh and filters', 'tail-task export', 'exactly500 terminal', 'group501', 'later-page failure' ], requests,
		protocol: 'Production React, actual useTasks and CompactListView, inert paginated API, 390x844 and1280x900. Behavior evidence, no production timing claim.',
	}, null, 2 ) );
	console.log( JSON.stringify( { accepted: true, output } ) );
} finally {
	releaseSecond();
	await browser.close();
	server.closeAllConnections();
	await new Promise( resolve => server.close( resolve ) );
}
