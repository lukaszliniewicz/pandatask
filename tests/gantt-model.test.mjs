import test from 'node:test';
import assert from 'node:assert/strict';
import {
	getGanttBarGeometry,
	getGanttDependencyPath,
} from '../src/gantt/geometry.mjs';
import {
	buildGanttTimelineWindow,
	buildGanttModel,
	formatGanttDate,
	ganttDayDifference,
	getGanttTaskSet,
	MAX_GANTT_TIMELINE_DAYS,
	parseGanttDate,
	pickGanttFocusDate,
} from '../src/ganttModel.mjs';

const rowById = ( model, id ) =>
	model.rows.find( ( row ) => row.id === String( id ) );

test( 'subtask order never creates implicit dependencies', () => {
	const model = buildGanttModel( [
		{
			id: 1,
			name: 'Parent',
			start_date: '2026-08-01',
			deadline: '2026-08-10',
		},
		{
			id: 2,
			parent_task_id: 1,
			name: 'First child',
			start_date: '2026-08-02',
			deadline: '2026-08-03',
		},
		{
			id: 3,
			parent_task_id: 1,
			name: 'Second child',
			start_date: '2026-08-04',
			deadline: '2026-08-05',
		},
	] );

	assert.deepEqual( model.edges, [] );
	assert.deepEqual(
		model.rows.map( ( row ) => [ row.id, row.depth ] ),
		[
			[ '1', 0 ],
			[ '2', 1 ],
			[ '3', 1 ],
		]
	);
} );

test( 'a parent display range is the union of its own dates and descendants', () => {
	const model = buildGanttModel( [
		{
			id: 1,
			name: 'Parent',
			start_date: '2026-08-05',
			deadline: '2026-08-20',
		},
		{
			id: 2,
			parent_task_id: 1,
			name: 'Early child',
			start_date: '2026-08-01',
			deadline: '2026-08-03',
		},
		{
			id: 3,
			parent_task_id: 1,
			name: 'Late child',
			start_date: '2026-08-12',
			deadline: '2026-08-15',
		},
	] );
	const parent = rowById( model, 1 );

	assert.equal( formatGanttDate( parent.effectiveStart ), '2026-08-01' );
	assert.equal( formatGanttDate( parent.effectiveEnd ), '2026-08-20' );
	assert.equal( parent.scheduleKind, 'parent-summary' );
	assert.ok(
		parent.warnings.some(
			( warning ) => warning.code === 'child-outside-parent'
		)
	);
} );

test( 'undated work remains explicitly unscheduled', () => {
	const model = buildGanttModel( [
		{ id: 1, name: 'No dates' },
		{ id: 2, name: 'Deadline only', deadline: '2026-08-07' },
		{
			id: 3,
			name: 'Legacy zero dates',
			start_date: '0000-00-00',
			deadline: '0000-00-00',
		},
	] );

	assert.deepEqual( model.unscheduledRows.map( ( row ) => row.id ).sort(), [
		'1',
		'3',
	] );
	assert.equal( rowById( model, 2 ).scheduleKind, 'deadline-only' );
} );

test( 'only explicit predecessor links produce arrows and overlap warnings', () => {
	const model = buildGanttModel( [
		{
			id: 1,
			name: 'Predecessor',
			start_date: '2026-08-01',
			deadline: '2026-08-10',
			status: 'in-progress',
		},
		{
			id: 2,
			name: 'Successor',
			start_date: '2026-08-08',
			deadline: '2026-08-12',
			predecessor_ids: [ 1 ],
		},
		{
			id: 3,
			name: 'Unrelated task',
			start_date: '2026-08-02',
			deadline: '2026-08-03',
		},
	] );

	assert.equal( model.edges.length, 1 );
	assert.deepEqual(
		{
			from: model.edges[ 0 ].from,
			to: model.edges[ 0 ].to,
			hasConflict: model.edges[ 0 ].hasConflict,
		},
		{ from: '1', to: '2', hasConflict: true }
	);
	assert.ok(
		rowById( model, 2 ).warnings.some(
			( warning ) => warning.code === 'dependency-overlap'
		)
	);
} );

test( 'completed predecessors remain as context when completed work is hidden', () => {
	const tasks = [
		{ id: 1, name: 'Completed predecessor', status: 'done' },
		{
			id: 2,
			name: 'Active successor',
			status: 'pending',
			predecessor_ids: [ 1 ],
		},
		{ id: 3, name: 'Unrelated completed task', status: 'done' },
	];
	const visible = getGanttTaskSet( tasks, false );

	assert.deepEqual(
		visible.map( ( task ) => task.id ),
		[ 1, 2 ]
	);
	assert.equal( visible[ 0 ].is_gantt_context, true );
	assert.equal( getGanttTaskSet( tasks, true ).length, 3 );
} );

