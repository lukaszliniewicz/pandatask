import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.dirname( path.dirname( fileURLToPath( import.meta.url ) ) );
const read = ( relative ) => fs.readFileSync( path.join( root, relative ), 'utf8' );

const walk = ( directory ) => fs.readdirSync( directory, { withFileTypes: true } ).flatMap( ( entry ) => {
	const full = path.join( directory, entry.name );
	if ( entry.isDirectory() ) {
		return walk( full );
	}
	return /\.[jt]sx?$/.test( entry.name ) ? [ full ] : [];
} );

const srcFiles = walk( path.join( root, 'src' ) )
	.map( ( file ) => ( { file, relative: path.relative( root, file ), text: fs.readFileSync( file, 'utf8' ) } ) );

test( 'removed legacy button, switch, segmented, badge and empty-state classes stay removed from src', () => {
	const forbidden = [
		'pandat69-switch',
		'pandat69-slider',
		'pandat69-empty-state',
		'pandat69-no-tasks',
		'pandat69-empty-note',
		'pandat69-note-empty',
		'pandat69-report-empty',
		'pandat69-view-option',
		'pandat69-view-switcher',
		'pandat69-work-view-switch',
		'pandat69-status-pill',
		'pandat69-status-dot-interactive',
		'pandat69-dependency-badge',
		'pandat69-checklist-count',
	];
	for ( const { relative, text } of srcFiles ) {
		for ( const name of forbidden ) {
			assert.equal( text.includes( name ), false, `${ name } came back in ${ relative }` );
		}
		assert.doesNotMatch( text, /className[^=]*=\s*["'`][^"'`]*\bpandat69-button\b[^"'`]*["'`]/, `pandat69-button came back in ${ relative }; use Button` );
		assert.doesNotMatch( text, /className[^=]*=\s*["'`][^"'`]*\bpandat69-button-primary\b/, `pandat69-button-primary came back in ${ relative }; use Button variant` );
		assert.doesNotMatch( text, /className[^=]*=\s*["'`][^"'`]*\bpandat69-button-danger\b/, `pandat69-button-danger came back in ${ relative }; use Button variant` );
		assert.doesNotMatch( text, /className[^=]*=\s*["'`][^"'`]*[\s"']secondary(?![\w-])/, `the undefined secondary modifier came back in ${ relative }` );
	}
} );

test( 'the legacy pandat69-button alias lives only in Button.jsx', () => {
	const button = read( 'src/components/ui/Button.jsx' );
	assert.match( button, /pandat69-button/ );
	for ( const { relative, text } of srcFiles ) {
		if ( relative === 'src/components/ui/Button.jsx' ) {
			continue;
		}
		assert.equal( text.includes( 'pandat69-button' ), false, `legacy button class outside Button.jsx in ${ relative }` );
	}
} );

test( 'bare element button selectors fixed by this packet stay fixed in SCSS', () => {
	const checks = [
		[ 'assets/scss/components/_gantt.scss', '.pandat69-gantt-zoom button' ],
		[ 'assets/scss/components/_gantt.scss', '.pandat69-container .pandat69-gantt-zoom button' ],
		[ 'assets/scss/components/_notes.scss', '.pandat69-note-list > li > button' ],
		[ 'assets/scss/components/_notes.scss', '.pandat69-note-reference-results button' ],
		[ 'assets/scss/components/_checklist.scss', '.pandat69-checklist-actions button' ],
		[ 'assets/scss/layouts/_header.scss', '.pandat69-header button.pandat69-view-option' ],
		[ 'assets/scss/layouts/_header.scss', '.pandat69-header-popover > button' ],
		[ 'assets/scss/components/_project-flow.scss', '.pandat69-flow-toolbar button' ],
		[ 'assets/scss/components/_work-reporting.scss', '.pandat69-work-view-switch' ],
		[ 'assets/scss/components/_work-reporting.scss', '.pandat69-work-report-breakdown button' ],
	];
	for ( const [ file, selector ] of checks ) {
		assert.equal( read( file ).includes( selector ), false, `${ selector } came back in ${ file }` );
	}
	const workLog = read( 'assets/scss/components/_work-log.scss' );
	assert.equal( workLog.includes( '\n\t> button {' ), false, 'bare > button came back in _work-log.scss' );
} );

test( 'ui components are exported and styled through token classes only', () => {
	const index = read( 'src/components/ui/index.js' );
	for ( const name of [ 'Button', 'StatusPill', 'StatusDot', 'Chip', 'Card', 'EmptyState', 'SegmentedControl', 'Switch', 'Checkbox', 'Radio' ] ) {
		assert.match( index, new RegExp( `export \\{ default as ${ name } \\}` ), `${ name } missing from ui index` );
		assert.match( read( `src/components/ui/${ name }.jsx` ), /forwardRef/, `${ name } must forward its ref` );
	}
	const styles = read( 'assets/scss/components/_ui-controls.scss' );
	assert.doesNotMatch( styles, /#[0-9a-fA-F]{3,8}\b/, 'raw colour in _ui-controls.scss' );
	assert.doesNotMatch( styles, /font-size:\s*[0-9]+px/, 'pixel font size in _ui-controls.scss' );
	assert.doesNotMatch( styles, /!important/, '!important in _ui-controls.scss' );
	assert.doesNotMatch( styles, /z-index:\s*[0-9]/, 'literal z-index in _ui-controls.scss' );
} );
