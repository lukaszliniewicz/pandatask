/**
 * Collects pandat69-* class names used in src/ (string and template literals)
 * and defined in assets/scss. Fails when a used class is not defined, against
 * a baseline of today's misses. Defined-but-unused classes are only reported.
 *
 * Usage: node scripts/check-classes.mjs [--update [--allow-increase]]
 */
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire( import.meta.url );
const ts = require( 'typescript' );
const root = path.dirname( path.dirname( fileURLToPath( import.meta.url ) ) );
const sourceRoot = path.join( root, 'src' );
const styleRoot = path.join( root, 'assets/scss' );
const baselineFile = path.join( root, 'scripts/baselines/classes.json' );
const update = process.argv.includes( '--update' );
const allowIncrease = process.argv.includes( '--allow-increase' );
const classPattern = /^pandat69-[A-Za-z0-9_-]+$/;
const modifierPattern = /^[A-Za-z_][A-Za-z0-9_-]*$/;

function sourceFiles( directory ) {
	return fs.readdirSync( directory, { withFileTypes: true } ).flatMap( ( entry ) => {
		const full = path.join( directory, entry.name );
		if ( entry.isDirectory() ) return sourceFiles( full );
		return /\.[jt]sx?$/.test( entry.name ) ? [ full ] : [];
	} ).sort();
}

function styleFiles( directory ) {
	return fs.readdirSync( directory, { withFileTypes: true } ).flatMap( ( entry ) => {
		const full = path.join( directory, entry.name );
		if ( entry.isDirectory() ) return styleFiles( full );
		return entry.name.endsWith( '.scss' ) ? [ full ] : [];
	} ).sort();
}

function walk( node, visit ) {
	visit( node );
	ts.forEachChild( node, ( child ) => walk( child, visit ) );
}

// --- Used classes ----------------------------------------------------------

const used = new Map(); // class name -> Set of "file:line"
const compounds = new Map(); // "base.modifier" -> Set of "file:line"
const dynamic = [];
const record = ( map, name, location ) => {
	if ( ! map.has( name ) ) map.set( name, new Set() );
	map.get( name ).add( location );
};
const tokens = ( text ) => text.split( /\s+/ ).filter( Boolean );

for ( const file of sourceFiles( sourceRoot ) ) {
	const relative = path.relative( root, file ).replaceAll( '\\', '/' );
	const source = ts.createSourceFile(
		file,
		fs.readFileSync( file, 'utf8' ),
		ts.ScriptTarget.Latest,
		true,
		file.endsWith( '.jsx' ) || file.endsWith( '.js' ) ? ts.ScriptKind.JSX : file.endsWith( '.tsx' ) ? ts.ScriptKind.TSX : ts.ScriptKind.TS
	);
	const locationOf = ( node ) => `${ relative }:${ source.getLineAndCharacterOfPosition( node.getStart( source ) ).line + 1 }`;
	walk( source, ( node ) => {
		if ( ts.isStringLiteral( node ) || ts.isNoSubstitutionTemplateLiteral( node ) ) collect( tokens( node.text ), locationOf( node ) );
		if ( ts.isTemplateExpression( node ) ) {
			const quasis = [ node.head.text, ...node.templateSpans.map( ( span ) => span.literal.text ) ];
			const location = locationOf( node );
			quasis.forEach( ( text, index ) => {
				const list = tokens( text );
				const endsOpen = text.length > 0 && ! /\s$/.test( text );
				const startsOpen = text.length > 0 && ! /^\s/.test( text );
				if ( endsOpen && index < quasis.length - 1 && list.length ) {
					const tail = list.pop();
					if ( tail.startsWith( 'pandat69-' ) ) dynamic.push( `${ location } ${ tail }\${…}` );
				}
				if ( startsOpen && index > 0 && list.length ) {
					const head = list.shift();
					if ( head.startsWith( 'pandat69-' ) ) dynamic.push( `${ location } \${…}${ head }` );
				}
				collect( list, location );
			} );
		}
	} );
}