test( 'completed parent tasks remain as hierarchy context', () => {
	const visible = getGanttTaskSet(
		[
			{ id: 1, name: 'Completed parent', status: 'done' },
			{
				id: 2,
				parent_task_id: 1,
				name: 'Active child',
				status: 'in-progress',
			},
		],
		false
	);

	assert.deepEqual(
		visible.map( ( task ) => task.id ),
		[ 1, 2 ]
	);
	assert.equal( visible[ 0 ].is_gantt_context, true );
} );

test( 'initial focus prefers a useful nearby cluster over a lone nearer task', () => {
	const model = buildGanttModel( [
		{
			id: 1,
			name: 'Cluster one',
			start_date: '2026-03-12',
			deadline: '2026-03-12',
		},
		{
			id: 2,
			name: 'Cluster two',
			start_date: '2026-03-14',
			deadline: '2026-03-14',
		},
		{
			id: 3,
			name: 'Cluster three',
			start_date: '2026-03-20',
			deadline: '2026-03-20',
		},
		{
			id: 4,
			name: 'Lone nearer task',
			start_date: '2026-05-30',
			deadline: '2026-05-30',
		},
	] );
	const focusDate = pickGanttFocusDate(
		model.scheduledRows,
		parseGanttDate( '2026-07-29' )
	);

	assert.equal( formatGanttDate( focusDate ), '2026-03-20' );
} );

test( 'century-spanning schedules produce a bounded render window', () => {
	const model = buildGanttModel( [
		{
			id: 1,
			name: 'Ancient task',
			start_date: '1900-01-01',
			deadline: '1900-01-02',
		},
		{
			id: 2,
			name: 'Current task',
			start_date: '2026-07-20',
			deadline: '2026-08-10',
		},
		{
			id: 3,
			name: 'Far future task',
			start_date: '2200-01-01',
			deadline: '2200-01-02',
		},
	] );
	const window = buildGanttTimelineWindow(
		model.scheduledRows,
		parseGanttDate( '2026-07-30' ),
		14
	);

	assert.equal( window.wasBounded, true );
	assert.equal( window.dayCount, MAX_GANTT_TIMELINE_DAYS );
	assert.equal( window.todayIsVisible, true );
	assert.deepEqual(
		window.visibleRows.map( ( row ) => row.id ),
		[ '2' ]
	);
	assert.equal( window.excludedRowCount, 2 );
} );

test( 'a task spanning the whole supported range remains visible in the bounded window', () => {
	const model = buildGanttModel( [
		{
			id: 1,
			name: 'Long programme',
			start_date: '1900-01-01',
			deadline: '2200-12-31',
		},
	] );
	const window = buildGanttTimelineWindow(
		model.scheduledRows,
		parseGanttDate( '2026-07-30' ),
		7
	);

	assert.equal( window.dayCount, MAX_GANTT_TIMELINE_DAYS );
	assert.equal( window.visibleRows.length, 1 );
} );

test( 'siblings sort by declared date, then by name, undated last', () => {
	const model = buildGanttModel( [
		{ id: 1, name: 'Beta', start_date: '2026-02-01', deadline: '2026-02-02' },
		{ id: 2, name: 'Alpha', start_date: '2026-02-01', deadline: '2026-02-02' },
		{ id: 3, name: 'Earlier', start_date: '2026-01-15', deadline: '2026-01-16' },
		{ id: 4, name: 'Undated', status: 'pending' },
		{
			id: 5,
			name: 'Parent',
			start_date: '2026-03-01',
			deadline: '2026-03-31',
		},
		{
			id: 6,
			parent_task_id: 5,
			name: 'Late child',
			start_date: '2026-03-20',
			deadline: '2026-03-21',
		},
		{
			id: 7,
			parent_task_id: 5,
			name: 'Early child',
			start_date: '2026-03-02',
			deadline: '2026-03-03',
		},
	] );

	assert.deepEqual(
		model.rows.map( ( row ) => row.id ),
		[ '3', '2', '1', '5', '7', '6', '4' ]
	);
} );

