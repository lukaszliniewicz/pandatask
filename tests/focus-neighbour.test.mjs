import assert from 'node:assert/strict';
import { test } from 'node:test';
import { pickNeighbour } from '../src/utils/focusNeighbour.js';

const items = ['a', 'b', 'c', 'd'];

test('pickNeighbour returns the next sibling after a middle removal', () => {
    assert.equal(pickNeighbour(items, 1), 'b');
    assert.equal(pickNeighbour(items, 0), 'a');
});

test('pickNeighbour returns the previous sibling when the last item was removed', () => {
    assert.equal(pickNeighbour(items, 4), 'd');
    assert.equal(pickNeighbour(items, 99), 'd');
});

test('pickNeighbour returns null for an empty list', () => {
    assert.equal(pickNeighbour([], 0), null);
    assert.equal(pickNeighbour(undefined, 2), null);
    assert.equal(pickNeighbour(null, null), null);
});

test('pickNeighbour clamps out-of-range indexes to the nearest item', () => {
    assert.equal(pickNeighbour(items, -3), 'a');
    assert.equal(pickNeighbour(items, Number.NaN), 'a');
    assert.equal(pickNeighbour(items, undefined), 'a');
});

test('pickNeighbour works on array-like lists such as NodeList results', () => {
    const listLike = { 0: 'x', 1: 'y', length: 2 };
    assert.equal(pickNeighbour(listLike, 0), 'x');
    assert.equal(pickNeighbour(listLike, 2), 'y');
});
