import assert from 'node:assert/strict';
import test from 'node:test';
import { formatProjectTaskCounts, projectHierarchyRows, projectParentOptions, projectTaskCounts } from '../src/projectHierarchyModel.mjs';

const projects = [
 { id: 3, name: 'Design', parent_project_id: 2, board_name: 'group_1' },
 { id: 1, name: 'Programme', parent_project_id: null, board_name: 'group_1' },
 { id: 4, name: 'Private', parent_project_id: null, board_name: 'user_1' },
 { id: 2, name: 'Website', parent_project_id: 1, board_name: 'group_1' },
];
test('orders arbitrarily nested projects with full paths and immediate children', () => {
 const rows = projectHierarchyRows(projects);
 assert.deepEqual(rows.map(({ project }) => project.id), [4, 1, 2, 3]);
 assert.equal(rows[3].path, 'Programme / Website / Design');
 assert.deepEqual(rows[1].children.map(p => p.id), [2]);
 assert.equal(rows[3].depth, 2);
});
test('parent options exclude self, descendants and different boards', () => {
 assert.deepEqual(projectParentOptions(projects, 'group_1', 2).map(r => r.project.id), [1]);
 assert.deepEqual(projectParentOptions(projects, 'group_1', 1), []);
 assert.equal(projectParentOptions(projects, 'group_1', null).length, 3);
});
test('missing parents and cross-board edges cannot hide or merge visible projects', () => {
 const rows = projectHierarchyRows([{id: 1, name: 'A', board_name:'a', parent_project_id: 99}, {id:2, name:'B', board_name:'b', parent_project_id:1}]);
 assert.deepEqual(rows.map(r => r.depth), [0, 0]);
});
test('task counts prefer the server split and format one shared label (I-14)', () => {
 const counted = { task_counts: { open: 5, done: 2, total: 7 }, tasks: [{ status: 'pending' }] };
 assert.deepEqual(projectTaskCounts(counted), { open: 5, done: 2 });
 assert.equal(formatProjectTaskCounts(projectTaskCounts(counted)), '5 open tasks, 2 done');
 assert.equal(formatProjectTaskCounts({ open: 1, done: 0 }), '1 open task, 0 done');
 assert.equal(formatProjectTaskCounts(null), '0 open tasks, 0 done');
 // Older payloads carry open summaries only; done tasks present in
 // the summaries still count as done.
 const legacy = { tasks: [{ status: 'pending' }, { status: 'done' }] };
 assert.deepEqual(projectTaskCounts(legacy), { open: 1, done: 1 });
 assert.deepEqual(projectTaskCounts({}), { open: 0, done: 0 });
 assert.deepEqual(projectTaskCounts(null), { open: 0, done: 0 });
});
test('corrupt cycles remain discoverable and terminate', () => {
 const rows = projectHierarchyRows([{id:1,name:'A',board_name:'a',parent_project_id:2},{id:2,name:'B',board_name:'a',parent_project_id:1}]);
 assert.equal(rows.length, 2);
 assert.equal(new Set(rows.map(r => r.project.id)).size, 2);
});
