import assert from 'node:assert/strict';
import test from 'node:test';
import {
	changeWorkLogSelection,
	workBreakdownRows,
	workEntryCsvRows,
	workSelectionParams,
	workTrendBuckets,
	validWorkLogRange,
	workProjectLabel,
	workProjectsForBoard,
} from '../src/workLogExplorerModel.mjs';
import { collectWorkLogCsv } from '../src/components/work/workLogExport.mjs';
import { workLogRangeForPreset } from '../src/workLogUiModel.mjs';

test( 'invalid and reversed custom dates do not become unbounded report selections', () => {
	assert.equal( validWorkLogRange( '', '2026-10-12' ), false );
	assert.equal( validWorkLogRange( '2026-02-29', '2026-03-12' ), false );
	assert.equal( validWorkLogRange( '2026-10-12', '2026-10-01' ), false );
	assert.equal( validWorkLogRange( '2024-02-29', '2024-02-29' ), true );
} );

test( 'period presets retain complete last weeks and leap-year months', () => {
	assert.deepEqual(
		workLogRangeForPreset( 'last_week', new Date( 2026, 9, 12, 12 ) ),
		{ startDate: '2026-10-05', endDate: '2026-10-11' }
	);
	assert.deepEqual(
		workLogRangeForPreset( 'last_month', new Date( 2024, 2, 12, 12 ) ),
		{ startDate: '2024-02-01', endDate: '2024-02-29' }
	);
	assert.deepEqual(
		workLogRangeForPreset( 'this_year', new Date( 2026, 9, 12, 12 ) ),
		{ startDate: '2026-01-01', endDate: '2026-10-12' }
	);
} );

test( 'search, snapshot project/category and safe entry sorting stay in the server selection', () => {
	assert.deepEqual(
		workSelectionParams(
			{ startDate: '2026-10-01', endDate: '2026-10-12' },
			{
				sort: 'duration_seconds:asc',
				board_name: 'group_10',
				project_id: '29',
				category_id: '17',
				activity_type: 'administration',
				capacity: '',
				kind: 'entry',
			},
			'  literal 100%_  '
		),
		{
			start_date: '2026-10-01',
			end_date: '2026-10-12',
			sort_by: 'duration_seconds',
			order: 'asc',
			board_name: 'group_10',
			project_id: 29,
			category_id: 17,
			activity_type: 'administration',
			kind: 'entry',
			search: 'literal 100%_',
		}
	);
} );

test( 'project-only selection and empty project preserve the intended allocation scope', () => {
	const range = { startDate: '2026-10-01', endDate: '2026-10-13' };
	assert.equal(
		workSelectionParams( range, { project_id: '29' } ).project_id,
		29
	);
	assert.equal(
		'project_id' in workSelectionParams( range, { project_id: '' } ),
		false
	);
	assert.equal(
		'board_name' in workSelectionParams( range, { project_id: '29' } ),
		false
	);
} );

test( 'board choices narrow recorded projects and clear only a known incompatible project', () => {
	const projects = [
		{ id: 29, name: 'Programme', board_names: [ 'group_10' ] },
		{ id: 30, name: 'Programme', board_names: [ 'group_30' ] },
		{
			id: 31,
			name: 'Archived project',
			board_names: [ 'group_10', 'group_30' ],
		},
	];
	assert.deepEqual(
		workProjectsForBoard( projects ).map( ( p ) => p.id ),
		[ 29, 30, 31 ]
	);
	assert.deepEqual(
		workProjectsForBoard( projects, 'group_30' ).map( ( p ) => p.id ),
		[ 30, 31 ]
	);
	const selection = {
		board_name: 'group_10',
		project_id: '29',
		category_id: '17',
	};
	assert.deepEqual(
		changeWorkLogSelection( selection, 'board_name', 'group_30', {
			projects,
		} ),
		{ board_name: 'group_30', project_id: '', category_id: '17' }
	);
	assert.equal(
		changeWorkLogSelection( selection, 'board_name', '', { projects } )
			.project_id,
		'29'
	);
	assert.equal(
		changeWorkLogSelection(
			{ ...selection, project_id: '31' },
			'board_name',
			'group_30',
			{ projects }
		).project_id,
		'31'
	);
	assert.equal(
		changeWorkLogSelection( selection, 'board_name', 'group_30' )
			.project_id,
		'29'
	);
	assert.equal(
		changeWorkLogSelection( selection, 'board_name', 'group_30', {
			projects: [],
		} ).project_id,
		'29'
	);
	assert.equal( selection.project_id, '29' );
	assert.equal(
		workProjectLabel( projects[ 0 ], [
			{ id: 'group_10', name: 'Example Group' },
		] ),
		'Programme · Example Group'
	);
} );

