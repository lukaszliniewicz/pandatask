import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { AppearanceProvider } from '../../src/appearance/AppearanceContext';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { CompletionProvider } from '../../src/context/CompletionContext';
import Header from '../../src/components/Header';
import BoardSettings from '../../src/components/BoardSettings';
import FilterBar from '../../src/components/FilterBar';
import TaskForm from '../../src/components/TaskForm';
import WorkLogView from '../../src/components/WorkLogView';
import WorkTypeManager from '../../src/components/work/WorkTypeManager';
import Modal from '../../src/components/Modal';
import ToastProvider from '../../src/components/ui/Toast';
import { ConfirmProvider } from '../../src/components/ui/ConfirmDialog';
import '../../assets/scss/main.scss';

// Board settings acceptance fixture. ?manage=0 renders a member who cannot
// manage the board; the default is a board manager. Status objects mirror
// the statuses endpoint shape, including sort_order and task_count.
const copy = (value) => JSON.parse(JSON.stringify(value));
const params = new URLSearchParams(window.location.search);
const canManage = params.get('manage') !== '0';
const statusError = (status, message) => Object.assign(new Error(message), { status });
const slugify = (text) => text.trim().toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');

let statuses = [
    { key: 'pending', label: 'Pending', color: '#b7791f', is_active: true, is_system: true, version: 0, sort_order: 10, task_count: 4 },
    { key: 'in-progress', label: 'In progress', color: '#384d68', is_active: true, is_system: true, version: 0, sort_order: 20, task_count: 3 },
    { key: 'blocked', label: 'Blocked', color: '#b44545', is_active: true, is_system: true, version: 0, sort_order: 30, task_count: 1 },
    { key: 'deferred', label: 'Deferred', color: '#76628d', is_active: true, is_system: true, version: 0, sort_order: 40, task_count: 1 },
    { key: 'in-review', label: 'In review', color: '#64748b', is_active: true, is_system: false, version: 1, sort_order: 50, task_count: 2 },
    { key: 'old-review', label: 'Old review', color: '#64748b', is_active: false, is_system: false, version: 2, sort_order: 60, task_count: 0 },
    { key: 'used-old', label: 'Used old status', color: '#64748b', is_active: false, is_system: false, version: 2, sort_order: 65, task_count: 3 },
    { key: 'done', label: 'Done', color: '#3e8d63', is_active: true, is_system: true, version: 0, sort_order: 70, task_count: 5 },
];
let categories = [
    { id: 1, name: 'Research', board_name: 'fixture' },
    { id: 2, name: 'Events', board_name: 'fixture' },
];
let workTypes = [
    { key: 'research', label: 'Research', is_active: true, is_system: true },
    { key: 'writing', label: 'Writing', is_active: true, is_system: true },
];
const pickerTasks = [
    { id: 31, name: 'Collect stories', status: 'pending', archived: 0 },
];
const emptyReport = {
    total_seconds: 0,
    entry_count: 0,
    active_days: 0,
    unallocated_seconds: 0,
    residual_seconds: 0,
    duration_basis: 'entry',
    daily_breakdown: [],
    board_breakdown: [],
    activity_breakdown: [],
    capacity_breakdown: [],
    category_breakdown: [],
    project_breakdown: [],
    task_breakdown: [],
    work_area_breakdown: null,
    filter_options: { boards: [], categories: [], projects: [], work_areas: [] },
    start_date: '2026-11-13',
    end_date: '2026-12-12',
};

