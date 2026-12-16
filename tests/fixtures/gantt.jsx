import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import GanttView from '../../src/components/GanttView';
import { Button, Menu, MenuItem } from '../../src/components/ui';
import '../../assets/scss/main.scss';

const defaultTasks = [
    { id: 1, name: 'Autumn gathering', status: 'in-progress', start_date: '2026-10-04', deadline: '2026-10-12' },
    { id: 2, parent_task_id: 1, name: 'Confirm venue', status: 'done', start_date: '2026-10-04', deadline: '2026-10-05' },
    { id: 3, parent_task_id: 1, name: 'Send invitations', status: 'pending', start_date: '2026-10-05', deadline: '2026-10-07', predecessor_ids: [ 2 ] },
    { id: 4, name: 'Prepare programme', status: 'pending', start_date: '2026-10-08', deadline: '2026-10-11', predecessor_ids: [ 3 ] },
    { id: 5, name: 'Unscheduled follow-up', status: 'pending' },
    { id: 6, name: 'Completed unrelated work', status: 'done', deadline: '2026-10-06' },
];

const formatDay = (date) => date.toISOString().slice(0, 10);

// A century-spanning board: the bounded 1096-day window is centred on
// the focus date, and today (fixed by the test clock) sits inside it.
const boundedTasks = [
    { id: 1, name: 'Ancient task', status: 'pending', start_date: '1900-01-01', deadline: '1900-01-02' },
    ...Array.from({ length: 40 }, (_, index) => {
        const start = new Date(Date.UTC(2026, 8, 1) + index * 86400000);
        const end = new Date(start.getTime() + 2 * 86400000);
        return {
            id: 10 + index,
            name: `Filler ${String(index + 1).padStart(2, '0')}`,
            status: 'pending',
            start_date: formatDay(start),
            deadline: formatDay(end),
        };
    }),
    { id: 2, name: 'Today task', status: 'in-progress', start_date: '2026-10-05', deadline: '2026-10-20' },
    { id: 3, name: 'Warning parent', status: 'pending', start_date: '2026-11-10', deadline: '2026-11-12' },
    { id: 4, parent_task_id: 3, name: 'Outside child', status: 'pending', start_date: '2026-11-01', deadline: '2026-11-02' },
    { id: 5, name: 'Far future task', status: 'pending', start_date: '2200-01-01', deadline: '2200-01-02' },
];

const params = new URLSearchParams(window.location.search);
const tasks = params.get('scene') === 'bounded' ? boundedTasks : defaultTasks;
const withMenu = params.has('menu');

const Fixture = () => {
    const [selection, setSelection] = useState('No task selected');
    return (
        <main className="pandat69-root">
            <h1>Gantt acceptance fixture</h1>
            <p role="status">{selection}</p>
            {withMenu && (
                <Menu
                    label="Fixture menu"
                    trigger={<Button variant="secondary" size="sm">Fixture menu</Button>}
                >
                    <MenuItem checked>Open tasks</MenuItem>
                    <MenuItem>Done tasks</MenuItem>
                </Menu>
            )}
            <GanttView tasks={tasks} onTaskAction={(action, task) => setSelection(`${action}: ${task.name}`)} />
        </main>
    );
};

createRoot(document.getElementById('root')).render(<Fixture />);
