import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { CompletionProvider } from '../../src/context/CompletionContext';
import { ConfirmProvider, ToastProvider } from '../../src/components/ui';
import TaskDetail from '../../src/components/TaskDetail';
import Header from '../../src/components/Header';
import CompactTaskItem from '../../src/components/CompactTaskItem';
import MonthCalendar from '../../src/components/MonthCalendar';
import Modal from '../../src/components/Modal';
import TaskDetailModalMeta from '../../src/components/task-detail/TaskDetailModalMeta';
import BoardSettings from '../../src/components/BoardSettings';
import KanbanView from '../../src/components/KanbanView';
import { useQuery } from '@tanstack/react-query';
import { queryKeys } from '../../src/query/queryKeys';
import TaskWorkspace from '../../src/components/TaskWorkspace';
import { useTasks } from '../../src/hooks/useTasks';
import { useTaskMutations } from '../../src/hooks/useTaskMutations';
import { DEFAULT_TASK_STATUSES } from '../../src/hooks/useTaskStatuses';

const mode = new URLSearchParams(window.location.search).get('mode') || 'active';
const done = ['completed', 'multi', 'untracked', 'recurrence', 'work-disabled'].includes(mode);
const copy = value => JSON.parse(JSON.stringify(value));
const avatar = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"><rect width="32" height="32" rx="16" fill="#dde5ef"/><text x="16" y="21" text-anchor="middle" font-family="sans-serif" font-size="13" fill="#384d68">L</text></svg>');
const task = {
    id: 42, creator_id: 8, board_name: 'fixture', name: 'Prepare the community newsletter',
    description: '<p>Share the next gathering, introduce our new volunteers, and invite stories from the community.</p>',
    status: done ? 'done' : 'in-progress', priority: 7,
    assigned_users: [{id: 8, name: 'Luke', avatar}], supervisor_users: [{id: 9, name: 'Alex', avatar}],
    deadline: '2026-09-25', start_date: '2026-09-12', project_name: 'Community news',
    estimated_effort_seconds: mode === 'simple' ? null : 7200,
    checklist: [{id: 'draft', text: 'Draft the introduction', checked: false}], checklist_version: 1, can_edit_checklist: true,
    recurrence_series_id: mode === 'recurrence' ? 1 : null, recurrence_sequence: 2, recurrence_scheduled_start: '2026-09-12',
    can_edit: mode !== 'forbidden', can_manage_roles: mode !== 'forbidden', category_id: 1, category_name: 'Research',
    comments: [], predecessors: [{id: 30, name: 'Collect community stories', status: 'done'}],
    successors: [{id: 77, name: 'Send the newsletter to the group', status: 'pending', archived: 0}],
};
if (mode === 'comments') {
    task.comments = [
        {id: 501, user_id: 9, user_name: 'Alex', user_avatar_url: avatar, created_at_formatted: '12 Dec 2026', can_manage: false, comment_text: 'Draft is ready. **Please check** the figures at https://example.org/newsletter-figures today.\n\n- Introduction\n- Figures\n- Closing note', comment_html_rendered: '<p>Draft is ready. <strong>Please check</strong> the figures at <a target="_blank" rel="noopener noreferrer" href="https://example.org/newsletter-figures">https://example.org/newsletter-figures</a> today.</p><ul><li>Introduction</li><li>Figures</li><li>Closing note</li></ul>'},
        ...Array.from({length: 24}, (_, index) => ({id: 502 + index, user_id: 9, user_name: 'Alex', user_avatar_url: avatar, created_at_formatted: '12 Dec 2026', can_manage: false, comment_text: `Discussion point ${index + 1}`, comment_html_rendered: `<p>Discussion point ${index + 1}</p>`})),
    ];
}
if (mode === 'long') {
    task.description = '<h2>Context and purpose</h2><p>' + 'A detailed task brief with enough context to make the work clear. '.repeat(50) + '</p><h3>Delivery requirements</h3><p>Keep the proportions readable.</p>';
    task.checklist[0].text = 'Read the complete working document, collect the decisions and open questions, then prepare a concise summary that everyone can use in the next discussion.';
}
let note = { task_id: 42, owner_user_id: 8, content: '<p>Private source trail and working context.</p>', content_rendered: '<p>Private source trail and working context.</p>', version: 1, share_with_assignees: mode === 'readonly', share_with_supervisors: false };
let noteCanEdit = true;
let createdTasks = [];
let workEntries = mode === 'simple' ? [] : [
    {id: 1, kind: 'specific', title: 'Drafting the newsletter', work_date: '2026-09-12', duration_seconds: 5400, activity_type: 'writing', capacity: 'volunteer', can_manage: true, allocations: []},
    {id: 2, kind: 'specific', title: 'Proofreading headlines', work_date: '2026-09-13', duration_seconds: 450, activity_type: 'research', capacity: 'paid', can_manage: true, allocations: []},
];
const escapeHtml = value => String(value).replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');
let denyNote = ['forbidden', 'simple'].includes(mode);
let requests = [];
let statuses = copy(DEFAULT_TASK_STATUSES);
let workTypes = [{key: 'writing', label: 'Writing', is_system: true, is_active: true}, {key: 'research', label: 'Research', is_system: true, is_active: true}];
let categories = [{id: 1, name: 'Research', board_name: 'fixture'}];
const extraTasks = ['pending', 'blocked', 'deferred', 'done'].map((status, index) => ({...task, id: 101 + index, status, name: ['Collect interviews', 'Await venue confirmation', 'Next quarter ideas', 'Publish the announcement'][index]}));
let dependencyStatus = 'pending';
let dependencyArchived = false;
let dependencyConnected = true;
const syncDependencies = () => {
    if (mode !== 'dependencies') return;
    const blocking = dependencyConnected && dependencyStatus !== 'done' && !dependencyArchived;
    task.is_blocked = blocking;
    task.blocking_predecessor_count = blocking ? 2 : 0;
    task.restricted_predecessor_count = dependencyConnected ? 1 : 0;
    task.restricted_blocking_predecessor_count = blocking ? 1 : 0;
    task.predecessors = dependencyConnected ? [{id: 30, name: 'Collect community stories', status: dependencyStatus, archived: dependencyArchived, is_blocking: blocking}] : [];
};
syncDependencies();
const historyEntries = (() => {
    if (mode !== 'history') return [];
    const beforeItems = [
        {id: 'a', text: 'Draft introduction', checked: false},
        {id: 'b', text: 'Gather stories', checked: true},
        {id: 'c', text: 'Old item', checked: false},
    ];
    const afterItems = [
        {id: 'a', text: 'Draft introduction', checked: true},
        {id: 'b', text: 'Gather stories', checked: false},
        {id: 'c', text: 'Old item', checked: false},
        {id: 'd', text: 'New item', checked: false},
    ];
    const entries = [];
    for (let id = 130; id >= 1; id--) {
        entries.push({
            id,
            user_name: 'Luke',
            field_changed: 'name',
            old_value: `Earlier name ${id}`,
            new_value: `Later name ${id}`,
            change_comment: '',
            changed_at: '2026-12-12 09:05:00',
        });
    }
    entries[0] = {
        id: 130,
        user_name: 'Luke',
        field_changed: 'task_updated_multiple',
        old_value: '',
        new_value: JSON.stringify({
            checklist: {
                from: JSON.stringify(beforeItems),
                to: JSON.stringify(afterItems),
                summary: {checked: 1, unchecked: 1, added: 1, removed: 0, edited: 0},
            },
        }),
        change_comment: '',
        changed_at: '2026-12-12 16:56:00',
    };
    return entries;
})();
let failure = false;
const statusError = (status, message) => Object.assign(new Error(message), {status});
const apiClient = {
    get: async (path, options) => {
        if (path === 'tasks/42') return {task: copy(task)};
        if (path === 'boards/fixture/tasks') return {tasks: [...(['workflow', 'dependencies'].includes(mode) ? [copy(task), ...copy(extraTasks)] : []), ...copy(createdTasks)]};
        if (path === 'boards/fixture/projects') return {projects: []};
        if (path === 'boards/fixture/statuses') return {statuses: copy(statuses), can_manage: true};
        if (path === 'boards/fixture/categories') return {categories: copy(categories)};
        if (path === 'users') return {users: [{id: 8, name: 'Luke', mention_name: 'luke', avatar}, {id: 11, name: 'Luke', mention_name: 'luke2', avatar}, {id: 9, name: 'Alex', mention_name: 'alex', avatar}, {id: 10, name: 'Morgan', mention_name: 'morgan', avatar}]};
        if (path === 'tasks/42/private-note') {
            if (denyNote) throw statusError(403, 'Not available');
            return {private_note: copy(note), can_edit: mode !== 'readonly' && noteCanEdit, history: []};
        }
        if (path === 'tasks/42/work') return {
            my_time: {specific_seconds: done ? 5400 : 7200, resolution: done ? {state: mode === 'untracked' ? 'not_tracked' : 'resolved', declared_actual_seconds: mode === 'multi' ? 5400 : 9000} : null},
            aggregate: {direct_seconds: mode === 'multi' ? 14400 : mode === 'untracked' ? 0 : done ? 9900 : mode === 'simple' ? 0 : 7200, original_occurrence_seconds: mode === 'multi' ? 14400 : mode === 'untracked' ? 0 : done ? 9000 : 7200, post_completion_seconds: mode === 'completed' ? 900 : 0, follow_up_task_count: mode === 'completed' ? 1 : 0, follow_up_task_seconds: 3600, related_work_seconds: 13500, descendant_count: 0},
            entries: copy(workEntries),
        };
        if (path === 'tasks/42/follow-ups') return {tasks: mode === 'completed' ? [{id: 80, name: 'Publish the next issue', status: 'pending'}] : []};
        if (path === 'tasks/42/history') {
            if (mode !== 'history') return {history: []};
            const params = options?.params ?? {};
            const limit = Number(params.limit) || 50;
            const beforeId = params.before_id ? Number(params.before_id) : null;
            const older = beforeId ? historyEntries.filter(entry => entry.id < beforeId) : historyEntries;
            const pageEntries = older.slice(0, limit);
            return {
                history: copy(pageEntries),
                has_more: older.length > limit,
                next_before_id: older.length > limit ? pageEntries[pageEntries.length - 1].id : null,
            };
        }
        if (path === 'tasks/42/recurrence') return {series: {active: true, next_start_date: '2026-09-19', current_task_id: 43}, occurrences: [{...task, recurrence_scheduled_start: '2026-09-12'}], has_more: false};
        if (path === 'work/activity-types') return {activity_types: copy(workTypes)};
        if (path === 'users/me/boards') return {boards: [{id: 'fixture', name: 'Fixture'}]};
        throw new Error(`Unexpected GET ${path}`);
    },
    post: async (path, body) => {
        requests.push({path, body: copy(body)});
        if (mode === 'complete-fails' && path === 'tasks/42/complete') throw statusError(500, 'The completion could not be saved. Please try again.');
        if (mode === 'dependencies' && ['tasks/30', 'tasks/30/complete', 'tasks/30/reopen'].includes(path)) {
            if (path.endsWith('/complete')) dependencyStatus = 'done';
            if (path.endsWith('/reopen')) dependencyStatus = 'pending';
            if (body.archived !== undefined) dependencyArchived = Boolean(body.archived);
            syncDependencies();
            return {task: {id: 30, board_name: 'fixture', status: dependencyStatus}};
        }
        if (path === 'tasks/42') {
            if (failure) { failure = false; throw statusError(500, 'The change could not be saved. Please try again.'); }
            Object.assign(task, body);
            if (mode === 'dependencies' && body.predecessor_ids) { dependencyConnected = body.predecessor_ids.length > 0; syncDependencies(); }
            if (body.category_id !== undefined) task.category_name = categories.find(category => Number(category.id) === Number(body.category_id))?.name || '';
            if (body.assigned_persons) { task.assigned_user_ids = body.assigned_persons; task.assigned_users = [{id: 8, name: 'Luke', avatar}, {id: 9, name: 'Alex', avatar}, {id: 10, name: 'Morgan', avatar}].filter(user => body.assigned_persons.includes(user.id)); }
            return {task: copy(task)};
        }
        if (path === 'boards/fixture/tasks') { const created = {id: 900 + createdTasks.length, name: body.name, parent_task_id: body.parent_task_id || null, project_id: body.project_id || null, board_name: body.board_name || 'fixture', status: 'pending', assigned_users: []}; createdTasks.push(created); return {task: copy(created)}; }
        if (path === 'tasks/42/comments') { const created = {id: 600 + task.comments.length, user_id: 8, user_name: 'Luke', user_avatar_url: avatar, created_at_formatted: 'just now', can_manage: true, comment_text: body.comment_text, comment_html_rendered: `<p>${escapeHtml(body.comment_text)}</p>`}; task.comments.push(created); return {comment: copy(created)}; }
        if (path === 'work/activity-types') { const type = {key: body.label.toLowerCase(), label: body.label, is_active: true, is_system: false}; workTypes.push(type); return {activity_type: copy(type)}; }
        if (path === 'boards/fixture/statuses') {
            const status = {key: body.label.toLowerCase().replaceAll(' ', '-'), label: body.label, color: body.color, is_active: true, is_system: false, version: 1, task_count: 0};
            statuses = [...statuses.filter((item) => item.key !== 'done'), status, ...statuses.filter((item) => item.key === 'done')];
            return {status: copy(status)};
        }
        if (path.startsWith('boards/fixture/statuses/')) {
            const status = statuses.find(item => item.key === path.split('/').at(-1));
            if (status.version !== body.expected_version) throw statusError(409, 'The state changed elsewhere. Reload it before saving.');
            Object.assign(status, body, {version: status.version + 1}); return {status: copy(status)};
        }
        if (path === 'boards/fixture/categories/defaults') {
            const before = categories.length;
            for (const name of ['Administration', 'Communications', 'Events', 'Governance', 'Research', 'Technology']) if (!categories.some(category => category.name === name)) categories.push({id: categories.length + 1, name, board_name: 'fixture'});
            return {categories: copy(categories), created_count: categories.length - before};
        }
        if (path === 'boards/fixture/categories') { const category = {id: categories.length + 1, name: body.name, board_name: 'fixture'}; categories.push(category); return {category}; }
        if (path.startsWith('categories/')) { const category = categories.find(item => item.id === Number(path.split('/').at(-1))); category.name = body.name; return {category}; }
        if (path === 'tasks/42/private-note') {
            if (denyNote || mode === 'readonly') throw statusError(403, 'Not available');
            if (body.expected_version !== note.version) throw statusError(409, 'Changed elsewhere');
            if (failure) { failure = false; throw statusError(500, 'Connection interrupted'); }
            note = {...note, ...body, content_rendered: body.content, version: note.version + 1};
            return {private_note: copy(note), can_edit: true, history: []};
        }
        return {};
    },
    patch: async (path, body) => { if (path.startsWith('work/activity-types/')) { const type = workTypes.find(item => item.key === path.split('/').at(-1)); Object.assign(type, body); return {activity_type: copy(type)}; } return {}; },
    put: async (path, body) => {
        if (path === 'boards/fixture/statuses') {
            const byKey = new Map(statuses.map((item) => [item.key, item]));
            const ordered = (body.order || []).filter((key) => key !== 'done' && byKey.has(key)).map((key) => byKey.get(key));
            const doneStatus = byKey.get('done');
            if (doneStatus) ordered.push(doneStatus);
            for (const item of statuses) {
                if (!ordered.includes(item)) ordered.push(item);
            }
            statuses = ordered.map((item, index) => ({...item, sort_order: (index + 1) * 10}));
            return {statuses: copy(statuses)};
        }
        return {};
    },
    delete: async path => {
        if (path.startsWith('work-entries/')) { requests.push({path, body: null}); workEntries = workEntries.filter(entry => entry.id !== Number(path.split('/').at(-1))); return {}; }
        if (path.startsWith('boards/fixture/statuses/')) {
            const status = statuses.find(item => item.key === path.split('/').at(-1));
            if (status && (status.task_count || 0) > 0) throw statusError(409, 'A task uses this status, so it cannot be deleted. Archive it instead.');
            statuses = statuses.filter(item => item.key !== status?.key);
            return {message: 'Status deleted', key: status?.key};
        }
        if (path.startsWith('work/activity-types/')) { workTypes.find(item => item.key === path.split('/').at(-1)).is_active = false; return {}; } categories = categories.filter(category => category.id !== Number(path.split('/').at(-1))); return {}; },
};
window.detailFixture = { requests, externalStateEdit: key => { const state = statuses.find(item => item.key === key); state.version++; state.label = 'External review'; }, note: () => copy(note), externalEdit: () => { note = {...note, version: note.version + 1, content: '<p>A newer saved note</p>', content_rendered: '<p>A newer saved note</p>'}; }, revoke: () => { denyNote = true; window.dispatchEvent(new Event('focus')); }, revokeCanEdit: () => { noteCanEdit = false; window.dispatchEvent(new Event('focus')); }, allowAgain: () => { denyNote = false; noteCanEdit = true; window.dispatchEvent(new Event('focus')); }, failNext: () => { failure = true; } };
const BoardPreview = () => {
    const [view, setView] = useState('compact');
    return <><Header currentTab="tasks" currentView={view} onViewChange={setView} onAddTask={() => {}} onManageCategories={() => {}} onFullscreen={() => {}} toggleSidebar={() => {}} />
        {view === 'calendar' ? <MonthCalendar tasks={[]} currentDate={new Date(2026, 10, 1)} onTaskClick={() => {}} /> : <ul className="pandat69-compact-list"><CompactTaskItem task={{...task, name: 'Review the full working document and prepare a complete summary for the trustees'}} onAction={() => {}} /></ul>}
    </>;
};
const WorkflowPreview = () => {
    const [detail, setDetail] = useState(false);
    const [settings, setSettings] = useState(false);
    const {data: tasks = []} = useQuery({queryKey: queryKeys.tasks.board('fixture'), queryFn: async () => (await apiClient.get('boards/fixture/tasks')).tasks});
    return <>
        <Header currentTab="tasks" currentView="kanban" onViewChange={() => {}} onAddTask={() => {}} onManageCategories={() => setSettings(true)} onFullscreen={() => {}} toggleSidebar={() => {}} />
        <KanbanView tasks={tasks} onTaskAction={() => setDetail(true)} />
        <div className="fixture-clipped-list" style={{overflow: 'hidden', height: '72px', border: '1px solid #ccd3dd', marginTop: '20px'}}><ul className="pandat69-compact-list"><CompactTaskItem task={task} onAction={() => setDetail(true)} /></ul></div>
        <button type="button" onClick={() => setDetail(true)}>Open task details</button>
        <Modal isOpen={detail} title="Task details" headerMeta={<TaskDetailModalMeta taskId={42} />} onClose={() => setDetail(false)}>{detail && <TaskDetail taskId={42} contextInModalHeader onEdit={() => {}} onNavigate={() => {}} />}</Modal>
        <Modal isOpen={settings} title="Board settings" onClose={() => setSettings(false)}><BoardSettings /></Modal>
    </>;
};