test( 'today sits in the middle of a bounded window when a task covers it', () => {
	const model = buildGanttModel( [
		{
			id: 1,
			name: 'Ancient task',
			start_date: '1900-01-01',
			deadline: '1900-01-02',
		},
		{
			id: 2,
			name: 'Current task',
			start_date: '2026-07-20',
			deadline: '2026-08-10',
		},
		{
			id: 3,
			name: 'Far future task',
			start_date: '2200-01-01',
			deadline: '2200-01-02',
		},
	] );
	const today = parseGanttDate( '2026-07-30' );
	const window = buildGanttTimelineWindow( model.scheduledRows, today, 14 );

	assert.equal( window.todayIsVisible, true );
	assert.equal( formatGanttDate( window.focusDate ), '2026-07-30' );
	assert.equal(
		model.rows.find( ( row ) => row.id === '2' ).effectiveStart <= today &&
			today <= model.rows.find( ( row ) => row.id === '2' ).effectiveEnd,
		true
	);
	// The bounded window is centred on the focus date, today.
	assert.equal( ganttDayDifference( window.start, today ), 547 );
	assert.ok( window.start <= today && today <= window.end );
	assert.deepEqual(
		window.visibleRows.map( ( row ) => row.id ),
		[ '2' ]
	);
} );

test( 'building the model for 2,000 clustered tasks stays fast (A-26)', () => {
	const tasks = Array.from( { length: 2000 }, ( _, index ) => {
		const startDay = ( index % 28 ) + 1;
		const endDay = startDay + 3;
		const task = {
			id: index + 1,
			name: `Task ${ index }`,
			status: 'pending',
			start_date: `2026-03-${ String( startDay ).padStart( 2, '0' ) }`,
			deadline: `2026-03-${ String( endDay ).padStart( 2, '0' ) }`,
		};
		if ( index > 0 && index % 3 === 0 ) {
			task.predecessor_ids = [ index ];
		}
		return task;
	} );
	const today = parseGanttDate( '2026-07-29' );
	const build = () => {
		const taskSet = getGanttTaskSet( tasks, false );
		const model = buildGanttModel( taskSet );
		return buildGanttTimelineWindow( model.scheduledRows, today, 14 );
	};

	build();
	const started = performance.now();
	const window = buildGanttTimelineWindow(
		buildGanttModel( getGanttTaskSet( tasks, false ) ).scheduledRows,
		today,
		14
	);
	const elapsed = performance.now() - started;

	assert.equal( formatGanttDate( window.focusDate ), '2026-03-25' );
	assert.ok(
		elapsed < 1000,
		`2,000-task model build took ${ elapsed.toFixed( 1 ) } ms; expected well under 1000 ms`
	);
} );

test( 'bar geometry clips roll-ups and their own dates to the visible window', () => {
	const model = buildGanttModel( [
		{ id: 1, start_date: '2026-10-02', deadline: '2026-10-06' },
		{
			id: 2,
			parent_task_id: 1,
			start_date: '2026-10-01',
			deadline: '2026-10-10',
		},
	] );
	const parent = rowById( model, 1 );
	const geometry = getGanttBarGeometry(
		parent,
		{
			start: parseGanttDate( '2026-10-03' ),
			end: parseGanttDate( '2026-10-08' ),
		},
		10
	);
	assert.deepEqual( geometry, {
		left: 0,
		width: 60,
		hasVisibleOwnRange: true,
		ownLeft: 0,
		ownWidth: 40,
	} );
} );

test( 'dependency geometry omits an unscheduled endpoint and clips scheduled endpoints', () => {
	const model = buildGanttModel( [
		{ id: 1, deadline: '2026-10-02' },
		{ id: 2, start_date: '2026-10-06', predecessor_ids: [ 1 ] },
		{ id: 3, predecessor_ids: [ 1 ] },
	] );
	const options = {
		rowIndexes: new Map( [
			[ '1', 0 ],
			[ '2', 1 ],
			[ '3', 2 ],
		] ),
		rowsById: new Map( model.rows.map( ( row ) => [ row.id, row ] ) ),
		timelineStart: parseGanttDate( '2026-10-03' ),
		timelineWidth: 20,
		dayWidth: 10,
		rowHeight: 40,
	};
	assert.equal(
		getGanttDependencyPath( {
			...options,
			edge: model.edges.find( ( edge ) => edge.to === '3' ),
		} ),
		''
	);
	assert.equal(
		getGanttDependencyPath( {
			...options,
			edge: model.edges.find( ( edge ) => edge.to === '2' ),
		} ),
		'M 0 20 H 10 V 60 H 20'
	);
} );
