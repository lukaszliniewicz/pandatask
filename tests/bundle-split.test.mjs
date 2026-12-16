import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const repoRoot = path.dirname( path.dirname( fileURLToPath( import.meta.url ) ) );

// Modules that must stay out of the entry (main.js) static graph: they are
// only reached through dynamic import() from the board shell, the view
// switch, a dialog layer, or a standalone mount.
const LAZY_MODULES = [
	'src/components/ArchiveView.jsx',
	'src/components/BugTracker.jsx',
	'src/components/CalendarView.jsx',
	'src/components/FloatingBugReporter.jsx',
	'src/components/MonthCalendar.jsx',
	'src/components/OverviewView.jsx',
	'src/components/RecurringDeleteModal.jsx',
	'src/components/TaskItem.jsx',
	'src/components/TaskList.jsx',
	'src/components/TimelineCalendar.jsx',
];

// ui components used only by lazy views and dialogs. The entry graph may
// import the ui barrel for shared components (Toast, Menu, Button and so
// on) but must never name one of these; naming it is what keeps its code
// in main.js.
const LAZY_UI_COMPONENTS = [
	'Checkbox',
	'Combobox',
	'DateField',
	'DateNavigator',
	'Disclosure',
	'Field',
	'FileInput',
	'Radio',
	'Tabs',
	'Textarea',
	'TextInput',
];

const SCRIPT_EXTENSIONS = [ '.jsx', '.js', '.mjs', '.ts', '.tsx' ];

const resolveModule = ( fromFile, specifier ) => {
	if ( ! specifier.startsWith( '.' ) ) {
		return null;
	}
	const base = path.resolve( path.dirname( fromFile ), specifier );
	const candidates = [ base ];
	for ( const extension of SCRIPT_EXTENSIONS ) {
		candidates.push( base + extension );
	}
	for ( const extension of SCRIPT_EXTENSIONS ) {
		candidates.push( path.join( base, `index${ extension }` ) );
	}
	for ( const candidate of candidates ) {
		if ( fs.existsSync( candidate ) && fs.statSync( candidate ).isFile() ) {
			return candidate;
		}
	}
	return null;
};

// Static import and re-export specifiers only: dynamic import() calls are
// the lazy boundary and are deliberately not followed.
const staticSpecifiers = ( contents ) => {
	const specifiers = [];
	const patterns = [
		/import\s+(?:[^'"]*?\s+from\s+)?['"]([^'"]+)['"]/g,
		/export\s+[^'"]*?\s+from\s+['"]([^'"]+)['"]/g,
	];
	for ( const pattern of patterns ) {
		for ( const match of contents.matchAll( pattern ) ) {
			specifiers.push( match[ 1 ] );
		}
	}
	return specifiers;
};

const importsBySpecifier = ( contents ) => {
	const imports = [];
	const pattern = /import\s+(?:\{([^}]*)\}|([A-Za-z_$][\w$]*)|\*\s+as\s+[A-Za-z_$][\w$]*)\s*(?:from\s+)?['"]([^'"]+)['"]/g;
	for ( const match of contents.matchAll( pattern ) ) {
		if ( match[ 3 ] ) {
			imports.push( { names: ( match[ 1 ] || match[ 2 ] || '' ).split( ',' ).map( ( name ) => name.trim().split( /\s+as\s+/ )[ 0 ] ).filter( Boolean ), specifier: match[ 3 ] } );
		}
	}
	return imports;
};

const staticClosure = ( entry ) => {
	const seen = new Set();
	const queue = [ entry ];
	while ( queue.length ) {
		const file = queue.pop();
		if ( seen.has( file ) ) {
			continue;
		}
		seen.add( file );
		for ( const specifier of staticSpecifiers( fs.readFileSync( file, 'utf8' ) ) ) {
			const resolved = resolveModule( file, specifier );
			if ( resolved && ! seen.has( resolved ) ) {
				queue.push( resolved );
			}
		}
	}
	return seen;
};

test( 'the entry static graph does not reach lazy views or dialogs', () => {
	const entry = path.join( repoRoot, 'src/index.jsx' );
	const closure = staticClosure( entry );
	const reached = LAZY_MODULES.filter( ( modulePath ) =>
		closure.has( path.join( repoRoot, modulePath ) )
	);
	assert.deepEqual(
		reached,
		[],
		`entry statically imports lazy modules: ${ reached.join( ', ' ) }`
	);
} );

test( 'the entry graph does not import lazy-only ui components', () => {
	const entry = path.join( repoRoot, 'src/index.jsx' );
	const closure = staticClosure( entry );
	const offenders = [];
	for ( const file of closure ) {
		if ( ! SCRIPT_EXTENSIONS.includes( path.extname( file ) ) ) {
			continue;
		}
		for ( const { names, specifier } of importsBySpecifier( fs.readFileSync( file, 'utf8' ) ) ) {
			const resolved = resolveModule( file, specifier );
			const inUi =
				resolved &&
				resolved.startsWith( path.join( repoRoot, 'src/components/ui' ) );
			if ( ! inUi ) {
				continue;
			}
			for ( const name of names ) {
				if ( LAZY_UI_COMPONENTS.includes( name ) ) {
					offenders.push(
						`${ path.relative( repoRoot, file ) } imports ${ name } from ${ specifier }`
					);
				}
			}
			if (
				resolved &&
				path.basename( resolved ).replace( /\.[tj]sx?$/, '' ) &&
				LAZY_UI_COMPONENTS.includes(
					path.basename( resolved ).replace( /\.[tj]sx?$/, '' )
				) &&
				names.length === 0
			) {
				offenders.push(
					`${ path.relative( repoRoot, file ) } imports ${ specifier }`
				);
			}
		}
	}
	assert.deepEqual( offenders, [], `entry imports lazy ui: ${ offenders.join( '; ' ) }` );
} );

test( 'moved modules are loaded with dynamic import()', () => {
	const loaders = [
		'src/components/board/viewLoaders.js',
		'src/components/board/taskViewLoaders.js',
	]
		.map( ( file ) => fs.readFileSync( path.join( repoRoot, file ), 'utf8' ) )
		.join( '\n' );
	for ( const modulePath of [
		'../ArchiveView',
		'../CalendarView',
		'../GanttView',
		'../KanbanView',
		'../OverviewView',
		'../TaskList',
	] ) {
		assert.ok(
			loaders.includes( `import( /* webpackChunkName:` ) &&
				loaders.includes( `'${ modulePath }'` ),
			`${ modulePath } should be a named lazy chunk in a board loader file`
		);
	}
} );
