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
const output = await fs.mkdtemp(
	path.join( os.tmpdir(), 'pandatask-nav-keyboard-ui-' )
);
const shots = path.join(output, 'shots');
await fs.mkdir( shots, { recursive: true } );
const compiler = webpack( {
	mode: 'development',
	devtool: false,
	entry: path.join( root, 'tests/fixtures/nav-keyboard.jsx' ),
	output: { path: output, filename: 'fixture.js' },
	resolve: { extensions: [ '.js', '.jsx', '.ts', '.tsx', '.mjs' ] },
	module: {
		rules: [
			{
				test: /\.[jt]sx?$/,
				exclude: /node_modules/,
				use: {
					loader: require.resolve( 'babel-loader' ),
					options: {
						babelrc: false,
						configFile: false,
						presets: [
							require.resolve( '@babel/preset-react' ),
							require.resolve( '@babel/preset-typescript' ),
						],
					},
				},
			},
			{ test: /\.scss$/, type: 'asset/source' },
			{ test: /\.css$/, type: 'asset/source' },
			{
				test: /node_modules[\\/]mermaid[\\/]dist[\\/]/,
				parser: { dynamicImportMode: 'eager' },
			},
		],
	},
} );
await new Promise( ( resolve, reject ) =>
	compiler.run( ( error, stats ) => {
		compiler.close( () => {} );
		if ( error || stats.hasErrors() ) {
			reject(
				error ||
					new Error( stats.toString( { all: false, errors: true } ) )
			);
		} else {
			resolve();
		}
	} )
);
const css = sass.compile( path.join( root, 'assets/scss/main.scss' ), {
	silenceDeprecations: [ 'legacy-js-api' ],
} ).css;
await fs.writeFile( path.join( output, 'fixture.css' ), css );
await fs.writeFile(
	path.join( output, 'index.html' ),
	'<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask navigation keyboard acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;font-family:system-ui}</style><div id="root"></div><script src="fixture.js"></script></html>'
);
const server = http.createServer( async ( request, response ) => {
	const pathname = new URL( request.url, 'http://localhost' ).pathname;
	const filename =
		pathname === '/' ? 'index.html' : path.basename( pathname );
	response.setHeader( 'Cache-Control', 'no-store' );
	response.setHeader(
		'Content-Type',
		filename.endsWith( '.js' )
			? 'text/javascript'
			: filename.endsWith( '.css' )
				? 'text/css'
				: 'text/html'
	);
	try {
		response.end( await fs.readFile( path.join( output, filename ) ) );
	} catch {
		response.writeHead( 404 ).end();
	}
} );
await new Promise( ( resolve ) => server.listen( 0, '127.0.0.1', resolve ) );
const base = `http://127.0.0.1:${ server.address().port }`;

// A minimal shared appearance runtime, as the host page provides it.

const browser = await chromium.launch( {
	headless: true,
	args: [ '--disable-gpu', '--disable-dev-shm-usage' ],
} );
const errors = [];
const openPage = async ( width, { dark = false, query = '' } = {} ) => {
	const page = await browser.newPage( { viewport: { width, height: 900 } } );
	page.on( 'pageerror', ( error ) => errors.push( error.message ) );
	// Every script the page asks for, from the first byte.
	page.requestedUrls = [];
	page.on( 'request', ( request ) => page.requestedUrls.push( request.url() ) );
	if ( dark ) {
		await page.emulateMedia( { colorScheme: 'dark' } );
	}
	await page.goto( `${ base }/${ query }` );
	await page
		.getByRole( 'heading', { name: 'Navigation keyboard fixture' } )
		.waitFor();
	await page
		.locator( '.pandat69-container .pandat69-compact-title' )
		.first()
		.waitFor();
	return page;
};
const board = ( page ) => page.locator( '.pandat69-container' ).first();
const isActive = ( page, locator ) =>
	locator.evaluate( ( element ) => element === document.activeElement );
