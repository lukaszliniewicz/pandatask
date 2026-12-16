import React, { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ConfigProvider } from '@fixture-src/context/ConfigContext';
import { CompletionProvider } from '@fixture-src/context/CompletionContext';
import CompactListView from '@fixture-src/components/CompactListView';
import TaskItem from '@fixture-src/components/TaskItem';
import { useTasks } from '@fixture-src/hooks/useTasks';
import { queryKeys } from '@fixture-src/query/queryKeys';

window.fixtureRequests = [];
window.longTasks = [];
new PerformanceObserver(list => window.longTasks.push(...list.getEntries().map(entry => entry.duration)))
    .observe({type: 'longtask', buffered: true});
const client = new QueryClient({defaultOptions: {queries: {retry: false, refetchOnWindowFocus: false}}});
const call = async (path, options = {}) => {
    const params = new URLSearchParams(options.params);
    if (new URLSearchParams(location.search).has('hierarchy')) params.set('hierarchy', '1');
    const response = await fetch('/api/' + path + '?' + params, options);
    const text = await response.text();
    window.fixtureRequests.push({path, params: Object.fromEntries(params), bytes: new TextEncoder().encode(text).length});
    if (!response.ok) throw Error('Fixture request failed');
    return JSON.parse(text);
};
const apiClient = {
    get: call,
    post: (path, data) => call(path, {method: 'POST', body: JSON.stringify(data)}),
};
function Board() {
    const [search, setSearch] = useState('');
    const [description, setDescription] = useState(false);
    const {data: tasks = []} = useTasks({search});
    useEffect(() => {
        if (!tasks.length || window.fixtureReady) return;
        requestAnimationFrame(() => requestAnimationFrame(() => {
            window.fixtureReady = {at: performance.now(), elements: document.querySelectorAll('*').length};
        }));
    }, [tasks]);
    window.fixtureTasks = tasks;
    const action = (kind, task) => {
        window.lastAction = {kind, task};
        if (kind === 'edit') window.editSummary = task;
    };
    return <main className="pandat69-container">
        <h1>Task performance fixture</h1>
        <button onClick={() => setSearch(search ? '' : 'twelve')}>Toggle filter</button>
        <button onClick={() => client.invalidateQueries({queryKey: queryKeys.tasks.board('user_8')})}>Refresh tasks</button>
        <button onClick={() => setDescription(!description)}>Toggle full row</button>
        <CompactListView tasks={tasks} onTaskAction={action} allSubtasksExpanded={false} groupByProject={false}/>
        {description && tasks[0] && <ul><TaskItem task={tasks[0]} onAction={action}/></ul>}
    </main>;
}
createRoot(document.getElementById('root')).render(
    <ConfigProvider config={{apiClient, boardName: 'user_8', currentUser: {id: 8}, features: {workLog: false}}}>
        <QueryClientProvider client={client}><CompletionProvider><Board/></CompletionProvider></QueryClientProvider>
    </ConfigProvider>,
);
