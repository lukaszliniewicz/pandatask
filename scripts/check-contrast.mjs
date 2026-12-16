/**
 * Checks WCAG contrast for the appearance token pairs the CSS uses together.
 *
 * Token values come from the light and dark colour mixins in
 * assets/scss/base/_tokens.scss. Pairs live in scripts/contrast-pairs.json
 * and known failures in scripts/baselines/contrast.json.
 *
 * Usage: node scripts/check-contrast.mjs [--update [--allow-increase]]
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.dirname( path.dirname( fileURLToPath( import.meta.url ) ) );
const tokensFile = path.join( root, 'assets/scss/base/_tokens.scss' );
const pairsFile = path.join( root, 'scripts/contrast-pairs.json' );
const baselineFile = path.join( root, 'scripts/baselines/contrast.json' );
const update = process.argv.includes( '--update' );
const allowIncrease = process.argv.includes( '--allow-increase' );

// --- Read the own colour token mixins into two palettes ---------------------

function readPalette( scss, mixin ) {
	const start = scss.indexOf( `@mixin ${ mixin } {` );
	if ( start === -1 ) throw new Error( `Cannot find ${ mixin } in ${ tokensFile }` );
	const open = scss.indexOf( '{', start );
	const close = scss.indexOf( '}', open );
	const body = scss.slice( open + 1, close );
	const palette = {};
	for ( const line of body.split( '\n' ) ) {
		const match = /^\s*(--pandatask-color-[a-z0-9-]+)\s*:\s*([^;]+);/.exec( line );
		if ( match ) palette[ match[ 1 ] ] = match[ 2 ].trim();
	}
	return palette;
}

const scss = fs.readFileSync( tokensFile, 'utf8' );
const palettes = {
	light: readPalette( scss, 'pandat69-colour-tokens-light' ),
	dark: readPalette( scss, 'pandat69-colour-tokens-dark' ),
};
const ROLE_COUNT = 27;
for ( const mode of [ 'light', 'dark' ] ) {
	if ( Object.keys( palettes[ mode ] ).length !== ROLE_COUNT ) {
		throw new Error( `${ mode } palette must declare ${ ROLE_COUNT } --pandatask-color-* roles.` );
	}
}

// --- Colour parsing and WCAG contrast --------------------------------------

function parseColor( value ) {
	const text = value.trim().toLowerCase();
	if ( text.startsWith( '#' ) ) {
		let hex = text.slice( 1 );
		if ( hex.length === 3 || hex.length === 4 ) hex = hex.split( '' ).map( ( digit ) => digit + digit ).join( '' );
		if ( hex.length !== 6 && hex.length !== 8 ) throw new Error( `Unsupported colour: ${ value }` );
		return [ 0, 2, 4 ].map( ( offset ) => parseInt( hex.slice( offset, offset + 2 ), 16 ) );
	}
	const rgb = /^rgba?\(([^)]+)\)$/.exec( text );
	if ( rgb ) {
		const [ channels ] = rgb[ 1 ].split( '/' );
		const parts = channels.trim().split( /[\s,]+/ ).map( Number );
		return parts.slice( 0, 3 );
	}
	throw new Error( `Unsupported colour: ${ value }` );
}

function luminance( [ red, green, blue ] ) {
	const channel = ( value ) => {
		const scaled = value / 255;
		return scaled <= 0.04045 ? scaled / 12.92 : Math.pow( ( scaled + 0.055 ) / 1.055, 2.4 );
	};
	return 0.2126 * channel( red ) + 0.7152 * channel( green ) + 0.0722 * channel( blue );
}

function ratio( foreground, background ) {
	const first = luminance( foreground );
	const second = luminance( background );
	return ( Math.max( first, second ) + 0.05 ) / ( Math.min( first, second ) + 0.05 );
}

const hex = ( channels ) => '#' + channels.map( ( channel ) => Math.round( channel ).toString( 16 ).padStart( 2, '0' ) ).join( '' );

// --- Evaluate every declared pair in both appearances ----------------------

const configuration = JSON.parse( fs.readFileSync( pairsFile, 'utf8' ) );
const results = [];
for ( const mode of [ 'light', 'dark' ] ) {
	for ( const pair of configuration.pairs ) {
		const foreground = palettes[ mode ][ `--pandatask-color-${ pair.foreground }` ];
		const background = palettes[ mode ][ `--pandatask-color-${ pair.background }` ];
		const minimum = configuration.minimums[ pair.kind ];
		const measured = ratio( parseColor( foreground ), parseColor( background ) );
		results.push( {
			mode,
			key: `${ mode }:${ pair.foreground }-on-${ pair.background }`,
			label: `${ pair.foreground } on ${ pair.background }`,
			foreground,
			background,
			minimum,
			ratio: measured,
			passes: measured >= minimum,
			note: pair.note ?? '',
		} );
	}
}

const failures = results.filter( ( result ) => ! result.passes );
const baseline = fs.existsSync( baselineFile ) ? JSON.parse( fs.readFileSync( baselineFile, 'utf8' ) ) : { schema: 1, pairs: [] };
const known = new Set( baseline.pairs );
const fresh = failures.filter( ( failure ) => ! known.has( failure.key ) );
const fixed = baseline.pairs.filter( ( key ) => ! failures.some( ( failure ) => failure.key === key ) );

for ( const failure of failures ) {
	const state = known.has( failure.key ) ? 'known' : 'NEW';
	console.error(
		`${ state } ${ failure.mode.padEnd( 5 ) } ${ failure.label.padEnd( 28 ) } ` +
			`${ failure.foreground } on ${ failure.background }  ` +
			`${ failure.ratio.toFixed( 2 ) }:1 (needs ${ failure.minimum }:1)` +
			( failure.note ? `  ${ failure.note }` : '' )
	);
}

if ( update ) {
	const next = failures.map( ( failure ) => failure.key ).sort();
	const refused = next.filter( ( key ) => ! known.has( key ) );
	const refuseGrowth = refused.length > 0 && ! allowIncrease && fs.existsSync( baselineFile );
	if ( refuseGrowth ) {
		console.error( `Contrast baseline growth refused for ${ refused.length } pair(s): ${ refused.join( ', ' ) }. Pass --allow-increase after reviewing them.` );
	}
	const saved = refuseGrowth ? baseline.pairs : next;
	fs.mkdirSync( path.dirname( baselineFile ), { recursive: true } );
	fs.writeFileSync( baselineFile, JSON.stringify( { schema: 1, pairs: saved }, null, 2 ) + '\n' );
	console.log( `Contrast baseline: ${ saved.length } known failing pair(s) saved to ${ path.relative( root, baselineFile ) }.` );
} else {
	if ( fixed.length ) console.log( `Contrast: ${ fixed.length } baseline pair(s) now pass; run with --update to shrink the baseline.` );
	console.log(
		`Contrast: ${ results.length } pair checks, ${ failures.length } failing ` +
			`(${ failures.length - fresh.length } known, ${ fresh.length } new).`
	);
	if ( fresh.length ) process.exitCode = 1;
}
