import React, { useEffect, useId, useMemo, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useConfig } from '../context/ConfigContext';
import { useTasks } from '../hooks/useTasks';
import { taskStatusDefinition, useTaskStatuses } from '../hooks/useTaskStatuses';
import { useDebouncedValue } from '../hooks/useDebouncedValue';
import { getDatedPredecessorIds, wouldCreatePredecessorCycle } from '../taskFormModel.mjs';
import { wouldCreateTaskCycle } from '../utils';
import { useFocusAfterRemoval } from '../utils/focusNeighbour';
import Icon from './Icon';
import { Button, Combobox } from './ui';
import { __, _n, sprintf } from '@wordpress/i18n';

const EMPTY_SELECTED_TASK_IDS = [];

const TaskSelect = ({
    selectedTaskIds = EMPTY_SELECTED_TASK_IDS,
    onChange,
    currentTaskId,
    excludeDone = false,
    mode = 'multiple',
    overrideBoardName,
    projectId,
    showDependencyBulkActions = false,
    inputLabel
}) => {
    const [search, setSearch] = useState('');
    const [isOpen, setIsOpen] = useState(false);
    const [refusalMessage, setRefusalMessage] = useState('');
    const searchId = useId().replace(/[^a-z0-9_-]/gi, '');
    const rootRef = useRef(null);
    const focusAfterRemoval = useFocusAfterRemoval(rootRef);
    // Single mode swaps the combobox for a chip (and back on remove), so
    // the focused input unmounts either way; pendingFocus says where
    // focus should land once the swap has rendered.
    const pendingFocusRef = useRef(null);

    const { apiClient, boardName: contextBoardName } = useConfig();
    const activeBoard = overrideBoardName || contextBoardName;
    const isServerSearch = mode === 'single';
    const { data: tasks, isLoading: isTasksLoading, isError: isTasksError, refetch: refetchTasks } = useTasks(
        { status: '' },
        overrideBoardName,
        { enabled: !isServerSearch }
    );
    const debouncedSearch = useDebouncedValue(search);
    const selectedSingleId = isServerSearch && selectedTaskIds
        ? parseInt(selectedTaskIds, 10)
        : 0;
    const { data: parentTasks, isLoading: isParentLoading, isError: isParentError, refetch: refetchParents } = useQuery({
        queryKey: [
            'potential-parents',
            activeBoard,
            debouncedSearch,
            currentTaskId || 0,
            selectedSingleId || 0,
        ],
        queryFn: async ({ signal }) => {
            const params = new URLSearchParams();
            params.set('search', debouncedSearch);
            params.set('limit', '20');
            if (currentTaskId) {
                params.set('current_task_id', String(currentTaskId));
            }
            if (selectedSingleId) {
                params.set('task_id', String(selectedSingleId));
            }
            const response = await apiClient.get(
                `boards/${activeBoard}/potential-parents`,
                { params, signal }
            );
            return response.parent_tasks || [];
        },
        enabled: isServerSearch && !!activeBoard && (isOpen || !!selectedSingleId),
        staleTime: 30000,
    });
    const pickerTasks = isServerSearch ? parentTasks : tasks;
    const isLoading = isServerSearch ? isParentLoading : isTasksLoading;
    const isLoadError = isServerSearch ? isParentError : isTasksError;
    const { statuses } = useTaskStatuses(overrideBoardName);
    const statusLabelFor = (task) => taskStatusDefinition(task, statuses).label;

    const selectedTaskIdSet = useMemo(
        () => new Set(
            (Array.isArray(selectedTaskIds) ? selectedTaskIds : [selectedTaskIds])
                .filter(Boolean)
                .map((id) => Number(id))
        ),
        [selectedTaskIds]
    );

    // A parent pick must not close a hierarchy loop, and a waiting-on
    // pick must not close a waiting-on loop (or put a task below its
    // own descendant). The server rejects both at save; refusing the
    // pick here says why straight away (B-05).
    const wouldCycle = (taskId) => {
        if (!currentTaskId) {
            return false;
        }
        const graphTasks = pickerTasks || [];
        if (mode === 'single') {
            return wouldCreateTaskCycle(graphTasks, currentTaskId, taskId);
        }
        return wouldCreatePredecessorCycle(graphTasks, currentTaskId, taskId) ||
            wouldCreateTaskCycle(graphTasks, currentTaskId, taskId);
    };

    const toggleTask = (taskId) => {
        const id = parseInt(taskId, 10);
        const alreadySelected = mode === 'single'
            ? parseInt(selectedTaskIds, 10) === id
            : selectedTaskIdSet.has(id);

        if (!alreadySelected && wouldCycle(id)) {
            const candidate = (pickerTasks || []).find((task) => parseInt(task.id, 10) === id);
            setRefusalMessage(sprintf(
                /* translators: %s: task name. */
                __( '“%s” was not chosen because it would create a cycle.', 'pandatask' ),
                candidate?.name || __( 'That task', 'pandatask' )
            ));
            return;
        }
        setRefusalMessage('');

        if (mode === 'single') {
            focusAfterRemoval.remember();
            pendingFocusRef.current = 'picked';
            onChange(id);
            setIsOpen(false);
        } else {
            let newSelection;
            if (selectedTaskIdSet.has(id)) {
                newSelection = selectedTaskIds.filter(tid => tid !== id);
            } else {
                newSelection = [...selectedTaskIds, id];
            }
            onChange(newSelection);
        }
        setSearch('');
    };

    // Retry a failed load. The suggestions list stays closed while
    // the error stands (see the open prop below), so this button is
    // reachable; when a retry succeeds the button unmounts, so focus
    // returns to the search input instead of dropping to <body>.
    const handleRetryLoad = async (event) => {
        focusAfterRemoval.remember(event.currentTarget);
        const result = isServerSearch ? await refetchParents() : await refetchTasks();
        if (result && !result.isError) {
            focusAfterRemoval.restore({ fallbackSelector: 'input[role="combobox"]', preferFallback: true });
        }
    };

    const handleRemoveSingle = () => {
        focusAfterRemoval.remember();
        pendingFocusRef.current = 'removed';
        setRefusalMessage('');
        onChange('');
    };

    const filteredTasks = pickerTasks ? pickerTasks.filter(t =>
        (currentTaskId ? t.id != currentTaskId : true) &&
        (isServerSearch || t.name.toLowerCase().includes(search.toLowerCase())) &&
        t.archived != 1 &&
        (!excludeDone || t.status !== 'done')
    ) : [];

    const projectPredecessorIds = useMemo(
        () => getDatedPredecessorIds({
            tasks,
            currentTaskId,
            projectId,
            scope: 'project'
        }),
        [tasks, currentTaskId, projectId]
    );
    const boardPredecessorIds = useMemo(
        () => getDatedPredecessorIds({
            tasks,
            currentTaskId,
            scope: 'board'
        }),
        [tasks, currentTaskId]
    );
    const addPredecessors = (taskIds) => {
        const addableIds = taskIds.filter((id) => !wouldCycle(id));
        const skippedCount = taskIds.length - addableIds.length;
        if (skippedCount > 0) {
            setRefusalMessage(sprintf(
                /* translators: %d: number of tasks not added. */
                _n(
                    '%d task was not added because it would create a cycle.',
                    '%d tasks were not added because they would create a cycle.',
                    skippedCount,
                    'pandatask'
                ),
                skippedCount
            ));
        } else {
            setRefusalMessage('');
        }
        const nextSelection = new Set(selectedTaskIdSet);
        addableIds.forEach((id) => nextSelection.add(id));
        onChange(Array.from(nextSelection));
    };
    const unselectedProjectCount = projectPredecessorIds.filter((id) => !selectedTaskIdSet.has(id)).length;
    const unselectedBoardCount = boardPredecessorIds.filter((id) => !selectedTaskIdSet.has(id)).length;

    let selectedTasksDisplay = [];
    if (mode === 'single') {
        if (selectedTaskIds) {
            const found = pickerTasks?.find(t => parseInt(t.id, 10) === parseInt(selectedTaskIds, 10));
            if (found) selectedTasksDisplay = [found];
        }
    } else {
        selectedTasksDisplay = tasks
            ? tasks.filter(t => selectedTaskIdSet.has(parseInt(t.id, 10)))
            : [];
    }

    useEffect(() => {
        if (pendingFocusRef.current === 'picked' && selectedTasksDisplay.length > 0) {
            pendingFocusRef.current = null;
            focusAfterRemoval.restore('[data-focus-return="task-select-remove"]');
        } else if (pendingFocusRef.current === 'removed' && selectedTasksDisplay.length === 0) {
            pendingFocusRef.current = null;
            focusAfterRemoval.restore('input[role="combobox"]');
        }
    }, [selectedTasksDisplay.length, focusAfterRemoval]);

    const isSelectedTask = (task) => {
        if (mode === 'single') {
            return parseInt(selectedTaskIds, 10) === parseInt(task.id, 10);
        }
        return selectedTaskIdSet.has(parseInt(task.id, 10));
    };

    const options = filteredTasks
        .filter((task) => !isSelectedTask(task))
        .map((task) => ({ value: task.id, label: task.name, status: statusLabelFor(task) }));

    return (
        <div ref={rootRef}>
            {mode === 'single' && selectedTasksDisplay.length > 0 && (
                <div className="pandat69-ui-combobox-chips">
                    {selectedTasksDisplay.map(task => (
                        <span key={task.id} className="pandat69-ui-combobox-chip">
                            <span className="pandat69-ui-combobox-chip-label">{task.name}</span>
                            <button
                                type="button"
                                className="pandat69-ui-combobox-chip-remove"
                                data-focus-return="task-select-remove"
                                onClick={handleRemoveSingle}
                                aria-label={sprintf(
                                    /* translators: %s: task name. */
                                    __( 'Remove %s', 'pandatask' ),
                                    task.name
                                )}
                            >
                                <Icon name="x" size={14} />
                            </button>
                        </span>
                    ))}
                </div>
            )}

            {showDependencyBulkActions && mode === 'multiple' && (
                <div className="pandat69-task-select-bulk-actions" aria-label={__( 'Add tasks to wait on in bulk', 'pandatask' )}>
                    {projectId && (
                        <button
                            type="button"
                            className="pandat69-task-select-bulk-action"
                            onClick={() => addPredecessors(projectPredecessorIds)}
                            disabled={unselectedProjectCount === 0}
                        >
                            <Icon name="folder" size={14} />
                            {__( 'Project\'s dated tasks', 'pandatask' )}
                            <span>{unselectedProjectCount}</span>
                        </button>
                    )}
                    <button
                        type="button"
                        className="pandat69-task-select-bulk-action"
                        onClick={() => addPredecessors(boardPredecessorIds)}
                        disabled={unselectedBoardCount === 0}
                    >
                        <Icon name="list-plus" size={14} />
                        {__( 'Board\'s dated tasks', 'pandatask' )}
                        <span>{unselectedBoardCount}</span>
                    </button>
                </div>
            )}

            {(mode !== 'single' || selectedTasksDisplay.length === 0) && (
                <Combobox
                    id={searchId}
                    label={inputLabel || (mode === 'single' ? __( 'Search for a parent task', 'pandatask' ) : __( 'Search for tasks to wait on', 'pandatask' ))}
                    hideLabel
                    placeholder={mode === 'single' ? __( 'Select parent task…', 'pandatask' ) : __( 'Search tasks…', 'pandatask' )}
                    value={search}
                    onChange={setSearch}
                    open={isLoadError ? false : undefined}
                    onOpenChange={setIsOpen}
                    options={options}
                    loading={isLoading}
                    loadingText={__( 'Loading…', 'pandatask' )}
                    emptyText={__( 'No tasks found', 'pandatask' )}
                    listLabel={__( 'Task suggestions', 'pandatask' )}
                    multiple={mode !== 'single'}
                    selected={mode === 'single' ? [] : selectedTasksDisplay.map(task => ({ value: task.id, label: task.name }))}
                    onSelect={(option) => toggleTask(option.value)}
                    onRemove={(option) => toggleTask(option.value)}
                    renderOption={(option) => (
                        <>
                            #{option.value} - {option.label}{' '}
                            <span className="pandat69-ui-combobox-option-secondary">({option.status})</span>
                        </>
                    )}
                />
            )}

            {refusalMessage && (
                <p className="pandat69-ui-field-error" role="alert">{refusalMessage}</p>
            )}
            {isLoadError && (
                <p className="pandat69-ui-field-error" role="alert">
                    {__( 'Tasks could not be loaded.', 'pandatask' )}{' '}
                    <Button onClick={(event) => { void handleRetryLoad(event); }}>{__( 'Try again', 'pandatask' )}</Button>
                </p>
            )}
        </div>
    );
};

export default TaskSelect;
