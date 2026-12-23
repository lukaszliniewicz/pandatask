import { readdir, stat } from 'node:fs/promises';
import { gzip } from 'node:zlib';
import { promisify } from 'node:util';
import { readFile } from 'node:fs/promises';

const gzipAsync = promisify( gzip );
const budgets = [
	// Dependency indicators and filtering add less than 1 KiB gzip to the shell.
	// Nested project navigation adds less than 1 KiB gzip to the shell.
	// Portable appearance state, scoped portal binding and the board control add about 2 KiB gzip.
	// Pandatask-only palette rules and semantic UI declarations add about 35 KiB CSS raw, including 15 KiB of scoped palette rules.
	// Task list projection, intent-driven statuses and the 50-row window add under 1 KiB gzip.
	// Rich editing and the larger views remain route-split.
	// Optional work-area classification adds a small selector and filter to the entry shell (under 1 KiB gzip).
	// The December fix pass (discard confirmation, media frame handling, note focus, one date model) adds under 1 KiB gzip and 2 KiB CSS raw.
	// Save conflicts, per-task rollback, header menus and retained user chips add about 1 KiB gzip; DOMPurify stays route-split.
	// V-04 shared components (buttons, fields, menus, toasts, confirm dialog, combobox, tabs, disclosure) and the V-07 container-mode hook add about 8 KiB gzip; they replace per-view markup and several local popovers, and the drawers and dialogs stay route-split.
	// Wave 5 (fourteen packets: Kanban card, projects, inbox, notes, calendar overview and export, Gantt report, task form, focus mode, undo) adds about 0.8 KiB gzip; the ceiling keeps about 2 KiB of headroom (the maintainer, 15 December 2026: budgets are guides, raise them with a reason rather than split for a few KiB).
	// L-05: wp.i18n calls and translator comments, 16 Dec 2026
	// axios 1.22 adds about 8 KiB raw and 3 KiB gzip over 1.20, which has a high-severity advisory; every later release is larger still (23 December 2026).
	{ path: 'build/main.js', maximum: 314 * 1024, maximumGzip: 98 * 1024 },
	// The compact board header (segmented views, header menus, narrow layout) adds about 3 KiB CSS raw.
	// Design tokens add about 4 KiB CSS raw, mostly var() aliases where SCSS variables were literals.
	// The V-04 component styles (_ui-*.scss) and the V-07 container-query layer add about 12 KiB CSS raw and 2 KiB gzip.
	// Wave 5's styles (Kanban card, calendar overview, Gantt report, notes, toasts, focus mode and the launcher reserve) add about 6 KiB CSS raw and under 1 KiB gzip.
	{ path: 'build/main.css', maximum: 204 * 1024, maximumGzip: 27 * 1024 },
];

let failed = false;

for ( const budget of budgets ) {
	const [ metadata, contents ] = await Promise.all( [
		stat( budget.path ),
		readFile( budget.path ),
	] );
	const compressed = await gzipAsync( contents );
	const rawKiB = ( metadata.size / 1024 ).toFixed( 1 );
	const gzipKiB = ( compressed.length / 1024 ).toFixed( 1 );
	const maximumKiB = ( budget.maximum / 1024 ).toFixed( 0 );
	const maximumGzipKiB = ( budget.maximumGzip / 1024 ).toFixed( 0 );
	const withinBudget =
		metadata.size <= budget.maximum &&
		compressed.length <= budget.maximumGzip;

	process.stdout.write(
		`${ withinBudget ? 'PASS' : 'FAIL' } ${ budget.path }: ${ rawKiB } KiB raw, ${ gzipKiB } KiB gzip (budgets ${ maximumKiB } KiB raw / ${ maximumGzipKiB } KiB gzip)\n`
	);
	failed ||= ! withinBudget;
}

const lazyStyleFiles = ( await readdir( 'build' ) ).filter(
	( file ) =>
		file.endsWith( '.css' ) &&
		file !== 'main.css' &&
		! file.endsWith( '-rtl.css' )
);
const unhashedLazyStyleFiles = lazyStyleFiles.filter(
	( file ) => ! /^\d+\.[a-f0-9]{8}\.css$/.test( file )
);
const lazyStylesAreCacheSafe =
	lazyStyleFiles.length > 0 && unhashedLazyStyleFiles.length === 0;

process.stdout.write(
	`${ lazyStylesAreCacheSafe ? 'PASS' : 'FAIL' } lazy CSS cache safety: ${
		lazyStyleFiles.length
	} content-hashed chunk(s)${
		unhashedLazyStyleFiles.length
			? `; unhashed: ${ unhashedLazyStyleFiles.join( ', ' ) }`
			: ''
	}\n`
);
failed ||= ! lazyStylesAreCacheSafe;

if ( failed ) {
	process.exitCode = 1;
}
