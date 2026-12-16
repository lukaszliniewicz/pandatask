import React, { useState, useMemo, useEffect, useRef } from 'react';
import { DndContext, KeyboardSensor, useSensor, useSensors, PointerSensor, TouchSensor } from '@dnd-kit/core';
import CompactTaskItem from './CompactTaskItem';
import { EmptyState } from './ui';
import { useTaskMutations } from '../hooks/useTaskMutations';
import { useConfig } from '../context/ConfigContext';
import {
    buildTaskListHierarchy,
    countTaskTree,
    groupTaskRoots,
    subtaskDropError,
    subtaskDropFailureMessage,
} from '../taskListModel.mjs';
import Button from './ui/Button';
import { useToast } from './ui';
import { createTaskDragAccessibility, focusElementWhenPresent } from '../utils';
import { __, sprintf } from '@wordpress/i18n';

const WINDOW_SIZE = 50;
const flattenRows = (items, expandedIds, depth = 0) => items.flatMap(task => {
    const hasChildren = Boolean(task.children?.length);
    const isExpanded = expandedIds.has(task.id);
    const row = { ...task, depth, hasChildren, isExpanded };
    return hasChildren && isExpanded
        ? [row, ...flattenRows(task.children, expandedIds, depth + 1)]
        : [row];
});

