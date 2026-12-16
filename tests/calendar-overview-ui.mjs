/**
 * Calendar and Overview acceptance (I-13a): Today and month jump, the
 * empty month, one focus stop per dated day with a day popover, seven
 * aligned week headings at narrow widths, the one-week request, and a
 * Retry action on failed loads in both views.
 */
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
const output = await fs.mkdtemp( path.join( os.tmpdir(), 'pandatask-calendar-overview-ui-' ) );
const compiler = webpack( {
	mode: 'development',
	devtool: false,
	context: root,
	entry: path.join( root, 'tests/fixtures/calendar-overview.jsx' ),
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
	}, { test: /\.scss$/, type: 'asset/source' }, { test: /\.css$/, type: 'asset/source' }, { test: /node_modules[\\/]mermaid[\\/]dist[\\/]/, parser: { dynamicImportMode: 'eager' } } ] },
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
await fs.writeFile( path.join( output, 'index.html' ), '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask calendar and overview acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;font-family:system-ui;padding:24px}.pandat69-container{max-width:1200px;margin:auto}</style><div id="root"></div><script src="fixture.js"></script></html>' );
const server = http.createServer( async ( request, response ) => {
	const pathname = new URL( request.url, 'http://localhost' ).pathname;
	const filename = pathname === '/' ? 'index.html' : path.basename( pathname );
	response.setHeader( 'Cache-Control', 'no-store' );
	response.setHeader( 'Content-Type', filename.endsWith( '.js' ) ? 'text/javascript' : filename.endsWith( '.css' ) ? 'text/css' : 'text/html' );
	try {
		const content = await fs.readFile( path.join( output, filename ) );
		response.end( content );
	} catch {
		response.writeHead( 404 ).end();
	}
} );
await new Promise( ( resolve ) => server.listen( 0, '127.0.0.1', resolve ) );
const base = `http://127.0.0.1:${ server.address().port }`;

const browser = await chromium.launch( { headless: true, args: [ '--disable-gpu', '--disable-dev-shm-usage' ] } );
const errors = [];
const FIXED = new Date( 2026, 11, 12, 12, 0, 0 ); // Saturday 12 December 2026, local noon.

async function openPage( { width = 1280, mode } ) {
	const page = await browser.newPage( { viewport: { width, height: 1000 } } );
	page.on( 'pageerror', ( error ) => errors.push( error.message ) );
	await page.clock.setFixedTime( FIXED );
	await page.goto( `${ base }/?mode=${ mode }` );
	return page;
}

const box = ( locator ) => locator.evaluate( ( element ) => {
	const rect = element.getBoundingClientRect();
	return { top: rect.top, bottom: rect.bottom, left: rect.left, right: rect.right, width: rect.width, height: rect.height };
} );

const activeLabel = ( page ) => page.evaluate( () => document.activeElement?.getAttribute( 'aria-label' ) || '' );

