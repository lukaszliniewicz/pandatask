import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { DndContext } from '@dnd-kit/core';
import { AppearanceProvider } from '../../src/appearance/AppearanceContext';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { CompletionProvider } from '../../src/context/CompletionContext';
import { DEFAULT_TASK_STATUSES } from '../../src/hooks/useTaskStatuses';
import TaskForm from '../../src/components/TaskForm';
import ProjectForm from '../../src/components/ProjectForm';
import TaskCompletionDialog from '../../src/components/TaskCompletionDialog';
import TaskFollowUpDialog from '../../src/components/TaskFollowUpDialog';
import ReopenTaskDialog from '../../src/components/ReopenTaskDialog';
import TaskMoveDialog from '../../src/components/TaskMoveDialog';
import InboxView from '../../src/components/InboxView';
import NoteForm from '../../src/components/notes/NoteForm';
import NoteTaskAction from '../../src/components/notes/NoteTaskAction';
import NotePublication from '../../src/components/notes/NotePublication';
import NoteCollection from '../../src/components/notes/NoteCollection';
import WorkEntryForm from '../../src/components/work/WorkEntryForm';
import WorkLogFilters from '../../src/components/work/WorkLogFilters';
import WorkReportView from '../../src/components/work/WorkReportView';
import BoardSettings from '../../src/components/BoardSettings';
import KanbanColumn from '../../src/components/KanbanColumn';
import ToastProvider from '../../src/components/ui/Toast';
import { ConfirmProvider } from '../../src/components/ui/ConfirmDialog';
import '../../assets/scss/main.scss';
import '../../assets/scss/components/_notes.scss';
import '../../assets/scss/components/_work-reporting.scss';

// Stub API shapes mirror the existing fixtures (task-attachment-form,
// notes-ui, work-allocation, task-move): statuses carry can_manage,
// boards are {id, name, display_name, kind}, work types are
// {key, label, is_active}. ?fail=1 makes every POST fail, for error states.
const copy = (value) => JSON.parse(JSON.stringify(value));
const params = new URLSearchParams(window.location.search);
const failPosts = params.get('fail') === '1';
// ?pickerError=1 fails picker loads every time (screenshots);
// ?pickerError=once fails the first searched people request only, so
// typing a name fails, Retry recovers, and results then load. The
// initial empty-search load succeeds: the people pickers query it on
// mount, before anyone types.
const pickerErrorMode = params.get('pickerError');
let pickerFailureUsed = false;
const shouldFailPickerRequest = (options) => {
    if (pickerErrorMode === '1') return true;
    const search = options?.params?.get?.('search') || '';
    if (pickerErrorMode === 'once' && search && !pickerFailureUsed) {
        pickerFailureUsed = true;
        return true;
    }
    return false;
};
let fixtureCategories = [{ id: 8, name: 'Research' }, { id: 9, name: 'Reading' }];
const fixtureTasks = [
    { id: 31, name: 'Collect stories', status: 'pending', archived: 0 },
    { id: 32, name: 'Book the hall', status: 'pending', archived: 0 },
];
const fixtureNote = {
    id: 101,
    scope: 'board',
    board_name: 'group_7',
    owner_user_id: 1,
    created_by: 1,
    updated_by: 1,
    title: 'Fixture note',
    content: '<p>Fixture body</p>',
    instructions: 'Fixture instructions',
    category_id: 8,
    format_version: 1,
    version: 1,
    can_edit: true,
    can_purge: true,
    trashed_at: null,
    sources: [
        {
            id: 5,
            kind: 'manual',
            namespace: 'pandatask-capture:v1',
            external_id: 'fixture-source',
            title: 'Desktop source',
            locator: {
                observation: {
                    application: 'Writer',
                    window: 'Fixture draft',
                    document_title: 'Fixture document',
                },
            },
        },
    ],
    references: [],
    assets: [],
    frontend_url: '/?note=101',
};

