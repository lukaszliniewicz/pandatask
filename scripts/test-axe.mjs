/**
 * Runs axe-core with the WCAG 2.2 AA tags on the quality fixture pages, in
 * light and dark at 360, 768, 1280 and 1440 px. Violations are compared with
 * a baseline keyed by rule id and a normalised selector; the check fails on
 * new keys. Baselines only shrink.
 *
 * Usage: node scripts/test-axe.mjs [--update [--allow-increase]]
 */
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
import { root, widths, modes, startFixtureServer, launchBrowser, openFixture } from '../tests/visual/harness.mjs';

const require = createRequire( import.meta.url );
const axeSource = fs.readFileSync( path.join( path.dirname( require.resolve( 'axe-core' ) ), 'axe.min.js' ), 'utf8' );
const pages = JSON.parse( fs.readFileSync( path.join( root, 'tests/visual/pages.json' ), 'utf8' ) );
const baselineFile = path.join( root, 'tests/visual/axe-baseline.json' );
const update = process.argv.includes( '--update' );
const allowIncrease = process.argv.includes( '--allow-increase' );
const tags = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const stable = ( selector ) =>
	selector
		.replace( /:nth-(?:child|of-type)\(\d+\)/g, '' )
		.replace( /\s+/g, ' ' )
		.trim();

const browser = await launchBrowser();
const found = new Map(); // key -> Set of page contexts
const byRule = new Map();
let runs = 0;
try {
	for ( const entry of pages ) {
		const server = await startFixtureServer( entry.fixture );
		try {
			for ( const mode of modes ) {
				for ( const width of widths ) {
					const contextName = `${ entry.name }-${ mode }-${ width }`;
					const { page, context } = await openFixture( browser, {
						url: server.url + ( entry.query ?? '' ),
						mode,
						width,
						routeApiError: entry.apiError ?? false,
					} );
					try {
						if ( entry.click ) await page.getByText( entry.click, { exact: true } ).first().click();
						await page.waitForTimeout( 150 );
						await page.addScriptTag( { content: axeSource } );
						const violations = await page.evaluate( async ( runTags ) => {
							const result = await window.axe.run( document, { runOnly: { type: 'tag', values: runTags } } );
							return result.violations.map( ( violation ) => ( {
								id: violation.id,
								targets: violation.nodes.map( ( node ) => node.target.join( ' >>> ' ) ),
							} ) );
						}, tags );
						runs++;
						for ( const violation of violations ) {
							byRule.set( violation.id, ( byRule.get( violation.id ) ?? 0 ) + violation.targets.length );
							for ( const target of violation.targets ) {
								const key = `${ violation.id }|${ stable( target ) }`;
								if ( ! found.has( key ) ) found.set( key, new Set() );
								found.get( key ).add( contextName );
							}
						}
					} finally {
						await context.close();
					}
				}
			}
		} finally {
			await server.stop();
		}
	}
} finally {
	await browser.close();
}

const keys = [ ...found.keys() ].sort();
const baseline = fs.existsSync( baselineFile ) ? JSON.parse( fs.readFileSync( baselineFile, 'utf8' ) ) : { schema: 1, keys: [] };
const known = new Set( baseline.keys );
const fresh = keys.filter( ( key ) => ! known.has( key ) );
const fixed = baseline.keys.filter( ( key ) => ! keys.includes( key ) );

for ( const key of fresh ) {
	const [ rule, selector ] = key.split( '|' );
	console.error( `NEW ${ rule }: ${ selector } (${ [ ...found.get( key ) ].slice( 0, 3 ).join( ', ' ) })` );
}
console.log( `Axe rules with violations: ${ [ ...byRule.entries() ].sort().map( ( [ rule, count ] ) => `${ rule } ${ count }` ).join( ', ' ) || 'none' }.` );

if ( update ) {
	const refuseGrowth = fresh.length > 0 && ! allowIncrease && fs.existsSync( baselineFile );
	if ( refuseGrowth ) console.error( `Axe baseline growth refused for ${ fresh.length } key(s). Pass --allow-increase after reviewing them.` );
	const saved = refuseGrowth ? baseline.keys : keys;
	fs.mkdirSync( path.dirname( baselineFile ), { recursive: true } );
	fs.writeFileSync( baselineFile, JSON.stringify( { schema: 1, tool: 'axe WCAG 2.2 AA', keys: saved }, null, 2 ) + '\n' );
	console.log( `Axe baseline: ${ saved.length } known violation(s) saved to ${ path.relative( root, baselineFile ) }.` );
} else {
	if ( fixed.length ) console.log( `Axe: ${ fixed.length } baseline violation(s) no longer found; run with --update to shrink the baseline.` );
	console.log( `Axe: ${ runs } page runs, ${ keys.length } violation key(s) (${ known.size } known, ${ fresh.length } new).` );
	if ( fresh.length ) process.exitCode = 1;
}
