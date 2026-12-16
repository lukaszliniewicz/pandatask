import React from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider, useQuery } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { CompletionProvider } from '../../src/context/CompletionContext';
import { ConfirmProvider, ToastProvider } from '../../src/components/ui';
import { DEFAULT_TASK_STATUSES } from '../../src/hooks/useTaskStatuses';
import { queryKeys } from '../../src/query/queryKeys';
import CompactListView from '../../src/components/CompactListView';
import TaskList from '../../src/components/TaskList';
import KanbanView from '../../src/components/KanbanView';
import TaskDetail from '../../src/components/TaskDetail';
import BugTracker from '../../src/components/BugTracker';
import '../../assets/scss/main.scss';

// One task-actions model fixture (I-05): the same tasks in Compact, List and
// Kanban, plus the task detail header, so a browser test can compare the
// menu in every view for an open, a done and an archived task.
const copy = (value) => JSON.parse(JSON.stringify(value));
const delay = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

let tasks = [
	{ id: 1, name: 'Prepare the newsletter', status: 'pending', board_name: 'fixture', board_display_name: 'Fixture board', priority: 9, deadline: '2025-07-29', archived: 0, parent_task_id: 0, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true, can_edit_checklist: true, comments: [], predecessors: [], description: '', project_name: 'Newsletter' },
	{ id: 2, name: 'Book the village hall', status: 'in-progress', board_name: 'fixture', board_display_name: 'Fixture board', priority: 5, deadline: '2027-01-15', archived: 0, parent_task_id: 0, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true, can_edit_checklist: true, comments: [], predecessors: [], description: '<p>Hall hire details.</p>', has_description: true, project_name: 'Events' },
	{ id: 3, name: 'Review the budget', status: 'done', board_name: 'fixture', board_display_name: 'Fixture board', priority: 8, deadline: '2027-01-20', archived: 0, parent_task_id: 0, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true, can_edit_checklist: true, comments: [], predecessors: [], description: '', project_name: 'Finance' },
	{ id: 4, name: 'Archived circular', status: 'pending', board_name: 'fixture', board_display_name: 'Fixture board', priority: 2, archived: 1, parent_task_id: 0, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true, can_edit_checklist: true, comments: [], predecessors: [], description: '' },
	{ id: 5, name: 'File the paperwork', status: 'pending', board_name: 'fixture', board_display_name: 'Fixture board', priority: 3, archived: 0, parent_task_id: 0, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true, can_edit_checklist: true, comments: [], predecessors: [], description: '' },
	{ id: 6, name: 'Visit the other board task', status: 'pending', board_name: 'other', board_display_name: 'Other board', priority: 5, deadline: '2027-02-01', archived: 0, parent_task_id: 0, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true, can_edit_checklist: true, comments: [], predecessors: [], description: '' },
	{ id: 7, name: 'Shared paperwork', status: 'pending', board_name: 'fixture', board_display_name: 'Fixture board', priority: 5, archived: 0, parent_task_id: 0, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true, can_delete: false, can_edit_checklist: true, comments: [], predecessors: [], description: '' },
	{ id: 8, name: 'Read only circular', status: 'pending', board_name: 'fixture', board_display_name: 'Fixture board', priority: 3, deadline: '2027-03-01', archived: 0, parent_task_id: 0, assigned_users: [], checklist: [], checklist_version: 1, can_edit: false, can_delete: false, can_edit_checklist: false, comments: [], predecessors: [], description: '' },
	{ id: 9, name: 'Board does not load', status: 'pending', board_name: 'fixture', board_display_name: 'Fixture board', priority: 5, task_type: 'bug', archived: 0, parent_task_id: 0, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true, can_delete: true, can_edit_checklist: true, comments: [], predecessors: [], description: '<p>Details.</p>' },
];

const findTask = (id) => tasks.find((task) => Number(task.id) === Number(id));
const requests = [];
const actions = [];

