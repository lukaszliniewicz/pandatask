import React, { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { CompletionProvider } from '../../src/context/CompletionContext';
import BoardShell from '../../src/components/board/BoardShell';
import { useBoardFullscreen } from '../../src/hooks/useBoardFullscreen';
import { useContainerMode } from '../../src/hooks/useContainerMode';
import { DEFAULT_TASK_STATUSES } from '../../src/hooks/useTaskStatuses';
import '../../assets/scss/main.scss';

const copy = (value) => JSON.parse(JSON.stringify(value));

const projects = [
	{ id: 1, name: 'Community news', board_name: 'fixture', board_scope: 'group', board_display_name: 'Fixture board', parent_project_id: null, tasks: [], deadline: null },
	{ id: 2, name: 'Venue planning', board_name: 'fixture', board_scope: 'group', board_display_name: 'Fixture board', parent_project_id: null, tasks: [], deadline: null },
];

const baseTask = {
	board_name: 'fixture',
	status: 'pending',
	priority: 3,
	assigned_users: [],
	supervisor_users: [],
	deadline: null,
	start_date: null,
	parent_task_id: 0,
	archived: 0,
	checklist: [],
	can_edit: true,
	category_id: null,
	category_name: null,
};
const fixtureTasks = [
	{ ...baseTask, id: 101, name: 'Collect community stories', project_id: 1, project_name: 'Community news' },
	{ ...baseTask, id: 102, name: 'Book the venue', project_id: 2, project_name: 'Venue planning' },
	{ ...baseTask, id: 103, name: 'Draft the agenda', project_id: null, project_name: null },
];
// ?long=1 gives the launcher-reserve checks a list that actually
// scrolls; the default stays the three rows above.
const tasks = new URLSearchParams(window.location.search).has('long')
	? [
		...fixtureTasks,
		...Array.from({ length: 37 }, (_, index) => ({
			...baseTask,
			id: 104 + index,
			name: `Scroll task ${String(index + 4).padStart(2, '0')}`,
			project_id: 1,
			project_name: 'Community news',
		})),
	]
	: fixtureTasks;

const apiClient = {
	get: async (path) => {
		if (path === 'boards/fixture/tasks') return { tasks: copy(tasks) };
		if (path === 'boards/fixture/projects') return { projects: copy(projects) };
		if (path === 'boards/fixture/statuses') return { statuses: copy(DEFAULT_TASK_STATUSES), can_manage: false };
		if (path === 'boards/fixture/categories') return { categories: [] };
		if (path === 'users/me/boards') return { boards: [{ id: 'fixture', name: 'Fixture board', display_name: 'Fixture board' }] };
		if (path === 'users') return { users: [] };
		if (path === 'boards/fixture/report') return { tasks_added: [], tasks_completed: [], missed_deadlines: [], tasks_per_person: [] };
		if (path === 'boards/fixture/work-report') return { total_seconds: 0 };
		return {};
	},
	post: async () => ({}),
	patch: async () => ({}),
	delete: async () => ({}),
};

// One real board shell with the real container-mode and fullscreen
// hooks. The controller is the smallest state BoardShell, its header,
// the project sidebar, the tab navigation, the task workspace and the
// dialog layer read; dialogs never open in this fixture.
const FixtureBoard = () => {
	const fullscreen = useBoardFullscreen();
	const container = useContainerMode();
	const [filters, setFilters] = useState({
		search: '',
		sort: 'created_at_desc',
		status: 'open',
		onlyMyTasks: false,
		archived: false,
		dependencyBlockedOnly: false,
		project: 'all',
	});
	const [currentTab, setCurrentTab] = useState('tasks');
	const [currentView, setCurrentView] = useState('compact');
	const [isSidebarOpen, setIsSidebarOpen] = useState(() => window.innerWidth >= 600);
	const [allSubtasksExpanded, setAllSubtasksExpanded] = useState(false);
	const [groupByProject, setGroupByProject] = useState(true);

	const narrow = container.narrow;
	useEffect(() => {
		if (narrow) {
			setIsSidebarOpen(false);
		}
	}, [narrow]);

	const setFilter = (key, value) => setFilters((current) => ({ ...current, [key]: value }));

	const controller = {
		containerRef: container.containerRef,
		containerMode: container.containerMode,
		narrow,
		isFullscreen: fullscreen.isFullscreen,
		fullscreenToggleRef: fullscreen.fullscreenToggleRef,
		toggleFullscreen: fullscreen.toggleFullscreen,
		isSidebarOpen,
		setIsSidebarOpen,
		toggleSidebar: () => setIsSidebarOpen((open) => !open),
		filters,
		setFilter,
		currentTab,
		setCurrentTab,
		currentView,
		setCurrentView,
		isUserBoard: false,
		workLogEnabled: true,
		data: tasks,
		isLoading: false,
		isError: false,
		error: null,
		handleTaskAction: () => {},
		allSubtasksExpanded,
		toggleAllSubtasks: () => setAllSubtasksExpanded((value) => !value),
		groupByProject,
		toggleProjectGrouping: () => setGroupByProject((value) => !value),
		selectedProjectId: filters.project,
		setSelectedProject: (projectId) => setFilter('project', projectId),
		currentProjectView: 'list',
		setCurrentProjectView: () => {},
		noteFocus: null,
		clearNoteFocus: () => {},
		dialog: null,
		closeDialogs: () => {},
		selectedNoteId: null,
		focusNote: () => {},
		isDetailModalOpen: false,
		selectedTaskId: null,
		addSubtask: () => {},
		navigateTask: () => {},
		openTask: () => {},
		openTaskDialog: () => {},
		openNoteDialog: () => {},
		openProjectDialog: () => {},
		openWorkDialog: () => {},
		openCategoryDialog: () => {},
		confirmRecurringDelete: () => {},
		isDeleting: false,
	};

	return <BoardShell controller={controller} />;
};

const Fixture = () => (
	<div>
		<div id="host-chrome" style={{ display: 'flex', gap: 16, padding: 12, background: '#dfe6ee' }}>
			<a href="#host-home">Host home</a>
			<button type="button">Host button</button>
		</div>
		<h1>Navigation keyboard fixture</h1>
		<FixtureBoard />
		{new URLSearchParams(window.location.search).has('second') && <FixtureBoard />}
	</div>
);

const client = new QueryClient({ defaultOptions: { queries: { retry: false, refetchOnWindowFocus: false } } });
createRoot(document.getElementById('root')).render(
	<ConfigProvider config={{ apiClient, boardName: 'fixture', currentUser: { id: 8, name: 'Luke' }, features: { workLog: true } }}>
		<QueryClientProvider client={client}>
			<CompletionProvider>
				<Fixture />
			</CompletionProvider>
		</QueryClientProvider>
	</ConfigProvider>
);
