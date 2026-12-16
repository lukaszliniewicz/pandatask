import assert from 'node:assert/strict';
import test from 'node:test';
import {
	blockingPredecessors,
	hiddenWaitingText,
	isDependencyBlocked,
	provisionalDeadlineDate,
	provisionalExplanation,
	provisionalStartDate,
	waitingOnChipText,
	waitingOnLabel,
	waitingStatusText,
} from '../src/taskDependencyModel.mjs';
import { buildTaskPayload, createTaskFormDefaults } from '../src/taskFormModel.mjs';

// Fixture tasks mirror the server shape in API_REFERENCE.md: every task
// object carries provisional_start_date/provisional_deadline (YYYY-MM-DD
// or null), is_blocked, blocking_predecessor_count,
// restricted_blocking_predecessor_count and predecessors[] entries with
// id, name, status, archived and is_blocking.
const predecessor = (overrides = {}) => ({
	id: 30,
	name: 'Collect community stories',
	status: 'pending',
	archived: 0,
	is_blocking: true,
	...overrides,
});

const waitingTask = (overrides = {}) => ({
	id: 42,
	name: 'Publish the newsletter',
	status: 'pending',
	start_date: null,
	deadline: null,
	provisional_start_date: '2026-12-20',
	provisional_deadline: '2026-12-23',
	deadline_days_after_start: 3,
	is_blocked: true,
	blocking_predecessor_count: 1,
	restricted_blocking_predecessor_count: 0,
	restricted_predecessor_count: 0,
	predecessors: [predecessor()],
	...overrides,
});

test('waiting-on label names the open tasks, in full', () => {
	assert.equal(
		waitingOnLabel(waitingTask()),
		'Waiting on Collect community stories'
	);
	assert.equal(
		waitingOnLabel(
			waitingTask({
				blocking_predecessor_count: 2,
				predecessors: [
					predecessor(),
					predecessor({ id: 31, name: 'Book the venue' }),
				],
			})
		),
		'Waiting on Collect community stories, Book the venue'
	);
	// Completed or archived tasks are not waited on.
	assert.deepEqual(
		blockingPredecessors(
			waitingTask({
				predecessors: [
					predecessor({ status: 'done', is_blocking: false }),
					predecessor({ id: 32, name: 'Old task', archived: 1, is_blocking: false }),
				],
			})
		),
		[]
	);
});

test('waiting-on label covers restricted and count-only tasks', () => {
	assert.equal(
		waitingOnLabel(
			waitingTask({
				predecessors: [],
				blocking_predecessor_count: 1,
				restricted_blocking_predecessor_count: 1,
			})
		),
		'Waiting on a task you cannot see'
	);
	assert.equal(hiddenWaitingText(3), '3 tasks you cannot see');
	assert.equal(
		waitingOnLabel(
			waitingTask({
				blocking_predecessor_count: 3,
				restricted_blocking_predecessor_count: 2,
				predecessors: [predecessor()],
			})
		),
		'Waiting on Collect community stories, 2 tasks you cannot see'
	);
	// Project-flow tasks carry counts but no readable names.
	assert.equal(
		waitingOnLabel({ status: 'pending', is_blocked: true, blocking_predecessor_count: 1 }),
		'Waiting on another task'
	);
	assert.equal(
		waitingOnLabel({ status: 'pending', is_blocked: 1, blocking_predecessor_count: 2 }),
		'Waiting on 2 other tasks'
	);
});

test('chip text truncates to the first task plus a count of the rest', () => {
	assert.equal(waitingOnChipText(waitingTask()), 'Waiting on Collect community stories');
	assert.equal(
		waitingOnChipText(
			waitingTask({
				blocking_predecessor_count: 2,
				predecessors: [
					predecessor(),
					predecessor({ id: 31, name: 'Book the venue' }),
				],
			})
		),
		'Waiting on Collect community stories and 1 more'
	);
	assert.equal(
		waitingOnChipText(
			waitingTask({
				predecessors: [],
				restricted_blocking_predecessor_count: 1,
			})
		),
		'Waiting on a task you cannot see'
	);
	assert.equal(waitingOnChipText(waitingTask(), true), 'Waiting');
});

test('only open waiting tasks are waiting; done and manual states are not', () => {
	assert.equal(isDependencyBlocked(waitingTask()), true);
	assert.equal(isDependencyBlocked(waitingTask({ status: 'done' })), false);
	assert.equal(isDependencyBlocked(waitingTask({ is_blocked: false })), false);
	assert.equal(isDependencyBlocked(waitingTask({ is_blocked: '0' })), false);
	assert.equal(isDependencyBlocked(null), false);
});

test('status wording matches the automatic start on completion', () => {
	const today = '2026-12-12';
	assert.match(
		waitingStatusText(waitingTask({ status: 'pending' }), today),
		/last of these tasks is completed, this task starts automatically because it is pending/
	);
	assert.match(
		waitingStatusText(waitingTask({ status: 'deferred' }), today),
		/stops waiting\. Its status stays as it is/
	);
	// A pending task with a future start date is deferred by the cascade.
	assert.match(
		waitingStatusText(
			waitingTask({ status: 'pending', start_date: '2027-01-05' }),
			today
		),
		/future start date, it does not start yet/
	);
});

test('provisional dates are used only where the task has no date of its own', () => {
	assert.deepEqual(provisionalStartDate(waitingTask()), {
		date: '2026-12-20',
		provisional: true,
	});
	assert.deepEqual(provisionalStartDate(waitingTask({ start_date: '2026-12-01' })), {
		date: '2026-12-01',
		provisional: false,
	});
	assert.equal(
		provisionalStartDate(waitingTask({ provisional_start_date: null })),
		null
	);
	assert.deepEqual(provisionalDeadlineDate(waitingTask()), {
		date: '2026-12-23',
		provisional: true,
	});
	assert.deepEqual(
		provisionalDeadlineDate(waitingTask({ deadline: '2026-12-30' })),
		{ date: '2026-12-30', provisional: false }
	);
});

test('provisional explanation names who the date is planned from', () => {
	assert.equal(
		provisionalExplanation(waitingTask()),
		'Planned from when Collect community stories is due.'
	);
	assert.equal(
		provisionalExplanation(
			waitingTask({
				predecessors: [
					predecessor(),
					predecessor({ id: 31, name: 'Book the venue' }),
				],
				blocking_predecessor_count: 2,
			})
		),
		'Planned from when Collect community stories, Book the venue are due.'
	);
});

test('form defaults and payload never carry provisional dates back', () => {
	const task = waitingTask({
		predecessor_ids: [30],
		assigned_user_ids: [],
		supervisor_user_ids: [],
	});
	const defaults = createTaskFormDefaults({
		task,
		boardName: 'group_delivery',
	});
	assert.equal('provisional_start_date' in defaults, false);
	assert.equal('provisional_deadline' in defaults, false);

	const payload = buildTaskPayload(
		{
			...defaults,
			provisional_start_date: '2026-12-20',
			provisional_deadline: '2026-12-23',
		},
		{
			boardName: 'group_delivery',
			isUserBoard: false,
			isEdit: true,
			task: { board_name: 'group_delivery' },
		}
	);
	assert.equal('provisional_start_date' in payload, false);
	assert.equal('provisional_deadline' in payload, false);
});
