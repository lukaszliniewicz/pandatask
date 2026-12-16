import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { useForm } from 'react-hook-form';
import { QueryClient, QueryClientProvider, useQuery } from '@tanstack/react-query';
import { AppearanceProvider } from '../../src/appearance/AppearanceContext';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { queryKeys } from '../../src/query/queryKeys';
import Modal from '../../src/components/Modal';
import { Combobox, Menu, MenuItem } from '../../src/components/ui';
import UserSelect from '../../src/components/UserSelect';
import TaskSelect from '../../src/components/TaskSelect';
import CategoryManager from '../../src/components/CategoryManager';
import TaskStatusManager from '../../src/components/TaskStatusManager';
import WorkTypeManager from '../../src/components/work/WorkTypeManager';
import TaskFormTabs from '../../src/components/task-form/TaskFormTabs';
import TaskGeneralFields from '../../src/components/task-form/TaskGeneralFields';
import TaskChecklist from '../../src/components/task-detail/TaskChecklist';
import TaskPrivateNote from '../../src/components/task-detail/TaskPrivateNote';
import TaskComments from '../../src/components/task-detail/TaskComments';
import { DEFAULT_TASK_STATUSES } from '../../src/hooks/useTaskStatuses';
import '../../assets/scss/main.scss';

const copy = (value) => JSON.parse(JSON.stringify(value));
const avatar = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"><rect width="32" height="32" rx="16" fill="#dde5ef"/><text x="16" y="21" text-anchor="middle" font-family="sans-serif" font-size="13" fill="#384d68">L</text></svg>');

const users = [
    { id: 8, name: 'Ada Example', mention_name: 'ada', avatar },
    { id: 9, name: 'Ben Example', mention_name: 'ben', avatar },
    { id: 10, name: 'Cara Example', mention_name: 'cara', avatar },
];

const pickerTasks = [
    { id: 964, name: 'Collect the stories', status: 'pending', archived: 0 },
    { id: 965, name: 'Book the venue', status: 'in-progress', archived: 0 },
    { id: 966, name: 'Publish the newsletter', status: 'pending', archived: 0 },
    { id: 968, name: 'File the report', status: 'pending', archived: 0 },
];

let categories = [
    { id: 1, name: 'Events' },
    { id: 2, name: 'Research' },
];
let nextCategoryId = 3;

let statusesState = copy(DEFAULT_TASK_STATUSES);
let workTypesState = [
    { key: 'research', label: 'Research', is_system: true, is_active: true },
    { key: 'writing', label: 'Writing', is_system: true, is_active: true },
];
const slugify = (text) => text.trim().toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');

let checklistTask = {
    id: 42,
    name: 'Publish the newsletter',
    board_name: 'fixture',
    status: 'pending',
    checklist: [
        { id: 'links', text: 'Check links', checked: false },
        { id: 'test-email', text: 'Send test email', checked: false },
        { id: 'schedule', text: 'Schedule delivery', checked: false },
    ],
    checklist_version: 1,
    can_edit_checklist: true,
    recurrence_series_id: null,
};

let commentsTask = {
    id: 9,
    name: 'Publish the newsletter',
    comments: [
        { id: 501, comment_text: 'First comment', user_name: 'Ada Example', user_avatar_url: avatar, created_at_formatted: '12 Dec 2026', can_manage: true },
    ],
};
let nextCommentId = 502;

let noteState = {
    can_edit: true,
    private_note: {
        content: '',
        content_rendered: '',
        share_with_assignees: false,
        share_with_supervisors: false,
        version: 1,
    },
    history: [],
};

const delay = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

