import test from 'node:test';
import assert from 'node:assert/strict';
import {
	buildTaskPayload,
	createTaskFormDefaults,
	getDatedPredecessorIds,
	requiresTaskChangeReason,
	validateFixedDateOrder,
	validateRecurrenceDays,
	validateRecurrenceEndsOn,
	validateRecurrenceInterval,
	validationErrorTab,
	wouldCreatePredecessorCycle,
} from '../src/taskFormModel.mjs';

test( 'a task with no optional context sends valid unset numeric fields', () => {
	const defaults = createTaskFormDefaults( {
		boardName: 'user_2',
		currentUser: { id: 2 },
	} );
	const payload = buildTaskPayload( { ...defaults, name: 'Write an article' }, {
		boardName: 'user_2',
		isUserBoard: true,
		isEdit: false,
	} );
	assert.equal( payload.name, 'Write an article' );
	assert.equal( payload.project_id, 0 );
	assert.equal( payload.category_id, null );
	assert.equal( payload.parent_task_id, null );
	assert.equal( payload.deadline_days_after_start, null );
	assert.equal( payload.attachment_post_id, null );
	assert.deepEqual( payload.assigned_persons, [ 2 ] );
} );

test( 'the web task form edit payload always sends project_id and category_id, unchanged or not', () => {
	const filedTask = {
		id: 5,
		board_name: 'user_2',
		status: 'pending',
		project_id: 7,
		category_id: 4,
	};
	const filedDefaults = createTaskFormDefaults( {
		boardName: 'user_2',
		currentUser: { id: 2 },
		task: filedTask,
	} );
	const renamedOnly = buildTaskPayload( { ...filedDefaults, name: 'Renamed' }, {
		boardName: 'user_2',
		isUserBoard: true,
		isEdit: true,
		task: filedTask,
	} );
	assert.equal( renamedOnly.project_id, 7 );
	assert.equal( renamedOnly.category_id, 4 );

	const unfiledTask = {
		id: 6,
		board_name: 'user_2',
		status: 'pending',
		project_id: null,
		category_id: null,
	};
	const unfiledDefaults = createTaskFormDefaults( {
		boardName: 'user_2',
		currentUser: { id: 2 },
		task: unfiledTask,
	} );
	const unfiledPayload = buildTaskPayload( { ...unfiledDefaults, name: 'Renamed' }, {
		boardName: 'user_2',
		isUserBoard: true,
		isEdit: true,
		task: unfiledTask,
	} );
	assert.equal( unfiledPayload.project_id, 0 );
	assert.equal( unfiledPayload.category_id, null );
} );

test( 'bulk dependencies include only active dated tasks in the requested scope', () => {
	const tasks = [
		{ id: 1, project_id: 8, status: 'pending', start_date: '2026-08-01' },
		{ id: 2, project_id: 8, status: 'in-progress', deadline: '2026-08-03' },
		{ id: 3, project_id: 9, status: 'pending', deadline: '2026-08-04' },
		{ id: 4, project_id: 8, status: 'done', deadline: '2026-08-05' },
		{ id: 5, project_id: 8, status: 'pending' },
		{ id: 6, project_id: 8, status: 'pending', archived: 1, deadline: '2026-08-06' },
	];

	assert.deepEqual(
		getDatedPredecessorIds( {
			tasks,
			currentTaskId: 2,
			projectId: 8,
			scope: 'project',
		} ),
		[ 1 ]
	);
	assert.deepEqual(
		getDatedPredecessorIds( { tasks, currentTaskId: 2 } ),
		[ 1, 3 ]
	);
} );

test( 'personal-board defaults assign a new task to the current user', () => {
	const defaults = createTaskFormDefaults( {
		boardName: 'user_42',
		currentUser: { id: '42' },
		defaultValues: {
			description: 'Prepared description',
			project_id: 9,
			target_board: 'group_delivery',
		},
	} );

	assert.deepEqual( defaults.assigned_persons, [ 42 ] );
	assert.equal( defaults.description, 'Prepared description' );
	assert.equal( defaults.project_id, 9 );
	assert.equal( defaults.target_board, 'group_delivery' );
	assert.equal( defaults.schedule_mode, 'fixed' );
} );