const apiClient = {
    get: async (path, options) => {
        if (path === 'users') {
            if (shouldFailPickerRequest(options)) throw new Error('Fixture picker load failure');
            return { users: [{ id: 8, name: 'Luke Fixture' }, { id: 9, name: 'Jo Morgan' }] };
        }
        if (path === 'users/me/boards') {
            return {
                boards: [
                    { id: 'user_1', name: 'My private board', display_name: 'My private board', kind: 'personal' },
                    { id: 'group_7', name: 'Example Group', display_name: 'Example Group', kind: 'group' },
                ],
            };
        }
        if (path === 'users/me/inbox') {
            return {
                tasks: [{ id: 55, name: 'Captured item', inbox_state: 'untriaged', capture_source: 'pandatask_quick_add', capture_url: '' }],
                pagination: { has_more: false, next_offset: null },
            };
        }
        if (path === 'users/me/inbox/delegates') {
            return { delegates: [{ user_id: 8, role: 'contributor' }] };
        }
        if (path === 'users/me/inbox/shared-with-me') {
            return { inboxes: [{ owner_user_id: 9, owner_name: 'Jo Morgan', can_read: true, can_submit: true }] };
        }
        if (path === 'work/activity-types') {
            return {
                activity_types: [
                    { key: 'research', label: 'Research', is_active: true },
                    { key: 'writing', label: 'Writing', is_active: true },
                ],
            };
        }
        if (path === 'notes') {
            return { notes: [], total: 0, page: 1, per_page: 30, total_pages: 1 };
        }
        if (path.startsWith('notes/')) {
            return { note: copy(fixtureNote) };
        }
        if (/^tasks\/\d+\/completion-open-work$/.test(path)) {
            // ?openWork=1 gives the completion fixture open work to list (I-09).
            return params.get('openWork') === '1'
                ? {
                      open_subtasks: [{ id: 43, name: 'Book the hall', status: 'pending' }],
                      open_subtask_count: 1,
                      unchecked_checklist_items: [
                          { id: 'i1', text: 'Send invitations' },
                          { id: 'i2', text: 'Confirm caterer' },
                      ],
                      unchecked_checklist_count: 2,
                  }
                : {
                      open_subtasks: [],
                      open_subtask_count: 0,
                      unchecked_checklist_items: [],
                      unchecked_checklist_count: 0,
                  };
        }
        if (/^tasks\/\d+\/work$/.test(path)) {
            return {
                my_time: { specific_seconds: 1800, resolution: null },
                can_complete_without_personal_time: true,
            };
        }
        if (path.endsWith('/projects')) return { projects: [] };
        if (path.endsWith('/categories')) {
            return { categories: copy(fixtureCategories) };
        }
        if (path.endsWith('/statuses')) {
            return { statuses: copy(DEFAULT_TASK_STATUSES), can_manage: true };
        }
        if (path.endsWith('/tasks')) {
            if (shouldFailPickerRequest(options)) throw new Error('Fixture picker load failure');
            return { tasks: copy(fixtureTasks) };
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
    post: async (path, body) => {
        if (failPosts) throw new Error('Fixture save failure');
        if (path.endsWith('move-preview')) {
            return {
                plan: {
                    can_move: true,
                    noop: false,
                    source_board: 'group_7',
                    destination_board: body.destination_board,
                    mode: body.mode || 'strict',
                    incompatibilities: {},
                    preserved: [],
                    update: { board_name: body.destination_board },
                },
            };
        }
        if (path.endsWith('/move')) {
            return {
                plan: { can_move: true, incompatibilities: {}, preserved: [] },
                task: { id: 42, name: 'Fixture task', board_name: body.destination_board },
            };
        }
        if (path.endsWith('/categories')) {
            const category = { id: 10, name: body.name };
            fixtureCategories = [...fixtureCategories, category];
            return { category: copy(category) };
        }
        if (path === 'notes') {
            return { note: { ...copy(fixtureNote), ...copy(body), id: 102 }, persisted: true };
        }
        if (path.includes('/actions')) {
            return {
                note: copy(fixtureNote),
                task: { id: 301, name: body.name, board_name: body.board_name, frontend_url: '/?task=301' },
                persisted: true,
            };
        }
        if (path.includes('/publish')) {
            return { note: { ...copy(fixtureNote), id: 102, scope: 'board', board_name: body.board_name }, persisted: true };
        }
        if (path.startsWith('notes/')) return { note: copy(fixtureNote) };
        if (path === 'users/me/work-entries') return { entry: { id: 7, ...copy(body) } };
        if (path.includes('inbox')) return { task: { id: 56, name: body?.name || 'Captured item' } };
        if (path.startsWith('tasks/')) return { task: { id: 100, ...copy(body) } };
        if (path.endsWith('/projects')) return { project: { id: 9, ...copy(body) } };
        return {};
    },
    put: async () => ({}),
};

const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false, refetchOnWindowFocus: false }, mutations: { retry: false } },
});
const config = {
    apiClient,
    boardName: 'group_7',
    currentUser: { id: 1, name: 'Luke Fixture', is_administrator: false },
    captureAccount: 'form-layout-fixture|1',
    text: {},
    features: { workLog: true, workAreas: false },
};

const task = { id: 42, name: 'Fixture task', board_name: 'group_7', status: 'pending' };

