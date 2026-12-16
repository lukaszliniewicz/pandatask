import test from 'node:test';
import assert from 'node:assert/strict';
import {
	PRIORITY_LEVELS,
	isPriorityLevelName,
	priorityLevelName,
	priorityValueForLevel,
} from '../src/priorityModel.mjs';

test('stored numbers map to the four named levels', () => {
	assert.equal(priorityLevelName(1), 'Low');
	assert.equal(priorityLevelName(2), 'Low');
	assert.equal(priorityLevelName(3), 'Low');
	assert.equal(priorityLevelName(4), 'Normal');
	assert.equal(priorityLevelName(5), 'Normal');
	assert.equal(priorityLevelName(6), 'Normal');
	assert.equal(priorityLevelName(7), 'High');
	assert.equal(priorityLevelName(8), 'High');
	assert.equal(priorityLevelName(9), 'Urgent');
	assert.equal(priorityLevelName(10), 'Urgent');
});

test('level boundaries fall on the documented sides', () => {
	assert.equal(priorityLevelName(3), 'Low');
	assert.equal(priorityLevelName(4), 'Normal');
	assert.equal(priorityLevelName(6), 'Normal');
	assert.equal(priorityLevelName(7), 'High');
	assert.equal(priorityLevelName(8), 'High');
	assert.equal(priorityLevelName(9), 'Urgent');
});

test('choosing a level writes its representative stored value', () => {
	assert.equal(priorityValueForLevel('Low'), 2);
	assert.equal(priorityValueForLevel('Normal'), 5);
	assert.equal(priorityValueForLevel('High'), 8);
	assert.equal(priorityValueForLevel('Urgent'), 10);
});

test('each level round trips through its representative value', () => {
	for (const level of PRIORITY_LEVELS) {
		assert.equal(priorityLevelName(level.value), level.name);
		assert.equal(priorityValueForLevel(level.name), level.value);
		assert.ok(isPriorityLevelName(level.name));
	}
});

test('missing or unknown input falls back to Normal', () => {
	assert.equal(priorityLevelName(undefined), 'Normal');
	assert.equal(priorityLevelName(null), 'Normal');
	assert.equal(priorityLevelName(''), 'Normal');
	assert.equal(priorityLevelName('high'), 'Normal');
	assert.equal(priorityValueForLevel('high'), 5);
	assert.equal(priorityValueForLevel(undefined), 5);
	assert.equal(isPriorityLevelName('high'), false);
});
