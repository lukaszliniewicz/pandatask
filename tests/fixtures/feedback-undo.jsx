import React, { useEffect, useMemo } from 'react';
import { createPortal } from 'react-dom';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider, useQuery } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { CompletionProvider } from '../../src/context/CompletionContext';
import { ConfirmProvider, ToastProvider, useToast } from '../../src/components/ui';
import Modal from '../../src/components/Modal';
import { DEFAULT_TASK_STATUSES } from '../../src/hooks/useTaskStatuses';
import { queryKeys } from '../../src/query/queryKeys';
import CompactListView from '../../src/components/CompactListView';
import KanbanView from '../../src/components/KanbanView';
import TaskChecklist from '../../src/components/task-detail/TaskChecklist';
import TaskComments from '../../src/components/task-detail/TaskComments';
import { useTaskLifecycleMutations } from '../../src/hooks/useTaskLifecycle';
import { useBoardFullscreen } from '../../src/hooks/useBoardFullscreen';
import { focusHeadingIfFocusLost } from '../../src/utils';
import '../../assets/scss/main.scss';

const copy = (value) => JSON.parse(JSON.stringify(value));
const delay = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const avatar = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"><rect width="32" height="32" rx="16" fill="#dde5ef"/><text x="16" y="21" text-anchor="middle" font-family="sans-serif" font-size="13" fill="#384d68">L</text></svg>');

const STATUSES = [
	...copy(DEFAULT_TASK_STATUSES),
	{ key: 'old-review', label: 'Old review', color: '#64748b', is_active: false, is_system: false, version: 3 },
];

