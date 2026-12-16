import React from 'react';
import { createRoot } from 'react-dom/client';
import TaskBoard from '../../src/components/TaskBoard';
import '../../assets/scss/main.scss';

const copy = (value) => JSON.parse(JSON.stringify(value));

// Project rows before their task summaries and counts are derived
// from the fixture tasks below, as the server derives them (I-14):
// own tasks that are not archived, split into open and done.
const projectRows = [
	{
		id: 4,
		name: 'Another test',
		board_name: 'fixture',
		board_scope: 'group',
		board_display_name: 'Fixture board',
		parent_project_id: null,
		deadline: null,
	},
	{
		id: 5,
		name: 'Community news',
		board_name: 'fixture',
		board_scope: 'group',
		board_display_name: 'Fixture board',
		parent_project_id: null,
		deadline: null,
		description: 'Stories and notices for the community.',
	},
];

const baseTask = {
	board_name: 'fixture',
	board_display_name: 'Fixture board',
	status: 'pending',
	priority: 3,
	assigned_users: [],
	assigned_user_ids: [],
	creator_id: 8,
	supervisor_users: [],
	deadline: null,
	start_date: null,
	parent_task_id: 0,
	archived: 0,
	is_blocked: false,
	blocking_predecessor_count: 0,
	predecessors: [],
	checklist: [],
	can_edit: true,
	category_id: null,
	category_name: null,
};

const tasks = [
	{
		...baseTask,
		id: 201,
		name: 'Collect community stories',
		project_id: 4,
		project_name: 'Another test',
		assigned_user_ids: [8],
		created_at: '2026-12-01T09:00:00',
	},
	{
		...baseTask,
		id: 202,
		name: 'Book the venue hall',
		project_id: 4,
		project_name: 'Another test',
		created_at: '2026-12-02T09:00:00',
	},
	{
		...baseTask,
		id: 203,
		name: 'Draft the agenda',
		status: 'in-progress',
		project_id: null,
		project_name: null,
		assigned_user_ids: [8],
		created_at: '2026-12-03T09:00:00',
	},
	{
		...baseTask,
		id: 204,
		name: 'Send thank-you notes',
		status: 'done',
		project_id: 5,
		project_name: 'Community news',
		assigned_user_ids: [8],
		created_at: '2026-12-04T09:00:00',
	},
	{
		...baseTask,
		id: 205,
		name: 'Prepare the venue visit',
		project_id: 4,
		project_name: 'Another test',
		created_at: '2026-12-05T09:00:00',
	},
	{
		...baseTask,
		id: 206,
		name: 'Order the venue keys',
		project_id: 4,
		project_name: 'Another test',
		parent_task_id: 205,
		assigned_user_ids: [8],
		is_blocked: true,
		blocking_predecessor_count: 1,
		created_at: '2026-12-06T09:00:00',
	},
	{
		...baseTask,
		id: 207,
		name: 'Choose the menu',
		project_id: 4,
		project_name: 'Another test',
		parent_task_id: 205,
		created_at: '2026-12-07T09:00:00',
	},
	{
		...baseTask,
		id: 208,
		name: 'File the annual return',
		status: 'done',
		project_id: 5,
		project_name: 'Community news',
		created_at: '2026-12-08T09:00:00',
	},
	{
		...baseTask,
		id: 209,
		name: 'Gather the receipts',
		project_id: 5,
		project_name: 'Community news',
		parent_task_id: 208,
		created_at: '2026-12-09T09:00:00',
	},
];

// The server project payload shape (I-14): open own-task summaries
// plus task_counts splitting own, not archived tasks into open and
// done. Project 5 has one open and two done tasks in this fixture.
const ownTasks = (projectId) =>
	tasks.filter((task) => task.project_id === projectId && task.archived !== 1);

const taskCountsFor = (projectId) => {
	const own = ownTasks(projectId);
	const done = own.filter((task) => task.status === 'done').length;
	return { open: own.length - done, done, total: own.length };
};

const projects = projectRows.map((project) => ({
	...project,
	tasks: ownTasks(project.id)
		.filter((task) => task.status !== 'done')
		.map((task) => ({
			id: task.id,
			name: task.name,
			status: task.status,
			start_date: task.start_date,
			deadline: task.deadline,
			priority: task.priority,
			parent_task_id: task.parent_task_id || null,
		})),
	task_counts: taskCountsFor(project.id),
}));

