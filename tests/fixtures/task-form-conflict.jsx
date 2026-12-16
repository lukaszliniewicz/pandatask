import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { CompletionProvider } from '../../src/context/CompletionContext';
import Modal from '../../src/components/Modal';
import TaskForm from '../../src/components/TaskForm';
import { DEFAULT_TASK_STATUSES } from '../../src/hooks/useTaskStatuses';

const copy = value => JSON.parse( JSON.stringify( value ) );
const requests = [];
const fixtureTasks = [
    { id: 31, name: 'Collect stories', status: 'pending', archived: 0 },
    { id: 42, name: 'Fixture task', status: 'pending', archived: 0 },
];

let serverTask = {
    id: 42,
    board_name: 'fixture',
    name: 'Original name',
    description: '',
    status: 'pending',
    task_type: 'task',
    priority: 5,
    assigned_user_ids: [ 8 ],
    supervisor_user_ids: [],
    predecessor_ids: [],
    is_recurring: 0,
    updated_at: '2026-12-12 10:00:00',
};
let successfulSaves = 0;

let failNextSave = false;
let failNextSaveDelay = 0;
window.__failNextSave = (delay = 0) => { failNextSave = true; failNextSaveDelay = delay; };

window.__conflictRequests = requests;
window.__setServerTask = ( patch ) => {
    serverTask = { ...serverTask, ...patch };
    return copy( serverTask );
};

const apiClient = {
    get: async path => {
        if ( path === 'users' ) return { users: [{ id: 8, name: 'Luke Fixture' }] };
        if ( path === 'users/me/boards' ) return { boards: [{ id: 'fixture', name: 'Fixture' }] };
        if ( path.endsWith( '/projects' ) ) return { projects: [] };
        if ( path.endsWith( '/categories' ) ) return { categories: [] };
        if ( path.endsWith( '/statuses' ) ) return { statuses: copy( DEFAULT_TASK_STATUSES ), can_manage: false };
        if ( path === 'tasks/42' ) return { task: copy( serverTask ) };
        if ( path.endsWith( '/tasks' ) ) return { tasks: copy( fixtureTasks ) };
        throw new Error( `Unexpected GET ${path}` );
    },
    post: async ( path, body ) => {
        requests.push( { path, body: copy( body ) } );
        if ( path !== 'tasks/42' ) {
            throw new Error( `Unexpected POST ${path}` );
        }
        if ( failNextSave ) {
            failNextSave = false;
            const delay = failNextSaveDelay;
            failNextSaveDelay = 0;
            if ( delay ) await new Promise( ( resolve ) => setTimeout( resolve, delay ) );
            throw Object.assign( new Error( 'Fixture save failure' ), { status: 500 } );
        }
        if ( body.expected_updated_at !== serverTask.updated_at ) {
            const error = new Error( 'This task changed while you were editing.' );
            error.status = 409;
            error.code = 'pandatask_task_conflict';
            error.details = {
                status: 409,
                expected_updated_at: body.expected_updated_at ?? null,
                current_updated_at: serverTask.updated_at,
            };
            throw error;
        }
        successfulSaves += 1;
        serverTask = {
            ...serverTask,
            name: body.name ?? serverTask.name,
            updated_at: `2026-12-12 12:00:0${successfulSaves}`,
        };
        return { task: copy( serverTask ) };
    },
};

const queryClient = new QueryClient( { defaultOptions: { queries: { retry: false, refetchOnWindowFocus: false } } } );
const Fixture = () => {
    const [editOpen, setEditOpen] = useState( false );
    return (
        <main className="pandat69-root pandat69-container">
            <h1>Task form conflict fixture</h1>
            <button type="button" onClick={() => setEditOpen( true )}>Edit fixture task</button>
            <Modal isOpen={editOpen} onClose={() => setEditOpen( false )} title="Edit Task">
                {editOpen && <TaskForm task={{ id: 42 }} onClose={() => setEditOpen( false )} />}
            </Modal>
        </main>
    );
};
createRoot( document.getElementById( 'root' ) ).render(
    <ConfigProvider config={{ apiClient, boardName: 'fixture', currentUser: { id: 1 }, text: {}, features: { workLog: false } }}>
        <QueryClientProvider client={queryClient}>
            <CompletionProvider>
                <Fixture />
            </CompletionProvider>
        </QueryClientProvider>
    </ConfigProvider>
);