const DependencyPreview = () => {
    const [view, setView] = useState('compact');
    const [detail, setDetail] = useState(false);
    const [filters, setFilters] = useState({status: '', search: '', project: 'all', dependencyBlockedOnly: false});
    const {data: tasks = [], isLoading} = useTasks();
    const {completeTask, reopenTask, updateTask} = useTaskMutations();
    return <>
        <div className="fixture-controls" aria-label="Dependency test controls">
            <button onClick={() => completeTask.mutate({id: 30, noPersonalWork: true})}>Complete prerequisites</button>
            <button onClick={() => reopenTask.mutate({id: 30, status: 'pending', reason: 'Fixture reopening'})}>Reopen prerequisites</button>
            <button onClick={() => updateTask.mutate({id: 30, data: {archived: 1}})}>Archive prerequisites</button>
            <button onClick={() => updateTask.mutate({id: 30, data: {archived: 0}})}>Unarchive prerequisites</button>
            <button onClick={() => updateTask.mutate({id: 42, data: {predecessor_ids: []}})}>Remove dependencies</button>
            <button onClick={() => setDetail(value => !value)}>Toggle task details</button>
        </div>
        <Header currentTab="tasks" currentView={view} onViewChange={setView} onAddTask={() => {}} onManageCategories={() => {}} onFullscreen={() => {}} toggleSidebar={() => {}} />
        <TaskWorkspace currentView={view} tasks={tasks} isLoading={isLoading} filters={filters} onFilterChange={(key, value) => setFilters(current => ({...current, [key]: value}))} onTaskAction={() => setDetail(true)} />
        {detail && <TaskDetail taskId={42} onNavigate={() => {}} />}
    </>;
};