test( 'existing task values take precedence and normalize relationship IDs', () => {
	const defaults = createTaskFormDefaults( {
		boardName: 'group_fallback',
		task: {
			assigned_user_ids: [ '7', 8 ],
			board_name: 'group_actual',
			deadline_days_after_start: 3,
			is_recurring: 1,
			recurrence_days: '1,3,5',
			recurrence_frequency: 'weekly',
			recurrence_interval: 2,
			supervisor_user_ids: [ '9' ],
		},
	} );

	assert.deepEqual( defaults.assigned_persons, [ 7, 8 ] );
	assert.deepEqual( defaults.supervisor_persons, [ 9 ] );
	assert.deepEqual( defaults.recurrence_days, [ '1', '3', '5' ] );
	assert.equal( defaults.recurrence_frequency, 'weekly' );
	assert.equal( defaults.recurrence_interval, 2 );
	assert.equal( defaults.schedule_mode, 'dynamic' );
	assert.equal( defaults.target_board, 'group_actual' );
} );

test( 'monthly weekday recurrence round-trips through form defaults and payload', () => {
	const defaults = createTaskFormDefaults( {
		boardName: 'group_delivery',
		task: {
			is_recurring: 1,
			recurrence_frequency: 'monthly_weekday',
			recurrence_interval: 3,
			recurrence_days: '7',
			recurrence_month_week: 'last',
		},
	} );

	assert.equal( defaults.recurrence_frequency, 'monthly_weekday' );
	assert.equal( defaults.recurrence_interval, 3 );
	assert.equal( defaults.recurrence_weekday, '7' );
	assert.equal( defaults.recurrence_month_week, 'last' );

	const payload = buildTaskPayload( defaults, {
		boardName: 'group_delivery',
		isUserBoard: false,
		isEdit: true,
		task: { board_name: 'group_delivery' },
	} );
	assert.equal( payload.recurrence_days, '7' );
	assert.equal( payload.recurrence_month_week, 'last' );
	assert.equal( payload.recurrence_interval, 3 );
	assert.equal( 'recurrence_weekday' in payload, false );
} );

test( 'dynamic dependent-task payload removes conflicting fixed dates', () => {
	const payload = buildTaskPayload(
		{
			name: 'Dependent task',
			status: 'in-progress',
			schedule_mode: 'dynamic',
			start_date: '2026-08-01',
			deadline: '2026-08-20',
			deadline_days_after_start: 4,
			predecessors: [ 3 ],
			is_recurring: false,
			notify_deadline: true,
			recurrence_days: [ '1', '5' ],
			parent_task_id: '12',
			target_board: 'group_delivery',
			attachment: {
				type: 'link',
				url: 'https://example.test/spec',
				id: '',
				filename: 'Specification',
			},
		},
		{
			boardName: 'user_42',
			isUserBoard: true,
			isEdit: false,
		}
	);

	assert.equal( payload.board_name, 'group_delivery' );
	assert.equal( payload.status, 'pending' );
	assert.equal( payload.start_date, '' );
	assert.equal( payload.deadline, '' );
	assert.equal( payload.parent_task_id, 12 );
	assert.equal( payload.is_recurring, 0 );
	assert.equal( payload.notify_deadline, 1 );
	assert.equal( payload.recurrence_days, '1,5' );
	assert.equal( payload.attachment_type, 'link' );
	assert.equal( payload.attachment_url, 'https://example.test/spec' );
	assert.equal( 'schedule_mode' in payload, false );
	assert.equal( 'target_board' in payload, false );
	assert.equal( 'attachment' in payload, false );
} );

test( 'fixed payload keeps the owning task board and records a change reason', () => {
	const payload = buildTaskPayload(
		{
			status: 'done',
			schedule_mode: 'fixed',
			deadline: '2026-09-01',
			deadline_days_after_start: 8,
			is_recurring: true,
			notify_deadline: false,
			recurrence_days: [],
			target_board: 'ignored_board',
		},
		{
			boardName: 'group_default',
			isUserBoard: false,
			isEdit: true,
			task: { board_name: 'group_owner' },
			changeComment: 'Finished during the review.',
		}
	);

	assert.equal( payload.board_name, 'group_owner' );
	assert.equal( payload.deadline_days_after_start, null );
	assert.equal( payload.is_recurring, 1 );
	assert.equal( payload.notify_deadline, 0 );
	assert.equal( payload.change_comment, 'Finished during the review.' );
} );

