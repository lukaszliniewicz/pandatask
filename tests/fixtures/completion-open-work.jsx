import React, { useEffect, useMemo } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider, useQuery } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { CompletionProvider, useTaskStatusTransition } from '../../src/context/CompletionContext';
import { ConfirmProvider, ToastProvider } from '../../src/components/ui';
import Modal from '../../src/components/Modal';
import CompactListView from '../../src/components/CompactListView';
import KanbanView from '../../src/components/KanbanView';
import StatusBadge from '../../src/components/StatusBadge';
import TaskChecklist from '../../src/components/task-detail/TaskChecklist';
import { useBoardNavigation } from '../../src/hooks/useBoardNavigation';
import { DEFAULT_TASK_STATUSES } from '../../src/hooks/useTaskStatuses';
import { queryKeys } from '../../src/query/queryKeys';
import '../../assets/scss/main.scss';

const copy = (value) => JSON.parse(JSON.stringify(value));
const delay = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const params = new URLSearchParams(window.location.search);
// ?workLog=0 exercises the direct completion path (no time prompt).
const workLogEnabled = params.get('workLog') !== '0';

const STATUSES = copy(DEFAULT_TASK_STATUSES);

let tasks = [
	{ id: 1, name: 'Prepare the gathering', status: 'pending', board_name: 'fixture', project_id: null, category_id: null, archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [
		{ id: 'c1', text: 'Agree the theme', checked: true },
		{ id: 'c2', text: 'Book the hall', checked: false },
		{ id: 'c3', text: 'Send invitations', checked: false },
	], checklist_version: 1, checklist_total: 3, checklist_checked: 1, can_edit: true, can_edit_checklist: true },
	{ id: 2, name: 'Book the hall prep', status: 'pending', board_name: 'fixture', project_id: null, category_id: null, archived: 0, parent_task_id: 1, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, checklist_total: 0, checklist_checked: 0, can_edit: true, can_edit_checklist: true },
	{ id: 3, name: 'Minute taking', status: 'done', board_name: 'fixture', project_id: null, category_id: null, archived: 0, parent_task_id: 1, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, checklist_total: 0, checklist_checked: 0, can_edit: true, can_edit_checklist: true },
	{ id: 4, name: 'Thank the volunteers', status: 'pending', board_name: 'fixture', project_id: null, category_id: null, archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [
		{ id: 'd1', text: 'Written thanks', checked: true },
	], checklist_version: 1, checklist_total: 1, checklist_checked: 1, can_edit: true, can_edit_checklist: true },
];
const WORK_SECONDS = { 1: 60, 2: 3600, 4: 7200 };
const requests = [];
const findTask = (id) => tasks.find((task) => Number(task.id) === Number(id));

const openWorkFor = (task) => {
	const open_subtasks = tasks
		.filter((candidate) => Number(candidate.parent_task_id) === Number(task.id) && candidate.status !== 'done' && !candidate.archived)
		.map((candidate) => ({ id: candidate.id, name: candidate.name, status: candidate.status }));
	const unchecked_checklist_items = (task.checklist || [])
		.filter((item) => !item.checked)
		.map((item) => ({ id: item.id, text: item.text }));
	return {
		open_subtasks,
		open_subtask_count: open_subtasks.length,
		unchecked_checklist_items,
		unchecked_checklist_count: unchecked_checklist_items.length,
	};
};