const apiClient = {
    get: async (path, options = {}) => {
        if (path === 'users') {
            const params = options.params;
            const search = (params?.get?.('search') || '').toLowerCase();
            const include = new Set((params?.getAll?.('include[]') || []).map(Number));
            return {
                users: users.filter((user) => user.name.toLowerCase().includes(search) || include.has(user.id)),
            };
        }
        if (path === 'boards/fixture/tasks') {
            return { tasks: copy(pickerTasks) };
        }
        if (path === 'boards/fixture/statuses') {
            return { statuses: copy(statusesState), can_manage: true };
        }
        if (path === 'work/activity-types') {
            return { activity_types: copy(workTypesState) };
        }
        if (path === 'boards/fixture/categories') {
            return { categories: copy(categories) };
        }
        if (path === 'boards/fixture/potential-parents') {
            return { parent_tasks: copy(pickerTasks) };
        }
        if (path === 'tasks/42') {
            return { task: copy(checklistTask) };
        }
        if (path === 'tasks/9') {
            return { task: copy(commentsTask) };
        }
        if (path === 'tasks/7/private-note') {
            return copy(noteState);
        }
        throw new Error(`Unexpected GET: ${path}`);
    },
    post: async (path, body = {}) => {
        if (path === 'boards/fixture/statuses') {
            await delay(30);
            const created = { key: slugify(body.label), label: body.label, color: body.color, is_active: true, is_system: false, version: 1, task_count: 0 };
            statusesState = [...statusesState.filter((status) => status.key !== 'done'), created, ...statusesState.filter((status) => status.key === 'done')];
            return {};
        }
        const statusUpdate = path.match(/^boards\/fixture\/statuses\/(.+)$/);
        if (statusUpdate) {
            await delay(30);
            statusesState = statusesState.map((status) => (status.key === decodeURIComponent(statusUpdate[1])
                ? { ...status, label: body.label ?? status.label, color: body.color ?? status.color, is_active: body.is_active ?? status.is_active }
                : status));
            return {};
        }
        if (path === 'work/activity-types') {
            await delay(30);
            const activityType = { key: slugify(body.label), label: body.label, is_system: false, is_active: true };
            workTypesState = [...workTypesState, activityType];
            return { activity_type: copy(activityType) };
        }
        if (path === 'boards/fixture/categories') {
            const category = { id: nextCategoryId, name: body.name };
            nextCategoryId += 1;
            categories = [...categories, category];
            return { category: copy(category) };
        }
        if (path.startsWith('categories/')) {
            const id = Number(path.split('/')[1]);
            categories = categories.map((category) => (category.id === id ? { ...category, name: body.name } : category));
            return {};
        }
        if (path === 'boards/fixture/categories/defaults') {
            return { created_count: 0 };
        }
        if (path === 'tasks/42/checklist') {
            await delay(30);
            checklistTask = {
                ...checklistTask,
                checklist: copy(body.items),
                checklist_version: checklistTask.checklist_version + 1,
            };
            return {
                checklist: copy(checklistTask.checklist),
                checklist_version: checklistTask.checklist_version,
                checklist_total: checklistTask.checklist.length,
                checklist_checked: checklistTask.checklist.filter((item) => item.checked).length,
                can_edit_checklist: true,
            };
        }
        if (path === 'tasks/9/comments') {
            await delay(30);
            const comment = {
                id: nextCommentId,
                comment_text: body.comment_text,
                user_name: 'Ada Example',
                user_avatar_url: avatar,
                created_at_formatted: '12 Dec 2026',
                can_manage: true,
            };
            nextCommentId += 1;
            commentsTask = { ...commentsTask, comments: [...commentsTask.comments, comment] };
            return { comment: copy(comment) };
        }
        if (path === 'tasks/7/private-note') {
            await delay(30);
            noteState = {
                ...noteState,
                private_note: {
                    ...noteState.private_note,
                    content: body.content,
                    content_rendered: body.content,
                    version: noteState.private_note.version + 1,
                },
            };
            return copy(noteState);
        }
        throw new Error(`Unexpected POST: ${path}`);
    },
    patch: async (path, body = {}) => {
        const match = path.match(/^work\/activity-types\/(.+)$/);
        if (match) {
            await delay(30);
            workTypesState = workTypesState.map((type) => (type.key === decodeURIComponent(match[1])
                ? { ...type, label: body.label ?? type.label, is_active: body.is_active ?? type.is_active }
                : type));
            return { activity_type: copy(workTypesState.find((type) => type.key === decodeURIComponent(match[1]))) };
        }
        throw new Error(`Unexpected PATCH: ${path}`);
    },
    put: async (path, body = {}) => {
        if (path === 'boards/fixture/statuses') {
            await delay(30);
            const byKey = new Map(statusesState.map((status) => [status.key, status]));
            const ordered = (body.order || []).filter((key) => key !== 'done' && byKey.has(key)).map((key) => byKey.get(key));
            const done = byKey.get('done');
            if (done) ordered.push(done);
            for (const status of statusesState) {
                if (!ordered.includes(status)) ordered.push(status);
            }
            statusesState = ordered.map((status, index) => ({ ...status, sort_order: (index + 1) * 10 }));
            return { statuses: copy(statusesState) };
        }
        const commentMatch = path.match(/^comments\/(\d+)$/);
        if (commentMatch) {
            const id = Number(commentMatch[1]);
            await delay(30);
            commentsTask = {
                ...commentsTask,
                comments: commentsTask.comments.map((comment) => (comment.id === id ? { ...comment, comment_text: body.comment_text } : comment)),
            };
            return { comment: copy(commentsTask.comments.find((comment) => comment.id === id)) };
        }
        throw new Error(`Unexpected PUT: ${path}`);
    },
    delete: async (path) => {
        const statusMatch = path.match(/^boards\/fixture\/statuses\/(.+)$/);
        if (statusMatch) {
            const key = decodeURIComponent(statusMatch[1]);
            const status = statusesState.find((item) => item.key === key);
            if (status && (status.task_count || 0) > 0) {
                throw Object.assign(new Error('A task uses this status, so it cannot be deleted. Archive it instead.'), { status: 409 });
            }
            statusesState = statusesState.filter((item) => item.key !== key);
            return { message: 'Status deleted', key };
        }
        const activityMatch = path.match(/^work\/activity-types\/(.+)$/);
        if (activityMatch) {
            workTypesState = workTypesState.map((type) => (type.key === decodeURIComponent(activityMatch[1]) ? { ...type, is_active: false } : type));
            return {};
        }
        const categoryMatch = path.match(/^categories\/(\d+)$/);
        if (categoryMatch) {
            categories = categories.filter((category) => category.id !== Number(categoryMatch[1]));
            return {};
        }
        throw new Error(`Unexpected DELETE: ${path}`);
    },
};

