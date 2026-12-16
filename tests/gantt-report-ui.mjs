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
const output = await fs.mkdtemp( path.join( os.tmpdir(), 'pandatask-gantt-report-ui-' ) );
const compiler = webpack( {
	mode: 'development',
	devtool: false,
	entry: {
		gantt: path.join( root, 'tests/fixtures/gantt.jsx' ),
		workreporting: path.join( root, 'tests/fixtures/work-reporting.jsx' ),
	},
	output: { path: output, filename: '[name].js' },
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
const pageHtml = ( script ) => `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask Gantt and report acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;font-family:system-ui}</style><div id="root"></div><script src="${ script }"></script></html>`;
await fs.writeFile( path.join( output, 'gantt.html' ), pageHtml( 'gantt.js' ) );
await fs.writeFile( path.join( output, 'reports.html' ), pageHtml( 'workreporting.js' ) );
const server = http.createServer( async ( request, response ) => {
	const pathname = new URL( request.url, 'http://localhost' ).pathname;
	const filename = path.basename( pathname );
	response.setHeader( 'Cache-Control', 'no-store' );
	response.setHeader( 'Content-Type', filename.endsWith( '.js' ) ? 'text/javascript' : filename.endsWith( '.css' ) ? 'text/css' : 'text/html' );
	try {
		response.end( await fs.readFile( path.join( output, filename ) ) );
	} catch {
		response.writeHead( 404 ).end();
	}
} );
await new Promise( ( resolve ) => server.listen( 0, '127.0.0.1', resolve ) );
const base = `http://127.0.0.1:${ server.address().port }`;

const browser = await chromium.launch( { headless: true, args: [ '--disable-gpu', '--disable-dev-shm-usage' ] } );
const errors = [];

const ganttScroll = ( page ) => page.locator( '.pandat69-gantt-scroll' );
const todayLineInView = ( page ) => page.evaluate( () => {
	const scroller = document.querySelector( '.pandat69-gantt-scroll' );
	const line = document.querySelector( '.pandat69-gantt-today-line' );
	if ( ! scroller || ! line ) return false;
	const scrollerRect = scroller.getBoundingClientRect();
	const lineRect = line.getBoundingClientRect();
	const timelineLeft = scrollerRect.left + 320;
	const timelineCentre = timelineLeft + ( scrollerRect.right - timelineLeft ) / 2;
	return Math.abs( ( lineRect.left + lineRect.width / 2 ) - timelineCentre ) < 120;
} );
const expanded = ( page ) => page.evaluate( () =>
	document.querySelector( '[data-pandatask-gantt-viewport]' )?.getAttribute( 'data-pandatask-gantt-viewport' ) === 'active'
);

try {
	// Gantt on a bounded (century-spanning) range, clock on a task that
	// covers today, so today is inside the shown window (A-18).
	const gantt = await browser.newPage( { viewport: { width: 1280, height: 900 } } );
	gantt.on( 'pageerror', ( error ) => errors.push( error.message ) );
	await gantt.clock.setFixedTime( new Date( '2026-10-07T12:00:00Z' ) );
	await gantt.goto( `${ base }/gantt.html?scene=bounded&menu=1` );
	await ganttScroll( gantt ).waitFor();

	assert.equal( await todayLineInView( gantt ), true, 'Today starts centred in the bounded window.' );

	// Task names, bar labels and header dates reach the 14 px step.
	const fontSize = ( selector ) => gantt.locator( selector ).first().evaluate( ( element ) => getComputedStyle( element ).fontSize );
	assert.equal( await fontSize( '.pandat69-gantt-task-name' ), '14px', 'Task names are body size.' );
	assert.equal( await fontSize( '.pandat69-gantt-bar > span:last-child' ), '14px', 'Bar labels are body size.' );
	assert.equal( await fontSize( '.pandat69-gantt-date-header > div' ), '14px', 'Header dates are body size.' );

	// No row's two lines overflow the row height (the parent row with
	// its expand button was clipping its meta line at 46 and 50 px).
	const overflowingRows = await gantt.evaluate( () => [ ...document.querySelectorAll( '.pandat69-gantt-row' ) ]
		.map( ( row ) => {
			const cell = row.querySelector( '.pandat69-gantt-task-cell' );
			const main = row.querySelector( '.pandat69-gantt-task-main' );
			const meta = row.querySelector( '.pandat69-gantt-task-meta' );
			if ( ! cell || ! main || ! meta ) return null;
			const cellRect = cell.getBoundingClientRect();
			const mainRect = main.getBoundingClientRect();
			const metaRect = meta.getBoundingClientRect();
			return {
				name: row.querySelector( '.pandat69-gantt-task-name' )?.textContent?.trim(),
				scrollOverflow: cell.scrollHeight - cell.clientHeight,
				mainAbove: cellRect.top - mainRect.top,
				metaBelow: metaRect.bottom - cellRect.bottom,
			};
		} )
		.filter( ( entry ) => entry && ( entry.scrollOverflow > 1 || entry.mainAbove > 1 || entry.metaBelow > 1 ) ) );
	assert.deepEqual( overflowingRows, [], 'Every Gantt row fits its name and meta lines.' );

	// The phone list prints L-03 dates, not ISO ranges.
	const mobileDateText = await gantt.locator( '.pandat69-gantt-mobile-card small' ).first().textContent();
	assert.match( mobileDateText.trim(), /^\d{1,2} [A-Z][a-z]{2,3} \d{4} – \d{1,2} [A-Z][a-z]{2,3} \d{4}/, 'Phone list dates use the L-03 format.' );

	// Scroll away, change the zoom (the range), and today is centred again.
	await ganttScroll( gantt ).evaluate( ( element ) => {
		element.scrollLeft = 0;
	} );
	await gantt.waitForFunction( () => {
		const scroller = document.querySelector( '.pandat69-gantt-scroll' );
		const line = document.querySelector( '.pandat69-gantt-today-line' );
		if ( ! scroller || ! line ) return false;
		const rect = line.getBoundingClientRect();
		const scrollerRect = scroller.getBoundingClientRect();
		return rect.left > scrollerRect.right;
	} );
	await gantt.getByRole( 'radiogroup', { name: 'Timeline scale' } ).getByRole( 'radio', { name: 'Week' } ).click();
	await gantt.waitForFunction( () => {
		const scroller = document.querySelector( '.pandat69-gantt-scroll' );
		const line = document.querySelector( '.pandat69-gantt-today-line' );
		if ( ! scroller || ! line ) return false;
		const scrollerRect = scroller.getBoundingClientRect();
		const lineRect = line.getBoundingClientRect();
		const timelineLeft = scrollerRect.left + 320;
		const timelineCentre = timelineLeft + ( scrollerRect.right - timelineLeft ) / 2;
		return Math.abs( ( lineRect.left + lineRect.width / 2 ) - timelineCentre ) < 120;
	}, null, { timeout: 10000 } );

	// The schedule warning summary jumps to the first warning row.
	await gantt.getByRole( 'button', { name: /schedule warning/ } ).click();
	await gantt.waitForFunction( () => {
		const scroller = document.querySelector( '.pandat69-gantt-scroll' );
		const row = [ ...document.querySelectorAll( '.pandat69-gantt-task-name' ) ]
			.find( ( element ) => element.textContent.includes( 'Warning parent' ) );
		if ( ! scroller || ! row ) return false;
		const scrollerRect = scroller.getBoundingClientRect();
		const rowCell = row.closest( '.pandat69-gantt-row' ).getBoundingClientRect();
		return rowCell.bottom > scrollerRect.top && rowCell.top < scrollerRect.bottom;
	}, null, { timeout: 10000 } );

	// Escape with a popover open closes only the popover: expanded mode
	// stays. A second Escape, with nothing open, leaves expanded mode.
	const expand = gantt.getByRole( 'button', { name: 'Gantt focus mode' } );
	await expand.click();
	await gantt.waitForFunction( () => document.querySelector( '[data-pandatask-gantt-viewport]' )?.getAttribute( 'data-pandatask-gantt-viewport' ) === 'active' );
	await gantt.evaluate( () => {
		const popover = document.createElement( 'div' );
		popover.className = 'pandat69-popover pandat69-ui-popover';
		popover.setAttribute( 'popover', 'manual' );
		popover.setAttribute( 'tabindex', '-1' );
		popover.textContent = 'Injected popover';
		popover.id = 'i13b-injected-popover';
		document.body.appendChild( popover );
		popover.showPopover();
		popover.focus();
	} );
	await gantt.keyboard.press( 'Escape' );
	assert.equal( await expanded( gantt ), true, 'Escape with a popover open does not leave expanded mode.' );
	await gantt.evaluate( () => {
		const popover = document.querySelector( '#i13b-injected-popover' );
		popover.hidePopover();
		popover.remove();
	} );
	await gantt.keyboard.press( 'Escape' );
	await gantt.waitForFunction( () => document.querySelector( '[data-pandatask-gantt-viewport]' )?.getAttribute( 'data-pandatask-gantt-viewport' ) === 'inline' );

	// The same order with a real menu from the shared components.
	await expand.click();
	await gantt.waitForFunction( () => document.querySelector( '[data-pandatask-gantt-viewport]' )?.getAttribute( 'data-pandatask-gantt-viewport' ) === 'active' );
	await gantt.getByRole( 'button', { name: 'Fixture menu' } ).focus();
	await gantt.keyboard.press( 'Enter' );
	await gantt.getByRole( 'menu', { name: 'Fixture menu' } ).waitFor();
	await gantt.keyboard.press( 'Escape' );
	await gantt.waitForFunction( () => !document.querySelector( '[role="menu"]' ) );
	assert.equal( await expanded( gantt ), true, 'Escape closing the menu keeps expanded mode.' );
	await gantt.keyboard.press( 'Escape' );
	await gantt.waitForFunction( () => document.querySelector( '[data-pandatask-gantt-viewport]' )?.getAttribute( 'data-pandatask-gantt-viewport' ) === 'inline' );
	await gantt.close();

	// Task report: sentence-case labels, a Show report button, empty
	// states that say what to change, and custom-range guidance.
	const report = await browser.newPage( { viewport: { width: 1280, height: 900 } } );
	report.on( 'pageerror', ( error ) => errors.push( error.message ) );
	await report.clock.setFixedTime( new Date( '2026-12-12T12:00:00Z' ) );
	await report.goto( `${ base }/reports.html?mode=reports` );
	// The board Report tab is the task report only (I-16): there is no
	// second switch to a work report here, so it shows straight away.
	assert.equal( await report.getByRole( 'radiogroup', { name: 'Report kind' } ).count(), 0, 'The Report tab carries no report-kind switch.' );

	await report.getByRole( 'button', { name: 'Show report' } ).waitFor();
	assert.equal( await report.getByText( 'Generate Report', { exact: true } ).count(), 0, 'The old Generate Report label is gone.' );
	await report.getByText( /Tasks added \(0\)/ ).waitFor();
	await report.getByText( 'No tasks were added in this period. Change the period to see tasks from another time.' ).waitFor();
	await report.getByRole( 'button', { name: /Tasks completed \(0\)/ } ).click();
	await report.getByText( 'No tasks were completed in this period. Change the period to see completions from another time.' ).waitFor();
	await report.getByRole( 'button', { name: /Missed deadlines \(0\)/ } ).click();
	await report.getByText( 'No deadlines were missed in this period.' ).waitFor();

	// Custom range with dates missing: guidance, never a blank area.
	await report.getByLabel( 'Select period' ).selectOption( 'custom' );
	await report.getByText( 'Enter a start date and an end date to show this report.' ).waitFor();
	await report.getByText( 'Enter a start date.' ).waitFor();
	await report.getByText( 'Enter an end date.' ).waitFor();
	assert.equal( await report.getByRole( 'button', { name: 'Show report' } ).isDisabled(), true, 'Show report waits for a complete range.' );

	await report.getByLabel( 'From' ).fill( '2026-12-01' );
	await report.getByText( 'Enter an end date to show this report.' ).waitFor();

	await report.getByLabel( 'To' ).fill( '2026-11-01' );
	await report.getByText( 'The end date is before the start date. Change the dates so that the end is after the start.' ).waitFor();

	await report.getByLabel( 'To' ).fill( '2026-12-10' );
	await report.getByText( /Tasks added \(0\)/ ).waitFor();
	assert.equal( await report.getByRole( 'button', { name: 'Show report' } ).isDisabled(), false, 'Show report is available for a complete range.' );

	// A filled period shows its tasks.
	await report.getByLabel( 'Select period' ).selectOption( 'last_month' );
	await report.getByText( 'Draft the autumn newsletter' ).waitFor();
	await report.getByRole( 'button', { name: /Tasks completed \(1\)/ } ).click();
	await report.getByText( 'Book the village hall' ).waitFor();
	await report.close();

	assert.deepEqual( errors, [] );
	console.log( 'Gantt and task report UI: today centred on a bounded range and again after a zoom change, 14 px task and date text, warning jump, expanded-mode Escape closes a popover then the mode, report empty states, custom-range guidance, and a filled period.' );
} finally {
	await browser.close();
	server.close();
	await fs.rm( output, { recursive: true, force: true } );
}
