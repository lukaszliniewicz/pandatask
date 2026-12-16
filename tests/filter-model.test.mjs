import assert from 'node:assert/strict';
import test from 'node:test';
import {
	DEFAULT_FILTERS,
	countNonDefaultFilters,
	differsFromDefaults,
	getActiveFilterChips,
} from '../src/filterModel.mjs';

const statusOptions = [
	{ value: 'open', label: 'Open tasks' },
	{ value: '', label: 'All states' },
	{ value: 'pending', label: 'Pending' },
	{ value: 'done', label: 'Done (archived)' },
];

test('the default board shows only the Open tasks chip and counts nothing active', () => {
	const chips = getActiveFilterChips({ ...DEFAULT_FILTERS }, { statusOptions });
	assert.deepEqual(chips.map((chip) => chip.label), ['Open tasks']);
	assert.equal(chips[0].filterKey, 'status');
	assert.equal(chips[0].filterValue, '', 'Removing Open tasks shows all states.');
	assert.equal(countNonDefaultFilters({ ...DEFAULT_FILTERS }), 0);
	assert.equal(differsFromDefaults({ ...DEFAULT_FILTERS }), false);
});

test('all states has no status chip because it does not narrow the list', () => {
	const filters = { ...DEFAULT_FILTERS, status: '' };
	assert.deepEqual(getActiveFilterChips(filters, { statusOptions }), []);
	assert.equal(countNonDefaultFilters(filters), 1, 'All states still differs from the default.');
	assert.equal(differsFromDefaults(filters), true);
});

test('every narrowing filter gets a chip that removes exactly that filter', () => {
	const filters = {
		...DEFAULT_FILTERS,
		status: 'pending',
		project: 4,
		search: 'venue',
		dependencyBlockedOnly: true,
		onlyMyTasks: true,
	};
	const chips = getActiveFilterChips(filters, {
		statusOptions,
		projectName: 'Another test',
	});
	assert.deepEqual(
		chips.map((chip) => [chip.id, chip.label, chip.filterValue]),
		[
			['status', 'Pending', ''],
			['project', 'Project: Another test', 'all'],
			['search', 'Search: “venue”', ''],
			['dependencyBlockedOnly', 'Waiting on another task', false],
			['onlyMyTasks', 'Mine only', false],
		]
	);
	assert.equal(countNonDefaultFilters(filters), 5);
});

test('no project and a personal board keep their own chip wording', () => {
	const noProject = getActiveFilterChips(
		{ ...DEFAULT_FILTERS, project: 'none' },
		{ statusOptions }
	);
	assert.equal(noProject.find((chip) => chip.id === 'project').label, 'No project');

	const privateOnly = getActiveFilterChips(
		{ ...DEFAULT_FILTERS, onlyMyTasks: true },
		{ statusOptions, isUserBoard: true }
	);
	assert.equal(privateOnly.find((chip) => chip.id === 'onlyMyTasks').label, 'Private only');
});

test('a hidden status filter (Kanban and Gantt) shows no status chip', () => {
	const chips = getActiveFilterChips(
		{ ...DEFAULT_FILTERS, status: 'pending' },
		{ statusOptions, hideStatusFilter: true }
	);
	assert.deepEqual(chips, []);
});

test('sort alone differs from the defaults but is not a filter chip or count', () => {
	const filters = { ...DEFAULT_FILTERS, sort: 'name_asc' };
	assert.equal(differsFromDefaults(filters), true);
	assert.equal(countNonDefaultFilters(filters), 0);
	assert.deepEqual(
		getActiveFilterChips(filters, { statusOptions }).map((chip) => chip.id),
		['status']
	);
});

test('an archived status label loses its suffix on the chip', () => {
	const chips = getActiveFilterChips(
		{ ...DEFAULT_FILTERS, status: 'done' },
		{ statusOptions }
	);
	assert.equal(chips[0].label, 'Done');
});