function collect( list, location ) {
	const bases = list.filter( ( token ) => classPattern.test( token ) );
	for ( const base of bases ) record( used, base, location );
	const modifiers = list.filter( ( token ) => modifierPattern.test( token ) && ! token.startsWith( 'pandat69-' ) );
	if ( bases.length === 1 ) for ( const modifier of modifiers ) record( compounds, `${ bases[ 0 ] }.${ modifier }`, location );
}

// --- Defined classes -------------------------------------------------------

const defined = new Set();
const definedCompounds = new Set();
const anyDefinedClass = new Set();
for ( const file of styleFiles( styleRoot ) ) {
	const source = fs.readFileSync( file, 'utf8' ).replace( /\/\*[\s\S]*?\*\//g, '' );
	for ( const selector of source.matchAll( /([^{}]+)\{/g ) ) {
		const classes = [ ...selector[ 1 ].matchAll( /\.(-?[_a-zA-Z][\w-]*)/g ) ].map( ( match ) => match[ 1 ] );
		for ( const name of classes ) {
			anyDefinedClass.add( name );
			if ( name.startsWith( 'pandat69-' ) ) defined.add( name );
		}
		for ( let index = 0; index + 1 < classes.length; index++ ) {
			definedCompounds.add( `${ classes[ index ] }.${ classes[ index + 1 ] }` );
		}
	}
}

// --- Compare ---------------------------------------------------------------

const misses = [
	...[ ...used.keys() ].filter( ( name ) => ! defined.has( name ) ),
	...[ ...compounds.keys() ].filter( ( name ) => {
		const [ base, modifier ] = name.split( '.' );
		return ! definedCompounds.has( name ) && ! anyDefinedClass.has( modifier ) && defined.has( base );
	} ),
].sort();
const unused = [ ...defined ].filter( ( name ) => ! used.has( name ) ).sort();
const baseline = fs.existsSync( baselineFile ) ? JSON.parse( fs.readFileSync( baselineFile, 'utf8' ) ) : { schema: 1, misses: [] };
const known = new Set( baseline.misses );
const fresh = misses.filter( ( name ) => ! known.has( name ) );
const fixed = baseline.misses.filter( ( name ) => ! misses.includes( name ) );

if ( dynamic.length ) console.log( `Classes: ${ dynamic.length } dynamic class fragment(s) skipped: ${ dynamic.slice( 0, 8 ).join( ', ' ) }${ dynamic.length > 8 ? ', …' : '' }` );
if ( unused.length ) console.log( `Classes: ${ unused.length } defined but never used: ${ unused.slice( 0, 12 ).join( ', ' ) }${ unused.length > 12 ? ', …' : '' }` );
for ( const name of fresh ) console.error( `NEW missing class: ${ name } (${ [ ...( used.get( name ) ?? compounds.get( name ) ?? [] ) ].slice( 0, 3 ).join( ', ' ) })` );
if ( process.argv.includes( '--verbose' ) ) for ( const name of misses.filter( ( name ) => known.has( name ) ) ) console.log( `known missing class: ${ name }` );

if ( update ) {
	const refused = fresh;
	const refuseGrowth = refused.length > 0 && ! allowIncrease && fs.existsSync( baselineFile );
	if ( refuseGrowth ) console.error( `Class baseline growth refused for ${ refused.length } class(es). Pass --allow-increase after reviewing them.` );
	const saved = refuseGrowth ? baseline.misses : misses;
	fs.mkdirSync( path.dirname( baselineFile ), { recursive: true } );
	fs.writeFileSync( baselineFile, JSON.stringify( { schema: 1, tool: 'pandat69 class usage', misses: saved }, null, 2 ) + '\n' );
	console.log( `Class baseline: ${ saved.length } known missing class(es) saved to ${ path.relative( root, baselineFile ) }.` );
} else {
	if ( fixed.length ) console.log( `Classes: ${ fixed.length } baseline miss(es) now defined; run with --update to shrink the baseline.` );
	console.log(
		`Classes: ${ used.size } pandat69-* class names used in src, ${ defined.size } defined in SCSS; ` +
			`${ misses.length } used but undefined (${ misses.length - fresh.length } known, ${ fresh.length } new).`
	);
	if ( fresh.length ) process.exitCode = 1;
}
