/**
 * Counts raw colours, pixel font sizes, literal z-index values and
 * !important uses per SCSS file and fails when a count grows above the
 * committed baseline. Baselines only shrink.
 *
 * Usage: node scripts/check-style-ratchet.mjs [--update [--allow-increase]]
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.dirname( path.dirname( fileURLToPath( import.meta.url ) ) );
const scssRoot = path.join( root, 'assets/scss' );
const baselineFile = path.join( root, 'scripts/baselines/style-ratchet.json' );
const metrics = [ 'important', 'pxFontSize', 'rawColour', 'zIndex' ];
const update = process.argv.includes( '--update' );
const allowIncrease = process.argv.includes( '--allow-increase' );

function scssFiles( directory ) {
	return fs.readdirSync( directory, { withFileTypes: true } ).flatMap( ( entry ) => {
		const full = path.join( directory, entry.name );
		if ( entry.isDirectory() ) return scssFiles( full );
		return entry.name.endsWith( '.scss' ) ? [ full ] : [];
	} ).sort();
}

function stripComments( source ) {
	return source
		.replace( /\/\*[\s\S]*?\*\//g, '' )
		.replace( /(^|[\s;{}])\/\/[^\n]*/g, '$1' );
}

// A small declaration scanner: selectors and at-rule preludes are discarded,
// declarations are collected even when their value spans several lines.
function declarations( source ) {
	const found = [];
	let buffer = '';
	let depth = 0;
	let quote = null;
	for ( let index = 0; index < source.length; index++ ) {
		const character = source[ index ];
		if ( quote ) {
			buffer += character;
			if ( character === '\\' ) buffer += source[ ++index ] ?? '';
			else if ( character === quote ) quote = null;
			continue;
		}
		if ( character === '"' || character === "'" ) {
			quote = character;
			buffer += character;
			continue;
		}
		if ( character === '(' || character === '[' ) depth++;
		else if ( character === ')' || character === ']' ) depth--;
		if ( depth === 0 && ( character === ';' || character === '{' || character === '}' ) ) {
			const text = buffer.trim();
			const colon = text.indexOf( ':' );
			if ( colon > 0 && ! text.startsWith( '@' ) ) {
				found.push( { property: text.slice( 0, colon ).trim(), value: text.slice( colon + 1 ).trim() } );
			}
			buffer = '';
			continue;
		}
		buffer += character;
	}
	return found;
}

function count( file, list ) {
	const relative = path.relative( root, file ).replaceAll( '\\', '/' );
	// Token definitions are where raw colours belong.
	const isAppearance = [ 'assets/scss/base/_appearance.scss', 'assets/scss/base/_tokens.scss' ].includes( relative );
	const counts = Object.fromEntries( metrics.map( ( metric ) => [ metric, 0 ] ) );
	for ( const { property, value } of list ) {
		const isCustomProperty = property.startsWith( '--' );
		if ( ! ( isAppearance && isCustomProperty ) ) {
			counts.rawColour += ( value.match( /#[0-9a-fA-F]{3,8}\b|\b(?:rgba?|hsla?)\(/g ) ?? [] ).length;
		}
		if ( property === 'font-size' || property === 'font' ) counts.pxFontSize += ( value.match( /\d(?:\.\d+)?px/g ) ?? [] ).length;
		if ( property === 'z-index' && /^-?\d+$/.test( value.replace( /!important/g, '' ).trim() ) ) counts.zIndex++;
		counts.important += ( value.match( /!important/g ) ?? [] ).length;
	}
	return { relative, counts };
}

const current = {};
for ( const file of scssFiles( scssRoot ) ) {
	const { relative, counts } = count( file, declarations( stripComments( fs.readFileSync( file, 'utf8' ) ) ) );
	if ( metrics.some( ( metric ) => counts[ metric ] > 0 ) ) current[ relative ] = counts;
}

const baseline = fs.existsSync( baselineFile ) ? JSON.parse( fs.readFileSync( baselineFile, 'utf8' ) ) : { schema: 1, files: {} };
const previous = baseline.files ?? {};
const totals = Object.fromEntries( metrics.map( ( metric ) => [ metric, Object.values( current ).reduce( ( sum, counts ) => sum + counts[ metric ], 0 ) ] ) );
const increases = [];
for ( const file of new Set( [ ...Object.keys( previous ), ...Object.keys( current ) ] ) ) {
	for ( const metric of metrics ) {
		const before = previous[ file ]?.[ metric ] ?? 0;
		const now = current[ file ]?.[ metric ] ?? 0;
		if ( now > before ) increases.push( { file, metric, before, now } );
	}
}

for ( const { file, metric, before, now } of increases ) {
	console.error( `${ file }: ${ metric } ${ before } -> ${ now }` );
}

if ( update ) {
	const refuseGrowth = increases.length > 0 && ! allowIncrease && fs.existsSync( baselineFile );
	const next = {};
	for ( const [ file, counts ] of Object.entries( current ) ) {
		const kept = {};
		for ( const metric of metrics ) {
			const before = previous[ file ]?.[ metric ] ?? 0;
			const value = refuseGrowth ? Math.max( before, Math.min( counts[ metric ], before ) ) : counts[ metric ];
			if ( value > 0 ) kept[ metric ] = value;
		}
		if ( Object.keys( kept ).length ) next[ file ] = kept;
	}
	if ( refuseGrowth ) console.error( `Style ratchet baseline growth refused for ${ increases.length } count(s). Pass --allow-increase after reviewing them.` );
	fs.mkdirSync( path.dirname( baselineFile ), { recursive: true } );
	fs.writeFileSync( baselineFile, JSON.stringify( { schema: 1, tool: 'SCSS style ratchet', files: next }, null, 2 ) + '\n' );
	console.log( `Style ratchet baseline saved to ${ path.relative( root, baselineFile ) }.` );
} else {
	console.log(
		`Style ratchet: ${ totals.rawColour } raw colours, ${ totals.pxFontSize } px font sizes, ` +
			`${ totals.zIndex } literal z-index values, ${ totals.important } !important ` +
			`across ${ Object.keys( current ).length } files; ${ increases.length } above baseline.`
	);
	if ( increases.length ) process.exitCode = 1;
}