const PeoplePicker = ({ inputLabel }) => {
    const [selected, setSelected] = useState([]);
    return (
        <UserSelect
            selectedUserIds={selected}
            onChange={setSelected}
            inputLabel={inputLabel}
        />
    );
};

const TaskPickerMultiple = () => {
    const [selected, setSelected] = useState([]);
    return (
        <TaskSelect
            selectedTaskIds={selected}
            onChange={setSelected}
            currentTaskId={966}
            inputLabel="Search for tasks to wait on"
        />
    );
};

const TaskPickerSingle = () => {
    const [selected, setSelected] = useState('');
    return (
        <TaskSelect
            selectedTaskIds={selected}
            onChange={setSelected}
            currentTaskId={966}
            mode="single"
            inputLabel="Search for a parent task"
        />
    );
};

const FruitCombobox = () => {
    const [value, setValue] = useState('');
    return (
        <div>
            <Combobox
                id="fk-fruit"
                label="Fruit"
                placeholder="Choose a fruit"
                value={value}
                onChange={setValue}
                options={[
                    { value: 'apple', label: 'Apple' },
                    { value: 'apricot', label: 'Apricot' },
                    { value: 'cherry', label: 'Cherry' },
                ]}
            />
            <p>Picked fruit: {value || 'none'}</p>
        </div>
    );
};

