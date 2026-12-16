import test from 'node:test';
import assert from 'node:assert/strict';
import {
	applyTaskPatch,
	createTaskToastMessage,
	insertTaskAt,
	removeTaskById,
	restoreTask,
	sameTaskId,
	taskFromCreateResponse,
} from '../src/taskMutationCache.mjs';
import {
	buildTaskPayload,
	taskConflictCurrentUpdatedAt,
} from '../src/taskFormModel.mjs';

test( 'task ids compare after normalising both sides to numbers', () => {
	assert.equal( sameTaskId( '42', 42 ), true );
	assert.equal( sameTaskId( 42, '42' ), true );
	assert.equal( sameTaskId( 42, 43 ), false );
	assert.equal( sameTaskId( 'not-a-number', 42 ), false );
	assert.equal( sameTaskId( undefined, 42 ), false );
} );

test( 'an optimistic patch only changes the affected task', () => {
	const tasks = [
		{ id: '1', name: 'First', status: 'pending' },
		{ id: 2, name: 'Second', status: 'pending' },
	];

	assert.deepEqual( applyTaskPatch( tasks, 1, { status: 'in-progress' } ), [
		{ id: '1', name: 'First', status: 'in-progress' },
		{ id: 2, name: 'Second', status: 'pending' },
	] );
} );

test( 'rollback restores only the failed task and keeps a later change to another row', () => {
	const originalFirst = { id: 1, name: 'First' };
	const tasks = [
		{ id: 1, name: 'Optimistic first' },
		{ id: 2, name: 'Later second' },
	];

	assert.deepEqual( restoreTask( tasks, '1', originalFirst ), [
		{ id: 1, name: 'First' },
		{ id: 2, name: 'Later second' },
	] );
} );

test( 'removing and reinserting a task uses normalised ids and preserves other rows', () => {
	const tasks = [
		{ id: 1, name: 'First' },
		{ id: '2', name: 'Second' },
		{ id: 3, name: 'Third' },
	];
	const removed = tasks[ 1 ];
	const remaining = removeTaskById( tasks, 2 );

	assert.deepEqual( remaining, [
		{ id: 1, name: 'First' },
		{ id: 3, name: 'Third' },
	] );
	assert.deepEqual( insertTaskAt( remaining, removed, 1 ), tasks );
} );

test( 'a full create response unwraps to its task, an acknowledgement does not', () => {
	const fullTask = { id: 42, name: 'Fix the thing' };
	assert.equal(
		taskFromCreateResponse( { message: 'Task added', task: fullTask } ),
		fullTask
	);
	// Public bug acknowledgement (P15-05): no decorated task is sent.
	assert.equal(
		taskFromCreateResponse( {
			message: 'Task added',
			id: 42,
			status: 'received',
		} ),
		null
	);
	assert.equal(
		taskFromCreateResponse( { message: 'Task added', id: 42 } ),
		null
	);
	assert.equal( taskFromCreateResponse( null ), null );
	assert.equal( taskFromCreateResponse( undefined ), null );
} );

test( 'create toast names a full task and thanks a received report', () => {
	assert.equal(
		createTaskToastMessage( {
			message: 'Task added',
			task: { id: 42, name: 'Fix the thing' },
		} ),
		'Created “Fix the thing”.'
	);
	assert.equal(
		createTaskToastMessage( {
			message: 'Task added',
			id: 42,
			status: 'received',
		} ),
		'Thank you, your report was received.'
	);
	assert.equal(
		createTaskToastMessage( { message: 'Task added', id: 42 } ),
		null
	);
	assert.equal( createTaskToastMessage( null ), null );
} );

test( 'only task conflicts expose the current updated_at', () => {
	const conflict = new Error( 'changed' );
	conflict.status = 409;
	conflict.code = 'pandatask_task_conflict';
	conflict.details = {
		status: 409,
		expected_updated_at: '2026-12-12 10:00:00',
		current_updated_at: '2026-12-12 11:00:00',
	};
	assert.equal(
		taskConflictCurrentUpdatedAt( conflict ),
		'2026-12-12 11:00:00'
	);

	const seriesConflict = new Error( 'series changed' );
	seriesConflict.status = 409;
	seriesConflict.details = { status: 409, series_version: 3 };
	assert.equal( taskConflictCurrentUpdatedAt( seriesConflict ), null );
	assert.equal( taskConflictCurrentUpdatedAt( new Error( 'boom' ) ), null );
} );

test( 'edit payloads carry the expected updated_at and creates do not', () => {
	const baseData = {
		name: 'Edited',
		status: 'pending',
		schedule_mode: 'fixed',
		target_board: 'group_delivery',
		is_recurring: false,
		notify_deadline: false,
		recurrence_days: [],
	};

	const editPayload = buildTaskPayload( baseData, {
		boardName: 'group_delivery',
		isUserBoard: false,
		isEdit: true,
		task: {
			board_name: 'group_delivery',
			updated_at: '2026-12-12 10:00:00',
		},
		expectedUpdatedAt: '2026-12-12 10:00:00',
	} );
	assert.equal( editPayload.expected_updated_at, '2026-12-12 10:00:00' );

	const createPayload = buildTaskPayload( baseData, {
		boardName: 'group_delivery',
		isUserBoard: false,
		isEdit: false,
		expectedUpdatedAt: '2026-12-12 10:00:00',
	} );
	assert.equal( 'expected_updated_at' in createPayload, false );
} );