const WorkFiltersFixture = () => {
    const [selection, setSelection] = useState({
        search: '',
        board_name: '',
        project_id: '',
        category_id: '',
        work_area_id: '',
        activity_type: '',
        capacity: '',
        kind: '',
        sort: 'work_date:desc',
    });
    const report = {
        total_seconds: 5400,
        entry_count: 3,
        active_days: 2,
        unallocated_seconds: 600,
        residual_seconds: 0,
        duration_basis: 'entry',
        daily_breakdown: [{ work_date: '2026-12-12', duration_seconds: 3600, entry_count: 2 }],
        board_breakdown: [{ id: 'group_7', name: 'Example Group', duration_seconds: 5400 }],
        activity_breakdown: [],
        capacity_breakdown: [],
        category_breakdown: [],
        project_breakdown: [],
        task_breakdown: [],
        work_area_breakdown: null,
        user_id: 1,
        start_date: '2026-12-01',
        end_date: '2026-12-12',
    };
    return (
        <>
            <WorkLogFilters
                selection={selection}
                onChange={(name, value) => setSelection((current) => ({ ...current, [name]: value }))}
                onReset={() => setSelection((current) => ({ ...current, search: '' }))}
                options={{
                    boards: [{ id: 'group_7' }, { id: 'user_1' }],
                    projects: [{ id: 3, name: 'Gathering', board_name: 'group_7' }],
                    categories: [{ id: 8, name: 'Research' }],
                    work_areas: [],
                }}
                activityTypes={[{ key: 'research', label: 'Research', is_active: true }]}
                boards={[
                    { id: 'group_7', name: 'Example Group', display_name: 'Example Group' },
                    { id: 'user_1', name: 'My private board', display_name: 'My private board' },
                ]}
            />
            <div style={{ marginTop: 24 }}>
                <WorkReportView
                    report={report}
                    activityTypes={[{ key: 'research', label: 'Research' }]}
                    boards={[{ id: 'group_7', name: 'Example Group' }]}
                />
            </div>
            <div style={{ marginTop: 24 }}>
                <NoteCollection />
            </div>
        </>
    );
};

const surface = params.get('form') || 'task';

const Fixture = () => {
    const [owner, setOwner] = useState(null);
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
                                        <h1>Form layout fixture</h1>
                                        {surface === 'task' && <TaskForm onClose={() => {}} />}
                                        {surface === 'project' && <ProjectForm onClose={() => {}} />}
                                        {surface === 'completion' && (
                                            <TaskCompletionDialog task={task} onClose={() => {}} onOpenTask={() => {}} canOpenTask />
                                        )}
                                        {surface === 'followup' && (
                                            <TaskFollowUpDialog task={task} isOpen onClose={() => {}} onCreated={() => {}} />
                                        )}
                                        {surface === 'reopen' && (
                                            <ReopenTaskDialog task={task} onClose={() => {}} />
                                        )}
                                        {surface === 'move' && (
                                            <TaskMoveDialog task={task} isOpen onClose={() => {}} onMoved={() => {}} />
                                        )}
                                        {surface === 'inbox' && <InboxView />}
                                        {surface === 'note' && <NoteForm onSaved={() => {}} />}
                                        {surface === 'note-actions' && (
                                            <>
                                                <NoteTaskAction note={fixtureNote} onChanged={async () => {}} onBusyChange={() => {}} onLockChange={() => {}} />
                                                <div style={{ marginTop: 24 }}>
                                                    <NotePublication note={fixtureNote} onPublished={() => {}} onChanged={async () => {}} onBusyChange={() => {}} onLockChange={() => {}} />
                                                </div>
                                            </>
                                        )}
                                        {surface === 'work' && (
                                            <WorkEntryForm
                                                initialValues={{
                                                    title: 'Coordinate autumn gathering',
                                                    activity_type: 'research',
                                                    duration_seconds: 1800,
                                                    work_date: '2026-12-12',
                                                    allocations: [],
                                                }}
                                                onSaved={() => {}}
                                            />
                                        )}
                                        {surface === 'board-settings' && <BoardSettings />}
                                        {surface === 'filters' && <WorkFiltersFixture />}
                                        {surface === 'kanban' && (
                                            <DndContext>
                                                <KanbanColumn
                                                    status="pending"
                                                    title="Pending"
                                                    color="#64748b"
                                                    tasks={[]}
                                                    columns={[
                                                        { key: 'pending', label: 'Pending' },
                                                        { key: 'in-progress', label: 'In progress' },
                                                    ]}
                                                    onGoToColumn={() => {}}
                                                />
                                            </DndContext>
                                        )}
                                    </main>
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