test( 'identically named categories with different IDs are not silently combined', () => {
	const rows = workBreakdownRows(
		{
			category_breakdown: [
				{ id: 1, name: 'Development', duration_seconds: 600 },
				{ id: 2, name: 'Development', duration_seconds: 1200 },
				{ id: 1, name: 'Former name', duration_seconds: 1800 },
			],
		},
		'category'
	);
	assert.deepEqual(
		rows.map( ( row ) => row.duration_seconds ),
		[ 1800, 1200, 600 ]
	);
	assert.equal( new Set( rows.map( ( row ) => row.key ) ).size, 3 );
} );

test( 'work types combine capacity variants while excluding residual task time', () => {
	const rows = workBreakdownRows(
		{
			activity_breakdown: [
				{
					activity_type: 'administration',
					kind: 'manual',
					capacity: 'paid',
					duration_seconds: 600,
				},
				{
					activity_type: 'administration',
					kind: 'manual',
					capacity: 'volunteer',
					duration_seconds: 900,
				},
				{
					activity_type: 'administration',
					kind: 'residual',
					duration_seconds: 2000,
				},
			],
		},
		'activity',
		{
			activityTypes: [
				{ key: 'administration', label: 'Administration' },
			],
		}
	);
	assert.deepEqual( rows, [
		{
			key: 'administration:Administration',
			label: 'Administration',
			duration_seconds: 1500,
		},
	] );
} );

test( 'trend charts include zero-work intervals and preserve selected totals', () => {
	const buckets = workTrendBuckets(
		[
			{ work_date: '2026-10-01', duration_seconds: 600 },
			{ work_date: '2026-10-03', duration_seconds: 1200 },
		],
		'2026-10-01',
		'2026-10-03'
	);
	assert.deepEqual(
		buckets.rows.map( ( row ) => row.seconds ),
		[ 600, 0, 1200 ]
	);
	const long = workTrendBuckets(
		[ { work_date: '2026-10-01', duration_seconds: 600 } ],
		'2000-01-01',
		'2026-12-31'
	);
	assert.ok( long.rows.length <= 60 );
	assert.equal(
		long.rows.reduce( ( total, row ) => total + row.seconds, 0 ),
		600
	);
	const weekly = workTrendBuckets(
		[
			{ work_date: '2026-10-12', duration_seconds: 600 },
			{ work_date: '2026-10-13', duration_seconds: 1200 },
		],
		'2026-09-01',
		'2026-11-01'
	);
	assert.equal( weekly.unit, 'week' );
	assert.equal(
		weekly.rows.find( ( row ) => row.date === '2026-10-12' ).seconds,
		1800
	);
} );

test( 'CSV exposes the selected allocation slice without replacing the full duration', () => {
	const row = workEntryCsvRows(
		[
			{
				work_date: '2026-10-12',
				activity_type: 'development',
				title: 'Split task',
				reported_seconds: 1800,
				duration_seconds: 5400,
				allocations: [
					{ task_name_snapshot: 'Task A' },
					{ board_name_snapshot: 'group_10' },
				],
				notes: 'Detail',
			},
		],
		[],
		[ { id: 'group_10', name: 'Example Group' } ]
	)[ 0 ];
	assert.equal( row[ 3 ], 1800 );
	assert.equal( row[ 4 ], 5400 );
	assert.equal( row[ 6 ], 'Task A | Example Group' );
} );