const client = new QueryClient({defaultOptions: {queries: {retry: false, refetchOnWindowFocus: false}}});
createRoot(document.getElementById('root')).render(
    <ConfigProvider config={mode === 'my-tasks' ? {apiClient, boardName: 'user_8', currentUser: {id: 8, name: 'Luke'}, features: {workLog: true}} : {apiClient, boardName: 'fixture', features: {workLog: !['work-disabled', 'complete-fails'].includes(mode)}}}>
        <QueryClientProvider client={client}><ToastProvider><ConfirmProvider><CompletionProvider>
            <main className="pandat69-root pandat69-container">{mode === 'dependencies' ? <DependencyPreview /> : mode === 'workflow' ? <WorkflowPreview /> : mode === 'board' || mode === 'my-tasks' ? <BoardPreview /> : mode === 'long' ? <Modal isOpen title="Task details" headerMeta={<TaskDetailModalMeta taskId={42} />} onClose={() => {}}><TaskDetail taskId={42} contextInModalHeader onEdit={() => {}} onNavigate={() => {}} /></Modal> : <TaskDetail taskId={42} onEdit={() => {}} onAddSubtask={() => {}} onNavigate={() => {}} />}</main>
        </CompletionProvider></ConfirmProvider></ToastProvider></QueryClientProvider>
    </ConfigProvider>
);
