import React, { useEffect, useId, useMemo, useRef, useState } from 'react';
import { useTasks } from '../../hooks/useTasks';
import { useTaskMutations } from '../../hooks/useTaskMutations';
import Icon from '../Icon';
import StatusBadge from '../StatusBadge';
import Button from '../ui/Button';
import TextInput from '../ui/TextInput';
import { memberErrorMessage } from '../../utils';
import { __, sprintf } from '@wordpress/i18n';

const TaskDetailSubtasks = ({ task, onNavigate, addFormSignal = 0 }) => {
    const { data: allTasks } = useTasks({ status: '', archived: false });
    const { createTask } = useTaskMutations();
    const [formOpen, setFormOpen] = useState(false);
    const [name, setName] = useState('');
    const [error, setError] = useState('');
    const [focusSubtaskId, setFocusSubtaskId] = useState(null);
    const inputRef = useRef(null);
    const rowRefs = useRef(new Map());
    const inputId = useId();
    const subtasks = useMemo(() => {
        if (!allTasks || !task.id) return [];
        return allTasks.filter(
            (candidate) => Number(candidate.parent_task_id) === Number(task.id)
        );
    }, [allTasks, task.id]);
    const isDone = task.status === 'done';
    const canAdd = task.can_edit !== false && !isDone;

    // The header menu's "Add subtask" asks for the inline form instead of
    // replacing this detail with the full task form (PT-UX-033).
    useEffect(() => {
        if (addFormSignal > 0) setFormOpen(true);
    }, [addFormSignal]);

    useEffect(() => {
        if (formOpen) inputRef.current?.focus();
    }, [formOpen]);

    // After creating, the member stays in the parent detail and focus
    // lands on the new subtask's row once the list carries it.
    useEffect(() => {
        if (focusSubtaskId == null) return;
        const row = rowRefs.current.get(focusSubtaskId);
        if (!row) return;
        setFocusSubtaskId(null);
        row.focus();
        row.scrollIntoView({ block: 'nearest' });
    }, [focusSubtaskId, subtasks]);

    const submit = async (event) => {
        event.preventDefault();
        if (!name.trim() || createTask.isPending) return;
        setError('');
        try {
            const createdResponse = await createTask.mutateAsync({
                name: name.trim(),
                parent_task_id: task.id,
                project_id: task.project_id || undefined,
                board_name: task.board_name || undefined,
            });
            setFormOpen(false);
            setName('');
            const created = createdResponse?.task ?? createdResponse;
            if (created?.id != null) setFocusSubtaskId(created.id);
        } catch (err) {
            setError(memberErrorMessage(err, __( 'The subtask could not be created. Try again.', 'pandatask' )));
        }
    };

    const cancel = () => {
        setFormOpen(false);
        setName('');
        setError('');
    };

    const addForm = formOpen && canAdd ? (
        <form
            className="pandat69-add-subtask-form"
            onSubmit={submit}
            onKeyDown={(event) => {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    event.stopPropagation();
                    cancel();
                }
            }}
        >
            <label htmlFor={inputId}>{sprintf(
                /* translators: %s: parent task name. */
                __( 'New subtask of “%s”', 'pandatask' ),
                task.name
            )}</label>
            <p className="pandat69-ui-field-hint">{__( 'It belongs to this task, its project and its board.', 'pandatask' )}</p>
            <TextInput
                ref={inputRef}
                id={inputId}
                value={name}
                onChange={(event) => setName(event.target.value)}
                placeholder={__( 'Subtask name', 'pandatask' )}
                maxLength={500}
            />
            {error && <p className="pandat69-ui-field-error" role="alert">{error}</p>}
            <div className="pandat69-add-subtask-actions">
                <Button variant="primary" type="submit" pending={createTask.isPending}>
                    {createTask.isPending ? __( 'Adding…', 'pandatask' ) : __( 'Add subtask', 'pandatask' )}
                </Button>
                <Button variant="quiet" size="sm" disabled={createTask.isPending} onClick={cancel}>{__( 'Cancel', 'pandatask' )}</Button>
            </div>
        </form>
    ) : null;

    if (!subtasks.length && !formOpen) {
        if (isDone) {
            return (
                <div className="pandat69-detail-add-subtask">
                    <p className="pandat69-ui-field-hint">{sprintf(
                        /* translators: %d: number of subtasks. */
                        __( 'Subtasks (%d)', 'pandatask' ),
                        subtasks.length
                    )}</p>
                    <p className="pandat69-ui-field-hint">{__( 'This task is done. Reopen it to add a subtask, or create a follow-up for new work that comes from it.', 'pandatask' )}</p>
                </div>
            );
        }
        return canAdd ? (
            <div className="pandat69-detail-add-subtask">
                <Button variant="quiet" size="sm" onClick={() => setFormOpen(true)}>{__( 'Add a subtask', 'pandatask' )}</Button>
                {addForm}
            </div>
        ) : null;
    }

    return (
        <section className="pandat69-detail-subtasks" aria-labelledby={`pandatask-subtasks-${task.id}`}>
            <div className="pandat69-section-header">
                <h3 id={`pandatask-subtasks-${task.id}`}><Icon name="list-tree" />{' '}{sprintf(
                    /* translators: %d: number of subtasks. */
                    __( 'Subtasks (%d)', 'pandatask' ),
                    subtasks.length
                )}</h3>
                {canAdd && !formOpen && (
                    <Button size="sm" onClick={() => setFormOpen(true)}>
                        <Icon name="list-plus" />{' '}{__( 'Add subtask', 'pandatask' )}
                    </Button>
                )}
            </div>
            {isDone && <p className="pandat69-ui-field-hint">{__( 'This task is done. Reopen it to add a subtask, or create a follow-up for new work that comes from it.', 'pandatask' )}</p>}
            {subtasks.length > 0 && (
                <ul className="pandat69-detail-subtask-list">
                    {subtasks.map((subtask) => (
                        <li key={subtask.id}>
                            <button
                                type="button"
                                ref={(element) => {
                                    if (element) rowRefs.current.set(subtask.id, element);
                                    else rowRefs.current.delete(subtask.id);
                                }}
                                className={`subtask-name ${subtask.status === 'done' ? 'done' : ''}`}
                                onClick={() => onNavigate(subtask.id)}
                            >
                                {subtask.name}
                            </button>
                            <div className="subtask-meta">
                                <StatusBadge task={subtask} mode="dot" />
                                {subtask.assigned_users?.[0] && (
                                    <img
                                        src={subtask.assigned_users[0].avatar}
                                        width="16"
                                        height="16"
                                        className="pandat69-subtask-avatar"
                                        alt={sprintf(
                                            /* translators: %s: assignee name. */
                                            __( 'Assigned to %s', 'pandatask' ),
                                            subtask.assigned_users[0].name
                                        )}
                                        loading="lazy"
                                        decoding="async"
                                    />
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            {addForm}
        </section>
    );
};

export default TaskDetailSubtasks;