const DialogDemo = () => {
    const [open, setOpen] = useState(false);
    const [removerOpen, setRemoverOpen] = useState(false);
    const [pickerOpen, setPickerOpen] = useState(false);
    const [menuDialogOpen, setMenuDialogOpen] = useState(false);
    const [menuAction, setMenuAction] = useState('');
    return (
        <section aria-label="Dialog focus">
            <h2>Dialog focus</h2>
            <button type="button" className="pandat69-button" onClick={() => setOpen(true)}>Open focus dialog</button>{' '}
            {!removerOpen && (
                <button type="button" className="pandat69-button" onClick={() => setRemoverOpen(true)}>Open dialog that removes its opener</button>
            )}{' '}
            <button type="button" className="pandat69-button" onClick={() => setPickerOpen(true)}>Open picker dialog</button>{' '}
            <button type="button" className="pandat69-button" onClick={() => setMenuDialogOpen(true)}>Open menu dialog</button>

            <Modal isOpen={open} onClose={() => setOpen(false)} title="Focus dialog">
                <label htmlFor="fk-dialog-field">Dialog field</label>
                <input id="fk-dialog-field" type="text" />
            </Modal>
            <Modal isOpen={removerOpen} onClose={() => setRemoverOpen(false)} title="Remover dialog">
                <label htmlFor="fk-remover-field">Remover field</label>
                <input id="fk-remover-field" type="text" />
            </Modal>
            <Modal isOpen={pickerOpen} onClose={() => setPickerOpen(false)} title="Picker dialog">
                <PeoplePicker inputLabel="Search people in dialog" />
            </Modal>
            <Modal isOpen={menuDialogOpen} onClose={() => setMenuDialogOpen(false)} title="Menu dialog">
                <p>Choose an action.</p>
                <Menu
                    label="Dialog actions"
                    trigger={<button type="button" className="pandat69-button">Dialog actions</button>}
                >
                    <MenuItem onClick={() => setMenuAction('Menu action chosen')}>Refresh list</MenuItem>
                </Menu>
                {menuAction && <p role="status">{menuAction}</p>}
            </Modal>
        </section>
    );
};

const TabsDemo = () => {
    const [activeTab, setActiveTab] = useState('general');
    return (
        <section aria-label="Task form tabs">
            <h2>Task form tabs</h2>
            <TaskFormTabs activeTab={activeTab} errors={{}} fieldPrefix="fk" onChange={setActiveTab} />
            <p>Active tab: {activeTab}</p>
        </section>
    );
};

const CategoriesDemo = () => {
    const [open, setOpen] = useState(false);
    return (
        <section aria-label="Categories">
            <h2>Categories</h2>
            <button type="button" className="pandat69-button" onClick={() => setOpen(true)}>Open board settings</button>
            <Modal isOpen={open} onClose={() => setOpen(false)} title="Board settings">
                <CategoryManager />
            </Modal>
        </section>
    );
};

const StatesDemo = () => {
    const [open, setOpen] = useState(false);
    return (
        <section aria-label="Task states">
            <h2>Task states</h2>
            <button type="button" className="pandat69-button" onClick={() => setOpen(true)}>Open task states</button>
            <Modal isOpen={open} onClose={() => setOpen(false)} title="Task states dialog">
                <TaskStatusManager />
            </Modal>
        </section>
    );
};

const WorkTypesDemo = () => (
    <section aria-label="Work types">
        <h2>Work types</h2>
        <WorkTypeManager />
    </section>
);

const CategoryCreateDemo = () => {
    const [showCategoryInput, setShowCategoryInput] = useState(false);
    const [newCategoryName, setNewCategoryName] = useState('');
    const [demoCategories, setDemoCategories] = useState([{ id: 1, name: 'Events' }]);
    const { register, control, setValue, watch } = useForm({
        defaultValues: {
            name: '',
            task_type: 'task',
            description: '',
            status: 'pending',
            priority: 5,
            estimated_effort_hours: '',
            project_id: '',
            category_id: '',
            parent_task_id: '',
            bug_url: '',
        },
    });
    const parentTaskId = watch('parent_task_id');
    const taskType = watch('task_type');
    return (
        <section aria-label="New category in task form">
            <h2>New category in task form</h2>
            <TaskGeneralFields
                active
                canManageCategories
                categories={demoCategories}
                statuses={DEFAULT_TASK_STATUSES}
                control={control}
                createCategory={{ isPending: false }}
                errors={{}}
                fieldPrefix="fkcat"
                isEdit={false}
                isUserBoard={false}
                newCategoryName={newCategoryName}
                onCancelCategory={() => { setShowCategoryInput(false); setNewCategoryName(''); }}
                onCreateCategory={() => {
                    const created = { id: 2, name: newCategoryName.trim() };
                    setDemoCategories((current) => [...current, created]);
                    setShowCategoryInput(false);
                    setNewCategoryName('');
                    setValue('category_id', created.id);
                }}
                onNewCategoryNameChange={setNewCategoryName}
                onShowCategoryInput={() => setShowCategoryInput(true)}
                parentTaskId={parentTaskId}
                projects={[]}
                register={register}
                showCategoryInput={showCategoryInput}
                targetBoard="fixture"
                task={null}
                taskType={taskType}
                userBoards={[]}
            />
        </section>
    );
};

