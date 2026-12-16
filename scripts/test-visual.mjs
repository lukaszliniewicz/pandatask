/**
 * Playwright screenshot comparison for the quality fixture pages, in light
 * and dark at 360, 768, 1280 and 1440 px. Baselines live in
 * tests/visual/baseline; failures are written to the ignored
 * tests/visual/output folder.
 *
 * Usage: node scripts/test-visual.mjs [--update]
 */
import fs from 'node:fs';
import path from 'node:path';
import { root, widths, modes, startFixtureServer, launchBrowser, openFixture, settle } from '../tests/visual/harness.mjs';
import { comparePng } from '../tests/visual/png.mjs';

const pages = JSON.parse( fs.readFileSync( path.join( root, 'tests/visual/pages.json' ), 'utf8' ) );
const baselineRoot = path.join( root, 'tests/visual/baseline' );
const outputRoot = path.join( root, 'tests/visual/output' );
const update = process.argv.includes( '--update' );
const budget = 8 * 1024 * 1024;
const browser = await launchBrowser();
const failures = [];
let captured = 0;

try {
	for ( const entry of pages ) {
		const server = await startFixtureServer( entry.fixture );
		try {
			for ( const mode of modes ) {
				for ( const width of widths ) {
					const name = `${ entry.name }-${ mode }-${ width }`;
					const baseline = path.join( baselineRoot, `${ name }.png` );
					const { page, context } = await openFixture( browser, {
						url: server.url + ( entry.query ?? '' ),
						mode,
						width,
						routeApiError: entry.apiError ?? false,
					} );
					try {
						if ( entry.click ) await page.getByText( entry.click, { exact: true } ).first().click();
						const actual = await settle( page );
						captured++;
						if ( update ) {
							fs.mkdirSync( baselineRoot, { recursive: true } );
							fs.writeFileSync( baseline, actual );
							continue;
						}
						if ( ! fs.existsSync( baseline ) ) {
							failures.push( `${ name }: no baseline image; run with --update` );
							continue;
						}
						const result = comparePng( fs.readFileSync( baseline ), actual );
						if ( ! result.different ) continue;
						fs.mkdirSync( outputRoot, { recursive: true } );
						const actualFile = path.join( outputRoot, `${ name }.actual.png` );
						const diffFile = path.join( outputRoot, `${ name }.diff.png` );
						fs.writeFileSync( actualFile, actual );
						if ( result.diff ) fs.writeFileSync( diffFile, result.diff );
						failures.push(
							`${ name }: ${ result.reason }; actual ${ path.relative( root, actualFile ) }` +
								( result.diff ? `, diff ${ path.relative( root, diffFile ) }` : '' )
						);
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

const size = fs.existsSync( baselineRoot )
	? fs.readdirSync( baselineRoot ).reduce( ( total, file ) => total + fs.statSync( path.join( baselineRoot, file ) ).size, 0 )
	: 0;
for ( const failure of failures ) console.error( `FAIL ${ failure }` );
if ( size > budget ) {
	failures.push( `The baseline set is ${ ( size / 1024 / 1024 ).toFixed( 2 ) } MB, above the 8 MB budget.` );
	console.error( failures.at( -1 ) );
}
console.log(
	`Visual: ${ captured } screenshot(s) ${ update ? 'written' : 'checked' }, ${ failures.length } failure(s); ` +
		`baseline set ${ ( size / 1024 / 1024 ).toFixed( 2 ) } MB.`
);
if ( failures.length ) process.exitCode = 1;
