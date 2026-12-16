import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { CompletionProvider } from '../../src/context/CompletionContext';
import Modal from '../../src/components/Modal';
import TaskForm from '../../src/components/TaskForm';
import ProjectForm from '../../src/components/ProjectForm';
import { DEFAULT_TASK_STATUSES } from '../../src/hooks/useTaskStatuses';

const copy = value => JSON.parse( JSON.stringify( value ) );
const requests = [];
const fixtureTasks = [
    { id: 31, name: 'Collect stories', status: 'pending', archived: 0 },
    { id: 32, name: 'Book the hall', status: 'pending', archived: 0 },
];

let mediaSelection = null;
const mediaHandlers = { select: [], close: [] };
const fireMediaEvent = event => {
    ( mediaHandlers[event] || [] ).slice().forEach( handler => handler() );
};
const mediaFrameElement = () => document.getElementById( 'fixture-media-frame' );
const hideMediaFrame = () => {
    const element = mediaFrameElement();
    if ( element ) element.hidden = true;
    window.__mediaFrameOpen = false;
};
const createMediaFrameElement = () => {
    if ( mediaFrameElement() ) return mediaFrameElement();
    const element = document.createElement( 'div' );
    element.id = 'fixture-media-frame';
    element.hidden = true;
    element.style.cssText = 'position:fixed;inset:0;background:#fff;color:#111;z-index:9999;padding:24px';
    element.innerHTML = '<h2>Media frame stub</h2>';
    const chooseButton = document.createElement( 'button' );
    chooseButton.type = 'button';
    chooseButton.textContent = 'Use fixture file';
    chooseButton.addEventListener( 'click', () => {
        mediaSelection = { id: 99, url: 'https://files.example/report.pdf', filename: 'report.pdf' };
        fireMediaEvent( 'select' );
        hideMediaFrame();
        fireMediaEvent( 'close' );
    } );
    const cancelButton = document.createElement( 'button' );
    cancelButton.type = 'button';
    cancelButton.textContent = 'Cancel media frame';
    cancelButton.addEventListener( 'click', () => {
        hideMediaFrame();
        fireMediaEvent( 'close' );
    } );
    element.append( chooseButton, cancelButton );
    document.body.append( element );
    return element;
};
window.wp = {
    media: () => {
        const frame = {
            on( event, handler ) {
                ( mediaHandlers[event] = mediaHandlers[event] || [] ).push( handler );
                return frame;
            },
            off( event, handler ) {
                mediaHandlers[event] = ( mediaHandlers[event] || [] ).filter( candidate => candidate !== handler );
                return frame;
            },
            open() {
                createMediaFrameElement().hidden = false;
                window.__mediaFrameOpen = true;
            },
            remove() {
                mediaFrameElement()?.remove();
            },
            state() {
                return {
                    get: () => ( {
                        first: () => ( {
                            toJSON: () => mediaSelection,
                        } ),
                    } ),
                };
            },
        };
        return frame;
    },
};

window.pandatask_api_settings = {
    root: `${ window.location.origin }/wp-json/pandatask/v1/`,
    nonce: 'fixture-nonce',
};

const apiClient = {
    get: async path => {
        if ( path === 'users' ) {
            if ( window.__usersShouldFail ) throw new Error( 'Users unavailable in fixture.' );
            return { users: [{ id: 8, name: 'Luke Fixture' }] };
        }
        if ( path === 'users/me/boards' ) return { boards: [{ id: 'fixture', name: 'Fixture' }] };
        if ( path.endsWith( '/projects' ) ) return { projects: [] };
        if ( path.endsWith( '/categories' ) ) return { categories: [] };
        if ( path.endsWith( '/statuses' ) ) return { statuses: copy( DEFAULT_TASK_STATUSES ), can_manage: false };
        if ( path.endsWith( '/tasks' ) ) return { tasks: copy( fixtureTasks ) };
        throw new Error( `Unexpected GET ${path}` );
    },
    post: async ( path, body ) => {
        requests.push( { path, body: copy( body ) } );
        return { task: { id: 100, ...copy( body ) } };
    },
};
window.attachmentFixture = { requests };

const queryClient = new QueryClient( { defaultOptions: { queries: { retry: false, refetchOnWindowFocus: false } } } );
const Fixture = () => {
    const [taskOpen, setTaskOpen] = useState( false );
    const [projectOpen, setProjectOpen] = useState( false );
    return (
        <main className="pandat69-root pandat69-container">
            <h1>Attachment form fixture</h1>
            <button type="button" onClick={() => setTaskOpen( true )}>Create task</button>
            <button type="button" onClick={() => setProjectOpen( true )}>Create project</button>
            <Modal isOpen={taskOpen} onClose={() => setTaskOpen( false )} title="Create task">
                {taskOpen && <TaskForm onClose={() => setTaskOpen( false )} />}
            </Modal>
            <Modal isOpen={projectOpen} onClose={() => setProjectOpen( false )} title="Create project">
                {projectOpen && <ProjectForm onClose={() => setProjectOpen( false )} />}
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
