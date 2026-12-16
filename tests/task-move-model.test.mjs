import assert from 'node:assert/strict';
import test from 'node:test';
import {
	buildDestinationOptions,
	getBoardLabel,
	getIncompatibilityList,
	getMoveDisabledReason,
	getPlanFromError,
	moveChangeSummary,
	sentenceFromClauses,
} from '../src/taskMoveModel.mjs';

// Board fixtures mirror API_REFERENCE.md "Get User's Writable Boards":
// { id, name, display_name, kind }, personal first, then groups by name.
const personalBoard = {
	id: 'user_1',
	name: 'My Tasks',
	display_name: 'My Tasks',
	kind: 'personal',
};
const developersBoard = {
	id: 'group_10',
	name: 'Developers',
	display_name: 'Developers',
	kind: 'group',
};
const exampleGroupBoard = {
	id: 'group_12',
	name: 'Example Group',
	display_name: 'Example Group',
	kind: 'group',
};
const gammaBoard = {
	id: 'group_99',
	name: 'Gamma Group',
	display_name: 'Gamma Group',
	kind: 'group',
};
const otherPersonalBoard = {
	id: 'user_8',
	name: "Eight User's tasks",
	display_name: "Eight User's tasks",
	kind: 'personal',
};

// Plan fixtures mirror API_REFERENCE.md "Preview and Move a Task Across
// Boards": incompatibilities keyed by field, each carrying reason, code,
// a plain member-facing message and a severity.
const subtaskBlocker = {
	reason: 'has_descendants',
	code: 'has_descendants',
	message:
		'This task has subtasks. Move or detach the subtasks first, then move this task.',
	severity: 'blocker',
	task_ids: [101],
	action: 'move_or_detach_subtasks_first',
};
const projectBlocker = {
	reason: 'not_on_destination',
	code: 'not_on_destination',
	message:
		'The project this task belongs to is not on the destination board. Clear values that do not exist on the destination, or choose a different destination board.',
	severity: 'blocker',
	value: 3,
};
const projectNote = {
	reason: 'not_on_destination',
	code: 'not_on_destination',
	message:
		'The project this task belongs to is not on the destination board, so it will be removed when the task moves.',
	severity: 'note',
	value: 3,
};

const strictPlan = {
	can_move: false,
	noop: false,
	source_board: 'group_10',
	destination_board: 'group_12',
	mode: 'strict',
	incompatibilities: {
		subtasks: subtaskBlocker,
		project_id: projectBlocker,
	},
	preserved: ['task_id', 'history', 'comments'],
	update: { board_name: 'group_12' },
};

const resetPlan = {
	...strictPlan,
	mode: 'reset_incompatible',
	incompatibilities: {
		subtasks: subtaskBlocker,
		project_id: projectNote,
	},
};

const refusedPlan = {
	can_move: false,
	noop: false,
	source_board: 'group_10',
	destination_board: 'group_99',
	mode: 'strict',
	reason:
		'You are not a member of this group, so you cannot move tasks to its board.',
	incompatibilities: {},
	preserved: ['task_id', 'history', 'comments'],
	update: {},
};

test('board labels come from display_name, never the board slug', () => {
	assert.equal(getBoardLabel(personalBoard), 'My Tasks');
	assert.equal(getBoardLabel(gammaBoard), 'Gamma Group');
	assert.equal(getBoardLabel({ id: 'group_10', name: 'Developers' }), 'Developers');
	assert.equal(getBoardLabel(null), '');
});

test('destinations keep the server order and omit the current board', () => {
	const options = buildDestinationOptions(
		[personalBoard, developersBoard, exampleGroupBoard],
		[],
		'group_10'
	);
	assert.deepEqual(
		options.map((option) => option.label),
		['My Tasks', 'Example Group']
	);
	assert.deepEqual(
		options.map((option) => option.value),
		['user_1', 'group_12']
	);
	assert.equal(options[0].board, personalBoard);
});

test('other boards appear once under a disabled heading, after the member boards', () => {
	const options = buildDestinationOptions(
		[personalBoard, exampleGroupBoard],
		[personalBoard, gammaBoard, otherPersonalBoard],
		'group_10'
	);
	assert.deepEqual(
		options.map((option) => option.label),
		['My Tasks', 'Example Group', 'Other boards', 'Gamma Group', "Eight User's tasks"]
	);
	const heading = options[2];
	assert.equal(heading.disabled, true);
	assert.equal(heading.group, 'heading');
	assert.equal(options[3].board, gammaBoard);
	assert.equal(options[3].group, 'other');
});

test('no other-boards heading without other boards', () => {
	const options = buildDestinationOptions([personalBoard], [], 'group_10');
	assert.deepEqual(
		options.map((option) => option.label),
		['My Tasks']
	);
});

