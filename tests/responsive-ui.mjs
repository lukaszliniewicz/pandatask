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
const output = await fs.mkdtemp( path.join( os.tmpdir(), 'pandatask-responsive-ui-' ) );
const compiler = webpack( {
	mode: 'development',
	devtool: false,
	entry: path.join( root, 'tests/fixtures/responsive.jsx' ),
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
const css = [
	sass.compile( path.join( root, 'assets/scss/main.scss' ), { silenceDeprecations: [ 'legacy-js-api' ] } ).css,
	sass.compile( path.join( root, 'assets/scss/components/_notes.scss' ), { silenceDeprecations: [ 'legacy-js-api' ] } ).css,
].join( '\n' );
await fs.writeFile( path.join( output, 'fixture.css' ), css );
await fs.writeFile( path.join( output, 'index.html' ), '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask responsive acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;font-family:system-ui}</style><div id="root"></div><script src="fixture.js"></script></html>' );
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
const base = `http://127.0.0.1:${ server.address().port }`;

const browser = await chromium.launch( { headless: true, args: [ '--disable-gpu', '--disable-dev-shm-usage' ] } );
const errors = [];
const box = ( locator ) => locator.evaluate( ( element ) => {
	const rect = element.getBoundingClientRect();
	return { top: rect.top, bottom: rect.bottom, left: rect.left, right: rect.right, width: rect.width, height: rect.height };
} );
const noOverflow = async ( locator, label ) => {
	assert.equal(
		await locator.evaluate( ( element ) => element.scrollWidth <= element.clientWidth + 1 ),
		true,
		`${ label } must not overflow sideways.`,
	);
};
const board = ( page, id ) => page.locator( `[data-board="${ id }"]` );

try {
	// Container proof: at a 1280 px viewport, each board follows its own
	// wrapper width, not the window width.
	const page = await browser.newPage( { viewport: { width: 1280, height: 1000 } } );
	page.on( 'pageerror', ( error ) => errors.push( error.message ) );
	await page.goto( base + '/' );
	await board( page, 'narrow-board' ).waitFor();

	const narrow = board( page, 'narrow-board' );
	assert.equal( await narrow.getByRole( 'combobox', { name: 'Board view' } ).isVisible(), true, 'A 360 px wrapper on a wide window uses the narrow view select.' );
	assert.equal( await narrow.getByRole( 'radiogroup', { name: 'Board view' } ).isVisible(), false, 'The segmented views give way to the select in a narrow container.' );

	const boundary = board( page, 'boundary-board' );
	assert.equal( await boundary.getByRole( 'radiogroup', { name: 'Board view' } ).isVisible(), true, 'A 600 px embedded board (600 px content) is a medium container, not narrow.' );
	assert.equal( await boundary.getByRole( 'combobox', { name: 'Board view', includeHidden: true } ).isVisible(), false );

	const medium = board( page, 'medium-board' );
	const mediumOption = medium.getByRole( 'radiogroup', { name: 'Board view' } ).getByRole( 'radio', { name: 'Compact' } );
	assert.equal( await mediumOption.isVisible(), true );
	assert.ok( ( await box( mediumOption ) ).width <= 40, 'Views show icons only in a medium container.' );

	const wide = board( page, 'wide-board' );
	const wideOption = wide.getByRole( 'radiogroup', { name: 'Board view' } ).getByRole( 'radio', { name: 'Compact' } );
	assert.ok( ( await box( wideOption ) ).width > 60, 'Views are labelled in a wide container.' );

	// Section tabs: visible at every width as a scrolling strip.
	for ( const [ label, host ] of [ [ 'narrow', narrow ], [ 'medium', medium ], [ 'wide', wide ] ] ) {
		const nav = host.locator( '.pandat69-desktop-nav' );
		assert.equal( await nav.isVisible(), true, `Section tabs stay visible in a ${ label } container.` );
		assert.match(
			await nav.locator( '.pandat69-tab-navigation' ).evaluate( ( element ) => getComputedStyle( element ).overflowX ),
			/auto|scroll/,
			`The ${ label } tab strip scrolls sideways instead of hiding.`,
		);
	}
	const firstTab = await box( narrow.getByRole( 'tab' ).first() );
	assert.ok( firstTab.height >= 44, `Tabs are 44 px targets in a narrow container (got ${ firstTab.height }).` );

	// Narrow rows: deadline and waiting-on chip stay, on the second line.
	// Compact rows format deadlines (I-22): 2026-12-20 reads "20 Dec 2026".
	assert.equal( await narrow.getByText( '20 Dec 2026' ).isVisible(), true, 'The deadline stays visible in a narrow row.' );
	assert.equal( await narrow.locator( '.pandat69-compact-meta .pandat69-ui-chip-warning' ).isVisible(), true, 'The waiting-on chip stays visible in a narrow row.' );
	const titleBox = await box( narrow.locator( '.pandat69-compact-title' ) );
	const metaBox = await box( narrow.locator( '.pandat69-compact-meta' ) );
	assert.ok( metaBox.top > titleBox.top + 10, 'Row meta moves to a second line in a narrow container.' );
	assert.equal( await narrow.locator( '.pandat69-drag-handle' ).isVisible(), false, 'The drag handle gives way in a narrow row.' );
	const kebab = await box( narrow.locator( '[data-task-id="42"] .pandat69-kebab-btn' ) );
	assert.ok( kebab.width >= 44 && kebab.height >= 44, 'The row menu is a 44 px target in a narrow container.' );
	const dot = narrow.locator( '[data-task-id="42"]' ).getByRole( 'button', { name: /Change status/ } );
	const dotBox = await box( dot );
	assert.ok( dotBox.width >= 44 && dotBox.height >= 44, `The status dot is a 44 px target in a narrow container (got ${ dotBox.width }x${ dotBox.height }).` );
	const wideDotBox = await box( wide.locator( '[data-task-id="42"]' ).getByRole( 'button', { name: /Change status/ } ) );
	assert.ok( wideDotBox.width >= 24 && wideDotBox.height >= 24, 'The status dot is at least 24 px outside narrow containers.' );

	// Narrow touch targets on the named small controls.
	for ( const [ label, locator ] of [
		[ 'comment edit', narrow.getByRole( 'button', { name: 'Edit comment' } ) ],
		[ 'remove person', narrow.getByRole( 'button', { name: /Remove Alexandra/ } ) ],
		[ 'remove category', narrow.getByRole( 'button', { name: /Remove Communications and community engagement/ } ) ],
	] ) {
		const size = await box( locator );
		assert.ok( size.width >= 44 && size.height >= 44, `The ${ label } target is 44 px in a narrow container (got ${ size.width }x${ size.height }).` );
	}

	// Nothing overflows sideways in the narrow board, including the
	// work log "Showing" card and the components with no small-screen
	// rules of their own before this packet.
	await noOverflow( narrow, 'The narrow board' );
	await noOverflow( narrow.locator( '.pandat69-work-toolbar' ), 'The work log Showing card' );
	assert.equal( await narrow.locator( '.pandat69-work-toolbar input[type="date"]' ).count(), 2, 'The custom range inputs are present in the Showing card.' );
	for ( const label of await narrow.locator( '.pandat69-work-custom-range label' ).all() ) {
		assert.ok( ( await box( label ) ).height < 80, 'A custom range field is as tall as its content, not a 150 px flex basis.' );
	}
	await noOverflow( narrow.locator( 'section[aria-label="Notes example"]' ), 'Notes' );
	await noOverflow( narrow.locator( 'section[aria-label="Comments example"]' ), 'Comments' );
	await noOverflow( narrow.locator( 'section[aria-label="People picker example"]' ), 'Autocomplete' );
	await noOverflow( narrow.locator( 'section[aria-label="Categories example"]' ), 'Categories' );
	await noOverflow( narrow.locator( 'section[aria-label="Bug tracker example"]' ), 'Bug tracker' );

	// Kanban: fits five columns wide, snaps and jumps by column narrow.
	await page.waitForFunction( ( id ) => document.querySelectorAll( `[data-board="${ id }"] .pandat69-kanban-column` ).length === 5, 'narrow-board' );
	await page.waitForFunction( ( id ) => document.querySelectorAll( `[data-board="${ id }"] .pandat69-kanban-column` ).length === 5, 'wide-board' );
	await noOverflow( wide.locator( '.pandat69-kanban-board' ), 'The wide Kanban board at five columns' );
	const narrowKanban = narrow.locator( '.pandat69-kanban-board' );
	assert.match(
		await narrowKanban.evaluate( ( element ) => getComputedStyle( element ).scrollSnapType ),
		/mandatory/,
		'Narrow Kanban columns scroll-snap.',
	);
	assert.equal( await wide.locator( '.pandat69-kanban-go-to-column select' ).first().isVisible(), false, 'The column jump select is only offered where columns scroll.' );
	const goTo = narrow.locator( '.pandat69-kanban-column' ).first().getByRole( 'combobox', { name: 'Go to column' } );
	assert.equal( await goTo.isVisible(), true, 'Each narrow column offers a Go to column select.' );
	assert.ok( ( await box( goTo ) ).height >= 44, 'The Go to column select is a 44 px target.' );
	for ( const [ label, host ] of [ [ 'narrow', narrow ], [ 'wide', wide ] ] ) {
		const handleBox = await box( host.locator( '.pandat69-kanban-drag-handle' ).first() );
		assert.ok( handleBox.width >= 24 && handleBox.height >= 24, `The Kanban drag handle is at least 24 px in a ${ label } container (got ${ handleBox.width }x${ handleBox.height }).` );
		assert.equal( await host.locator( '.pandat69-kanban-card' ).first().getAttribute( 'role' ), null, `The Kanban card in a ${ label } container is no longer a button.` );
	}

	// Embedded static board: the frame is gone; standalone keeps it.
	const embeddedStyle = await medium.evaluate( ( element ) => {
		const style = getComputedStyle( element );
		return { border: style.borderTopWidth, padding: style.paddingLeft, margin: style.marginBottom, background: style.backgroundColor };
	} );
	assert.deepEqual( embeddedStyle, { border: '0px', padding: '0px', margin: '0px', background: 'rgba(0, 0, 0, 0)' }, 'An embedded board has no outer border, padding, margin or background.' );
	assert.equal( await narrow.evaluate( ( element ) => getComputedStyle( element ).borderTopWidth ), '1px', 'A standalone board keeps its frame.' );

	// Reduced motion: transitions off.
	await page.emulateMedia( { reducedMotion: 'reduce' } );
	assert.equal(
		await narrow.locator( '.pandat69-kanban-card' ).first().evaluate( ( element ) => getComputedStyle( element ).transitionDuration ),
		'0s',
		'Reduced motion turns transitions off.',
	);
	await page.emulateMedia( { reducedMotion: 'no-preference' } );
	await page.close();

	// The real Kanban view: choosing a column scrolls it into view and
	// moves focus to its heading; five real columns fit wide.
	const kanban = await browser.newPage( { viewport: { width: 1280, height: 1000 } } );
	kanban.on( 'pageerror', ( error ) => errors.push( error.message ) );
	await kanban.goto( base + '/?mode=kanban-narrow' );
	await kanban.waitForFunction( () => document.querySelectorAll( '[data-board="narrow-board"] .pandat69-kanban-column' ).length === 5 );
	const realGoTo = board( kanban, 'narrow-board' ).locator( '.pandat69-kanban-column' ).first().getByRole( 'combobox', { name: 'Go to column' } );
	await realGoTo.selectOption( 'done' );
	await kanban.waitForFunction( () => document.querySelector( '[data-board="narrow-board"] .pandat69-kanban-board' ).scrollLeft > 0 );
	await kanban.waitForFunction( () => {
		const host = document.querySelector( '[data-board="narrow-board"] .pandat69-kanban-board' );
		const column = host.querySelector( '.pandat69-kanban-column[data-status="done"]' );
		const hostRect = host.getBoundingClientRect();
		const columnRect = column.getBoundingClientRect();
		return columnRect.left >= hostRect.left - 1 && columnRect.left < hostRect.right;
	} );
	assert.match( await kanban.evaluate( () => document.activeElement?.textContent || '' ), /Done/, 'Choosing a column moves focus to its heading.' );
	await kanban.goto( base + '/?mode=kanban-wide' );
	await kanban.waitForFunction( () => document.querySelectorAll( '[data-board="wide-board"] .pandat69-kanban-column' ).length === 5 );
	await noOverflow( board( kanban, 'wide-board' ).locator( '.pandat69-kanban-board' ), 'The real wide Kanban board at five columns' );
	await kanban.close();

	// A 360 px viewport with only the narrow board: no horizontal
	// overflow of the document, in light and then in dark.
	const phone = await browser.newPage( { viewport: { width: 360, height: 800 } } );
	phone.on( 'pageerror', ( error ) => errors.push( error.message ) );
	await phone.goto( base + '/?only=narrow' );
	await board( phone, 'narrow-board' ).waitFor();
	assert.equal( await phone.evaluate( () => document.documentElement.scrollWidth <= window.innerWidth ), true, 'No horizontal overflow at 360 px in light mode.' );
	const lightBackground = await board( phone, 'narrow-board' ).evaluate( ( element ) => getComputedStyle( element ).backgroundColor );
	// Keyboard focus lands on a tab with a visible focus ring.
	let focusedTab = false;
	for ( let tries = 0; tries < 40 && ! focusedTab; tries ++ ) {
		await phone.keyboard.press( 'Tab' );
		focusedTab = await phone.evaluate( () => document.activeElement?.classList.contains( 'pandat69-tab-item' ) );
	}
	assert.equal( focusedTab, true, 'Keyboard focus reaches a board tab.' );
	const ring = await phone.evaluate( () => {
		const style = getComputedStyle( document.activeElement );
		return { outlineWidth: style.outlineWidth, outlineStyle: style.outlineStyle, shadow: style.boxShadow };
	} );
	assert.ok( ring.outlineStyle !== 'none' || ring.shadow !== 'none', `The focused tab shows a focus ring (got ${ JSON.stringify( ring ) }).` );

	await phone.emulateMedia( { colorScheme: 'dark' } );
	await phone.waitForFunction( ( background ) => getComputedStyle( document.querySelector( '[data-board="narrow-board"]' ) ).backgroundColor !== background, lightBackground );
	assert.equal( await phone.evaluate( () => document.documentElement.scrollWidth <= window.innerWidth ), true, 'No horizontal overflow at 360 px in dark mode.' );

	// Focus mode fills the viewport, standalone page and in-page shell.
	// The standalone page always carries its bar (I-18), so board plus
	// bar together fill the height.
	const geometry = await phone.evaluate( () => {
		document.body.classList.add( 'pandat69-fullscreen-body' );
		const bar = document.createElement( 'header' );
		bar.className = 'pandat69-fullscreen-bar';
		bar.innerHTML = '<a href="/">Back to Example Site</a>';
		document.body.appendChild( bar );
		const pageBoard = document.createElement( 'div' );
		pageBoard.className = 'pandat69-container pandat69-root';
		document.body.appendChild( pageBoard );
		const pageHeight = bar.getBoundingClientRect().height + pageBoard.getBoundingClientRect().height;
		bar.remove();
		pageBoard.remove();
		document.body.classList.remove( 'pandat69-fullscreen-body' );
		const shell = document.createElement( 'div' );
		shell.className = 'pandat69-container pandat69-viewport-shell';
		document.body.appendChild( shell );
		const shellRect = shell.getBoundingClientRect();
		shell.remove();
		return { pageHeight, shellHeight: shellRect.height, shellWidth: shellRect.width, innerHeight: window.innerHeight, innerWidth: window.innerWidth };
	} );
	assert.ok( geometry.pageHeight >= geometry.innerHeight - 1, `The standalone focus page fills the viewport height (got ${ geometry.pageHeight } of ${ geometry.innerHeight }).` );
	assert.ok( geometry.shellHeight >= geometry.innerHeight - 1 && geometry.shellWidth >= geometry.innerWidth - 1, 'The in-page focus shell fills the viewport.' );

	await phone.close();

	// The host contract, called exactly as the Network will call it:
	// mountBoard(container, { embedded: true, ... }).
	const embedded = await browser.newPage( { viewport: { width: 1024, height: 800 } } );
	embedded.on( 'pageerror', ( error ) => errors.push( error.message ) );
	await embedded.goto( base + '/?mode=embedded' );
	await embedded.locator( '[data-testid="embedded-host"] .pandat69-embedded' ).waitFor();
	const mountedStyle = await embedded.locator( '[data-testid="embedded-host"] .pandat69-embedded' ).evaluate( ( element ) => {
		const style = getComputedStyle( element );
		return { border: style.borderTopWidth, padding: style.paddingLeft, margin: style.marginBottom, background: style.backgroundColor };
	} );
	assert.deepEqual( mountedStyle, { border: '0px', padding: '0px', margin: '0px', background: 'rgba(0, 0, 0, 0)' }, 'mountBoard with embedded: true removes the board frame.' );
	const standaloneHost = embedded.locator( '[data-testid="standalone-host"] .pandat69-container' );
	await standaloneHost.waitFor();
	assert.equal( await standaloneHost.evaluate( ( element ) => getComputedStyle( element ).borderTopWidth ), '1px', 'mountBoard without embedded keeps the standalone frame.' );
	assert.notEqual( await standaloneHost.evaluate( ( element ) => getComputedStyle( element ).paddingLeft ), '0px', 'A standalone mounted board keeps its padding.' );
	await embedded.close();

	assert.deepEqual( errors, [] );
	console.log( 'Responsive UI: container widths drive the board at 360/600/768/1280 wrappers on a 1280 window, tabs scroll, narrow rows keep deadline and waiting-on, Kanban fits five wide and snaps with a Go to column select narrow, embedded mounts drop the frame, the work log Showing card and notes/comments/autocomplete/categories/bug tracker do not overflow at 360 px, focus mode fills the viewport, reduced motion stops transitions, and both appearances pass.' );
} finally {
	await browser.close();
	server.close();
	await fs.rm( output, { recursive: true, force: true } );
}