const ChecklistDemo = () => {
    const { data } = useQuery({ queryKey: queryKeys.task(42), queryFn: async () => (await apiClient.get('tasks/42')).task });
    if (!data) return <p>Loading checklist…</p>;
    return (
        <section aria-label="Checklist">
            <h2>Checklist</h2>
            <TaskChecklist task={data} />
        </section>
    );
};

const CommentsDemo = () => {
    const { data } = useQuery({ queryKey: queryKeys.task(9), queryFn: async () => (await apiClient.get('tasks/9')).task });
    if (!data) return <p>Loading comments…</p>;
    return (
        <section aria-label="Discussion">
            <h2>Discussion</h2>
            <TaskComments task={data} embedded />
        </section>
    );
};

const AsyncMenuDialog = () => {
    const [menuOpen, setMenuOpen] = useState(false);
    const [dialogOpen, setDialogOpen] = useState(false);
    return (
        <section aria-label="Menu to dialog">
            <h2>Menu to dialog</h2>
            <Menu
                label="Move options"
                open={menuOpen}
                onOpenChange={setMenuOpen}
                trigger={<button type="button" className="pandat69-button">Move options</button>}
            >
                <MenuItem
                    closeOnSelect={false}
                    onClick={async () => {
                        setDialogOpen(true);
                        await delay(120);
                        setMenuOpen(false);
                    }}
                >
                    Move task
                </MenuItem>
            </Menu>
            <Modal isOpen={dialogOpen} onClose={() => setDialogOpen(false)} title="Move task">
                <label htmlFor="fk-move-field">Destination</label>
                <input id="fk-move-field" type="text" />
            </Modal>
        </section>
    );
};

const SyncMenuDialog = () => {
    const [dialogOpen, setDialogOpen] = useState(false);
    return (
        <section aria-label="Sync menu to dialog">
            <Menu
                label="Sync options"
                trigger={<button type="button" className="pandat69-button">Sync options</button>}
            >
                <MenuItem onClick={() => setDialogOpen(true)}>Open sync dialog</MenuItem>
            </Menu>
            <Modal isOpen={dialogOpen} onClose={() => setDialogOpen(false)} title="Sync move dialog">
                <label htmlFor="fk-sync-field">Sync destination</label>
                <input id="fk-sync-field" type="text" />
            </Modal>
        </section>
    );
};

const Fixture = () => {
    const [owner, setOwner] = useState(null);
    return (
        <div
            ref={setOwner}
            style={{ '--pandatask-font-family': '"Board Font", serif' }}
        >
            <AppearanceProvider owner={owner}>
                <main className="pandat69-root pandat69-container" data-testid="board">
                    <h1>Focus and keyboard fixture</h1>
                    <DialogDemo />
                    <TabsDemo />
                    <section aria-label="People picker">
                        <h2>People picker</h2>
                        <PeoplePicker inputLabel="Search people" />
                    </section>
                    <section aria-label="Task pickers">
                        <h2>Task pickers</h2>
                        <h3>Tasks to wait on</h3>
                        <TaskPickerMultiple />
                        <h3>Parent task</h3>
                        <TaskPickerSingle />
                    </section>
                    <section aria-label="Fruit combobox">
                        <h2>Fruit combobox</h2>
                        <FruitCombobox />
                    </section>
                    <CategoriesDemo />
                    <StatesDemo />
                    <WorkTypesDemo />
                    <CategoryCreateDemo />
                    <ChecklistDemo />
                    <section aria-label="Working note">
                        <h2>Working note</h2>
                        <TaskPrivateNote task={{ id: 7, description: '' }} />
                    </section>
                    <CommentsDemo />
                    <AsyncMenuDialog />
                    <SyncMenuDialog />
                </main>
            </AppearanceProvider>
        </div>
    );
};

const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, refetchOnWindowFocus: false } } });

createRoot(document.getElementById('root')).render(
    <ConfigProvider config={{ apiClient, boardName: 'fixture', currentUser: { id: 8 } }}>
        <QueryClientProvider client={queryClient}>
            <Fixture />
        </QueryClientProvider>
    </ConfigProvider>
);