try {
	// Busy calendar: Today, the month jump, and the day focus model.
	const page = await openPage( { mode: 'busy' } );
	const navLabel = page.locator( '.pandat69-ui-date-nav-label' );
	await navLabel.filter( { hasText: 'December 2026' } ).waitFor();
	await page.getByRole( 'button', { name: 'Next month' } ).click();
	await navLabel.filter( { hasText: 'January 2027' } ).waitFor();
	await page.getByRole( 'button', { name: 'Today', exact: true } ).click();
	await navLabel.filter( { hasText: 'December 2026' } ).waitFor();

	// Month jump through the navigator date picker. React tracks the
	// input value, so set it through the native setter before firing.
	await page.locator( '.pandat69-ui-date-nav-picker' ).evaluate( ( element ) => {
		const setter = Object.getOwnPropertyDescriptor( HTMLInputElement.prototype, 'value' ).set;
		setter.call( element, '2026-10-15' );
		element.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		element.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );
	await navLabel.filter( { hasText: 'October 2026' } ).waitFor();
	await page.getByRole( 'button', { name: 'Today', exact: true } ).click();
	await navLabel.filter( { hasText: 'December 2026' } ).waitFor();

	// December 2026 starts on a Tuesday, so the Monday-start grid opens
	// on Monday 30 November (the other-month cell before the 1st).
	assert.equal( await page.locator( '.pandat69-month-day-number' ).first().textContent(), '30' );

	// One tab stop per dated day (16 days carry a task in this grid),
	// and the bars themselves are not focusable controls.
	assert.equal( await page.locator( '.pandat69-month-day-cell[tabindex="0"]' ).count(), 16 );
	assert.equal(
		await page.locator( '.pandat69-month-task-bar' ).evaluateAll( ( bars ) => bars.every( ( bar ) => bar.tagName === 'SPAN' && bar.tabIndex === -1 ) ),
		true,
		'Task bars must be visuals, not tab stops.'
	);
	const wednesday9 = page.getByRole( 'button', { name: /9 December 2026, 4 tasks/ } );
	assert.equal( await wednesday9.count(), 1 );

	// Tab leaves the day for the next dated day, not for a task segment.
	await wednesday9.focus();
	await page.keyboard.press( 'Tab' );
	assert.match( await activeLabel( page ), /10 December 2026, 1 task/ );

	// Arrow keys move between days, across empty ones too.
	await wednesday9.focus();
	await page.keyboard.press( 'ArrowRight' );
	assert.match( await activeLabel( page ), /10 December 2026/ );
	await page.keyboard.press( 'ArrowDown' );
	assert.match( await activeLabel( page ), /17 December 2026/ );
	await page.keyboard.press( 'ArrowLeft' );
	assert.match( await activeLabel( page ), /16 December 2026/ );

	// Enter opens the day popover; its buttons are the tasks, focus
	// lands on the first, and Escape returns focus to the day.
	await wednesday9.focus();
	await page.keyboard.press( 'Enter' );
	const popover = page.getByRole( 'dialog', { name: /Tasks on .*9 December 2026/ } );
	await popover.waitFor();
	for ( const name of [ 'Prepare the winter newsletter draft for trustees', 'Collect venue confirmation', 'Book the village hall', 'Send the papers to the printer' ] ) {
		assert.equal( await popover.getByRole( 'button', { name } ).count(), 1, `Day popover lists ${ name }.` );
	}
	await page.keyboard.press( 'Escape' );
	assert.match( await activeLabel( page ), /9 December 2026, 4 tasks/ );

	// Choosing a task in the popover opens it; so does clicking a bar.
	await wednesday9.focus();
	await page.keyboard.press( 'Enter' );
	await page.getByRole( 'dialog', { name: /Tasks on .*9 December 2026/ } ).getByRole( 'button', { name: 'Book the village hall' } ).click();
	await page.getByLabel( 'Selected task' ).filter( { hasText: 'Selected task: #3' } ).waitFor();
	await page.locator( '.pandat69-month-task-bar' ).first().click();
	await page.getByLabel( 'Selected task' ).filter( { hasText: 'Selected task: #1' } ).waitFor();
	await page.close();

	// Empty month: what would put tasks here, and the filters caveat.
	const empty = await openPage( { mode: 'empty' } );
	await empty.getByText( 'No tasks this month' ).waitFor();
	const emptyText = await empty.locator( '.pandat69-ui-empty-state' ).innerText();
	assert.match( emptyText, /start date or a deadline/ );
	assert.match( emptyText, /Filters may hide some tasks\./ );
	// The grid stays visible under the message while paging months.
	assert.equal( await empty.locator( '.pandat69-month-day-cell' ).count(), 42 );
	assert.equal( await empty.locator( '.pandat69-month-day-number' ).first().textContent(), '30' );
	const messageBox = await box( empty.locator( '.pandat69-ui-empty-state' ) );
	const gridBox = await box( empty.locator( '.pandat69-month-grid-container' ) );
	assert.ok( messageBox.bottom <= gridBox.top + 1, 'The empty-month message sits above the grid.' );
	await empty.close();

	// Month grid and navigator at 360px: seven headings over seven
	// columns, and Previous, the label and Next all inside the row.
	const busy360 = await openPage( { width: 360, mode: 'busy' } );
	const monthHeadings = busy360.locator( '.pandat69-month-day-header' );
	assert.deepEqual( await monthHeadings.allTextContents(), [ 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun' ] );
	const monthCells = busy360.locator( '.pandat69-month-day-cell' );
	const monthViewBox = await box( busy360.locator( '.pandat69-month-calendar-view' ) );
	for ( let i = 0; i < 7; i++ ) {
		const headingBox = await box( monthHeadings.nth( i ) );
		const cellBox = await box( monthCells.nth( i ) );
		assert.ok(
			Math.abs( headingBox.left - cellBox.left ) <= 2 && Math.abs( headingBox.width - cellBox.width ) <= 2,
			`Month heading ${ i } sits over its column at 360px: heading ${ JSON.stringify( headingBox ) } vs cell ${ JSON.stringify( cellBox ) }.`
		);
		assert.ok( headingBox.right <= monthViewBox.right + 1, `Month heading ${ i } is inside the calendar at 360px.` );
	}
	const nav = busy360.locator( '.pandat69-ui-date-nav' ).first();
	const navBox = await box( nav );
	const previousBox = await box( busy360.getByRole( 'button', { name: 'Previous month' } ) );
	const nextBox = await box( busy360.getByRole( 'button', { name: 'Next month' } ) );
	assert.ok( previousBox.left >= navBox.left - 1, 'Previous stays inside the navigator at 360px.' );
	assert.ok( nextBox.right <= navBox.right + 1, 'Next stays inside the navigator at 360px.' );
	assert.equal( await nav.locator( '.pandat69-ui-date-nav-label-compact' ).isVisible(), true, 'The compact range label shows at 360px.' );
	assert.equal( await nav.locator( '.pandat69-ui-date-nav-label-full' ).isVisible(), false, 'The full range label gives way at 360px.' );
	assert.equal(
		await busy360.evaluate( () => document.documentElement.scrollWidth <= window.innerWidth ),
		true,
		'No sideways page overflow in the busy month at 360px.'
	);
	await busy360.close();

	// Overview: one bounded week request, seven aligned headings.
	for ( const [ width, mode ] of [ [ 360, 'overview' ], [ 768, 'overview' ], [ 1280, 'overview-narrow' ] ] ) {
		const overview = await openPage( { width, mode } );
		await overview.locator( '.pandat69-calendar-day-column' ).first().waitFor();
		const requests = await overview.evaluate( () => window.calendarFixture.requests );
		const weekRequest = requests.find( ( request ) => request.overlapFrom );
		assert.equal( weekRequest?.overlapFrom, '2026-12-07', `Week request starts Monday 7 December at ${ width }px.` );
		assert.equal( weekRequest?.overlapTo, '2026-12-13', `Week request ends Sunday 13 December at ${ width }px.` );

		const headings = overview.locator( '.pandat69-calendar-day-column' );
		assert.equal( await headings.count(), 7, `Seven headings at ${ width }px (${ mode }).` );
		assert.equal( ( await headings.allTextContents() )[ 0 ], 'Mon 7 Dec' );
		assert.equal( ( await headings.allTextContents() )[ 6 ], 'Sun 13 Dec' );
		const bodyCells = overview.locator( '.pandat69-calendar-day-cell' );
		for ( let i = 0; i < 7; i++ ) {
			const headingBox = await box( headings.nth( i ) );
			const cellBox = await box( bodyCells.nth( i ) );
			assert.ok(
				Math.abs( headingBox.left - cellBox.left ) <= 2 && Math.abs( headingBox.width - cellBox.width ) <= 2,
				`Heading ${ i } sits over its column at ${ width }px (${ mode }): heading ${ JSON.stringify( headingBox ) } vs cell ${ JSON.stringify( cellBox ) }.`
			);
		}
		if ( width === 360 ) {
			// Narrow headings stack weekday over day number with the
			// month dropped from sight, never broken inside a word;
			// the full date remains the accessible name.
			assert.equal( await overview.getByRole( 'columnheader', { name: 'Mon 7 Dec' } ).count(), 1 );
			assert.equal( await overview.getByRole( 'columnheader', { name: 'Sun 13 Dec' } ).count(), 1 );
			assert.equal( await headings.locator( '.pandat69-calendar-day-weekday' ).first().isVisible(), true );
			assert.equal( await headings.locator( '.pandat69-calendar-day-month' ).first().isVisible(), false );
			const weekdayBox = await box( headings.locator( '.pandat69-calendar-day-weekday' ).first() );
			const dateBox = await box( headings.locator( '.pandat69-calendar-day-date' ).first() );
			assert.ok( dateBox.top >= weekdayBox.bottom - 1, 'The day number sits below the weekday at 360px.' );
			for ( let i = 0; i < 7; i++ ) {
				const lines = await headings.locator( '.pandat69-calendar-day-weekday' ).nth( i ).evaluate( ( element ) => element.getClientRects().length );
				assert.equal( lines, 1, `Weekday heading ${ i } stays on one line at 360px.` );
			}
		}
		assert.equal(
			await overview.evaluate( () => document.documentElement.scrollWidth <= window.innerWidth ),
			true,
			`No sideways page overflow at ${ width }px (${ mode }).`
		);
		await overview.close();
	}

	// Failed loads offer Retry in both views.
	const overviewError = await openPage( { mode: 'overview-error' } );
	await overviewError.getByRole( 'button', { name: 'Retry' } ).waitFor();
	assert.match( await overviewError.locator( '.pandat69-error' ).innerText(), /Tasks could not be loaded\./ );
	await overviewError.getByRole( 'button', { name: 'Retry' } ).click();
	await overviewError.waitForFunction( () => window.calendarFixture.requests.length >= 2 );
	await overviewError.close();

	const calendarError = await openPage( { mode: 'calendar-error' } );
	await calendarError.getByRole( 'button', { name: 'Retry' } ).waitFor();
	await calendarError.getByRole( 'button', { name: 'Retry' } ).click();
	assert.equal( await calendarError.evaluate( () => window.calendarFixture.retries() ), 1 );
	await calendarError.close();

	const workspaceError = await openPage( { mode: 'workspace-error' } );
	await workspaceError.getByRole( 'button', { name: 'Retry' } ).waitFor();
	assert.equal( await workspaceError.locator( '.pandat69-error' ).count(), 1, 'The calendar error is shown once, not by both layers.' );
	await workspaceError.getByRole( 'button', { name: 'Retry' } ).click();
	assert.equal( await workspaceError.evaluate( () => window.calendarFixture.retries() ), 1 );
	await workspaceError.close();

	assert.deepEqual( errors, [] );
	console.log( 'Calendar and overview UI acceptance passed.' );
} catch ( error ) {
	console.error( 'Browser errors:', errors );
	throw error;
} finally {
	await browser.close();
	await new Promise( ( resolve ) => server.close( resolve ) );
}
