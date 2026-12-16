import test from 'node:test';
import assert from 'node:assert/strict';
import { isDependencyBlocked, waitingOnLabel } from '../src/taskDependencyModel.mjs';
import {
	buildTaskListHierarchy,
	countTaskTree,
	groupTaskRoots,
	subtaskDropError,
	subtaskDropFailureMessage,
	withAncestorContext,
} from '../src/taskListModel.mjs';

const tasks = [
	{
		id: 1,
		name: 'Project B parent',
		project_id: 20,
		project_name: 'Project B',
		board_name: 'group_10',
		board_display_name: 'Example Group',
	},
	{
		id: 2,
		name: 'Project B child',
		parent_task_id: 1,
		project_id: 20,
		project_name: 'Project B',
		board_name: 'group_10',
		board_display_name: 'Example Group',
	},
	{
		id: 3,
		name: 'Project A task',
		project_id: 10,
		project_name: 'Project A',
		board_name: 'group_10',
		board_display_name: 'Example Group',
	},
	{
		id: 4,
		name: 'Unassigned task',
		board_name: 'group_10',
		board_display_name: 'Example Group',
	},
];

test('task list hierarchy preserves children and project groups in source order', () => {
	const roots = buildTaskListHierarchy(tasks);
	const contexts = groupTaskRoots(roots);

	assert.deepEqual(
		roots.map((task) => task.id),
		[1, 3, 4]
	);
	assert.deepEqual(
		roots[0].children.map((task) => task.id),
		[2]
	);
	assert.deepEqual(
		contexts[0].projects.map((project) => project.label),
		['Project B', 'Project A', 'No project']
	);
	assert.equal(countTaskTree(contexts[0].projects[0].tasks), 2);
});

test('project grouping can be disabled without removing personal board headings', () => {
	const roots = buildTaskListHierarchy([
		{ ...tasks[0], assigned_user_ids: [7] },
		{ ...tasks[2], id: 5, creator_id: 7, assigned_user_ids: [] },
	]);
	const contexts = groupTaskRoots(roots, {
		isUserBoard: true,
		currentUserId: 7,
		groupByProject: false,
	});

	assert.deepEqual(
		contexts.map((context) => context.label),
		['Example Group', 'Added by me']
	);
	assert.ok(contexts.every((context) => context.projects.length === 1));
	assert.ok(contexts.every((context) => context.projects[0].label === ''));
});

test('legacy cyclic tasks remain reachable in the list model', () => {
	const roots = buildTaskListHierarchy([
		{ id: 8, parent_task_id: 9 },
		{ id: 9, parent_task_id: 8 },
	]);

	assert.deepEqual(
		roots.map((task) => task.id),
		[8, 9]
	);
});

test('dependency filtering preserves chosen states and excludes manual or completed blocking', () => {
	const tasks = [
		{ id: 1, status: 'in-progress', is_blocked: true, blocking_predecessor_count: 2 },
		{ id: 2, status: 'blocked', is_blocked: false },
		{ id: 3, status: 'done', is_blocked: true },
		{ id: 4, status: 'review', is_blocked: '1' },
		{ id: 5, status: 'pending', is_blocked: '0' },
	];
	assert.deepEqual(tasks.filter(isDependencyBlocked).map(task => task.id), [1, 4]);
	assert.equal(tasks[0].status, 'in-progress');
	assert.equal(waitingOnLabel(tasks[0]), 'Waiting on 2 other tasks');
	assert.equal(waitingOnLabel({ blocking_predecessor_count: 1 }), 'Waiting on another task');
});

test('dragging a task onto its own subtask explains why the drop is refused', () => {
	const chain = [
		{ id: 1 },
		{ id: 2, parent_task_id: 1 },
		{ id: 3, parent_task_id: 2 },
	];

	assert.equal(
		subtaskDropError(chain, chain[0], 3),
		'A task cannot be made a subtask of one of its own subtasks.'
	);
	assert.equal(subtaskDropError(chain, chain[0], 1), null);
	assert.equal(subtaskDropError(chain, chain[2], 1), null);
	assert.equal(
		subtaskDropError(chain, { id: 3, parent_task_id: 1 }, 1),
		null
	);
});

test('a failed subtask drop surfaces the server reason or a plain fallback', () => {
	assert.equal(
		subtaskDropFailureMessage(new Error('That board is not writable.')),
		'That board is not writable.'
	);
	assert.equal(
		subtaskDropFailureMessage(null),
		'The task could not be moved. Try again.'
	);
});

test('waiting-on filtering keeps a matching subtask under its parent as context', () => {
	const all = [
		{ id: 10, name: 'Parent' },
		{ id: 11, name: 'Waiting subtask', parent_task_id: 10, is_blocked: true },
		{ id: 12, name: 'Plain sibling', parent_task_id: 10 },
		{ id: 13, name: 'Waiting grandchild', parent_task_id: 11, is_blocked: true },
		{ id: 14, name: 'Unrelated' },
	];
	const kept = withAncestorContext(all, isDependencyBlocked);

	assert.deepEqual(kept.map((task) => task.id), [10, 11, 13]);
	assert.equal(kept[0].isFilterContext, true, 'The non-matching parent is marked as context.');
	assert.equal(kept[1].isFilterContext, undefined, 'Matching tasks stay unmarked.');
	assert.equal(kept[1], all[1], 'Matching tasks are returned unchanged.');

	const roots = buildTaskListHierarchy(kept);
	assert.deepEqual(roots.map((task) => task.id), [10], 'The subtask is not promoted to the top level.');
	assert.deepEqual(roots[0].children.map((task) => task.id), [11]);
	assert.deepEqual(roots[0].children[0].children.map((task) => task.id), [13]);
});

test('ancestor context keeps a whole chain and survives a legacy cycle', () => {
	const chain = withAncestorContext(
		[
			{ id: 20 },
			{ id: 21, parent_task_id: 20 },
			{ id: 22, parent_task_id: 21, is_blocked: true },
		],
		isDependencyBlocked
	);
	assert.deepEqual(chain.map((task) => task.id), [20, 21, 22]);
	assert.deepEqual(chain.filter((task) => task.isFilterContext).map((task) => task.id), [20, 21]);

	const cyclic = withAncestorContext(
		[
			{ id: 30, parent_task_id: 31, is_blocked: true },
			{ id: 31, parent_task_id: 30 },
		],
		isDependencyBlocked
	);
	assert.deepEqual(cyclic.map((task) => task.id), [30, 31]);
});
