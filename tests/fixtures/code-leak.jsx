import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { CompletionProvider } from '../../src/context/CompletionContext';
import { ToastProvider } from '../../src/components/ui';
import { DEFAULT_TASK_STATUSES } from '../../src/hooks/useTaskStatuses';
import Header from '../../src/components/Header';
import CompactListView from '../../src/components/CompactListView';
import KanbanView from '../../src/components/KanbanView';
import TaskDetailModalMeta from '../../src/components/task-detail/TaskDetailModalMeta';
import ProjectTaskTree from '../../src/components/projects/ProjectTaskTree';
import ProjectReferenceDialog from '../../src/components/projects/ProjectReferenceDialog';
import TaskMoveDialog from '../../src/components/TaskMoveDialog';
import InboxView from '../../src/components/InboxView';
import WorkLogFilters from '../../src/components/work/WorkLogFilters';
import '../../assets/scss/main.scss';

// Slug-bearing fixture data (packet L-04): board slugs with no usable
// display name, a server-style "Group 19" fallback label, an unknown
// status key, an unknown capture source and API errors whose message is
// a code. None of it may reach the screen.
const copy = (value) => JSON.parse(JSON.stringify(value));

const codeError = () =>
	Object.assign(
		new Error(
			'pandatask_task_update_failed: rest_invalid_param has_descendants',
		),
		{ code: 'pandatask_task_update_failed', status: 500 },
	);

const compactTasks = [
	{
		id: 966,
		name: 'Prepare the newsletter',
		status: 'awaiting_review',
		board_name: 'group_19',
		priority: 3,
		checklist: [],
		assigned_users: [],
		can_edit: true,
	},
	{
		id: 967,
		name: 'Book the village hall',
		status: 'in-progress',
		board_name: 'group_19',
		parent_task_id: 966,
		priority: 2,
		checklist: [],
		assigned_users: [],
		can_edit: true,
	},
];

const kanbanTasks = [
	{
		id: 966,
		name: 'Prepare the newsletter',
		status: 'pending',
		board_name: 'group_19',
		board_display_name: 'Group 19',
		priority: 3,
		checklist: [],
		assigned_users: [],
		can_edit: true,
	},
	{
		id: 968,
		name: 'Review the budget',
		status: 'awaiting_review',
		board_name: 'group_19',
		priority: 4,
		checklist: [],
		assigned_users: [],
		can_edit: true,
	},
	{
		id: 969,
		name: 'Thank the volunteers',
		status: 'in-progress',
		board_name: 'group_19',
		priority: 2,
		checklist: [],
		assigned_users: [],
		can_edit: true,
	},
];

const detailTask = {
	id: 966,
	name: 'Prepare the newsletter',
	status: 'in-progress',
	board_name: 'group_19',
	project_name: 'Newsletter',
	can_edit: true,
};

const apiClient = {
	get: async (path) => {
		if (path.endsWith('/statuses')) {
			return { statuses: copy(DEFAULT_TASK_STATUSES), can_manage: false };
		}
		if (path === 'users/me/boards') {
			return {
				boards: [
					{
						id: 'group_19',
						name: 'group_19',
						display_name: 'Group 19',
						kind: 'group',
					},
					{ id: 'group_12', name: 'group_12', kind: 'group' },
				],
			};
		}
		if (path === 'users/me/inbox') {
			return {
				tasks: [
					{
						id: 501,
						name: 'Captured paperwork',
						inbox_state: 'untriaged',
						capture_source: 'mcp',
						capture_url: '',
					},
					{
						id: 502,
						name: 'Forwarded letter',
						inbox_state: 'untriaged',
						capture_source: 'mcp_android',
						capture_url: '',
					},
					{
						id: 503,
						name: 'Quick note item',
						inbox_state: 'reviewed',
						capture_source: 'pandatask_quick_add',
						capture_url: '',
					},
				],
				pagination: { has_more: false, next_offset: null },
			};
		}
		if (path === 'users/me/inbox/delegates') {
			return {
				delegates: [
					{ user_id: 9, display_name: 'Ada Example', role: 'triager' },
					{
						user_id: 12,
						display_name: 'Ben Example',
						role: 'contributor',
					},
				],
			};
		}
		if (path === 'users/me/inbox/shared-with-me') {
			return { inboxes: [] };
		}
		if (path === 'users') {
			return {
				users: [
					{ id: 9, name: 'Ada Example' },
					{ id: 12, name: 'Ben Example' },
				],
			};
		}
		if (path === 'users/me/tasks') {
			return {
				tasks: [
					{
						id: 777,
						name: 'Search result task',
						status: 'awaiting_review',
						board_name: 'group_19',
						board_display_name: 'Group 19',
						project_name: '',
					},
				],
			};
		}
		if (path === 'tasks/966') {
			return { task: copy(detailTask) };
		}
		if (path === 'meta') {
			return {
				plugin_version: 'fixture',
				today: '2026-12-12',
				timezone: 'Europe/London',
				is_administrator: false,
				capabilities: {},
				limits: {},
			};
		}
		return {};
	},
	post: async (path) => {
		if (
			path.includes('move-preview') ||
			path === 'users/me/inbox' ||
			path.startsWith('tasks/')
		) {
			throw codeError();
		}
		return {};
	},
	put: async () => ({}),
	delete: async () => ({}),
};