const apiClient = {
    get: async (path) => {
        if (path === 'boards/fixture/statuses') return { statuses: copy(statuses), can_manage: canManage };
        if (path === 'boards/fixture/categories') return { categories: copy(categories) };
        if (path === 'boards/fixture/projects') return { projects: [] };
        if (path === 'boards/fixture/tasks') return { tasks: copy(pickerTasks) };
        if (path === 'boards/fixture/potential-parents') return { parent_tasks: [] };
        if (path === 'users/me/boards') {
            return {
                boards: [
                    { id: 'user_8', name: 'My private board', display_name: 'My private board', kind: 'personal' },
                    { id: 'fixture', name: 'Fixture board', display_name: 'Fixture board', kind: 'group' },
                ],
            };
        }
        if (path === 'users') return { users: [] };
        if (path === 'work/activity-types') return { activity_types: copy(workTypes) };
        if (path === 'users/me/work-entries') return { entries: [], pagination: { has_more: false, next_offset: null } };
        if (path === 'users/me/work-report') return copy(emptyReport);
        if (path === 'users/me/work-log-sharing') return { shared_group_ids: [], groups: [] };
        if (path === 'users/me/work-suggestions') return { suggestions: [] };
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
        if (path.startsWith('tasks/')) return { task: { id: 31, name: 'Collect stories', board_name: 'fixture', status: 'pending' } };
        return {};
    },
    post: async (path, body = {}) => {
        if (path === 'boards/fixture/statuses') {
            const status = {
                key: slugify(body.label),
                label: body.label,
                color: body.color,
                is_active: true,
                is_system: false,
                version: 1,
                sort_order: statuses.filter((item) => item.key !== 'done').length * 10 + 10,
                task_count: 0,
            };
            statuses = [
                ...statuses.filter((item) => item.key !== 'done'),
                status,
                statuses.find((item) => item.key === 'done'),
            ];
            return { status: copy(status) };
        }
        const statusUpdate = path.match(/^boards\/fixture\/statuses\/(.+)$/);
        if (statusUpdate) {
            const key = decodeURIComponent(statusUpdate[1]);
            const status = statuses.find((item) => item.key === key);
            if (!status || status.version !== body.expected_version) {
                throw statusError(409, 'The status changed elsewhere. Reload it before saving.');
            }
            Object.assign(status, body, { version: status.version + 1 });
            delete status.expected_version;
            return { status: copy(status) };
        }
        if (path === 'boards/fixture/categories') {
            const category = { id: categories.length + 3, name: body.name, board_name: 'fixture' };
            categories = [...categories, category];
            return { category: copy(category) };
        }
        if (path === 'boards/fixture/categories/defaults') {
            const before = categories.length;
            for (const name of ['Administration', 'Communications', 'Governance', 'Technology']) {
                if (!categories.some((category) => category.name === name)) {
                    categories = [...categories, { id: categories.length + 3, name, board_name: 'fixture' }];
                }
            }
            return { categories: copy(categories), created_count: categories.length - before };
        }
        if (path.startsWith('categories/')) {
            const category = categories.find((item) => item.id === Number(path.split('/')[1]));
            if (category) category.name = body.name;
            return { category: copy(category) };
        }
        if (path === 'work/activity-types') {
            const type = { key: slugify(body.label), label: body.label, is_active: true, is_system: false };
            workTypes = [...workTypes, type];
            return { activity_type: copy(type) };
        }
        if (path.startsWith('tasks/')) return { task: { id: 100, ...copy(body) } };
        return {};
    },
    put: async (path, body = {}) => {
        if (path === 'boards/fixture/statuses') {
            const byKey = new Map(statuses.map((status) => [status.key, status]));
            const ordered = (body.order || [])
                .filter((key) => key !== 'done' && byKey.has(key))
                .map((key) => byKey.get(key));
            const done = byKey.get('done');
            if (done) ordered.push(done);
            for (const status of statuses) {
                if (!ordered.includes(status)) ordered.push(status);
            }
            statuses = ordered.map((status, index) => ({ ...status, sort_order: (index + 1) * 10 }));
            return { statuses: copy(statuses) };
        }
        return {};
    },
    patch: async (path, body = {}) => {
        if (path.startsWith('work/activity-types/')) {
            const type = workTypes.find((item) => item.key === decodeURIComponent(path.split('/').at(-1)));
            if (type) Object.assign(type, body);
            return { activity_type: copy(type) };
        }
        return {};
    },
    delete: async (path) => {
        const statusDelete = path.match(/^boards\/fixture\/statuses\/(.+)$/);
        if (statusDelete) {
            const key = decodeURIComponent(statusDelete[1]);
            const status = statuses.find((item) => item.key === key);
            if (status && status.task_count > 0) {
                throw statusError(409, 'A task uses this status, so it cannot be deleted. Archive it instead.');
            }
            statuses = statuses.filter((item) => item.key !== key);
            return { message: 'Status deleted', key };
        }
        if (path.startsWith('work/activity-types/')) {
            const type = workTypes.find((item) => item.key === decodeURIComponent(path.split('/').at(-1)));
            if (type) type.is_active = false;
            return {};
        }
        categories = categories.filter((category) => category.id !== Number(path.split('/').at(-1)));
        return {};
    },
};

