import assert from 'node:assert/strict';
import { test } from 'node:test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.join( path.dirname( fileURLToPath( import.meta.url ) ), '..' );

function scssFiles( dir ) {
	return fs
		.readdirSync( dir, { withFileTypes: true } )
		.flatMap( ( entry ) => {
			const full = path.join( dir, entry.name );
			if ( entry.isDirectory() ) {
				return scssFiles( full );
			}
			return entry.name.endsWith( '.scss' ) ? [ full ] : [];
		} )
		.sort();
}

function srcFiles( dir ) {
	return fs
		.readdirSync( dir, { withFileTypes: true } )
		.flatMap( ( entry ) => {
			if ( entry.name === 'node_modules' ) {
				return [];
			}
			const full = path.join( dir, entry.name );
			if ( entry.isDirectory() ) {
				return srcFiles( full );
			}
			return /\.(?:js|jsx|ts|tsx|mjs)$/.test( entry.name ) ? [ full ] : [];
		} )
		.sort();
}

// Viewport width breakpoints are not responsive design in Pandatask: the
// board root is a size container and every width rule is a container
// query on it. Print and prefers-* media queries are fine; anything
// sizing against the viewport window width is not. There is no
// allow-list beyond those two families today.
const VIEWPORT_WIDTH_MEDIA = /@media[^{]*\(\s*(?:max|min)-width\s*:/g;

test( 'no viewport width breakpoint reappears in assets/scss', () => {
	const offenders = [];
	for ( const file of scssFiles( path.join( root, 'assets/scss' ) ) ) {
		const text = fs.readFileSync( file, 'utf8' );
		for ( const match of text.matchAll( VIEWPORT_WIDTH_MEDIA ) ) {
			const line = text.slice( 0, match.index ).split( '\n' ).length;
			offenders.push( `${ path.relative( root, file ) }:${ line }: ${ match[ 0 ].trim() }` );
		}
	}
	assert.deepEqual(
		offenders,
		[],
		`viewport width breakpoints found (use @container pandatask-board):\n${ offenders.join( '\n' ) }`,
	);
} );

test( 'the board root is the named size container', () => {
	const base = fs.readFileSync( path.join( root, 'assets/scss/base/_base.scss' ), 'utf8' );
	assert.match( base, /\.pandat69-container,[\s\S]*?container:\s*pandatask-board \/ inline-size/ );
} );

test( 'the three container widths are the only responsive widths in use', () => {
	const allowed = new Set( [ '599', '600', '1023', '1024' ] );
	const unexpected = [];
	for ( const file of scssFiles( path.join( root, 'assets/scss' ) ) ) {
		const text = fs.readFileSync( file, 'utf8' );
		for ( const match of text.matchAll( /@container\s+pandatask-board\s*\((?:max|min)-width:\s*(\d+)px\)/g ) ) {
			if ( ! allowed.has( match[ 1 ] ) ) {
				const line = text.slice( 0, match.index ).split( '\n' ).length;
				unexpected.push( `${ path.relative( root, file ) }:${ line }: ${ match[ 1 ] }px` );
			}
		}
	}
	assert.deepEqual( unexpected, [], `unexpected container widths:\n${ unexpected.join( '\n' ) }` );
} );

test( 'removed container-mode patterns do not come back in src', () => {
	const removed = [ 'is-container-narrow', 'is-container-wide', 'COMPACT_BOARD_WIDTH' ];
	const offenders = [];
	for ( const file of srcFiles( path.join( root, 'src' ) ) ) {
		const text = fs.readFileSync( file, 'utf8' );
		for ( const pattern of removed ) {
			if ( text.includes( pattern ) ) {
				offenders.push( `${ path.relative( root, file ) }: ${ pattern }` );
			}
		}
	}
	assert.deepEqual( offenders, [], `removed patterns found:\n${ offenders.join( '\n' ) }` );
} );

test( 'the container mode hook uses the three widths and a ResizeObserver', () => {
	const hook = fs.readFileSync( path.join( root, 'src/hooks/useContainerMode.js' ), 'utf8' );
	assert.match( hook, /NARROW_LIMIT = 600/ );
	assert.match( hook, /WIDE_LIMIT = 1024/ );
	assert.match( hook, /ResizeObserver/ );
	assert.match( hook, /narrow/ );
	assert.match( hook, /medium/ );
	assert.match( hook, /wide/ );
	assert.doesNotMatch( hook, /1080/ );
	assert.doesNotMatch( hook, /window\.innerWidth/ );
} );

test( 'the embedded mount contract is wired through mountBoard', () => {
	const entry = fs.readFileSync( path.join( root, 'src/index.jsx' ), 'utf8' );
	const board = fs.readFileSync( path.join( root, 'src/components/TaskBoard.jsx' ), 'utf8' );
	const shell = fs.readFileSync( path.join( root, 'src/components/board/BoardShell.jsx' ), 'utf8' );
	assert.match( entry, /embedded=\{ Boolean\( props\.embedded \) \}/ );
	assert.match( board, /embedded = false/ );
	assert.match( shell, /pandat69-embedded/ );
	const base = fs.readFileSync( path.join( root, 'assets/scss/base/_base.scss' ), 'utf8' );
	assert.match( base, /\.pandat69-container\.pandat69-embedded \{[\s\S]*?border: 0;[\s\S]*?padding: 0;[\s\S]*?margin: 0;[\s\S]*?background: transparent;/ );
} );
