import React from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider, useQuery } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { CompletionProvider } from '../../src/context/CompletionContext';
import { ConfirmProvider, ToastProvider } from '../../src/components/ui';
import { DEFAULT_TASK_STATUSES } from '../../src/hooks/useTaskStatuses';
import { queryKeys } from '../../src/query/queryKeys';
import { useBoardController } from '../../src/hooks/useBoardController';
import StatusBadge from '../../src/components/StatusBadge';
import TaskChecklist from '../../src/components/task-detail/TaskChecklist';
import ProjectsView from '../../src/components/ProjectsView';
import CategoryManager from '../../src/components/CategoryManager';
import KanbanView from '../../src/components/KanbanView';
import '../../assets/scss/main.scss';

const copy = (value) => JSON.parse(JSON.stringify(value));
const delay = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

const STATUSES = [
	...copy(DEFAULT_TASK_STATUSES),
	{ key: 'old-review', label: 'Old review', color: '#64748b', is_active: false, is_system: false, version: 3 },
];

let tasks = [
	{ id: 11, name: 'Delete this task', status: 'pending', board_name: 'fixture', archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
	{ id: 12, name: 'Archive this task', status: 'pending', board_name: 'fixture', archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
	{ id: 13, name: 'Restore this task', status: 'pending', board_name: 'fixture', archived: 1, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
	{ id: 21, name: 'Checklist task', status: 'pending', board_name: 'fixture', archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [
		{ id: 'k1', text: 'First step', checked: false },
		{ id: 'k2', text: 'Second step', checked: false },
	], checklist_version: 1, can_edit: true, can_edit_checklist: true },
	{ id: 31, name: 'Drag me', status: 'pending', board_name: 'fixture', archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
	{ id: 32, name: 'Finished task', status: 'done', board_name: 'fixture', archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
	{ id: 33, name: 'Old task', status: 'old-review', board_name: 'fixture', archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
	{ id: 34, name: 'Bystander task', status: 'in-progress', board_name: 'fixture', archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
	{ id: 35, name: 'Subtask of checklist task', status: 'pending', board_name: 'fixture', archived: 0, parent_task_id: 21, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
	{ id: 36, name: 'Finished subtask', status: 'done', board_name: 'fixture', archived: 0, parent_task_id: 21, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
];
let projects = [
	{ id: 7, name: 'Village fete', board_name: 'fixture', description: 'Annual fete', tasks: [] },
];
let categories = [
	{ id: 1, name: 'Events' },
	{ id: 2, name: 'Research' },
];
const requests = [];
const findTask = (id) => tasks.find((task) => Number(task.id) === Number(id));

const apiClient = {
	get: async (path) => {
		await delay(20);
		if (path === 'boards/fixture/statuses') return { statuses: copy(STATUSES), can_manage: true };
		if (path === 'boards/fixture/tasks') return { tasks: copy(tasks) };
		if (path === 'boards/fixture/projects') return { projects: copy(projects) };
		if (path === 'boards/fixture/categories') return { categories: copy(categories) };
		const taskMatch = path.match(/^tasks\/(\d+)$/);
		if (taskMatch) return { task: copy(findTask(taskMatch[1])) };
		const openWorkMatch = path.match(/^tasks\/(\d+)\/completion-open-work$/);
		if (openWorkMatch) {
			const task = findTask(openWorkMatch[1]);
			const open_subtasks = tasks.filter((candidate) => Number(candidate.parent_task_id) === Number(task.id) && candidate.status !== 'done' && !candidate.archived).map((candidate) => ({ id: candidate.id, name: candidate.name, status: candidate.status }));
			const unchecked_checklist_items = (task.checklist || []).filter((item) => !item.checked).map((item) => ({ id: item.id, text: item.text }));
			return { open_subtasks, open_subtask_count: open_subtasks.length, unchecked_checklist_items, unchecked_checklist_count: unchecked_checklist_items.length };
		}
		if (path.match(/^tasks\/(\d+)\/work$/)) return { my_time: { specific_seconds: 1800, resolution: null }, can_complete_without_personal_time: false };
		if (path === 'users/me/boards') return { boards: [{ id: 'fixture', name: 'Fixture board', display_name: 'Fixture board', kind: 'board' }] };
		throw new Error(`Unexpected GET: ${path}`);
	},
	post: async (path, body = {}) => {
		await delay(25);
		requests.push({ path, body: copy(body) });
		const completeMatch = path.match(/^tasks\/(\d+)\/complete$/);
		if (completeMatch) { const task = findTask(completeMatch[1]); task.status = 'done'; return { task: copy(task) }; }
		const reopenMatch = path.match(/^tasks\/(\d+)\/reopen$/);
		if (reopenMatch) {
			if (!body.reason) throw Object.assign(new Error('Explain why the completed task is being reopened.'), { status: 422 });
			const task = findTask(reopenMatch[1]); task.status = body.status; return { task: copy(task) };
		}
		const checklistMatch = path.match(/^tasks\/(\d+)\/checklist$/);
		if (checklistMatch) {
			const task = findTask(checklistMatch[1]);
			if (body.expected_version !== task.checklist_version) throw Object.assign(new Error('Checklist conflict'), { status: 409 });
			task.checklist = copy(body.items);
			task.checklist_version += 1;
			return { checklist: copy(task.checklist), checklist_version: task.checklist_version, checklist_total: task.checklist.length, checklist_checked: task.checklist.filter((item) => item.checked).length, can_edit_checklist: true };
		}
		const taskMatch = path.match(/^tasks\/(\d+)$/);
		if (taskMatch) {
			const task = findTask(taskMatch[1]);
			for (const [key, value] of Object.entries(body)) task[key] = value;
			return { task: copy(task) };
		}
		throw new Error(`Unexpected POST: ${path}`);
	},
	put: async () => ({}),
	delete: async (path) => {
		await delay(25);
		requests.push({ path, body: null });
		const taskMatch = path.match(/^tasks\/(\d+)$/);
		if (taskMatch) { tasks = tasks.filter((task) => Number(task.id) !== Number(taskMatch[1])); return {}; }
		const projectMatch = path.match(/^projects\/(\d+)$/);
		if (projectMatch) { projects = projects.filter((project) => Number(project.id) !== Number(projectMatch[1])); return {}; }
		const categoryMatch = path.match(/^categories\/(\d+)$/);
		if (categoryMatch) { categories = categories.filter((category) => Number(category.id) !== Number(categoryMatch[1])); return {}; }
		throw new Error(`Unexpected DELETE: ${path}`);
	},
};

window.confirmationFixture = {
	getTasks: () => copy(tasks),
	getTask: (id) => { const task = findTask(id); return task ? copy(task) : undefined; },
	getProjects: () => copy(projects),
	getCategories: () => copy(categories),
	requests,
};

const config = { apiClient, boardName: 'fixture', currentUser: { id: 8, name: 'Fixture member' }, features: { workLog: true } };
const noop = () => {};

const ControllerHarness = () => {
	const controller = useBoardController();
	const task = (id) => tasks.find((candidate) => candidate.id === id);
	return (
		<div ref={controller.containerRef}>
			<h2>Board actions</h2>
			<div>
				<button type="button" onClick={() => { void controller.handleTaskAction('archive', task(12)); }}>Archive task</button>{' '}
				<button type="button" onClick={() => { void controller.handleTaskAction('unarchive', task(13)); }}>Unarchive task</button>{' '}
				<button type="button" onClick={() => { void controller.handleTaskAction('delete', task(11)); }}>Delete task</button>
			</div>
		</div>
	);
};

const StatusAndChecklist = () => {
	const { data } = useQuery({ queryKey: queryKeys.task(21), queryFn: async () => (await apiClient.get('tasks/21')).task });
	if (!data) return <p>Loading task…</p>;
	return (
		<section aria-label="Status and checklist">
			<h2>Status and checklist</h2>
			<p>Status: <StatusBadge task={data} /></p>
			<TaskChecklist task={data} />
		</section>
	);
};

const KanbanSection = () => {
	const { data } = useQuery({ queryKey: queryKeys.tasks.board('fixture'), queryFn: async () => (await apiClient.get('boards/fixture/tasks')).tasks });
	// Done starts empty so drops resolve to the column, not a card in it.
	const kanbanTasks = (data || []).filter((task) => [31, 33, 34].includes(task.id));
	return (
		<section aria-label="Kanban">
			<h2>Kanban</h2>
			<KanbanView tasks={kanbanTasks} onTaskAction={noop} />
		</section>
	);
};

const Fixture = () => (
	<main className="pandat69-root pandat69-container" data-pandatask-container-mode="wide">
		<h1>Confirmation fixture</h1>
		<section aria-label="Board actions section">
			<ControllerHarness />
		</section>
		<StatusAndChecklist />
		<section aria-label="Projects">
			<h2>Projects</h2>
			<ProjectsView
				onEditProject={noop}
				onAddNote={noop}
				onTaskAction={noop}
				privateOnly={false}
				selectedProjectId="all"
				onSelectProject={noop}
				currentProjectView="list"
				onProjectViewChange={noop}
			/>
		</section>
		<section aria-label="Categories">
			<h2>Categories</h2>
			<CategoryManager />
		</section>
		<KanbanSection />
	</main>
);

const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, refetchOnWindowFocus: false }, mutations: { retry: false } } });

createRoot(document.getElementById('root')).render(
	<ConfigProvider config={config}>
		<QueryClientProvider client={queryClient}>
			<ToastProvider>
				<ConfirmProvider>
					<CompletionProvider>
						<Fixture />
					</CompletionProvider>
				</ConfirmProvider>
			</ToastProvider>
		</QueryClientProvider>
	</ConfigProvider>,
);
