import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { CompletionProvider } from '../../src/context/CompletionContext';
import { ToastProvider } from '../../src/components/ui';
import CompactTaskItem from '../../src/components/CompactTaskItem';
import DependencyFilter from '../../src/components/DependencyFilter';
import TaskItem from '../../src/components/TaskItem';
import KanbanCard from '../../src/components/KanbanCard';
import TaskSelect from '../../src/components/TaskSelect';
import TaskDetail from '../../src/components/TaskDetail';
import Modal from '../../src/components/Modal';
import TaskDetailModalMeta from '../../src/components/task-detail/TaskDetailModalMeta';
import { useBoardNavigation } from '../../src/hooks/useBoardNavigation';
import { DEFAULT_TASK_STATUSES } from '../../src/hooks/useTaskStatuses';

const copy = (value) => JSON.parse(JSON.stringify(value));
const avatar = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"><rect width="32" height="32" rx="16" fill="#dde5ef"/><text x="16" y="21" text-anchor="middle" font-family="sans-serif" font-size="13" fill="#384d68">L</text></svg>');

// Task objects mirror the server shape in API_REFERENCE.md, including
// provisional_start_date/provisional_deadline on every object.
const predecessor = (overrides = {}) => ({
    id: 964,
    name: 'Collect the stories',
    status: 'pending',
    archived: 0,
    is_blocking: true,
    ...overrides,
});

const baseTask = (overrides = {}) => ({
    id: 966,
    board_name: 'fixture',
    board_display_name: 'Fixture',
    name: 'Publish the newsletter',
    description: '<p>Send the finished newsletter to subscribers.</p>',
    description_rendered: '<p>Send the finished newsletter to subscribers.</p>',
    status: 'pending',
    status_definition: null,
    can_edit: true,
    can_edit_checklist: true,
    can_manage_roles: false,
    priority: 5,
    start_date: null,
    deadline: null,
    provisional_start_date: null,
    provisional_deadline: null,
    deadline_days_after_start: null,
    notify_deadline: 0,
    notify_days_before: 3,
    archived: 0,
    parent_task_id: null,
    parent_task_name: null,
    completed_at: null,
    created_at: '2026-12-01 09:00:00',
    updated_at: '2026-12-01 09:00:00',
    category_id: null,
    category_name: null,
    project_id: null,
    project_name: null,
    is_recurring: 0,
    recurrence_series_id: null,
    checklist: [],
    checklist_version: 1,
    comments: [],
    assigned_users: [{ id: 8, name: 'Luke', avatar }],
    assigned_user_ids: [8],
    supervisor_users: [],
    supervisor_user_ids: [],
    creator_id: 8,
    estimated_effort_seconds: null,
    follow_up_of_task_id: null,
    follow_up_of_task_name: null,
    follow_up_source_restricted: false,
    predecessors: [],
    predecessor_ids: [],
    restricted_predecessor_count: 0,
    blocking_predecessor_count: 0,
    restricted_blocking_predecessor_count: 0,
    is_blocked: false,
    ...overrides,
});

const stories = baseTask({
    id: 964,
    name: 'Collect the stories',
    status: 'pending',
    start_date: '2026-12-10',
    deadline: '2026-12-20',
});
const venue = baseTask({
    id: 965,
    name: 'Book the venue',
    status: 'in-progress',
    start_date: '2026-12-11',
    deadline: '2026-12-28',
});
const severalTask = baseTask({
    provisional_start_date: '2026-12-28',
    provisional_deadline: '2026-12-31',
    deadline_days_after_start: 3,
    is_blocked: true,
    blocking_predecessor_count: 2,
    predecessors: [predecessor(), predecessor({ id: 965, name: 'Book the venue', status: 'in-progress' })],
    predecessor_ids: [964, 965],
});
const oneTask = baseTask({
    id: 969,
    name: 'Send the newsletter',
    provisional_start_date: '2026-12-20',
    provisional_deadline: '2026-12-23',
    deadline_days_after_start: 3,
    is_blocked: true,
    blocking_predecessor_count: 1,
    predecessors: [predecessor()],
    predecessor_ids: [964],
});
const restrictedTask = baseTask({
    id: 967,
    name: 'Print the programmes',
    is_blocked: true,
    blocking_predecessor_count: 1,
    restricted_blocking_predecessor_count: 1,
    restricted_predecessor_count: 1,
});
const realTask = baseTask({
    id: 968,
    name: 'File the report',
    start_date: '2026-12-15',
    deadline: '2026-12-31',
});
const blockedTask = baseTask({
    id: 970,
    name: 'Arrange the chairs',
    status: 'blocked',
    deadline: '2026-12-19',
});
const doneTask = baseTask({
    id: 971,
    name: 'Order the printer paper',
    status: 'done',
    start_date: '2026-12-01',
    deadline: '2026-12-05',
});
// Waits on task 966, the picker preview's current task: choosing it as
// a waiting-on task for 966 would close a cycle.
const chasingTask = baseTask({
    id: 972,
    name: 'Chase the proofs',
    deadline: '2026-12-29',
    is_blocked: true,
    blocking_predecessor_count: 1,
    predecessors: [predecessor({ id: 966, name: 'Publish the newsletter' })],
    predecessor_ids: [966],
});