let tasks = [
	{ id: 1, name: 'Prepare the newsletter', status: 'pending', board_name: 'fixture', project_id: 7, category_id: 2, archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [
		{ id: 'c1', text: 'Check links', checked: false },
		{ id: 'c2', text: 'Send test email', checked: false },
		{ id: 'c3', text: 'Schedule delivery', checked: false },
	], checklist_version: 1, can_edit: true, can_edit_checklist: true },
	{ id: 2, name: 'Book the village hall', status: 'pending', board_name: 'fixture', archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
	{ id: 3, name: 'Review the budget', status: 'in-progress', board_name: 'fixture', project_id: 7, archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
	{ id: 4, name: 'Thank the volunteers', status: 'done', board_name: 'fixture', archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
	{ id: 5, name: 'Old circular', status: 'old-review', board_name: 'fixture', archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
	{ id: 6, name: 'Archived circular', status: 'pending', board_name: 'fixture', archived: 1, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
	{ id: 7, name: 'Second archived circular', status: 'pending', board_name: 'fixture', archived: 1, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
	{ id: 41, name: 'Discuss the newsletter', status: 'pending', board_name: 'fixture', archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [
		{ id: 'd1', text: 'Agree the date', checked: false },
		{ id: 'd2', text: 'Book a room', checked: false },
		{ id: 'd3', text: 'Send the invitations', checked: false },
	], checklist_version: 1, can_edit: true, can_edit_checklist: true, comments: [
		{ id: 501, comment_text: 'First comment', user_name: 'Ada Example', user_avatar_url: avatar, created_at_formatted: '12 Dec 2026', can_manage: true },
	] },
	{ id: 50, name: 'Order the banners', status: 'pending', board_name: 'fixture', archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
	{ id: 51, name: 'Print the programme', status: 'pending', board_name: 'fixture', archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
	{ id: 52, name: 'Confirm the caterer', status: 'pending', board_name: 'fixture', archived: 0, parent_task_id: 0, priority: 5, assigned_users: [], checklist: [], checklist_version: 1, can_edit: true },
];
// Tasks 50 to 52 belong to the Focus mode board only, whose list shows
// pending tasks: a status change takes a row out of it.
const FOCUS_BOARD_IDS = new Set([50, 51, 52]);
let nextCommentId = 502;
// Network latency the tests can raise to open a window for the member to
// move focus while a request is out.
const latency = { get: 20, post: 25 };
const requests = [];

const findTask = (id) => tasks.find((task) => Number(task.id) === Number(id));

const apiClient = {
	get: async (path) => {
		await delay(latency.get);
		if (path === 'boards/fixture/statuses') return { statuses: copy(STATUSES), can_manage: true };
		if (path === 'boards/fixture/tasks') return { tasks: copy(tasks) };
		if (path === 'users/me/boards') return { boards: [
			{ id: 'fixture', name: 'Fixture board', display_name: 'Fixture board', kind: 'board' },
			{ id: 'other', name: 'Other board', display_name: 'Other board', kind: 'board' },
		] };
		const taskMatch = path.match(/^tasks\/(\d+)$/);
		if (taskMatch) return { task: copy(findTask(taskMatch[1])) };
		const openWorkMatch = path.match(/^tasks\/(\d+)\/completion-open-work$/);
		if (openWorkMatch) {
			const task = findTask(openWorkMatch[1]);
			const open_subtasks = tasks.filter((candidate) => Number(candidate.parent_task_id) === Number(task.id) && candidate.status !== 'done' && !candidate.archived).map((candidate) => ({ id: candidate.id, name: candidate.name, status: candidate.status }));
			const unchecked_checklist_items = (task.checklist || []).filter((item) => !item.checked).map((item) => ({ id: item.id, text: item.text }));
			return { open_subtasks, open_subtask_count: open_subtasks.length, unchecked_checklist_items, unchecked_checklist_count: unchecked_checklist_items.length };
		}
		const workMatch = path.match(/^tasks\/(\d+)\/work$/);
		if (workMatch) return { my_time: { specific_seconds: 1800, resolution: null }, can_complete_without_personal_time: false };
		throw new Error(`Unexpected GET: ${path}`);
	},
	post: async (path, body = {}) => {
		await delay(latency.post);
		requests.push({ path, body: copy(body) });
		const moveMatch = path.match(/^tasks\/(\d+)\/move$/);
		if (moveMatch) {
			const task = findTask(moveMatch[1]);
			const source = task.board_name;
			const mode = body.mode || 'strict';
			// Same plan keys as TaskMoveService::buildPlan: incompatibilities
			// by field with a severity, and changes.owner_added/inbox_cleared.
			const incompatibilities = {};
			if (mode === 'reset_incompatible' && task.status === 'in-progress' && body.destination_board.startsWith('user_')) {
				incompatibilities.status = { value: task.status, reason: 'not_on_destination', code: 'not_on_destination', severity: 'note', message: 'This status is not used on the destination board, so it will be reset to Pending.' };
				task.status = 'pending';
			}
			const ownerMatch = body.destination_board.match(/^user_(\d+)$/);
			const ownerAdded = Boolean(ownerMatch) && !(task.assigned_users || []).some((user) => Number(user.id) === Number(ownerMatch[1]));
			if (ownerAdded) task.assigned_users = [...(task.assigned_users || []), { id: Number(ownerMatch[1]), name: 'Fixture member' }];
			task.board_name = body.destination_board;
			if (body.project_id !== undefined) task.project_id = body.project_id ? Number(body.project_id) : 0;
			if (body.category_id !== undefined) task.category_id = body.category_id ? Number(body.category_id) : 0;
			return { task: copy(task), plan: { source_board: source, destination_board: body.destination_board, can_move: true, noop: false, mode, incompatibilities, changes: { owner_added: ownerAdded, inbox_cleared: false } } };
		}
		if (path.includes('move-preview')) {
			return { plan: { source_board: 'fixture', destination_board: body.destination_board, can_move: true } };
		}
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
			return { checklist: copy(task.checklist), checklist_version: task.checklist_version, checklist_total: task.checklist.length, checklist_checked: task.checklist.filter((item) => item.checked).length, can_edit_checklist: true };
		}
		const commentMatch = path.match(/^tasks\/(\d+)\/comments$/);
		if (commentMatch) {
			const task = findTask(commentMatch[1]);
			const comment = { id: nextCommentId, comment_text: body.comment_text, user_name: 'Ada Example', user_avatar_url: avatar, created_at_formatted: '12 Dec 2026', can_manage: true };
			nextCommentId += 1;
			task.comments = [...(task.comments || []), comment];
			return { comment: copy(comment) };
		}
		const taskMatch = path.match(/^tasks\/(\d+)$/);
		if (taskMatch) {
			const task = findTask(taskMatch[1]);
			// As TaskMutationService: only a reopen takes a task out of Done.
			if (body.status && body.status !== 'done' && task.status === 'done') {
				throw Object.assign(new Error('Completed tasks must be reopened through the explicit reopen action so completion history is preserved.'), { status: 409, code: 'pandatask_reopen_required' });
			}
			for (const [key, value] of Object.entries(body)) task[key] = value;
			return { task: copy(task) };
		}
		throw new Error(`Unexpected POST: ${path}`);
	},
	put: async (path, body = {}) => {
		const match = path.match(/^comments\/(\d+)$/);
		if (match) {
			const task = tasks.find((candidate) => (candidate.comments || []).some((comment) => Number(comment.id) === Number(match[1])));
			const comment = task.comments.find((candidate) => Number(candidate.id) === Number(match[1]));
			comment.comment_text = body.comment_text;
			return { comment: copy(comment) };
		}
		throw new Error(`Unexpected PUT: ${path}`);
	},
	delete: async (path) => {
		requests.push({ path, body: null });
		const match = path.match(/^comments\/(\d+)$/);
		if (match) {
			for (const task of tasks) task.comments = (task.comments || []).filter((comment) => Number(comment.id) !== Number(match[1]));
			return {};
		}
		throw new Error(`Unexpected DELETE: ${path}`);
	},
};

window.feedbackFixture = {
	getTasks: () => copy(tasks),
	getTask: (id) => copy(findTask(id)),
	// A change made elsewhere (another member, another tab).
	serverPatch: (id, patch) => Object.assign(findTask(id), patch),
	latency,
	focusHeadingIfFocusLost,
	requests,
};

const config = { apiClient, boardName: 'fixture', currentUser: { id: 8, name: 'Fixture member' }, features: { workLog: true } };
const noop = () => {};

const useBoardTasks = () => useQuery({
	queryKey: queryKeys.tasks.board('fixture'),
	queryFn: async () => (await apiClient.get('boards/fixture/tasks')).tasks,
});

const MoveHarness = () => {
	const { moveTask } = useTaskLifecycleMutations();
	return (
		<section aria-label="Board move">
			<h2>Board move</h2>
			<button type="button" onClick={() => { void moveTask.mutateAsync({ taskId: 3, data: { destination_board: 'other', mode: 'strict' } }).catch(() => {}); }}>
				Move Review the budget to the other board
			</button>
			<button type="button" onClick={() => { void moveTask.mutateAsync({ taskId: 3, data: { destination_board: 'user_8', mode: 'reset_incompatible' } }).catch(() => {}); }}>
				Move Review the budget to my board, resetting values
			</button>
		</section>
	);
};

// A toast with an action and nothing else attached, for the timing checks.
const ToastProbe = () => {
	const toast = useToast();
	useEffect(() => {
		window.feedbackFixture.toast = toast;
	}, [toast]);
	return (
		<section aria-label="Toast probe">
			<h2>Toast probe</h2>
			<button type="button" onClick={() => toast('Probe done.', { onUndo: () => { window.probeUndone = true; } })}>
				Show probe toast
			</button>
		</section>
	);
};

// A host page field inside an open shadow root, beside the board (I-22):
// keydown events reach the board's document listener retargeted to the
// host element, with the field itself only in the composed path.
const ShadowField = () => {
	const hostRef = React.useRef(null);
	React.useEffect(() => {
		const host = hostRef.current;
		if (!host || host.shadowRoot) return;
		const root = host.attachShadow({ mode: 'open' });
		root.innerHTML = '<label>Host page field <input type="text" placeholder="Shadow field"></label>';
		window.feedbackFixture.focusShadowField = () => root.querySelector('input').focus();
		window.feedbackFixture.shadowInputValue = () => root.querySelector('input').value;
	}, []);
	return (
		<section aria-label="Host shadow field">
			<h2>Host shadow field</h2>
			<div ref={hostRef} id="shadow-host" />
		</section>
	);
};

// A second board in its own React root with its own ToastProvider, as a
// host page mounting two boards would (I-22): one document listener must
// serve both, undoing only the newest toast across them.
const SecondBoardProbe = () => {
	const toast = useToast();
	useEffect(() => {
		window.secondBoardToast = toast;
	}, [toast]);
	return (
		<section aria-label="Second board">
			<h2>Second board</h2>
			<button type="button" onClick={() => toast('Second board done.', { onUndo: () => { window.secondBoardUndone = (window.secondBoardUndone || 0) + 1; } })}>
				Show second board toast
			</button>
		</section>
	);
};

// Layout.jsx and BoardShell in miniature: the real useBoardFullscreen hook,
// the board portalled to <body> in Focus mode, focus on its heading.
const FocusModeBoard = ({ tasks: boardTasks }) => {
	const { isFullscreen, toggleFullscreen, fullscreenToggleRef } = useBoardFullscreen();
	const headingRef = React.useRef(null);
	useEffect(() => {
		if (isFullscreen) headingRef.current?.focus({ preventScroll: true });
	}, [isFullscreen]);
	const board = (
		<section className={`pandat69-root pandat69-container ${isFullscreen ? 'pandat69-viewport-shell' : ''}`} data-pandatask-container-mode="wide" aria-label="Focus mode board">
			<h2 ref={headingRef} tabIndex={-1}>Focus mode board</h2>
			<button type="button" ref={fullscreenToggleRef} onClick={toggleFullscreen}>{isFullscreen ? 'Exit focus mode' : 'Focus mode'}</button>
			<CompactListView tasks={boardTasks} onTaskAction={noop} allSubtasksExpanded={false} groupByProject={false} />
		</section>
	);
	return isFullscreen ? createPortal(board, document.body) : board;
};

const ChecklistSection = () => {
	const { data } = useQuery({ queryKey: queryKeys.task(1), queryFn: async () => (await apiClient.get('tasks/1')).task });
	if (!data) return <p>Loading checklist…</p>;
	return (
		<section aria-label="Checklist">
			<h2>Checklist</h2>
			<TaskChecklist task={data} />
		</section>
	);
};

// TaskDetail in miniature: the checklist inside a real Modal, with a
// full-width sticky footer button under where toasts appear, so a press on
// a toast that fell through to the dialog would land on it.
const TaskDialog = () => {
	const [open, setOpen] = React.useState(false);
	const { data } = useQuery({ queryKey: queryKeys.task(41), queryFn: async () => (await apiClient.get('tasks/41')).task });
	return (
		<section aria-label="Task dialog">
			<h2>Task dialog</h2>
			<button type="button" onClick={() => setOpen(true)}>Open the task dialog</button>
			<Modal isOpen={open} onClose={() => setOpen(false)} title="Discuss the newsletter" fixedHeight>
				{data ? <TaskChecklist task={data} /> : <p>Loading checklist…</p>}
				{/* Long enough that the sticky footer sits at the bottom of the sheet. */}
				<div style={{ minHeight: '70vh' }} aria-hidden="true" />
				<div className="pandat69-form-actions">
					<button type="button" className="pandat69-button" style={{ width: '100%', minHeight: '120px' }} onClick={() => { window.dialogSavePressed = true; }}>
						Save changes
					</button>
				</div>
			</Modal>
		</section>
	);
};

const CommentsSection = () => {
	const { data } = useQuery({ queryKey: queryKeys.task(41), queryFn: async () => (await apiClient.get('tasks/41')).task });
	if (!data) return <p>Loading comments…</p>;
	return (
		<section aria-label="Discussion">
			<h2>Discussion</h2>
			<TaskComments task={data} embedded />
		</section>
	);
};

const Fixture = () => {
	const { data } = useBoardTasks();
	const openTasks = useMemo(() => (data || []).filter((task) => !task.archived && task.status !== 'done' && task.id !== 41 && !FOCUS_BOARD_IDS.has(task.id)), [data]);
	const focusBoardTasks = useMemo(() => (data || []).filter((task) => FOCUS_BOARD_IDS.has(task.id) && !task.archived && task.status === 'pending'), [data]);
	const archivedTasks = useMemo(() => (data || []).filter((task) => task.archived), [data]);
	if (!data) return <p>Loading tasks…</p>;
	return (
		<>
		<main className="pandat69-root pandat69-container" data-pandatask-container-mode="wide">
			<h1>Feedback and undo fixture</h1>
			<input type="search" aria-label="Search tasks" />
			<section aria-label="Open tasks">
				<h2>Open tasks</h2>
				<CompactListView tasks={openTasks} onTaskAction={noop} allSubtasksExpanded={false} groupByProject={false} />
			</section>
			<section aria-label="Archived tasks">
				<h2>Archived tasks</h2>
				<CompactListView tasks={archivedTasks} onTaskAction={noop} allSubtasksExpanded={false} groupByProject={false} />
			</section>
			<ChecklistSection />
			<section aria-label="Kanban">
				<h2>Kanban</h2>
				<KanbanView tasks={data.filter((task) => task.id !== 41 && !task.archived && !FOCUS_BOARD_IDS.has(task.id))} onTaskAction={noop} />
			</section>
			<MoveHarness />
			<ToastProbe />
			<ShadowField />
			<CommentsSection />
			<TaskDialog />
		</main>
		<FocusModeBoard tasks={focusBoardTasks} />
		</>
	);
};

const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, refetchOnWindowFocus: false }, mutations: { retry: false } } });
// After serverPatch, so the board shows the server's state again.
window.feedbackFixture.refetch = () => queryClient.invalidateQueries();

const secondBoardElement = document.createElement('div');
secondBoardElement.id = 'second-board-root';
document.body.appendChild(secondBoardElement);
createRoot(secondBoardElement).render(
	<ToastProvider>
		<SecondBoardProbe />
	</ToastProvider>,
);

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
