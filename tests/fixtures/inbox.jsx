import React from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { ToastProvider } from '../../src/components/ui';
import InboxView from '../../src/components/InboxView';
import '../../assets/scss/main.scss';

const copy = (value) => JSON.parse(JSON.stringify(value));

let tasks = [
	{ id: 11, name: 'Idea from the weekend', status: 'pending', inbox_state: 'untriaged', capture_source: 'pandatask_quick_add', capture_url: null, board_name: 'user_8', archived: 0, project_id: null, category_id: null },
	{ id: 12, name: 'Article to read', status: 'pending', inbox_state: 'untriaged', capture_source: 'browser_extension', capture_url: 'https://example.test/article', board_name: 'user_8', archived: 0, project_id: null, category_id: null },
	{ id: 13, name: 'Voice note transcript', status: 'pending', inbox_state: 'reviewed', capture_source: 'mcp', capture_url: null, board_name: 'user_8', archived: 0, project_id: null, category_id: null },
	{ id: 14, name: 'Email thread to file', status: 'pending', inbox_state: 'untriaged', capture_source: 'email', capture_url: null, board_name: 'user_8', archived: 0, project_id: null, category_id: null },
];
let nextId = 15;
const requests = [];
let inboxDelay = 0;

const boards = [
	{ id: 'user_8', name: 'My tasks', display_name: 'My tasks', kind: 'personal' },
	{ id: 'group_10', name: 'Example Group', display_name: 'Example Group', kind: 'group' },
];
const projectsByBoard = {
	group_10: [
		{ id: 500, name: 'Autumn programme' },
		{ id: 501, name: 'Community news' },
	],
	user_8: [{ id: 502, name: 'Personal plans' }],
};
const categoriesByBoard = {
	group_10: [
		{ id: 101, name: 'Website' },
		{ id: 102, name: 'Correspondence' },
	],
	user_8: [{ id: 103, name: 'Personal' }],
};

const findTask = (id) => tasks.find((task) => Number(task.id) === Number(id));

const planFor = (task, data) => {
	const sameBoard = data.destination_board === task.board_name;
	const hasClassification = 'project_id' in data || 'category_id' in data;
	const inboxCleared = !sameBoard || hasClassification;
	return {
		can_move: true,
		noop: sameBoard && !hasClassification,
		source_board: task.board_name,
		destination_board: data.destination_board,
		mode: data.mode || 'strict',
		incompatibilities: {},
		changes: { owner_added: false, inbox_cleared: inboxCleared },
		preserved: ['task_id', 'history', 'comments', 'attachments', 'work', 'capture_provenance', 'follow_up_lineage'],
		update: {
			board_name: data.destination_board,
			project_id: data.project_id || null,
			category_id: data.category_id || null,
			...(inboxCleared ? { inbox_state: null } : {}),
		},
	};
};

