import React, { useId, useRef, useState } from 'react';
import { useTaskMutations } from '../../hooks/useTaskMutations';
import { useCategories } from '../../hooks/useCategories';
import UserSelect from '../UserSelect';
import { Popover } from '../ui';
import Icon from '../Icon';
import Button from '../ui/Button';
import Select from '../ui/Select';
import DateField from '../ui/DateField';
import { PRIORITY_LEVELS, isPriorityLevelName, priorityLevelLabel, priorityLevelName, priorityValueForLevel } from '../../priorityModel.mjs';
import { createInterpolateElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const PEOPLE_FIELDS = new Set(['assigned_persons', 'supervisor_persons']);
const initialValue = (task, field) => field === 'priority'
    ? priorityLevelName(task.priority)
    : field === 'assigned_persons'
    ? (task.assigned_user_ids || task.assigned_users?.map(user => user.id) || []).map(Number)
    : field === 'supervisor_persons' ? (task.supervisor_user_ids || task.supervisor_users?.map(user => user.id) || []).map(Number)
    : task[field] ?? '';

const FieldForm = ({ task, field, label, onClose }) => {
    const [value, setValue] = useState(() => initialValue(task, field));
    const [error, setError] = useState('');
    const { updateTask } = useTaskMutations();
    const { data: categories = [], isLoading: loadingCategories, isError: categoryError } = useCategories(field === 'category_id' ? task.board_name : '');
    const id = useId();
    const hintId = `${id}-hint`;
    const errorId = `${id}-error`;
    const describedBy = [task.recurrence_series_id ? hintId : undefined, error ? errorId : undefined].filter(Boolean).join(' ') || undefined;
    const busy = updateTask.isPending;
    const save = async event => {
        event.preventDefault();
        setError('');
        let next = value;
        if (field === 'priority') {
            if (!isPriorityLevelName(value)) { setError( __( 'Choose a priority level.', 'pandatask' ) ); return; }
            // Same level as stored: leave the stored number exactly as it is.
            next = value === priorityLevelName(task.priority) ? Number(task.priority) : priorityValueForLevel(value);
        }
        if (field === 'category_id') next = value ? Number(value) : null;
        if (['start_date', 'deadline'].includes(field)) {
            if (value && ((field === 'deadline' && task.start_date && value < task.start_date) || (field === 'start_date' && task.deadline && !task.deadline_days_after_start && value > task.deadline))) {
                setError( __( 'The deadline cannot be earlier than the start date.', 'pandatask' ) ); return;
            }
            next = value || null;
        }
        try {
            await updateTask.mutateAsync({ id: task.id, data: { [field]: next } });
            onClose();
        } catch (err) { setError(err?.message || __( 'This change could not be saved. Your edit is still here.', 'pandatask' )); }
    };
    return <form onSubmit={save} className="pandat69-quick-edit-form">
        <label htmlFor={PEOPLE_FIELDS.has(field) ? undefined : id}>{label}</label>
        <fieldset disabled={busy}>
            {PEOPLE_FIELDS.has(field) ? <UserSelect selectedUserIds={value} onChange={setValue} overrideBoardName={task.board_name} inputLabel={sprintf(
            /* translators: %s: field label. */
            __( 'Search %s', 'pandatask' ),
            label.toLowerCase()
        )} />
                : field === 'category_id' ? <Select id={id} size="sm" aria-describedby={describedBy} aria-invalid={error ? true : undefined} value={value} onChange={event => setValue(event.target.value)} disabled={loadingCategories || categoryError}>
                    <option value="">{__( 'No category', 'pandatask' )}</option>
                    {value && !categories.some(category => Number(category.id) === Number(value)) && <option value={value}>{task.category_name || __( 'Current category', 'pandatask' )}</option>}
                    {categories.map(category => <option key={category.id} value={category.id}>{category.name}</option>)}
                </Select>
                : field === 'priority' ? <Select id={id} size="sm" required aria-describedby={describedBy} aria-invalid={error ? true : undefined} value={value} onChange={event => setValue(event.target.value)}>{PRIORITY_LEVELS.map(level => <option key={level.name} value={level.name}>{priorityLevelLabel(level.name)}</option>)}</Select>
                : <DateField id={id} size="sm" aria-describedby={describedBy} aria-invalid={error ? true : undefined} value={value} onChange={event => setValue(event.target.value)} />}
        </fieldset>
        {field === 'category_id' && categoryError && <p role="alert">{__( 'Categories could not be loaded. Close and try again.', 'pandatask' )}</p>}
        {task.recurrence_series_id && <p id={hintId} className="pandat69-ui-field-hint">{__( 'Changes apply to this occurrence.', 'pandatask' )}</p>}
        {error && <p id={errorId} className="pandat69-ui-field-error" role="alert">{error}</p>}
        <div className="pandat69-quick-edit-actions">
            <Button variant="primary" type="submit"  disabled={busy || (field === 'category_id' && (loadingCategories || categoryError))}>{busy ? __( 'Saving…', 'pandatask' ) : __( 'Save', 'pandatask' )}</Button>
            <Button disabled={busy} onClick={onClose}>{__( 'Cancel', 'pandatask' )}</Button>
            {['start_date', 'deadline'].includes(field) && <Button variant="quiet" size="sm" disabled={busy || !value} onClick={() => setValue('')}>{__( 'Clear date', 'pandatask' )}</Button>}
        </div>
    </form>;
};

const TaskQuickField = ({ task, field, label, children, computed = false, onEditSchedule }) => {
    const [open, setOpen] = useState(false);
    const anchor = useRef(null);
    const canEdit = PEOPLE_FIELDS.has(field) ? task.can_manage_roles === true : (task.can_edit ?? task.can_edit_checklist) === true;
    if (!canEdit) return children;
    if (computed) return <span>{children}<small className="pandat69-computed-hint">{createInterpolateElement(
        /* translators: <button> is the Edit schedule button. */
        __( 'Automatic · <button>Edit schedule</button>', 'pandatask' ),
        { button: <Button variant="quiet" size="sm" onClick={onEditSchedule} /> }
    )}</small></span>;
    return <>
        <button ref={anchor} type="button" className="pandat69-quick-edit-trigger" aria-label={sprintf(
            /* translators: %s: field label. */
            __( 'Edit %s', 'pandatask' ),
            label.toLowerCase()
        )} aria-haspopup="dialog" aria-expanded={open} onClick={() => setOpen(!open)}>
            {children}<Icon name="pencil" size={12} />
        </button>
        {open && <Popover role="dialog" label={sprintf(
            /* translators: %s: field label. */
            __( 'Edit %s', 'pandatask' ),
            label.toLowerCase()
        )} anchorRef={anchor} onClose={() => setOpen(false)} className="pandat69-quick-edit-popover">
            <FieldForm task={task} field={field} label={label} onClose={() => setOpen(false)} />
        </Popover>}
    </>;
};
export default TaskQuickField;