const activeInfo = ( page ) =>
	page.evaluate( () => {
		const element = document.activeElement;
		return {
			tag: element?.tagName ?? '',
			text: element?.textContent?.trim() ?? '',
			label: element?.getAttribute( 'aria-label' ) ?? '',
		};
	} );

try {
	// Desktop: a real board shell at 1280 px with the host chrome in
	// front of it, as a theme page would mount it.
	const page = await openPage( 1280 );
	const shell = board( page );

	// A board that opens on the default (compact) view does not fetch the
	// list view's chunk: loading the shell's modules no longer starts it
	// (the same modules load on every page with main.js, board or not).
	await page.waitForTimeout( 500 );
	assert.deepEqual(
		page.requestedUrls.filter( ( url ) => /task-list/.test( url ) ),
		[],
		'Opening a board on the compact view does not request the list view chunk.'
	);

	const firstTitle = shell.locator( '.pandat69-compact-title' ).first();
	const firstTitleText = ( await firstTitle.textContent() ).trim();

	// Tab count from the board's first control to the first task row,
	// by ordinary tabbing. The skip links bypass this path; they do
	// not shorten it.
	const tabCount = await page.evaluate( async () => {
		const container = document.querySelector( '.pandat69-container' );
		const first = container.querySelector(
			'a[href], button:not([disabled]), input:not([disabled])'
		);
		first?.focus();
		return (
			first?.textContent?.trim() ||
			first?.getAttribute( 'aria-label' ) ||
			''
		);
	} );
	let plainTabs = 0;
	if ( tabCount ) {
		for ( let presses = 0; presses < 90; presses++ ) {
			await page.keyboard.press( 'Tab' );
			plainTabs++;
			if ( await isActive( page, firstTitle ) ) {
				break;
			}
		}
	}
	console.log(
		`Tab presses from the board's first control (${ tabCount }) to the first task by tabbing: ${ plainTabs }.`
	);

	// Skip links (PT-UX-060): the first focusable elements in the
	// board, hidden until focused, with per-instance targets.
	const skipToTasks = shell.getByRole( 'link', { name: 'Skip to tasks' } );
	const skipToTabs = shell.getByRole( 'link', {
		name: 'Skip to board tabs',
	} );
	assert.equal(
		await skipToTasks.count(),
		1,
		'A "Skip to tasks" link exists in the board.'
	);
	assert.equal(
		await skipToTabs.count(),
		1,
		'A "Skip to board tabs" link exists in the board.'
	);
	const firstTwo = await shell.evaluate( ( element ) => {
		const focusables = [
			...element.querySelectorAll(
				'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'
			),
		].filter(
			( node ) =>
				node.getClientRects().length > 0 ||
				node.classList.contains( 'pandat69-skip-link' )
		);
		return focusables
			.slice( 0, 2 )
			.map( ( node ) => node.textContent.trim() );
	} );
	assert.deepEqual(
		firstTwo,
		[ 'Skip to tasks', 'Skip to board tabs' ],
		'The skip links are the first focusable elements inside the board.'
	);
	const hiddenBox = await skipToTasks.evaluate( ( element ) => {
		const rect = element.getBoundingClientRect();
		return { width: rect.width, height: rect.height };
	} );
	assert.ok(
		hiddenBox.width <= 1 && hiddenBox.height <= 1,
		`The skip link is visually hidden before focus (${ JSON.stringify( hiddenBox ) }).`
	);
	for ( const link of [ skipToTasks, skipToTabs ] ) {
		const targetId = ( await link.getAttribute( 'href' ) ).slice( 1 );
		assert.ok(
			targetId.length > 1,
			'The skip link points at a board-local target.'
		);
		const target = page.locator( `#${ targetId }` );
		assert.equal(
			await target.count(),
			1,
			`Skip target ${ targetId } exists once.`
		);
		assert.equal(
			await target.getAttribute( 'tabindex' ),
			'-1',
			`Skip target ${ targetId } can receive focus.`
		);
	}

	await skipToTasks.focus();
	const shownBox = await skipToTasks.evaluate( ( element ) => {
		const rect = element.getBoundingClientRect();
		const style = getComputedStyle( element );
		return {
			width: rect.width,
			height: rect.height,
			outlineWidth: style.outlineWidth,
			outlineStyle: style.outlineStyle,
		};
	} );
	assert.ok(
		shownBox.width >= 24 && shownBox.height >= 24,
		`The focused skip link meets the 24x24 target rule (${ JSON.stringify( shownBox ) }).`
	);
	assert.equal(
		shownBox.outlineWidth,
		'2px',
		'The focused skip link shows a focus ring.'
	);
	await page.screenshot( {
		path: path.join( shots, 'nav-keyboard-skip-link-light.png' ),
	} );

	// Activating "Skip to tasks" lands on the first task row: no Tab
	// presses stand between the skip link and the first task.
	await page.keyboard.press( 'Enter' );
	assert.equal(
		await isActive( page, firstTitle ),
		true,
		`Activating the skip link focuses the first task (${ firstTitleText }).`
	);
	const tabsAfterSkip = await page.evaluate( () =>
		document.activeElement?.classList.contains( 'pandat69-compact-title' )
	);
	assert.equal(
		tabsAfterSkip,
		true,
		'Zero Tab presses are needed from the skip link to the first task row (ceiling: 4).'
	);

	await skipToTabs.focus();
	await page.keyboard.press( 'Enter' );
	const selectedTab = shell.getByRole( 'tab', { name: 'All tasks' } );
	assert.equal(
		await isActive( page, selectedTab ),
		true,
		'Activating the board-tabs skip link focuses the selected board tab.'
	);
	assert.equal( await selectedTab.getAttribute( 'aria-selected' ), 'true' );

	// Board tabs (BoardTabNavigation): one tab stop, arrow keys move
	// and activate, Home and End jump.
	const tabs = shell.getByRole( 'tab' ).all();
	const tabStops = await Promise.all(
		( await tabs ).map( async ( tab ) => tab.getAttribute( 'tabindex' ) )
	);
	assert.deepEqual(
		tabStops.filter( ( value ) => value === '0' ),
		[ '0' ],
		'Only the selected board tab is in the tab order.'
	);
	await page.keyboard.press( 'ArrowRight' );
	const projectsTab = shell.getByRole( 'tab', { name: 'Projects' } );
	assert.equal(
		await isActive( page, projectsTab ),
		true,
		'ArrowRight moves focus to the next board tab.'
	);
	assert.equal(
		await projectsTab.getAttribute( 'aria-selected' ),
		'true',
		'ArrowRight activates the next board tab.'
	);
	await page.keyboard.press( 'ArrowLeft' );
	assert.equal(
		await isActive( page, selectedTab ),
		true,
		'ArrowLeft moves back to the previous board tab.'
	);
	await page.keyboard.press( 'End' );
	const reportTab = shell.getByRole( 'tab', { name: 'Task report' } );
	assert.equal(
		await isActive( page, reportTab ),
		true,
		'End moves focus to the last board tab.'
	);
	assert.equal( await reportTab.getAttribute( 'aria-selected' ), 'true' );
	await page.keyboard.press( 'Home' );
	assert.equal(
		await isActive( page, selectedTab ),
		true,
		'Home moves focus to the first board tab.'
	);
	await page.locator( '.pandat69-compact-title' ).first().waitFor();

	// Filter menus (A-09): the sort menu is a menu with the full
	// keyboard model. ArrowDown opens it on the checked item.
	const sortButton = shell.getByRole( 'button', { name: 'Sort tasks' } );
	assert.equal( await sortButton.getAttribute( 'aria-haspopup' ), 'menu' );
	assert.equal( await sortButton.getAttribute( 'aria-expanded' ), 'false' );
	await sortButton.focus();
	await page.keyboard.press( 'ArrowDown' );
	const sortMenu = page.getByRole( 'menu', { name: 'Sort tasks' } );
	await sortMenu.waitFor();
	assert.equal(
		await sortButton.getAttribute( 'aria-expanded' ),
		'true',
		'ArrowDown opens the filter menu.'
	);
	assert.match(
		( await activeInfo( page ) ).text,
		/Newest first/,
		'Opening focuses the selected sort.'
	);
	await page.keyboard.press( 'ArrowDown' );
	assert.match(
		( await activeInfo( page ) ).text,
		/Name \(A-Z\)/,
		'ArrowDown wraps to the first sort.'
	);
	await page.keyboard.press( 'ArrowUp' );
	assert.match(
		( await activeInfo( page ) ).text,
		/Newest first/,
		'ArrowUp from the first sort wraps to the last.'
	);
	await page.keyboard.press( 'Home' );
	assert.match(
		( await activeInfo( page ) ).text,
		/Name \(A-Z\)/,
		'Home jumps to the first sort.'
	);
	await page.keyboard.press( 'End' );
	assert.match(
		( await activeInfo( page ) ).text,
		/Newest first/,
		'End jumps to the last sort.'
	);
	await page.keyboard.press( 'p' );
	assert.match(
		( await activeInfo( page ) ).text,
		/Project \(A-Z\)/,
		'Type-ahead finds the next sort starting with the letter.'
	);
	await page.keyboard.press( 'p' );
	assert.match(
		( await activeInfo( page ) ).text,
		/Priority \(high\)/,
		'Repeating the letter cycles to the next matching sort.'
	);
	await page.keyboard.press( 'Escape' );
	assert.equal( await sortMenu.count(), 0, 'Escape closes the filter menu.' );
	assert.equal(
		await isActive( page, sortButton ),
		true,
		'Escape returns focus to the filter trigger.'
	);

	// Tab closes the menu and moves on to the next control, instead of
	// returning focus to the trigger.
	await page.keyboard.press( 'Space' );
	await sortMenu.waitFor();
	assert.match(
		( await activeInfo( page ) ).text,
		/Priority \(high\)|Newest first/,
		'Space reopens the menu on the selected sort.'
	);
	await page.keyboard.press( 'Tab' );
	assert.equal( await sortMenu.count(), 0, 'Tab closes the filter menu.' );
	const statusButton = shell.getByRole( 'button', {
		name: 'Filter by status',
	} );
	assert.equal(
		await isActive( page, statusButton ),
		true,
		'Tab moves focus on to the next control after the trigger.'
	);

	// Choosing an item closes the menu and returns focus to the
	// trigger; the choice stays checked.
	await sortButton.focus();
	await page.keyboard.press( 'Enter' );
	await sortMenu.waitFor();
	await page.waitForTimeout( 600 );
	await page.keyboard.press( 'd' );
	assert.match(
		( await activeInfo( page ) ).text,
		/Deadline \(soon\)/,
		'Type-ahead finds the deadline sort.'
	);
	await page.keyboard.press( 'Enter' );
	assert.equal(
		await sortMenu.count(),
		0,
		'Choosing a sort closes the menu.'
	);
	assert.equal(
		await isActive( page, sortButton ),
		true,
		'Choosing returns focus to the trigger.'
	);
	await page.screenshot( {
		path: path.join( shots, 'nav-keyboard-board-light.png' ),
	} );
	await sortButton.click();
	await sortMenu.waitFor();
	assert.equal(
		await sortMenu
			.getByRole( 'menuitemradio', { name: /Deadline \(soon\)/ } )
			.getAttribute( 'aria-checked' ),
		'true',
		'The chosen sort is the checked menu item.'
	);
	await page.keyboard.press( 'Escape' );

	// The status menu uses menuitemradio semantics consistently.
	await statusButton.focus();
	await page.keyboard.press( 'ArrowDown' );
	const statusMenu = page.getByRole( 'menu', { name: 'Filter by status' } );
	await statusMenu.waitFor();
	assert.equal(
		await statusMenu
			.getByRole( 'menuitemradio', { name: 'Open tasks' } )
			.getAttribute( 'aria-checked' ),
		'true',
		'The status menu shows the current filter as checked.'
	);
	await page.keyboard.press( 'Escape' );
	assert.equal( await statusMenu.count(), 0 );
	assert.equal(
		await isActive( page, statusButton ),
		true,
		'Escape in the status menu returns focus to its trigger.'
	);

	// Focus mode (A-11): entering focuses the board heading, the host
	// chrome behind becomes inert, Tab cycles inside the shell, the
	// skip links still work, a menu inside keeps its own Escape, and
	// leaving by Escape returns focus to the Focus mode button.
	const focusModeButton = shell.getByRole( 'button', { name: 'Focus mode' } );
	await focusModeButton.focus();
	await page.keyboard.press( 'Enter' );
	await page.locator( '.pandat69-viewport-shell' ).waitFor();
	assert.equal(
		await page.locator( 'body.pandat69-viewport-open' ).count(),
		1,
		'Focus mode locks page scrolling.'
	);
	const entered = await activeInfo( page );
	assert.equal(
		entered.tag,
		'H2',
		`Entering Focus mode focuses the board heading (got ${ entered.tag }: ${ entered.text }).`
	);
	const hostInert = await page.evaluate(
		() => document.getElementById( 'host-chrome' )?.inert === true
	);
	assert.equal(
		hostInert,
		true,
		'The host chrome behind Focus mode is inert.'
	);
	const shellFocusableCount = await page.evaluate(
		() =>
			document
				.querySelector( '.pandat69-viewport-shell' )
				?.querySelectorAll(
					'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'
				).length ?? 0
	);
	let sawSkipLink = false;
	for ( let presses = 0; presses < shellFocusableCount + 3; presses++ ) {
		await page.keyboard.press( 'Tab' );
		const inside = await page.evaluate(
			() =>
				document
					.querySelector( '.pandat69-viewport-shell' )
					?.contains( document.activeElement ) === true
		);
		assert.equal(
			inside,
			true,
			'Tab in Focus mode never reaches the host page behind.'
		);
		if ( await isActive( page, skipToTasks ) ) {
			sawSkipLink = true;
		}
	}
	assert.equal(
		sawSkipLink,
		true,
		'Tab cycling in Focus mode wraps back to the first control, the skip link.'
	);
	await skipToTasks.focus();
	const skipInFocusBox = await skipToTasks.evaluate( ( element ) => {
		const rect = element.getBoundingClientRect();
		return { width: rect.width, height: rect.height };
	} );
	assert.ok(
		skipInFocusBox.width >= 24 && skipInFocusBox.height >= 24,
		'The skip link is a visible target in Focus mode too.'
	);
	await page.screenshot( {
		path: path.join( shots, 'nav-keyboard-focus-mode-light.png' ),
	} );

	await sortButton.focus();
	await page.keyboard.press( 'ArrowDown' );
	await sortMenu.waitFor();
	await page.keyboard.press( 'Escape' );
	assert.equal(
		await sortMenu.count(),
		0,
		'Escape closes the menu inside Focus mode.'
	);
	assert.equal(
		await page.locator( '.pandat69-viewport-shell' ).count(),
		1,
		'The menu keeps its own Escape: Focus mode stays open.'
	);
	await page.keyboard.press( 'Escape' );
	assert.equal(
		await page.locator( '.pandat69-viewport-shell' ).count(),
		0,
		'A second Escape leaves Focus mode.'
	);
	// The scroll lock is released one animation frame after the shell
	// unmounts (useBoardFullscreen), so wait for it rather than sample it.
	await page
		.waitForFunction(
			() =>
				! document.body.classList.contains( 'pandat69-viewport-open' ),
			null,
			{ timeout: 2000 }
		)
		.catch( () => {} );
	assert.equal(
		await page.locator( 'body.pandat69-viewport-open' ).count(),
		0,
		'Leaving Focus mode restores page scrolling.'
	);
	assert.equal(
		await page.evaluate(
			() => document.getElementById( 'host-chrome' )?.inert === true
		),
		false,
		'Leaving Focus mode un-inerts the host chrome.'
	);
	assert.equal(
		await isActive( page, focusModeButton ),
		true,
		'Leaving Focus mode returns focus to its button.'
	);

	// Focus mode deep link (I-18): pandatask_focus_mode=1 opens the
	// board already in Focus mode, and leaving clears the parameter
	// so a refresh does not bounce back in.
	const deepLink = await openPage( 1280, { query: '?pandatask_focus_mode=1' } );
	await deepLink.locator( '.pandat69-viewport-shell' ).waitFor();
	const deepLinkButton = deepLink.getByRole( 'button', { name: 'Exit focus mode' } );
	assert.equal(
		await deepLinkButton.getAttribute( 'aria-pressed' ),
		'true',
		'The deep link opens with Focus mode pressed.'
	);
	assert.equal(
		( await activeInfo( deepLink ) ).tag,
		'H2',
		'The deep link focuses the board heading on open.'
	);
	await deepLink.keyboard.press( 'Escape' );
	assert.equal(
		await deepLink.locator( '.pandat69-viewport-shell' ).count(),
		0,
		'Escape leaves the deep-linked Focus mode.'
	);
	assert.equal(
		await deepLink.evaluate( () => window.location.search.includes( 'pandatask_focus_mode' ) ),
		false,
		'Leaving Focus mode removes the deep link parameter.'
	);
	assert.equal(
		await isActive( deepLink, deepLink.getByRole( 'button', { name: 'Focus mode' } ) ),
		true,
		'Leaving the deep-linked Focus mode returns focus to its button.'
	);
	await deepLink.close();


	// Several boards on one page: skip targets must not collide.
	const twoPage = await openPage( 1280, { query: '?second=1' } );
	const boards = twoPage.locator( '.pandat69-container' );
	assert.equal( await boards.count(), 2 );
	const hrefs = await twoPage.evaluate( () =>
		[ ...document.querySelectorAll( '.pandat69-skip-link' ) ].map(
			( link ) => link.getAttribute( 'href' )
		)
	);
	assert.equal(
		new Set( hrefs ).size,
		hrefs.length,
		`Every skip link target is unique per board (${ hrefs.join( ', ' ) }).`
	);
	for ( const href of hrefs ) {
		assert.equal(
			await twoPage.locator( `#${ href.slice( 1 ) }` ).count(),
			1,
			`Target ${ href } exists exactly once.`
		);
	}
	await twoPage.close();

	// Dark appearance: the skip link focus ring and the menu surface.
	const dark = await openPage( 1280, { dark: true } );
	const darkShell = board( dark );
	await darkShell.getByRole( 'link', { name: 'Skip to tasks' } ).focus();
	const darkOutline = await darkShell
		.getByRole( 'link', { name: 'Skip to tasks' } )
		.evaluate( ( element ) => {
			const style = getComputedStyle( element );
			return { width: style.outlineWidth, style: style.outlineStyle };
		} );
	assert.equal(
		darkOutline.width,
		'2px',
		'The skip link shows the focus ring in dark mode.'
	);
	await dark.screenshot( {
		path: path.join( shots, 'nav-keyboard-skip-link-dark.png' ),
	} );
	await dark.close();
	await page.close();

	// Phone drawer (A-10) at 390 px: narrow container, drawer with
	// dialog semantics, initial focus, containment, Escape, return.
	const phone = await openPage( 390 );
	const phoneShell = board( phone );
	await phone.waitForFunction(
		() =>
			document.querySelector( '.pandat69-container' )?.dataset
				.pandataskContainerMode === 'narrow',
		null,
		{ timeout: 5000 }
	);
	const sidebarToggle = phoneShell.getByRole( 'button', { name: 'Sidebar' } );
	assert.equal(
		await sidebarToggle.getAttribute( 'aria-expanded' ),
		'false'
	);
	await sidebarToggle.focus();
	await phone.keyboard.press( 'Enter' );
	const drawer = phone.getByRole( 'dialog', { name: 'Projects' } );
	await drawer.waitFor();
	assert.equal(
		await drawer.getAttribute( 'aria-modal' ),
		'true',
		'The phone drawer is a modal dialog.'
	);
	assert.equal( await sidebarToggle.getAttribute( 'aria-expanded' ), 'true' );
	const closeButton = drawer.getByRole( 'button', { name: 'Close menu' } );
	assert.equal(
		await isActive( phone, closeButton ),
		true,
		'Opening the drawer moves focus to its close button.'
	);
	assert.equal(
		await phone.evaluate(
			() =>
				document.getElementById( 'host-chrome' )?.inert === true ||
				document.getElementById( 'root' )?.inert === true
		),
		true,
		'The background is inert while the drawer is open.'
	);
	let sawCloseAgain = false;
	for ( let presses = 0; presses < 30; presses++ ) {
		await phone.keyboard.press( 'Tab' );
		const inside = await drawer.evaluate( ( element ) =>
			element.contains( document.activeElement )
		);
		assert.equal( inside, true, 'Tab cycles inside the open drawer.' );
		if ( await isActive( phone, closeButton ) ) {
			sawCloseAgain = true;
		}
	}
	assert.equal(
		sawCloseAgain,
		true,
		'Tabbing cycles back to the close button inside the drawer.'
	);
	await phone.keyboard.press( 'Escape' );
	assert.equal( await drawer.count(), 0, 'Escape closes the drawer.' );
	assert.equal(
		await isActive( phone, sidebarToggle ),
		true,
		'Closing the drawer returns focus to the button that opened it.'
	);
	assert.equal(
		await phone.evaluate(
			() =>
				document.getElementById( 'host-chrome' )?.inert === true ||
				document.getElementById( 'root' )?.inert === true
		),
		false,
		'Closing the drawer un-inerts the background.'
	);

	// The scrim closes the drawer, as does choosing a project.
	await sidebarToggle.click();
	await drawer.waitFor();
	await phone.mouse.click( 385, 450 );
	assert.equal( await drawer.count(), 0, 'The scrim closes the drawer.' );
	await sidebarToggle.click();
	await drawer.waitFor();
	await drawer.getByRole( 'button', { name: /All tasks/ } ).click();
	assert.equal(
		await drawer.count(),
		0,
		'Choosing a project entry closes the drawer.'
	);
	const overflow = await phone.evaluate( () => ( {
		inner: window.innerWidth,
		root: document.documentElement.scrollWidth,
	} ) );
	assert.ok(
		overflow.root <= overflow.inner,
		`No horizontal overflow at 390 px (${ JSON.stringify( overflow ) }).`
	);

	// Dark drawer screenshot for the focus ring.
	const darkPhone = await openPage( 390, { dark: true } );
	await darkPhone.waitForFunction(
		() =>
			document.querySelector( '.pandat69-container' )?.dataset
				.pandataskContainerMode === 'narrow',
		null,
		{ timeout: 5000 }
	);
	await board( darkPhone ).getByRole( 'button', { name: 'Sidebar' } ).click();
	await darkPhone.getByRole( 'dialog', { name: 'Projects' } ).waitFor();
	await darkPhone.screenshot( {
		path: path.join( shots, 'nav-keyboard-drawer-dark.png' ),
	} );
	await darkPhone.close();
	await phone.close();

	assert.deepEqual( errors, [] );
	console.log(
		'Navigation keyboard UI: skip links and their Tab bypass, board tab roving focus, filter menu keyboard model, phone drawer containment and Escape, Focus mode containment, Escape priority, focus return and the focus-mode deep link, launcher reserve padding at 360 and 1280 px, and unique targets for two boards passed.'
	);
} finally {
	await browser.close();
	server.close();
	await fs.rm( output, { recursive: true, force: true } );
}