const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false, refetchOnWindowFocus: false }, mutations: { retry: false } },
});
const config = {
    apiClient,
    boardName: 'fixture',
    currentUser: { id: 8, name: 'Luke Fixture', is_administrator: false },
    features: { workLog: true },
};

const Fixture = () => {
    const [owner, setOwner] = useState(null);
    const [settingsOpen, setSettingsOpen] = useState(false);
    const [workTypesOpen, setWorkTypesOpen] = useState(false);
    const [filters, setFilters] = useState({ search: '', status: '', project: 'all', sort: 'name_asc', dependencyBlockedOnly: false, onlyMyTasks: false });
    const [view, setView] = useState('list');
    return (
        <div
            ref={setOwner}
        >
            <AppearanceProvider owner={owner}>
                <QueryClientProvider client={queryClient}>
                    <ConfigProvider config={config}>
                        <CompletionProvider>
                            <ToastProvider>
                                <ConfirmProvider>
                                    <main className="pandat69-container" style={{ padding: 24 }}>
                                        <section aria-label="Board header">
                                            <Header
                                                currentTab="tasks"
                                                currentView={view}
                                                onViewChange={setView}
                                                onAddTask={() => {}}
                                                onManageCategories={() => setSettingsOpen(true)}
                                                onFullscreen={() => {}}
                                                toggleSidebar={() => {}}
                                                isSidebarOpen={false}
                                                workLogEnabled
                                                isFullscreen={false}
                                            />
                                        </section>
                                        <section aria-label="Status filter" style={{ marginTop: 24 }}>
                                            <h2>Status filter</h2>
                                            <FilterBar
                                                filters={filters}
                                                onFilterChange={(key, value) => setFilters((current) => ({ ...current, [key]: value }))}
                                            />
                                        </section>
                                        <section aria-label="Task form" style={{ marginTop: 24 }}>
                                            <h2>Task form</h2>
                                            <TaskForm onClose={() => {}} />
                                        </section>
                                        <section aria-label="Personal work log" style={{ marginTop: 24 }}>
                                            <WorkLogView
                                                onLogWork={() => {}}
                                                onManageWorkTypes={() => setWorkTypesOpen(true)}
                                                onOpenTask={() => {}}
                                            />
                                        </section>
                                    </main>
                                    <Modal
                                        isOpen={settingsOpen}
                                        onClose={() => setSettingsOpen(false)}
                                        fixedHeight
                                        title="Board settings"
                                    >
                                        {settingsOpen && <BoardSettings />}
                                    </Modal>
                                    <Modal
                                        isOpen={workTypesOpen}
                                        onClose={() => setWorkTypesOpen(false)}
                                        title="Manage work types"
                                    >
                                        <WorkTypeManager />
                                    </Modal>
                                </ConfirmProvider>
                            </ToastProvider>
                        </CompletionProvider>
                    </ConfigProvider>
                </QueryClientProvider>
            </AppearanceProvider>
        </div>
    );
};

createRoot(document.getElementById('root')).render(<Fixture />);