const CompactListView = ({ tasks, onTaskAction, allSubtasksExpanded, groupByProject = true }) => {
    const { updateTask } = useTaskMutations();
    const toast = useToast();
    const { boardName, currentUser } = useConfig();
    const safeTasks = useMemo(() => tasks || [], [tasks]);
    const listRef = useRef(null);
    const pendingFocus = useRef(null);
    const windowKey = `${boardName}|${groupByProject}|${safeTasks.map(task => task.id).join(',')}`;
    const [windowState, setWindowState] = useState({ key: '', limit: WINDOW_SIZE });
    const [error, setError] = useState('');
    const visibleLimit = windowState.key === windowKey ? windowState.limit : WINDOW_SIZE;

    useEffect(() => {
        setWindowState(current => current.key === windowKey ? current : { key: windowKey, limit: WINDOW_SIZE });
    }, [windowKey]);

    useEffect(() => {
        if (pendingFocus.current === null) return;
        listRef.current?.querySelector(`[data-task-id="${Number(pendingFocus.current)}"] .pandat69-compact-title`)?.focus();
        pendingFocus.current = null;
    }, [visibleLimit, windowKey]);
    
    const isUserBoard = boardName.startsWith('user_');

    const parentIds = useMemo(
        () => Array.from(
            new Set(
                safeTasks.flatMap((task) => {
                    const parentId = Number(task.parent_task_id);
                    return parentId ? [parentId] : [];
                })
            )
        ),
        [safeTasks]
    );
    // Expansion is derived from the toggle plus manual choices, so
    // parents that only appear after a filter or search change open
    // when the toggle is on instead of rendering collapsed. Turning
    // the global toggle either way clears manual choices made under
    // the previous setting.
    const [manualExpandedIds, setManualExpandedIds] = useState(() => new Set());
    const [manualCollapsedIds, setManualCollapsedIds] = useState(() => new Set());
    const previousAllExpanded = useRef(allSubtasksExpanded);
    useEffect(() => {
        if (previousAllExpanded.current !== allSubtasksExpanded) {
            previousAllExpanded.current = allSubtasksExpanded;
            setManualExpandedIds(new Set());
            setManualCollapsedIds(new Set());
        }
    }, [allSubtasksExpanded]);

    const expandedIds = useMemo(() => {
        const effective = new Set();
        if (allSubtasksExpanded) {
            parentIds.forEach((id) => effective.add(id));
            manualCollapsedIds.forEach((id) => effective.delete(id));
        } else {
            manualExpandedIds.forEach((id) => effective.add(id));
        }
        // A filter-context parent stays open so its matching subtask
        // remains visible underneath it.
        safeTasks.forEach((task) => {
            if (task.isFilterContext) {
                effective.add(Number(task.id));
            }
        });
        return effective;
    }, [allSubtasksExpanded, manualCollapsedIds, manualExpandedIds, parentIds, safeTasks]);

    const toggleExpand = (task) => {
        const taskId = task.id;
        if (expandedIds.has(taskId)) {
            if (allSubtasksExpanded) {
                setManualCollapsedIds((previous) => new Set(previous).add(taskId));
            } else {
                setManualExpandedIds((previous) => {
                    const next = new Set(previous);
                    next.delete(taskId);
                    return next;
                });
            }
        } else {
            setManualExpandedIds((previous) => new Set(previous).add(taskId));
            setManualCollapsedIds((previous) => {
                const next = new Set(previous);
                next.delete(taskId);
                return next;
            });
            // Expansion is explicit intent; reveal children even at the window edge.
            setWindowState({ key: windowKey, limit: visibleLimit + flattenRows(task.children || [], expandedIds).length });
        }
    };

    const sensors = useSensors(
        useSensor(PointerSensor, { activationConstraint: { distance: 8 } }),
        useSensor(TouchSensor),
        useSensor(KeyboardSensor)
    );

    const hierarchyRoots = useMemo(
        () => buildTaskListHierarchy(safeTasks),
        [safeTasks]
    );
    const groupedContexts = useMemo(
        () => groupTaskRoots(hierarchyRoots, {
            isUserBoard,
            currentUserId: currentUser?.id,
            groupByProject,
        }),
        [currentUser?.id, groupByProject, hierarchyRoots, isUserBoard]
    );

    const flatGroups = useMemo(() => groupedContexts.map(context => ({
        ...context,
        projects: context.projects.map(project => ({ ...project, rows: flattenRows(project.tasks, expandedIds) })),
    })), [expandedIds, groupedContexts]);
    const totalRows = flatGroups.reduce((sum, context) => sum + context.projects.reduce((count, project) => count + project.rows.length, 0), 0);

    const renderContent = () => {
        if (!hierarchyRoots || hierarchyRoots.length === 0) {
            return (
                <li>
                    <EmptyState>{__( 'No tasks found.', 'pandatask' )}</EmptyState>
                </li>
            );
        }

        let remaining = visibleLimit;
        return flatGroups.map((context) => remaining > 0 && (
            <React.Fragment key={context.key}>
                {context.label && (
                    <li className="pandat69-task-context-heading">
                        {context.label}
                    </li>
                )}
                {context.projects.map((project) => {
                    if (remaining <= 0) return null;
                    const flatGroup = project.rows.slice(0, remaining);
                    remaining -= flatGroup.length;
                    return (
                        <React.Fragment key={`${context.key}-${project.key}`}>
                            {project.label && (
                                <li className="pandat69-task-project-heading">
                                    <span>{project.label}</span>
                                    <span className="pandat69-task-group-count">
                                        {countTaskTree(project.tasks)}
                                    </span>
                                </li>
                            )}
                            {flatGroup.map(task => (
                                <CompactTaskItem
                                    key={task.id}
                                    task={task}
                                    depth={task.depth}
                                    hasChildren={task.hasChildren}
                                    isExpanded={task.isExpanded}
                                    onToggleExpand={() => toggleExpand(task)}
                                    onAction={onTaskAction}
                                />
                            ))}
                        </React.Fragment>
                    );
                })}
            </React.Fragment>
        ));
    };

    const handleDragEnd = async (event) => {
        const { active, over } = event;
        if (!over) return;

        const taskId = active.id;
        const activeTask = safeTasks.find((task) => Number(task.id) === Number(taskId));
        if (!activeTask) return;

        if (over.data.current?.type === 'Task' && taskId !== over.id) {
            const targetTaskId = over.id;
            if (Number(activeTask.parent_task_id) === Number(targetTaskId)) return;
            const dropError = subtaskDropError(safeTasks, activeTask, targetTaskId);
            if (dropError) {
                setError(dropError);
                return;
            }

            setError('');
            // Focus moves to the dropped row afterwards only if the member
            // has not moved it while the save was out.
            const dropFocus = document.activeElement;
            const previousParentId = activeTask.parent_task_id || 0;
            const targetTask = safeTasks.find((task) => Number(task.id) === Number(targetTaskId));
            try {
                await updateTask.mutateAsync({
                    id: taskId,
                    data: { parent_task_id: targetTaskId }
                });
                toast(targetTask?.name ? sprintf(
                    /* translators: 1: moved task name, 2: new parent task name. */
                    __( 'Moved “%1$s” under “%2$s”.', 'pandatask' ),
                    activeTask.name,
                    targetTask.name
                ) : sprintf(
                    /* translators: %s: moved task name. */
                    __( 'Moved “%s”.', 'pandatask' ),
                    activeTask.name
                ), {
                    onUndo: async () => {
                        const armedFocus = document.activeElement;
                        try {
                            await updateTask.mutateAsync({ id: taskId, data: { parent_task_id: previousParentId } });
                            toast( sprintf(
                                /* translators: %s: task name. */
                                __( 'Restored “%s”.', 'pandatask' ),
                                activeTask.name
                            ) );
                            focusElementWhenPresent(`[data-task-id="${taskId}"] .pandat69-drag-handle`, { armedFocus });
                        } catch { toast( sprintf(
                            /* translators: %s: task name. */
                            __( 'Couldn\'t undo “%s”: the task has changed since. Open it to change it back.', 'pandatask' ),
                            activeTask.name
                        ) ); }
                    },
                });
                focusElementWhenPresent(`[data-task-id="${taskId}"] .pandat69-drag-handle`, { armedFocus: dropFocus });
            } catch (err) {
                setError(subtaskDropFailureMessage(err));
            }
        }
    };

    const dragAccessibility = createTaskDragAccessibility({
        awayLabel: __( 'a task', 'pandatask' ),
        targetLabel: (over) => {
            const targetTask = over.data.current?.task || safeTasks.find(task => Number(task.id) === Number(over.id));
            return targetTask?.name ? sprintf(
                /* translators: %s: task name. */
                __( 'the task %s', 'pandatask' ),
                targetTask.name
            ) : '';
        },
    });

    return (
        <DndContext sensors={sensors} onDragEnd={handleDragEnd} accessibility={dragAccessibility}>
            <div ref={listRef} className="pandat69-compact-list-container">
                {error && <p role="alert" className="pandat69-ui-field-error">{error}</p>}
                <ul className="pandat69-compact-list">
                    {renderContent()}
                </ul>
                {totalRows > WINDOW_SIZE && <div className="pandat69-list-pagination">
                    <p role="status">{sprintf(
                        /* translators: 1: number of tasks shown, 2: total number of visible tasks. */
                        __( 'Showing %1$s of %2$s visible tasks', 'pandatask' ),
                        Math.min(visibleLimit, totalRows),
                        totalRows
                    )}</p>
                    {visibleLimit < totalRows && <Button onClick={() => {
                        pendingFocus.current = flatGroups.flatMap(context => context.projects.flatMap(project => project.rows))[visibleLimit]?.id ?? null;
                        setWindowState({ key: windowKey, limit: visibleLimit + WINDOW_SIZE });
                    }}>{sprintf(
                        /* translators: %d: number of further tasks to show. */
                        __( 'Show %d more tasks', 'pandatask' ),
                        Math.min(WINDOW_SIZE, totalRows - visibleLimit)
                    )}</Button>}
                </div>}
            </div>
        </DndContext>
    );
};

export default CompactListView;
