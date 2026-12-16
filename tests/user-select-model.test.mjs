import assert from 'node:assert/strict';
import test from 'node:test';
import {
	mergeKnownUsers,
	selectedUsersFromKnown,
} from '../src/userSelectModel.mjs';

test('selected user chips keep their data while the query refetches', () => {
	const luke = { id: 8, name: 'Luke' };
	const alex = { id: 9, name: 'Alex' };

	let known = mergeKnownUsers(new Map(), [luke, alex]);
	assert.deepEqual(selectedUsersFromKnown([8, 9], known, []), [luke, alex]);

	known = mergeKnownUsers(known, undefined);
	assert.deepEqual(selectedUsersFromKnown([8, 9], known, undefined), [
		luke,
		alex,
	]);

	known = mergeKnownUsers(known, []);
	assert.deepEqual(selectedUsersFromKnown([9], known, []), [alex]);
});

test('a fresher user record replaces the retained one', () => {
	const known = mergeKnownUsers(new Map(), [{ id: 8, name: 'Luke' }]);
	const renamed = { id: 8, name: 'Ada Example' };
	const merged = mergeKnownUsers(known, [renamed]);

	assert.deepEqual(selectedUsersFromKnown([8], merged, []), [renamed]);
});

test('no chip is rendered for a selected id with no known record', () => {
	const known = mergeKnownUsers(new Map(), [{ id: 9, name: 'Alex' }]);

	assert.deepEqual(selectedUsersFromKnown([8, 9], known, []), [
		{ id: 9, name: 'Alex' },
	]);
	assert.deepEqual(selectedUsersFromKnown([8], new Map(), null), []);
});

test('chips follow selection order and string ids match numeric records', () => {
	const known = mergeKnownUsers(new Map(), [
		{ id: 8, name: 'Luke' },
		{ id: 9, name: 'Alex' },
	]);

	assert.deepEqual(
		selectedUsersFromKnown(['9', '8'], known, []).map((user) => user.id),
		[9, 8]
	);
});