const queryClient = new QueryClient({
	defaultOptions: {
		queries: { retry: false, refetchOnWindowFocus: false },
		mutations: { retry: false },
	},
});

const noop = () => {};
const baseConfig = {
	apiClient,
	currentUser: { id: 8, name: 'Fixture member' },
	features: { workLog: true },
};

function WorkFiltersFixture() {
	const [selection, setSelection] = useState({
		search: '',
		board_name: '',
		project_id: '',
		category_id: '',
		work_area_id: '',
		capacity: '',
		kind: '',
		sort: 'work_date:desc',
	});
	return (
		<WorkLogFilters
			selection={selection}
			onChange={(name, value) =>
				setSelection((current) => ({ ...current, [name]: value }))
			}
			onReset={() =>
				setSelection((current) => ({
					...current,
					search: '',
					board_name: '',
					project_id: '',
					category_id: '',
					work_area_id: '',
					capacity: '',
					kind: '',
				}))
			}
			options={{
				boards: [{ id: 'group_19' }, { id: 'user_8' }],
				projects: [],
				categories: [],
			}}
			boards={[
				{ id: 'group_19', display_name: 'Group 19' },
				{ id: 'user_8', display_name: 'User 8' },
			]}
			activityTypes={[]}
		/>
	);
}

function DialogsFixture() {
	const [referenceOpen, setReferenceOpen] = useState(false);
	const [moveOpen, setMoveOpen] = useState(false);
	return (
		<>
			<button type="button" onClick={() => setReferenceOpen(true)}>
				Open reference dialog
			</button>{' '}
			<button type="button" onClick={() => setMoveOpen(true)}>
				Open move dialog
			</button>
			<ProjectReferenceDialog
				isOpen={referenceOpen}
				onClose={() => setReferenceOpen(false)}
				onSubmit={async () => {}}
				project={{ id: 1, name: 'Newsletter project' }}
				tasks={[
					{
						task_id: 966,
						workspace_key: 'task-966',
						name: 'Prepare the newsletter',
						origin: 'native',
						status: 'pending',
					},
				]}
				references={[]}
				isSaving={false}
			/>
			<TaskMoveDialog
				task={{
					id: 966,
					name: 'Prepare the newsletter',
					board_name: 'group_19',
					status: 'pending',
				}}
				isOpen={moveOpen}
				onClose={() => setMoveOpen(false)}
				onMoved={noop}
			/>
		</>
	);
}

function Fixture() {
	const headerConfig = { ...baseConfig, boardName: 'group_19' };
	const personalConfig = { ...baseConfig, boardName: 'user_8' };
	return (
		<main>
			<h1>Code leak fixture</h1>
			<section aria-label="Board header example">
				<ConfigProvider config={headerConfig}>
					<Header
						currentTab="tasks"
						currentView="compact"
						onViewChange={noop}
						onAddTask={noop}
						onAddNote={noop}
						onAddProject={noop}
						onLogWork={noop}
						workLogEnabled={true}
						onManageCategories={noop}
						onFullscreen={noop}
						isFullscreen={false}
						toggleSidebar={noop}
						isSidebarOpen={false}
					/>
				</ConfigProvider>
			</section>
			<section aria-label="Compact list example">
				<ConfigProvider config={personalConfig}>
					<CompactListView
						tasks={compactTasks}
						onTaskAction={noop}
						allSubtasksExpanded={true}
					/>
				</ConfigProvider>
			</section>
			<section aria-label="Kanban example">
				<ConfigProvider config={headerConfig}>
					<KanbanView tasks={kanbanTasks} onTaskAction={noop} />
				</ConfigProvider>
			</section>
			<section aria-label="Task detail meta example">
				<ConfigProvider config={headerConfig}>
					<TaskDetailModalMeta taskId={966} />
				</ConfigProvider>
			</section>
			<section aria-label="Project tree example">
				<ProjectTaskTree
					expandedTaskIds={new Set()}
					nodes={[
						{
							key: 'task-966',
							task: {
								id: 966,
								name: 'Prepare the newsletter',
								status: 'awaiting_review',
								deadline: '2026-12-20',
								checklist: [],
							},
							children: [],
						},
					]}
					onTaskAction={noop}
					onToggle={noop}
				/>
			</section>
			<section aria-label="Work log filters example">
				<WorkFiltersFixture />
			</section>
			<section aria-label="Inbox example">
				<ConfigProvider config={headerConfig}>
					<InboxView onOpenTask={noop} />
				</ConfigProvider>
			</section>
			<section aria-label="Dialogs example">
				<ConfigProvider config={headerConfig}>
					<DialogsFixture />
				</ConfigProvider>
			</section>
		</main>
	);
}

createRoot(document.getElementById('root')).render(
	<ConfigProvider config={{ ...baseConfig, boardName: 'group_19' }}>
		<QueryClientProvider client={queryClient}>
			<ToastProvider>
			<CompletionProvider>
				<div
					className="pandat69-root pandat69-container"
					data-pandatask-container-mode="wide"
				>
					<Fixture />
				</div>
			</CompletionProvider>
			</ToastProvider>
		</QueryClientProvider>
	</ConfigProvider>,
);