const apiClient = {
	get: async (path) => {
		await delay(20);
		if (path === 'boards/fixture/statuses') return { statuses: copy(STATUSES), can_manage: true };
		if (path === 'boards/fixture/tasks') return { tasks: copy(tasks) };
		if (path === 'users/me/boards') return { boards: [{ id: 'fixture', name: 'Fixture board', display_name: 'Fixture board', kind: 'board' }] };
		const openWorkMatch = path.match(/^tasks\/(\d+)\/completion-open-work$/);
		if (openWorkMatch) return openWorkFor(findTask(openWorkMatch[1]));
		const workMatch = path.match(/^tasks\/(\d+)\/work$/);
		if (workMatch) return { my_time: { specific_seconds: WORK_SECONDS[workMatch[1]] || 0, resolution: null }, can_complete_without_personal_time: false };
		const taskMatch = path.match(/^tasks\/(\d+)$/);
		if (taskMatch) return { task: copy(findTask(taskMatch[1])) };
		throw new Error(`Unexpected GET: ${path}`);
	},
	post: async (path, body = {}) => {
		await delay(25);
		requests.push({ path, body: copy(body) });
		const completeMatch = path.match(/^tasks\/(\d+)\/complete$/);
		if (completeMatch) {
			const task = findTask(completeMatch[1]);
			task.status = 'done';
			return { task: copy(task) };
		}
		const reopenMatch = path.match(/^tasks\/(\d+)\/reopen$/);
		if (reopenMatch) {
			if (!body.reason) throw Object.assign(new Error('Explain why the completed task is being reopened.'), { status: 422 });
			const task = findTask(reopenMatch[1]);
			task.status = body.status;
			return { task: copy(task) };
		}
		const checklistMatch = path.match(/^tasks\/(\d+)\/checklist$/);
		if (checklistMatch) {
			const task = findTask(checklistMatch[1]);
			if (body.expected_version !== task.checklist_version) throw Object.assign(new Error('Checklist conflict'), { status: 409 });
			task.checklist = copy(body.items);
			task.checklist_version += 1;
			task.checklist_total = task.checklist.length;
			task.checklist_checked = task.checklist.filter((item) => item.checked).length;
			return { checklist: copy(task.checklist), checklist_version: task.checklist_version, checklist_total: task.checklist_total, checklist_checked: task.checklist_checked, can_edit_checklist: true };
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

window.completionFixture = {
	getTask: (id) => copy(findTask(id)),
	requests,
};

const config = { apiClient, boardName: 'fixture', currentUser: { id: 8, name: 'Fixture member' }, features: { workLog: workLogEnabled } };

// The board in miniature: the real navigation hook registers its task
// opener with the completion provider, as useBoardController does, and
// the detail modal renders the real checklist component.
const Board = () => {
	const navigation = useBoardNavigation(false, workLogEnabled);
	const { openTask, selectedTaskId, isDetailModalOpen, closeTask } = navigation;
	const { setStatus, registerTaskOpener } = useTaskStatusTransition();
	// ?noOpener=1 stands in for a standalone widget under the outer
	// provider, where no board registers an opener (I-09 fix).
	const noOpener = params.get('noOpener') === '1';
	useEffect(() => (noOpener ? undefined : registerTaskOpener((taskId) => openTask(taskId))), [noOpener, openTask, registerTaskOpener]);

	const { data } = useQuery({
		queryKey: queryKeys.tasks.board('fixture'),
		queryFn: async () => (await apiClient.get('boards/fixture/tasks')).tasks,
	});
	const { data: detailTask } = useQuery({
		queryKey: queryKeys.task(selectedTaskId || 0),
		queryFn: async () => (await apiClient.get(`tasks/${selectedTaskId}`)).task,
		enabled: Boolean(selectedTaskId),
	});

	const handleTaskAction = async (action, task) => {
		if (action === 'view') {
			openTask(task.id);
		} else if (action === 'complete') {
			await setStatus(task, 'done');
		} else if (action === 'reopen') {
			await setStatus(task, 'in-progress');
		}
	};

	const openTasks = useMemo(() => (data || []).filter((task) => !task.archived && task.status !== 'done'), [data]);
	if (!data) return <p>Loading tasks…</p>;
	return (
		<main className="pandat69-root pandat69-container" data-pandatask-container-mode="wide">
			<h1>Completion open work fixture</h1>
			<section aria-label="Open tasks">
				<h2>Open tasks</h2>
				<CompactListView tasks={openTasks} onTaskAction={handleTaskAction} allSubtasksExpanded={false} groupByProject={false} />
			</section>
			<section aria-label="Kanban">
				<h2>Kanban</h2>
				<KanbanView tasks={data.filter((task) => !task.archived)} onTaskAction={handleTaskAction} />
			</section>
			<Modal isOpen={isDetailModalOpen} onClose={() => closeTask()} title={detailTask?.name || 'Task details'}>
				{detailTask ? (
					<>
						<p>Status: <StatusBadge task={detailTask} /></p>
						<div style={{ minHeight: '110vh' }} aria-hidden="true" />
						<TaskChecklist key={detailTask.id} task={detailTask} />
					</>
				) : <p>Loading task…</p>}
			</Modal>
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
						<Board />
					</CompletionProvider>
				</ConfirmProvider>
			</ToastProvider>
		</QueryClientProvider>
	</ConfigProvider>,
);