const apiClient = {
	get: async (path, { params = {} } = {}) => {
		requests.push({ method: 'GET', path, params: copy(params) });
		if (path === 'users/me/inbox/shared-with-me') return { inboxes: [] };
		if (path === 'users/me/inbox/delegates') return { delegates: [] };
		if (path === 'users/me/inbox') {
			if (inboxDelay) await new Promise((resolve) => setTimeout(resolve, inboxDelay));
			const search = String(params.search || '').toLowerCase();
			const status = String(params.status || 'all');
			const matching = tasks.filter(
				(task) =>
					task.archived !== 1 &&
					task.inbox_state &&
					(status !== 'open' || task.status !== 'done') &&
					(!search || task.name.toLowerCase().includes(search))
			);
			const limit = Number(params.limit || 200);
			const offset = Number(params.offset || 0);
			const page = matching.slice(offset, offset + limit);
			const hasMore = offset + limit < matching.length;
			return {
				tasks: copy(page),
				pagination: {
					limit,
					offset,
					returned: page.length,
					has_more: hasMore,
					next_offset: hasMore ? offset + limit : null,
				},
			};
		}
		if (path === 'users/me/boards') {
			const search = String(params.search || '').toLowerCase();
			const matching = boards.filter(
				(board) =>
					!search ||
					`${board.display_name} ${board.name}`.toLowerCase().includes(search)
			);
			return { boards: copy(matching.slice(0, Number(params.limit || 20))) };
		}
		const projectsMatch = path.match(/^boards\/([^/]+)\/projects$/);
		if (projectsMatch) return { projects: copy(projectsByBoard[projectsMatch[1]] || []) };
		const categoriesMatch = path.match(/^boards\/([^/]+)\/categories$/);
		if (categoriesMatch) return { categories: copy(categoriesByBoard[categoriesMatch[1]] || []) };
		throw new Error(`Unexpected GET: ${path}`);
	},
	post: async (path, data = {}) => {
		requests.push({ method: 'POST', path, data: copy(data) });
		if (path === 'users/me/inbox') {
			const task = {
				id: nextId++,
				name: data.name,
				description: data.description || '',
				status: 'pending',
				inbox_state: 'untriaged',
				capture_source: data.capture_source || 'quick_capture',
				capture_url: data.source_url || null,
				board_name: 'user_8',
				archived: 0,
				project_id: null,
				category_id: null,
			};
			tasks.unshift(task);
			return { task: copy(task) };
		}
		const stateMatch = path.match(/^tasks\/(\d+)\/inbox-state$/);
		if (stateMatch) {
			const task = findTask(stateMatch[1]);
			task.inbox_state = data.state;
			return { task: copy(task) };
		}
		const discardMatch = path.match(/^tasks\/(\d+)\/inbox-discard$/);
		if (discardMatch) {
			const task = findTask(discardMatch[1]);
			task.archived = data.discarded ? 1 : 0;
			return { task: copy(task) };
		}
		const previewMatch = path.match(/^tasks\/(\d+)\/move-preview$/);
		if (previewMatch) return { plan: planFor(findTask(previewMatch[1]), data) };
		const moveMatch = path.match(/^tasks\/(\d+)\/move$/);
		if (moveMatch) {
			const task = findTask(moveMatch[1]);
			const plan = planFor(task, data);
			task.board_name = data.destination_board;
			if ('project_id' in data) task.project_id = data.project_id || null;
			if ('category_id' in data) task.category_id = data.category_id || null;
			if (plan.changes.inbox_cleared) task.inbox_state = null;
			return { task: copy(task), plan };
		}
		throw new Error(`Unexpected POST: ${path}`);
	},
	put: async (path, data = {}) => {
		requests.push({ method: 'PUT', path, data: copy(data) });
		return {};
	},
};

window.inboxFixture = {
	getTask: (id) => {
		const task = findTask(id);
		return task ? copy(task) : null;
	},
	requests: () => copy(requests),
	delayInbox: (milliseconds) => { inboxDelay = milliseconds; },
};

const queryClient = new QueryClient({
	defaultOptions: {
		queries: { retry: false, staleTime: 0 },
		mutations: { retry: false },
	},
});

const Fixture = () => (
	<QueryClientProvider client={queryClient}>
		<ConfigProvider
			config={{
				currentUser: { id: 8, name: 'Ada Example', isAdministrator: false },
				boardName: 'user_8',
				apiClient,
			}}
		>
			<ToastProvider>
				<main
					className="pandat69-root"
					style={{
						maxWidth: 1180,
						margin: 'auto',
						padding: 20,
						background: 'var(--pandatask-color-canvas)',
						color: 'var(--pandatask-color-text)',
					}}
				>
					<InboxView onOpenTask={() => {}} />
				</main>
			</ToastProvider>
		</ConfigProvider>
	</QueryClientProvider>
);

createRoot(document.getElementById('root')).render(<Fixture />);