const allTasks = [stories, venue, severalTask, oneTask, restrictedTask, realTask, blockedTask, doneTask, chasingTask];
const tasksById = Object.fromEntries(allTasks.map((task) => [task.id, task]));

const statusError = (status, message) => Object.assign(new Error(message), { status });
const apiClient = {
    get: async (path) => {
        const taskMatch = path.match(/^tasks\/(\d+)(?:\/(.*))?$/);
        if (taskMatch) {
            const [, id, rest] = taskMatch;
            if (rest === 'history') return { history: [] };
            if (rest === 'private-note') throw statusError(403, 'Not available');
            if (rest === 'work') {
                return {
                    my_time: { specific_seconds: 0, resolution: null },
                    aggregate: { direct_seconds: 0, original_occurrence_seconds: 0, post_completion_seconds: 0, follow_up_task_count: 0, follow_up_task_seconds: 0, related_work_seconds: 0, descendant_count: 0 },
                    entries: [],
                };
            }
            if (rest === 'follow-ups') return { tasks: [] };
            if (!rest && tasksById[id]) return { task: copy(tasksById[id]) };
        }
        if (path === 'boards/fixture/tasks') return { tasks: copy(allTasks) };
        if (path === 'boards/fixture/statuses') return { statuses: copy(DEFAULT_TASK_STATUSES), can_manage: false };
        if (path === 'boards/fixture/categories') return { categories: [] };
        if (path === 'users') return { users: [{ id: 8, name: 'Luke', mention_name: 'luke', avatar }] };
        if (path === 'users/me/boards') return { boards: [{ id: 'fixture', name: 'Fixture' }] };
        if (path === 'work/activity-types') return { activity_types: [] };
        throw new Error(`Unexpected GET ${path}`);
    },
    post: async () => ({}),
    patch: async () => ({}),
    delete: async () => ({}),
};

const noop = () => {};

function PickerPreview() {
    const [selected, setSelected] = useState([]);
    return (
        <section aria-label="Task picker">
            <h2>Tasks to wait on</h2>
            <TaskSelect
                selectedTaskIds={selected}
                onChange={setSelected}
                currentTaskId={966}
                excludeDone
                inputLabel="Search for tasks to wait on"
            />
            <output aria-label="Selected tasks">{selected.join(',')}</output>
        </section>
    );
}

function DetailPreview() {
    const navigation = useBoardNavigation(false, true);
    return (
        <section aria-label="Task detail navigation">
            <h2>Board</h2>
            <button type="button" onClick={() => navigation.openTask(966)}>Open the waiting task</button>
            <Modal
                isOpen={navigation.isDetailModalOpen}
                onClose={navigation.closeTask}
                title="Task Details"
                headerMeta={<TaskDetailModalMeta taskId={navigation.selectedTaskId} />}
            >
                {navigation.selectedTaskId && (
                    <TaskDetail
                        taskId={navigation.selectedTaskId}
                        onEdit={noop}
                        onAddSubtask={noop}
                        onNavigate={(id) => navigation.openTask(id)}
                        contextInModalHeader
                    />
                )}
            </Modal>
            <p>Board stays here.</p>
        </section>
    );
}

const client = new QueryClient({ defaultOptions: { queries: { retry: false, refetchOnWindowFocus: false } } });
createRoot(document.getElementById('root')).render(
    <ConfigProvider config={{ apiClient, boardName: 'fixture', features: { workLog: false } }}>
        <QueryClientProvider client={client}>
            <ToastProvider><CompletionProvider>
                <main className="pandat69-root pandat69-container">
                    <h1>Waiting-on tasks fixture</h1>
                    <section aria-label="Chips and rows">
                        <h2>Chips and rows</h2>
                        <DependencyFilter active={false} onChange={noop} />
                        <ul className="pandat69-compact-list">
                            <CompactTaskItem task={copy(severalTask)} onAction={noop} />
                        </ul>
                        <ul>
                            <TaskItem task={copy(oneTask)} onAction={noop} />
                            <TaskItem task={copy(realTask)} onAction={noop} />
                        </ul>
                        <div className="pandat69-kanban-board" aria-label="Kanban preview">
                            <KanbanCard task={copy(restrictedTask)} onAction={noop} />
                        </div>
                    </section>
                    <PickerPreview />
                    <DetailPreview />
                </main>
            </CompletionProvider></ToastProvider>
        </QueryClientProvider>
    </ConfigProvider>
);