test( 'reason and validation helpers identify sensitive changes and tabs', () => {
	const task = { status: 'pending', deadline: '2026-08-01' };

	assert.equal(
		requiresTaskChangeReason( task, {
			status: 'in-progress',
			schedule_mode: 'dynamic',
		} ),
		true
	);
	assert.equal(
		requiresTaskChangeReason( task, {
			status: 'pending',
			schedule_mode: 'fixed',
			deadline: '2026-08-02',
		} ),
		true
	);
	assert.equal(
		requiresTaskChangeReason( task, {
			status: 'pending',
			schedule_mode: 'fixed',
			deadline: '2026-08-01',
		} ),
		false
	);
	assert.equal( validationErrorTab( { name: {} } ), 'general' );
	assert.equal( validationErrorTab( { description: {} } ), 'general' );
	assert.equal(
		validationErrorTab( { deadline_days_after_start: {} } ),
		'schedule'
	);
	assert.equal( validationErrorTab( {} ), null );
} );

test( 'a start date after the deadline is a field error, as in quick edit', () => {
	assert.equal(
		validateFixedDateOrder( '2027-01-10', '2027-01-04' ),
		'The deadline cannot be earlier than the start date.'
	);
	// Same day and either date missing are fine.
	assert.equal( validateFixedDateOrder( '2027-01-04', '2027-01-04' ), true );
	assert.equal( validateFixedDateOrder( '', '2027-01-04' ), true );
	assert.equal( validateFixedDateOrder( '2027-01-04', '' ), true );
	assert.equal( validateFixedDateOrder( '2027-01-04', '2027-01-10' ), true );
	assert.equal( validationErrorTab( { deadline: {} } ), 'schedule' );
	assert.equal( validationErrorTab( { start_date: {} } ), 'schedule' );
} );

test( 'recurrence interval and weekday validation run before submit', () => {
	assert.equal( validateRecurrenceInterval( 1 ), true );
	assert.equal( validateRecurrenceInterval( 3 ), true );
	assert.match( validateRecurrenceInterval( 0 ), /at least 1/ );
	assert.match( validateRecurrenceInterval( NaN ), /at least 1/ );
	assert.match( validateRecurrenceInterval( '' ), /at least 1/ );
	assert.match( validateRecurrenceInterval( 1.5 ), /at least 1/ );
	assert.match( validateRecurrenceInterval( undefined ), /at least 1/ );

	assert.equal( validateRecurrenceDays( [ '1' ] ), true );
	assert.equal( validateRecurrenceDays( [ '1', '4' ] ), true );
	assert.match( validateRecurrenceDays( [] ), /at least one weekday/ );
	assert.match( validateRecurrenceDays( undefined ), /at least one weekday/ );

	assert.equal( validateRecurrenceEndsOn( '2027-01-04', '2027-06-30' ), true );
	assert.match(
		validateRecurrenceEndsOn( '2027-06-30', '2027-01-04' ),
		/before the start date/
	);
	assert.equal( validationErrorTab( { recurrence_interval: {} } ), 'schedule' );
	assert.equal( validationErrorTab( { recurrence_days: {} } ), 'schedule' );
	assert.equal( validationErrorTab( { recurrence_ends_on: {} } ), 'schedule' );
} );

test( 'waiting-on picks that would close a cycle are refused', () => {
	const tasks = [
		{ id: 1, predecessor_ids: [] },
		{ id: 2, predecessor_ids: [ 1 ] },
		{ id: 3, predecessors: [ { id: 2 } ] },
		{ id: 4, predecessor_ids: [ 3 ] },
	];
	// 2 already waits on 1, so 1 cannot wait on 2.
	assert.equal( wouldCreatePredecessorCycle( tasks, 1, 2 ), true );
	// Transitive: 4 waits on 3, which waits on 2, which waits on 1.
	assert.equal( wouldCreatePredecessorCycle( tasks, 1, 4 ), true );
	// A task waiting on itself is a cycle; unrelated waits are not.
	assert.equal( wouldCreatePredecessorCycle( tasks, 1, 1 ), true );
	assert.equal( wouldCreatePredecessorCycle( tasks, 2, 1 ), false );
	assert.equal( wouldCreatePredecessorCycle( tasks, 4, 1 ), false );
	// No current task (a new task) cannot close a cycle.
	assert.equal( wouldCreatePredecessorCycle( tasks, null, 2 ), false );
	assert.equal( wouldCreatePredecessorCycle( tasks, 1, null ), false );
	assert.equal( wouldCreatePredecessorCycle( [], 1, 2 ), false );
} );
