/**
 * Shared setup for the browser visual and axe checks.
 *
 * Each fixture page is built and served by scripts/serve-quality-fixture.mjs,
 * exactly as the other fixture tests do. Before capture the page gets the
 * global stylesheet and the appearance attributes the production runtime
 * supplies, a fixed clock, reduced motion and a stable viewport.
 */
import { spawn } from 'node:child_process';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire( import.meta.url );
const sass = require( 'sass' );
const { chromium } = require( 'playwright' );

export const root = path.dirname( path.dirname( path.dirname( fileURLToPath( import.meta.url ) ) ) );
export const widths = [ 360, 768, 1280, 1440 ];
const heights = { 360: 800, 768: 900, 1280: 900, 1440: 900 };
export const modes = [ 'light', 'dark' ];
const fixedTime = new Date( '2026-12-12T12:00:00Z' );

const globalStylesheet = sass.compile( path.join( root, 'assets/scss/main.scss' ), { silenceDeprecations: [ 'legacy-js-api' ] } ).css;
// The component fixtures mount no appearance runtime, so the control stays
// hidden in every tree, as before the own store and host adapter existed.

function stop( child ) {
	return new Promise( ( resolve ) => {
		if ( child.exitCode !== null ) return resolve();
		const timer = setTimeout( () => child.kill( 'SIGKILL' ), 10000 );
		timer.unref();
		child.once( 'exit', () => {
			clearTimeout( timer );
			resolve();
		} );
		child.kill( 'SIGTERM' );
	} );
}

export function startFixtureServer( name ) {
	return new Promise( ( resolve, reject ) => {
		const child = spawn( process.execPath, [ path.join( root, 'scripts/serve-quality-fixture.mjs' ), name ], {
			cwd: root,
			stdio: [ 'ignore', 'pipe', 'pipe' ],
		} );
		let stdout = '';
		let stderr = '';
		const timer = setTimeout( () => {
			child.kill( 'SIGKILL' );
			reject( new Error( `Timed out building the ${ name } fixture.\n${ stdout }\n${ stderr }` ) );
		}, 300000 );
		child.stdout.setEncoding( 'utf8' );
		child.stdout.on( 'data', ( data ) => {
			stdout += data;
			const match = /Quality fixture: (http:\/\/\S+)/.exec( stdout );
			if ( match ) {
				clearTimeout( timer );
				resolve( { url: match[ 1 ], stop: () => stop( child ) } );
			}
		} );
		child.stderr.setEncoding( 'utf8' );
		child.stderr.on( 'data', ( data ) => {
			stderr += data;
		} );
		child.once( 'exit', ( code ) => {
			clearTimeout( timer );
			reject( new Error( `The ${ name } fixture server exited with ${ code }.\n${ stdout }\n${ stderr }` ) );
		} );
	} );
}

export async function launchBrowser() {
	// Partial raster made rounded-corner anti-aliasing depend on paint history; without it the dark notes captures were byte-identical 6 of 6 at 360 and 1280.
	return chromium.launch( { headless: true, args: [ '--disable-gpu', '--disable-dev-shm-usage', '--disable-partial-raster' ] } );
}

export async function openFixture( browser, { url, mode, width, routeApiError = false } ) {
	const context = await browser.newContext( {
		viewport: { width, height: heights[ width ] },
		deviceScaleFactor: 1,
		colorScheme: mode,
		reducedMotion: 'reduce',
	} );
	const page = await context.newPage();
	await page.addInitScript( () => {
		window.PandataskAppearanceAdapter = {
			control: {
				getState: () => null,
				subscribe: ( listener ) => {
					listener( null );
					return () => {};
				},
				setPreference: () => false,
			},
		};
	} );
	if ( routeApiError ) {
		// Chromium's message for an empty 404 body alternates between two
		// wordings, and the fixture renders it verbatim. A JSON error keeps
		// the same failed-request state with a stable message.
		await page.route( '**/api/**', ( route ) => route.fulfill( {
			status: 404,
			contentType: 'application/json',
			body: JSON.stringify( { message: 'Not found' } ),
		} ) );
	}
	await page.clock.setFixedTime( fixedTime );
	await page.goto( url, { waitUntil: 'networkidle' } );
	await page.addStyleTag( { content: globalStylesheet } );
	// The production host paints the page canvas; the fixture HTML does not.
	await page.addStyleTag( { content: 'html{background:var(--pandatask-color-canvas);color:var(--pandatask-color-text)}' } );
	await page.addStyleTag( { content: '*,*::before,*::after{animation:none!important;transition:none!important;caret-color:transparent!important}' } );
	await page.evaluate( ( appearance ) => {
		const element = document.documentElement;
		element.dataset.pandataskMode = appearance;
		element.style.colorScheme = appearance;
	}, mode );
	await page.evaluate( () => document.fonts.ready );
	await page.waitForTimeout( 600 );
	return { page, context };
}

/**
 * Waits until two consecutive frames are identical (async data, images and
 * layout have settled) and returns the last frame.
 */
export async function settle( page, { attempts = 10, interval = 300 } = {} ) {
	let previous = null;
	for ( let attempt = 0; attempt < attempts; attempt++ ) {
		const current = await page.screenshot( { animations: 'disabled', caret: 'hide', type: 'png' } );
		if ( previous && current.equals( previous ) ) return current;
		previous = current;
		await page.waitForTimeout( interval );
	}
	return previous;
}
