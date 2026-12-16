import assert from 'node:assert/strict';
import test from 'node:test';
import {
	reportCounts,
	reportSectionCount,
	reportSectionTruncation,
} from '../src/taskReportModel.mjs';

const rows = ( n ) => Array.from( { length: n }, ( _, i ) => ( { id: i + 1 } ) );

test( 'headings count from totals when a list is capped', () => {
	const report = {
		tasks_added: rows( 500 ),
		tasks_completed: rows( 3 ),
		missed_deadlines: [],
		totals: { tasks_added: 731, tasks_completed: 3, missed_deadlines: 0 },
	};
	assert.deepEqual( reportCounts( report ), {
		tasks_added: 731,
		tasks_completed: 3,
		missed_deadlines: 0,
	} );
	assert.deepEqual( reportSectionTruncation( report, 'tasks_added' ), {
		shown: 500,
		total: 731,
	} );
	assert.equal( reportSectionTruncation( report, 'tasks_completed' ), null );
} );

test( 'an older response without totals falls back to the list length', () => {
	const report = { tasks_added: rows( 4 ), tasks_completed: [], missed_deadlines: [] };
	assert.equal( reportSectionCount( report, 'tasks_added' ), 4 );
	assert.equal( reportSectionTruncation( report, 'tasks_added' ), null );
} );

test( 'a total smaller than the list, or not a number, is ignored', () => {
	const report = { tasks_added: rows( 5 ), totals: { tasks_added: 2, tasks_completed: 'x' } };
	assert.equal( reportSectionCount( report, 'tasks_added' ), 5 );
	assert.equal( reportSectionCount( report, 'tasks_completed' ), 0 );
} );

test( 'the report view reads its headings through the model', async () => {
	const { readFile } = await import( 'node:fs/promises' );
	const source = await readFile( new URL( '../src/components/TaskReportView.jsx', import.meta.url ), 'utf8' );
	assert.match( source, /reportSectionCount\(\s*data,\s*'tasks_added'\s*\)/ );
	assert.doesNotMatch( source, /data\.tasks_(added|completed)\.length|data\.missed_deadlines\.length/ );
} );
