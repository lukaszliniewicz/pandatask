import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import TaskFollowUpDialog from '../../src/components/TaskFollowUpDialog';
import '../../assets/scss/main.scss';

const queryClient = new QueryClient();
const config = { apiClient: { post: async () => { throw new Error('Fixture save failure'); } } };

const Fixture = () => {
    const [task, setTask] = useState({ id: 42, name: 'Prepare the newsletter' });
    const [isOpen, setIsOpen] = useState(false);
    const [refresh, setRefresh] = useState('No background refresh');
    const scheduleRefresh = () => {
        setRefresh('Refresh scheduled');
        window.setTimeout(() => {
            setTask(current => ({ ...current, name: 'Prepare the updated newsletter' }));
            setRefresh('Source refreshed');
        }, 15000);
    };
    return (
        <QueryClientProvider client={queryClient}>
            <ConfigProvider config={config}>
                <main className="pandat69-root">
                    <h1>Follow-up draft fixture</h1>
                    <p role="status">{refresh}</p>
                    <p>Source: {task.name} (#{task.id})</p>
                    <button onClick={scheduleRefresh}>Schedule background rename</button>
                    <button onClick={() => setTask({ id: 43, name: 'Coordinate the gathering' })}>Switch source</button>
                    <button onClick={() => setIsOpen(true)}>Open follow-up</button>
                    <TaskFollowUpDialog task={task} isOpen={isOpen} onClose={() => setIsOpen(false)} />
                </main>
            </ConfigProvider>
        </QueryClientProvider>
    );
};

createRoot(document.getElementById('root')).render(<Fixture />);