const apiClient = {
	get: async (path, options) => {
		await delay(10);
		if (path === 'boards/fixture/statuses' || path === 'boards/other/statuses') return { statuses: copy(DEFAULT_TASK_STATUSES), can_manage: true };
		if (path === 'boards/fixture/tasks' && options?.params?.get('task_type_filter') === 'bug') return { tasks: copy(tasks.filter((task) => task.task_type === 'bug')) };
		if (path === 'boards/fixture/tasks' || path === 'boards/other/tasks') return { tasks: copy(tasks) };
		if (path === 'boards/fixture/categories') return { categories: [] };
		if (path === 'boards/fixture/projects') return { projects: [] };
		if (path === 'users') return { users: [] };
		if (path === 'users/me/boards') return { boards: [
			{ id: 'fixture', name: 'Fixture board', display_name: 'Fixture board', kind: 'board' },
			{ id: 'other', name: 'Other board', display_name: 'Other board', kind: 'board' },
		] };
		if (path.startsWith('notes')) return { notes: [], pagination: { has_more: false, next_offset: null } };
		const privateNote = path.match(/^tasks\/(\d+)\/private-note$/);
		if (privateNote) return { private_note: { task_id: Number(privateNote[1]), owner_user_id: 8, content: '', content_rendered: '', version: 1, share_with_assignees: false, share_with_supervisors: false }, can_edit: true, history: [] };
		const work = path.match(/^tasks\/(\d+)\/work$/);
		if (work) return { my_time: { specific_seconds: 0, resolution: null }, can_complete_without_personal_time: false };
		const followUps = path.match(/^tasks\/(\d+)\/follow-ups$/);
		if (followUps) return { tasks: [] };
		const history = path.match(/^tasks\/(\d+)\/history$/);
		if (history) return { history: [] };
		const taskMatch = path.match(/^tasks\/(\d+)$/);
		if (taskMatch) return { task: copy(findTask(taskMatch[1])) };
		throw new Error(`Unexpected GET: ${path}`);
	},
	post: async (path, body = {}) => {
		await delay(15);
		requests.push({ path, body: copy(body) });
		const completeMatch = path.match(/^tasks\/(\d+)\/complete$/);
		if (completeMatch) {
			const task = findTask(completeMatch[1]);
			task.status = 'done';
			return { task: copy(task) };
		}
		const reopenMatch = path.match(/^tasks\/(\d+)\/reopen$/);
		if (reopenMatch) {
			const task = findTask(reopenMatch[1]);
			task.status = body.status;
			return { task: copy(task) };
		}
		const moveMatch = path.match(/^tasks\/(\d+)\/move$/);
		if (moveMatch) {
			const task = findTask(moveMatch[1]);
			return { task: copy(task), plan: { source_board: 'fixture', destination_board: body.destination_board, can_move: true } };
		}
		if (path.includes('move-preview')) {
			return { plan: { source_board: 'fixture', destination_board: body.destination_board, can_move: true } };
		}
		const followUpMatch = path.match(/^tasks\/(\d+)\/follow-ups$/);
		if (followUpMatch) {
			const source = findTask(followUpMatch[1]);
			const created = { ...copy(source), id: 99, name: body.name, status: 'pending', follow_up_of_task_id: source.id };
			tasks = [...tasks, created];
			return { task: copy(created) };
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
	delete: async () => ({}),
};

window.taskActionsFixture = {
	actions,
	requests,
	getTask: (id) => copy(findTask(id)),
};

const config = { apiClient, boardName: 'fixture', currentUser: { id: 8, name: 'Fixture member' }, features: { workLog: true } };
const recordAction = (action, task) => { actions.push({ action, id: task.id }); };

const useBoardTasks = () => useQuery({
	queryKey: queryKeys.tasks.board('fixture'),
	queryFn: async () => (await apiClient.get('boards/fixture/tasks')).tasks,
});

const Fixture = () => {
	const { data } = useBoardTasks();
	if (!data) return <p>Loading tasks…</p>;
	const open = data.filter((task) => !task.archived && task.board_name === 'fixture' && task.task_type !== 'bug');
	const archived = data.filter((task) => task.archived);
	const mixed = data.filter((task) => [1, 6].includes(task.id));
	return (
		<main className="pandat69-root pandat69-container" data-pandatask-container-mode="wide">
			<h1>Task actions fixture</h1>
			<section aria-label="Compact tasks">
				<h2>Compact</h2>
				<CompactListView tasks={open} onTaskAction={recordAction} allSubtasksExpanded={false} groupByProject={false} />
			</section>
			<section aria-label="Archived tasks">
				<h2>Archived</h2>
				<CompactListView tasks={archived} onTaskAction={recordAction} allSubtasksExpanded={false} groupByProject={false} />
			</section>
			<section aria-label="List tasks">
				<h2>List</h2>
				<TaskList tasks={[...data.filter((task) => task.board_name === 'fixture' && task.task_type !== 'bug')]} onTaskAction={recordAction} groupByProject={false} />
			</section>
			<section aria-label="Kanban tasks">
				<h2>Kanban</h2>
				<KanbanView tasks={open} onTaskAction={recordAction} />
			</section>
			<section aria-label="Mixed board Kanban tasks">
				<h2>Kanban across boards</h2>
				<KanbanView tasks={mixed} onTaskAction={recordAction} />
			</section>
			<section aria-label="Open task detail">
				<h2>Detail, open task</h2>
				<TaskDetail taskId={1} onEdit={(task) => recordAction('edit', task)} onAddSubtask={(id) => recordAction('add-subtask', { id })} onNavigate={() => {}} onDelete={(task) => recordAction('delete', task)} />
			</section>
			<section aria-label="Done task detail">
				<h2>Detail, done task</h2>
				<TaskDetail taskId={3} onEdit={(task) => recordAction('edit', task)} onAddSubtask={(id) => recordAction('add-subtask', { id })} onNavigate={() => {}} onDelete={(task) => recordAction('delete', task)} />
			</section>
			<section aria-label="Bug tracker tasks">
				<h2>Bug tracker</h2>
				<BugTracker />
			</section>
		</main>
	);
};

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