test( 'complete CSV export follows explicit pagination with unchanged filters', async () => {
	const calls = [];
	const entry = {
		title: '=malicious()',
		work_date: '2026-10-12',
		reported_seconds: 60,
		duration_seconds: 120,
	};
	const api = {
		get: async ( route, { params } ) => {
			calls.push( { route, params } );
			return params.offset === 0
				? {
						entries: [ entry ],
						pagination: { has_more: true, next_offset: 1 },
					}
				: {
						entries: [ entry ],
						pagination: { has_more: false, next_offset: null },
					};
		},
	};
	const chunks = await collectWorkLogCsv(
		api,
		'groups/10/work-logs/8',
		{ board_name: 'group_33', project_id: 29, order: 'asc' },
		[],
		[]
	);
	assert.deepEqual(
		calls.map( ( call ) => call.params.offset ),
		[ 0, 1 ]
	);
	assert.ok(
		calls.every(
			( call ) =>
				call.params.board_name === 'group_33' &&
				call.params.project_id === 29 &&
				call.params.order === 'asc' &&
				call.params.include_report === false
		)
	);
	assert.equal( chunks.join( '' ).split( '\uFEFF' ).length, 2 );
	assert.equal( chunks.join( '' ).split( '\n' ).length, 3 );
	assert.match( chunks.join( '' ), /'=malicious\(\)/ );
} );

test( 'export rejects stalled pagination and propagates revoked sharing', async () => {
	await assert.rejects(
		collectWorkLogCsv(
			{
				get: async () => ( {
					entries: [ { title: 'Work' } ],
					pagination: { has_more: true, next_offset: 0 },
				} ),
			},
			'route',
			{},
			[],
			[]
		),
		/pagination did not advance/
	);
	await assert.rejects(
		collectWorkLogCsv(
			{
				get: async () => {
					throw new Error( 'Sharing withdrawn' );
				},
			},
			'route',
			{},
			[],
			[]
		),
		/Sharing withdrawn/
	);
} );

test( 'category labels identify their boards when names are identical', () => {
	const report = {
		category_breakdown: [
			{ id: 1, name: 'Website', duration_seconds: 600 },
			{ id: 2, name: 'Website', duration_seconds: 1200 },
		],
		filter_options: {
			categories: [
				{ id: 1, name: 'Website', board_names: [ 'group_10' ] },
				{ id: 2, name: 'Website', board_names: [ 'group_30' ] },
			],
		},
	};
	const rows = workBreakdownRows( report, 'category', {
		boards: [
			{ id: 'group_10', name: 'Example Group' },
			{ id: 'group_30', name: 'BEYOND.' },
		],
	} );
	assert.deepEqual(
		rows.map( ( row ) => row.label ),
		[ 'Website · BEYOND.', 'Website · Example Group' ]
	);
} );

test( 'project breakdowns identify duplicate names and preserve historical labels', () => {
	const rows = workBreakdownRows(
		{
			project_breakdown: [
				{ id: 29, name: 'Programme', duration_seconds: 600 },
				{ id: 30, name: 'Programme', duration_seconds: 1200 },
				{ id: 29, name: 'Earlier programme', duration_seconds: 1800 },
			],
			filter_options: {
				projects: [
					{ id: 29, name: 'Programme', board_names: [ 'group_10' ] },
					{ id: 30, name: 'Programme', board_names: [ 'group_30' ] },
				],
			},
		},
		'project',
		{
			boards: [
				{ id: 'group_10', name: 'Example Group' },
				{ id: 'group_30', name: 'BEYOND.' },
			],
		}
	);
	assert.deepEqual(
		rows.map( ( row ) => row.label ),
		[
			'Earlier programme · Example Group',
			'Programme · BEYOND.',
			'Programme · Example Group',
		]
	);
	assert.equal( new Set( rows.map( ( row ) => row.key ) ).size, 3 );
} );