test('incompatibility list exposes only the member message and severity', () => {
	const list = getIncompatibilityList(strictPlan);
	assert.deepEqual(list, [
		{ severity: 'blocker', message: subtaskBlocker.message },
		{ severity: 'blocker', message: projectBlocker.message },
	]);
	for (const entry of list) {
		assert.equal('reason' in entry, false);
		assert.equal('code' in entry, false);
		assert.doesNotMatch(entry.message, /has_descendants|not_on_destination/);
	}
});

test('reset mode turns clearable incompatibilities into notes', () => {
	assert.deepEqual(getIncompatibilityList(resetPlan), [
		{ severity: 'blocker', message: subtaskBlocker.message },
		{ severity: 'note', message: projectNote.message },
	]);
});

test('refused and missing plans have no incompatibilities to list', () => {
	assert.deepEqual(getIncompatibilityList(refusedPlan), []);
	assert.deepEqual(getIncompatibilityList(null), []);
	assert.deepEqual(getIncompatibilityList({}), []);
	assert.deepEqual(
		getIncompatibilityList({
			incompatibilities: { project_id: { reason: 'not_on_destination' } },
		}),
		[]
	);
});

test('a 409 move error carries its plan in the error details', () => {
	const error = Object.assign(
		new Error(
			'The task has board-scoped values that are incompatible with the destination. Review the move preview or use reset_incompatible.'
		),
		{
			status: 409,
			code: 'pandatask_move_incompatible',
			details: { status: 409, plan: strictPlan },
		}
	);
	assert.equal(getPlanFromError(error), strictPlan);
	assert.equal(getPlanFromError(new Error('boom')), null);
	assert.equal(getPlanFromError(null), null);
	assert.equal(
		getPlanFromError({
			response: { data: { data: { plan: resetPlan } } },
		}),
		resetPlan
	);
});

test('the disabled Move button always says why', () => {
	assert.equal(
		getMoveDisabledReason({}),
		'Choose a destination board.'
	);
	assert.equal(
		getMoveDisabledReason({ destinationBoard: exampleGroupBoard }),
		'Checking whether this task can move…'
	);
	assert.equal(
		getMoveDisabledReason({
			destinationBoard: exampleGroupBoard,
			hasError: true,
		}),
		'Could not check this move. See the error above.'
	);
	assert.equal(
		getMoveDisabledReason({
			destinationBoard: exampleGroupBoard,
			plan: strictPlan,
		}),
		'This task cannot move to that board yet.'
	);
	assert.equal(
		getMoveDisabledReason({
			destinationBoard: gammaBoard,
			plan: refusedPlan,
		}),
		'This task cannot move to that board yet.'
	);
	assert.equal(
		getMoveDisabledReason({
			destinationBoard: personalBoard,
			plan: { can_move: true },
		}),
		''
	);
	assert.equal(
		getMoveDisabledReason({
			destinationBoard: personalBoard,
			plan: { can_move: true },
			isMoving: true,
		}),
		''
	);
});

// The plan shape matches TaskMoveService::buildPlan (tests/task-move-boards.php
// checks the server side): incompatibilities keyed by field with a severity,
// and changes.owner_added / changes.inbox_cleared booleans.
test( 'a move that changed nothing besides the board has no summary, so it keeps Undo', () => {
	assert.deepEqual( moveChangeSummary( { mode: 'strict', incompatibilities: {}, changes: { owner_added: false, inbox_cleared: false } } ), [] );
	assert.deepEqual( moveChangeSummary( { mode: 'reset_incompatible', incompatibilities: {} } ), [] );
	assert.equal( sentenceFromClauses( [] ), '' );
} );

test( 'a move that reset values or added the owner says what changed, without codes', () => {
	const clauses = moveChangeSummary( {
		mode: 'reset_incompatible',
		incompatibilities: {
			status: { code: 'not_on_destination', severity: 'note', message: 'This status is not used on the destination board, so it will be reset to Pending.' },
			assigned_persons: { code: 'user_not_allowed_on_destination', severity: 'note', values: [ 8 ] },
		},
		changes: { owner_added: true, inbox_cleared: true },
	} );
	assert.equal( clauses.length, 4 );
	const sentence = sentenceFromClauses( clauses );
	assert.equal( sentence, 'Its status was reset to Pending, people who cannot be assigned there were removed, the board’s owner was added to the people assigned and it left the inbox.' );
	assert.doesNotMatch( sentence, /_/ );
} );

test( 'a blocker never counts as a change: the move did not happen with it', () => {
	assert.deepEqual( moveChangeSummary( { incompatibilities: { subtasks: { severity: 'blocker' } } } ), [] );
} );