// The workspace payload shape: every own task as a node, with the
// same open and done split in counts.
const workspaceFor = (projectId) => {
	const project = projectRows.find((entry) => entry.id === projectId) || projectRows[0];
	const own = ownTasks(project.id);
	return {
		project: copy(project),
		counts: {
			native: own.length,
			external: 0,
			restricted: 0,
			...taskCountsFor(project.id),
		},
		tasks: own.map((task) => ({
			workspace_key: `task-${task.id}`,
			task_id: task.id,
			name: task.name,
			status: task.status,
			origin: 'native',
			restricted: false,
			visible_in_visuals: true,
			parent_workspace_key: task.parent_task_id ? `task-${task.parent_task_id}` : null,
			predecessor_keys: [],
			relation_types: [],
			is_blocked: Boolean(task.is_blocked),
			start_date: task.start_date,
			deadline: task.deadline,
			priority: task.priority,
			board_name: task.board_name,
			board_display_name: task.board_display_name,
			project_id: task.project_id,
			project_name: task.project_name,
			checklist: task.checklist || [],
			checklist_total: 0,
			checklist_checked: 0,
		})),
		references: [],
		dependencies: [],
	};
};

// Mimics the server narrowing the real board applies through useTasks, so
// the fixture list changes when a filter changes, as production does.
const queryTasks = (params) => {
	let list = copy(tasks);
	if (params.get('archived') === '1') {
		list = list.filter((task) => task.archived === 1);
	} else {
		list = list.filter((task) => task.archived !== 1);
	}
	const status = params.get('status_filter');
	if (status === 'open') {
		list = list.filter((task) => task.status !== 'done');
	} else if (status) {
		list = list.filter((task) => task.status === status);
	}
	const project = params.get('project_filter');
	if (project === 'none') {
		list = list.filter((task) => !task.project_id);
	} else if (project && project !== 'all') {
		list = list.filter((task) => String(task.project_id) === String(project));
	}
	if (params.get('assigned_to_me') === 'true' || params.get('private_only') === 'true') {
		list = list.filter((task) => task.assigned_user_ids.includes(8));
	}
	const search = (params.get('search') || '').toLowerCase();
	if (search) {
		list = list.filter((task) => task.name.toLowerCase().includes(search));
	}
	const sort = params.get('sort') || 'created_at_desc';
	if (sort === 'name_asc') {
		list.sort((a, b) => a.name.localeCompare(b.name));
	} else if (sort === 'created_at_desc') {
		list.sort((a, b) => String(b.created_at).localeCompare(String(a.created_at)));
	}
	return list;
};

const taskStatuses = [
	{ key: 'pending', label: 'Pending', color: 'var(--pandatask-status-warning)', is_active: true, is_system: true, version: 0 },
	{ key: 'in-progress', label: 'In progress', color: 'var(--pandatask-status-progress)', is_active: true, is_system: true, version: 0 },
	{ key: 'blocked', label: 'Blocked', color: 'var(--pandatask-status-danger)', is_active: true, is_system: true, version: 0 },
	{ key: 'deferred', label: 'Deferred', color: 'var(--pandatask-status-neutral)', is_active: true, is_system: true, version: 0 },
	{ key: 'done', label: 'Done', color: 'var(--pandatask-status-success)', is_active: true, is_system: true, version: 0 },
];

window.__statusReads = 0;

const apiClient = {
	get: async (path, options = {}) => {
		const params = options.params instanceof URLSearchParams
			? options.params
			: new URLSearchParams(options.params || {});
		if (path === 'boards/fixture/tasks') {
			return { tasks: queryTasks(params) };
		}
		if (path === 'boards/fixture/projects') {
			return { projects: copy(projects) };
		}
		if (path === 'boards/fixture/statuses') {
			window.__statusReads += 1;
			return { statuses: copy(taskStatuses), can_manage: false };
		}
		if (path === 'boards/fixture/categories') {
			return { categories: [] };
		}
		if (path.startsWith('projects/') && path.endsWith('/workspace')) {
			const id = Number(path.split('/')[1]);
			return workspaceFor(id);
		}
		if (path === 'users/me/boards') {
			return { boards: [{ id: 'fixture', name: 'Fixture board', display_name: 'Fixture board' }] };
		}
		if (path === 'users') {
			return { users: [] };
		}
		if (path === 'boards/fixture/report') {
			return { tasks_added: [], tasks_completed: [], missed_deadlines: [], tasks_per_person: [] };
		}
		if (path === 'boards/fixture/work-report') {
			return { total_seconds: 0 };
		}
		if (path === 'boards/fixture/notes') {
			return { notes: [] };
		}
		return {};
	},
	post: async () => ({}),
	patch: async () => ({}),
	delete: async () => ({}),
};

createRoot(document.getElementById('root')).render(
	<div>
		<h1>Filters fixture</h1>
		<TaskBoard
			boardName="fixture"
			apiSettings={{ apiClient }}
			currentUser={{ id: 8, name: 'Ada Example' }}
		/>
	</div>
);
