import { useAppearanceBoundary } from '../appearance/AppearanceContext';
import React, { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { DndContext, KeyboardSensor, useSensor, useSensors, PointerSensor, TouchSensor } from '@dnd-kit/core';
import KanbanColumn from './KanbanColumn';
import { useTaskStatusTransition } from '../context/CompletionContext';
import { useTaskMutations } from '../hooks/useTaskMutations';
import { useTaskStatuses, statusIsActive, taskStatusDefinition } from '../hooks/useTaskStatuses';
import { useConfig } from '../context/ConfigContext';
import { createTaskDragAccessibility, focusElementWhenPresent, memberErrorMessage, wouldCreateTaskCycle } from '../utils';
import Icon from './Icon';
import { Popover, useToast } from './ui';
import DependencyFilter from './DependencyFilter';
import { Button, Checkbox, EmptyState } from './ui';
import { isLiveLayer } from '../utils/liveLayer';
import { __, _n, sprintf } from '@wordpress/i18n';
import { interpolateTextParts } from '../utils';

const readColumns = key => {
    try { const value = JSON.parse(localStorage.getItem(key)); return Array.isArray(value) && value.every(item => typeof item === 'string') ? value : null; }
    catch { return null; }
};

const KanbanView = ({ tasks, onTaskAction, dependencyBlockedOnly = false, onDependencyFilterChange }) => {
    const safeTasks = tasks || [];
    const { boardName, currentUser } = useConfig();
    const { statuses, isError: statusError } = useTaskStatuses();
    const { setStatus, isPending } = useTaskStatusTransition();
    const { updateTask } = useTaskMutations();
    const toast = useToast();
    const storageKey = `pandatask:kanban-columns:${currentUser?.id || 'viewer'}:${boardName}`;
    const [selection, setSelection] = useState(() => ({ key: storageKey, columns: readColumns(storageKey) }));
    const selected = selection.key === storageKey ? selection.columns : readColumns(storageKey);
    const [columnsOpen, setColumnsOpen] = useState(false);
    const [expanded, setExpanded] = useState(false);
    const [error, setError] = useState('');
    const columnsButton = useRef(null);
    const boardRef = useRef(null);
    const expandButton = useRef(null);
    const priorExpanded = useRef(false);
    const viewportRef = useRef(null);
    useAppearanceBoundary(viewportRef, expanded);
    const columns = statuses.filter(status => statusIsActive(status) || safeTasks.some(task => task.status === status.key));
    for (const task of safeTasks) {
        if (!columns.some(column => column.key === task.status)) columns.push(taskStatusDefinition(task, []));
    }
    columns.sort((left, right) => Number(left.key === 'done') - Number(right.key === 'done'));
    const visible = selected === null ? columns : columns.filter(column => selected.includes(column.key));
    const visibleKeys = new Set(visible.map(column => column.key));
    const hiddenCount = safeTasks.filter(task => !visibleKeys.has(task.status)).length;
    const choose = value => {
        setSelection({ key: storageKey, columns: value });
        try { localStorage.setItem(storageKey, JSON.stringify(value)); } catch { /* Session-only when storage is unavailable. */ }
    };
    const goToColumn = key => {
        const board = boardRef.current;
        if (!board) return;
        const target = [...board.children].find(element => element.dataset?.status === key);
        if (!target) return;
        const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
        target.scrollIntoView({ behavior: reducedMotion ? 'auto' : 'smooth', inline: 'start', block: 'nearest' });
        target.querySelector('.pandat69-kanban-column-title')?.focus({ preventScroll: true });
    };
    useEffect(() => {
        if (!expanded) {
            if (priorExpanded.current) expandButton.current?.focus();
            priorExpanded.current = false;
            return undefined;
        }
        priorExpanded.current = true;
        expandButton.current?.focus();
        document.body.classList.add('pandat69-kanban-viewport-open');
        // The toast layer stays live so Undo and its announcement still work here.
        const background = [...document.body.children].filter(element => element !== viewportRef.current && !isLiveLayer(element));
        const wasInert = background.map(element => element.inert);
        background.forEach(element => { element.inert = true; });
        const escape = event => {
            if (document.querySelector('.pandat69-react-modal[open]') || document.querySelector('.pandat69-popover:popover-open')) return;
            if (event.key === 'Tab') {
                const controls = [...viewportRef.current.querySelectorAll('button:not(:disabled), [tabindex="0"]')];
                const first = controls[0], last = controls.at(-1);
                if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
                else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
            }
            if (event.key === 'Escape') {
                event.preventDefault(); setExpanded(false);
            }
        };
        document.addEventListener('keydown', escape);
        return () => { background.forEach((element, index) => { element.inert = wasInert[index]; }); document.body.classList.remove('pandat69-kanban-viewport-open'); document.removeEventListener('keydown', escape); };
    }, [expanded]);
    const sensors = useSensors(
        useSensor(PointerSensor, { activationConstraint: { distance: 8 } }),
        useSensor(TouchSensor),
        useSensor(KeyboardSensor)
    );
    const handleDragEnd = async ({ active, over }) => {
        if (!over || isPending || updateTask.isPending) return;
        const activeTask = safeTasks.find(task => Number(task.id) === Number(active.id));
        if (!activeTask) return;
        setError('');
        // The moved card's drag handle takes focus afterwards only if
        // the member has not moved it while the save was out (armed
        // here, or when Undo runs). The card itself is not focusable
        // since I-21; the handle is its keyboard drag control.
        const dropFocus = document.activeElement;
        const focusCard = (armedFocus = dropFocus) => focusElementWhenPresent(`[data-task-id="${activeTask.id}"] .pandat69-kanban-drag-handle`, { armedFocus });
        try {
            if (over.data.current?.type === 'Task') {
                if (Number(active.id) === Number(over.id) || Number(activeTask.parent_task_id) === Number(over.id) || wouldCreateTaskCycle(safeTasks, active.id, over.id)) return;
                const previousParentId = activeTask.parent_task_id || 0;
                const overTask = over.data.current?.task || safeTasks.find(task => Number(task.id) === Number(over.id));
                await updateTask.mutateAsync({ id: activeTask.id, data: { parent_task_id: over.id } });
                toast(overTask?.name ? sprintf(
                    /* translators: 1: moved task name, 2: new parent task name. */
                    __( 'Moved “%1$s” under “%2$s”.', 'pandatask' ),
                    activeTask.name,
                    overTask.name
                ) : sprintf(
                    /* translators: %s: moved task name. */
                    __( 'Moved “%s”.', 'pandatask' ),
                    activeTask.name
                ), {
                    onUndo: async () => {
                        const armedFocus = document.activeElement;
                        try {
                            await updateTask.mutateAsync({ id: activeTask.id, data: { parent_task_id: previousParentId } });
                            toast( sprintf(
                                /* translators: %s: task name. */
                                __( 'Restored “%s”.', 'pandatask' ),
                                activeTask.name
                            ) );
                            focusCard(armedFocus);
                        } catch { toast( sprintf(
                            /* translators: %s: task name. */
                            __( 'Couldn\'t undo “%s”: the task has changed since. Open it to change it back.', 'pandatask' ),
                            activeTask.name
                        ) ); }
                    },
                });
                focusCard();
            } else if (visibleKeys.has(over.id) && activeTask.status !== over.id) {
                const column = visible.find(item => item.key === over.id) || columns.find(item => item.key === over.id);
                if (column && !statusIsActive(column)) {
                    toast( __( 'Archived tasks can\'t be dragged here. Use Archive on the task instead.', 'pandatask' ) );
                    focusCard();
                    return;
                }
                // Done and out-of-Done drops open their dialog inside
                // setStatus before anything moves; a direct status move
                // settles here and focus stays on the card. A dialog
                // returns focus to whatever held it when it opened, so
                // on those paths the handle takes focus first: a
                // pointer drag from the card body leaves focus on
                // <body> otherwise, and the dialog would hand it to
                // the board container instead of the card.
                const direct = over.id !== 'done' && activeTask.status !== 'done';
                if (!direct) {
                    document.querySelector(`[data-task-id="${activeTask.id}"] .pandat69-kanban-drag-handle`)?.focus({ preventScroll: true });
                }
                await setStatus(activeTask, over.id);
                if (direct) focusCard();
            }
        } catch (err) { setError(memberErrorMessage(err, __( 'The task could not be moved. Try again.', 'pandatask' ))); }
    };
    const boardsAreMixed = new Set(safeTasks.map(task => task.board_name)).size > 1;
    const dragAccessibility = createTaskDragAccessibility({
        awayLabel: __( 'any column', 'pandatask' ),
        refusedLabel: (over) => {
            if (over.data.current?.type === 'Task') return '';
            const column = visible.find(item => item.key === over.id) || columns.find(item => item.key === over.id);
            return column && !statusIsActive(column)
                ? __( 'Archived tasks can\'t be dragged here. Use Archive on the task instead.', 'pandatask' )
                : '';
        },
        targetLabel: (over) => {
            if (over.data.current?.type === 'Task') {
                const targetTask = over.data.current?.task || safeTasks.find(task => Number(task.id) === Number(over.id));
                return targetTask?.name ? sprintf(
                    /* translators: %s: task name. */
                    __( 'the task %s', 'pandatask' ),
                    targetTask.name
                ) : '';
            }
            const column = visible.find(item => item.key === over.id) || columns.find(item => item.key === over.id);
            return column?.label ? sprintf(
                /* translators: %s: column label. */
                __( 'the %s column', 'pandatask' ),
                column.label
            ) : '';
        },
    });
    const view = <section ref={viewportRef} role={expanded ? 'dialog' : undefined} aria-modal={expanded ? true : undefined} className={`pandat69-kanban-view-content ${expanded ? 'is-viewport-expanded pandat69-root' : ''}`} aria-label={__( 'Kanban board', 'pandatask' )} data-pandatask-kanban-viewport={expanded ? 'active' : 'inline'}>
        <div className="pandat69-kanban-toolbar">
            <p className="pandat69-kanban-summary">{expanded && <strong>{__( 'Kanban', 'pandatask' )}</strong>}<span>{interpolateTextParts(
                _n(
                    /* translators: 1: visible column count, 2: total column count, 3: number of tasks shown. */
                    '%1$d of %2$d columns · %3$d task',
                    '%1$d of %2$d columns · %3$d tasks',
                    safeTasks.length - hiddenCount,
                    'pandatask'
                ),
                [ visible.length, columns.length, safeTasks.length - hiddenCount ]
            )}</span></p>
            <div className="pandat69-kanban-toolbar-actions">
                {onDependencyFilterChange && <DependencyFilter active={dependencyBlockedOnly} onChange={onDependencyFilterChange} />}
                <Button ref={columnsButton} title={__( 'Columns', 'pandatask' )} aria-expanded={columnsOpen} aria-haspopup="dialog" onClick={() => setColumnsOpen(!columnsOpen)}><Icon name="columns" size={16} /><span className="pandat69-tool-label">{__( 'Columns', 'pandatask' )}</span></Button>
                <Button ref={expandButton} title={expanded ? __( 'Exit Kanban focus mode', 'pandatask' ) : __( 'Kanban focus mode', 'pandatask' )} aria-pressed={expanded} onClick={() => { setColumnsOpen(false); setExpanded(!expanded); }}><Icon name={expanded ? 'minimize' : 'maximize'} size={16} /><span className="pandat69-tool-label">{expanded ? __( 'Exit Kanban focus mode', 'pandatask' ) : __( 'Kanban focus mode', 'pandatask' )}</span></Button>
            </div>
        </div>
        {columnsOpen && <Popover anchorRef={columnsButton} onClose={() => setColumnsOpen(false)} role="dialog" label={__( 'Kanban columns', 'pandatask' )} align="end" className="pandat69-column-picker">
            <strong>{__( 'Visible columns', 'pandatask' )}</strong>
            <Button onClick={() => choose(null)}>{__( 'Show all columns', 'pandatask' )}</Button>
            {columns.map(column => <label key={column.key}>
                <Checkbox checked={visibleKeys.has(column.key)} onChange={event => choose(event.target.checked ? [...visibleKeys, column.key] : [...visibleKeys].filter(key => key !== column.key))} aria-label={column.label} />
                <span className="pandat69-state-swatch" style={{ backgroundColor: column.color }} />{column.label}
            </label>)}
        </Popover>}
        {hiddenCount > 0 && <p className="pandat69-kanban-notice" role="status">{sprintf(
            /* translators: %d: number of tasks in hidden columns. */
            _n( '%d task in hidden columns.', '%d tasks in hidden columns.', hiddenCount, 'pandatask' ),
            hiddenCount
        )}{' '}<button type="button" className="pandat69-link-button" onClick={() => choose(null)}>{__( 'Show all columns', 'pandatask' )}</button></p>}
        {statusError && <p role="alert">{__( 'Custom statuses could not be loaded. Existing tasks are still shown.', 'pandatask' )}</p>}
        {error && <p role="alert" className="pandat69-ui-field-error">{error}</p>}
        <DndContext sensors={sensors} onDragEnd={handleDragEnd} accessibility={dragAccessibility}>
            <div className="pandat69-kanban-board" ref={boardRef}>
                {visible.map(column => <KanbanColumn key={column.key} status={column.key} title={column.label} color={column.color}
                    archived={!statusIsActive(column)} tasks={safeTasks.filter(task => task.status === column.key)} onTaskAction={onTaskAction}
                    showBoardLabel={boardsAreMixed}
                    columns={visible} onGoToColumn={goToColumn} />)}
                {!visible.length && <EmptyState message={__( 'No columns selected.', 'pandatask' )} action={<Button onClick={() => choose(null)}>{__( 'Show all columns', 'pandatask' )}</Button>} />}
            </div>
        </DndContext>
    </section>;
    return expanded ? createPortal(view, document.body) : view;
};
export default KanbanView;
