import React, { useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import WorkEntryForm from '../../src/components/work/WorkEntryForm';
import '../../assets/scss/main.scss';

const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
});
const tasks = [
    { id: 42, name: 'Prepare gathering', status: 'in-progress', archived: 0 },
    { id: 43, name: 'Publish programme', status: 'pending', archived: 0 },
    { id: 44, name: 'Follow up invitations', status: 'pending', archived: 0 },
];
const initialValues = {
    title: 'Coordinate autumn gathering', activity_type: 'research',
    duration_seconds: 3600, work_date: '2026-10-05',
    allocations: [{ task_id: 42, seconds: 1200 }],
};

const Fixture = () => {
    const failNext = useRef(false);
    const renamed = useRef(false);
    const [payload, setPayload] = useState(null);
    const [saved, setSaved] = useState('No entry saved');
    const [attempts, setAttempts] = useState(0);
    const edit = new URLSearchParams(window.location.search).has('edit');
    const save = async (data) => {
        setPayload(data);
        setAttempts(count => count + 1);
        if (failNext.current) {
            failNext.current = false;
            throw new Error('Fixture save failure');
        }
        return { id: 7, ...data };
    };
    const config = {
        currentUser: { id: 1 }, boardName: 'user_1',
        apiClient: {
            get: async (route) => {
                if (route === 'work/activity-types') return { activity_types: [{ key: 'research', label: 'Research', is_active: true }] };
                if (route === 'users/me/boards') return { boards: [{ id: 'group_7', name: 'Gathering committee' }, { id: 'user_1', name: 'My private board' }] };
                if (route === 'boards/user_1/tasks') return { tasks: tasks.map(task => ({ ...task, name: renamed.current ? `${task.name} (updated)` : task.name })) };
                const match = /^tasks\/(42|43|44)\/work$/.exec(route);
                if (match) return { my_time: {
                    specific_seconds: 2400,
                    resolution: match[1] === '44' ? null : {
                        state: 'resolved', declared_actual_seconds: match[1] === '42' ? 3600 : 2400,
                    },
                } };
                throw new Error(`Unexpected fixture route: ${route}`);
            },
            post: async (route, data) => {
                if (route !== 'users/me/work-entries') throw new Error(`Unexpected fixture route: ${route}`);
                return { entry: await save(data) };
            },
        },
    };
    return (
        <QueryClientProvider client={queryClient}>
            <ConfigProvider config={config}>
                <main className="pandat69-root"
                    style={{ background: 'var(--pandatask-color-canvas)', color: 'var(--pandatask-color-text)', padding: 24 }}>
                    <h1>Work allocation acceptance</h1>
                    <p role="status">{saved} · {attempts} save attempts · {edit ? 'Edit' : 'Create'} mode</p>
                    <button type="button" onClick={() => { failNext.current = true; }}>Fail next save</button>
                    <button type="button" onClick={() => {
                        renamed.current = true;
                        queryClient.invalidateQueries();
                    }}>Refresh task names</button>
                    <WorkEntryForm
                        initialValues={initialValues}
                        onSaved={entry => setSaved(`Saved entry #${entry.id}`)}
                        onSubmitOverride={edit ? save : null}
                    />
                    <details><summary>Last submitted payload</summary><pre>{JSON.stringify(payload, null, 2)}</pre></details>
                </main>
            </ConfigProvider>
        </QueryClientProvider>
    );
};
createRoot(document.getElementById('root')).render(<Fixture />);
