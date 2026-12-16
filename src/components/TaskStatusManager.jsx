import React, { useEffect, useId, useRef, useState } from 'react';
import { useFocusAfterRemoval } from '../utils/focusNeighbour';
import { useTaskStatuses, useStatusMutations, statusIsActive } from '../hooks/useTaskStatuses';
import Button from './ui/Button';
import TextInput from './ui/TextInput';
import Field from './ui/Field';
import { useConfirm, useToast } from './ui';
import { memberErrorMessage } from '../utils';
import { __, sprintf } from '@wordpress/i18n';

const PROTECTED = new Set(['pending', 'in-progress', 'done']);

// After a reorder settles, focus the moved row's own move button: the
// same button when it is still usable, else the other move button
// when the row reached the end and that control is now disabled.
const focusMovedStatusRow = (container, pendingMove) => {
    const row = container?.querySelector(`[data-status-key="${pendingMove.key}"]`);
    if (!row) return false;
    const buttons = [...row.querySelectorAll('button')];
    const usable = (direction) => buttons.find(button => !button.disabled && button.dataset.statusMove === direction);
    const target = usable(pendingMove.direction < 0 ? 'up' : 'down')
        || usable(pendingMove.direction < 0 ? 'down' : 'up')
        || buttons.find(button => !button.disabled);
    if (!target) return false;
    target.focus({ preventScroll: true });
    return document.activeElement === target;
};
const TaskStatusManager = () => {
    const { statuses, isLoading, isError, refetch, canManage } = useTaskStatuses();
    const { create, update, reorder, remove } = useStatusMutations();
    const askConfirm = useConfirm();
    const toast = useToast();
    const [draft, setDraft] = useState(null);
    const [label, setLabel] = useState('');
    const [color, setColor] = useState('#64748b');
    const [conflict, setConflict] = useState(false);
    const [error, setError] = useState('');
    const prefix = useId();
    const busy = create.isPending || update.isPending || reorder.isPending || remove.isPending;
    const containerRef = useRef(null);
    const createInputRef = useRef(null);
    const renameInputRef = useRef(null);
    const editReturnPendingRef = useRef(false);
    const togglePendingRef = useRef(false);
    const movePendingRef = useRef(false);
    const pendingDeleteRef = useRef(null);
    const { remember, restore } = useFocusAfterRemoval(containerRef);

    // Opening a rename replaces its button: focus the name field. Closing
    // it (save, cancel or Escape) returns focus to the row Rename button.
    useEffect(() => {
        if (draft) {
            renameInputRef.current?.focus();
        } else if (editReturnPendingRef.current) {
            editReturnPendingRef.current = false;
            restore();
        }
    }, [draft, restore]);

    // Archive, Restore and the Move buttons settle with focus put back on
    // the row control the member used; a row that moved to a boundary has
    // that control disabled, so a moved row lands on its other move
    // button instead of on the page body.
    useEffect(() => {
        if (!busy && (togglePendingRef.current || movePendingRef.current)) {
            const pendingMove = movePendingRef.current && typeof movePendingRef.current === 'object' ? movePendingRef.current : null;
            togglePendingRef.current = false;
            movePendingRef.current = false;
            if (!pendingMove || !focusMovedStatusRow(containerRef.current, pendingMove)) {
                restore();
            }
        }
    }, [busy, restore]);

    // After a deletion settles, focus a neighbouring row action.
    useEffect(() => {
        const pending = pendingDeleteRef.current;
        if (!pending || busy) return;
        if (statuses.length < pending.countBefore) {
            pendingDeleteRef.current = null;
            restore();
        }
    }, [statuses.length, busy, restore]);

    const cancelDraft = () => {
        editReturnPendingRef.current = true;
        setDraft(null);
    };
    const save = async event => {
        event.preventDefault();
        setError(''); setConflict(false);
        try {
            if (draft) {
                await update.mutateAsync({ key: draft.key, expected_version: draft.version, label: draft.label.trim(), color: draft.color });
                toast( sprintf(
                    /* translators: %s: status label. */
                    __( 'Saved status “%s”.', 'pandatask' ),
                    draft.label.trim()
                ) );
                editReturnPendingRef.current = true;
                setDraft(null);
            } else {
                await create.mutateAsync({ label: label.trim(), color });
                toast( sprintf(
                    /* translators: %s: status label. */
                    __( 'Created status “%s”.', 'pandatask' ),
                    label.trim()
                ) );
                setLabel('');
            }
        } catch (err) { setError(memberErrorMessage(err, __( 'The status could not be saved. Try again.', 'pandatask' ))); setConflict((err?.status || err?.response?.status) === 409); }
    };
    const toggle = async (status, trigger = null) => {
        if (trigger) remember(trigger);
        togglePendingRef.current = true;
        setError(''); setConflict(false);
        const archiving = statusIsActive(status);
        try {
            await update.mutateAsync({ key: status.key, expected_version: status.version, is_active: !archiving });
            toast(archiving ? sprintf(
                /* translators: %s: status label. */
                __( 'Archived status “%s”.', 'pandatask' ),
                status.label
            ) : sprintf(
                /* translators: %s: status label. */
                __( 'Restored status “%s”.', 'pandatask' ),
                status.label
            ));
        }
        catch (err) { setError(memberErrorMessage(err, __( 'The status could not be updated. Try again.', 'pandatask' ))); }
    };
    const move = async (status, direction, trigger) => {
        const index = statuses.findIndex(item => item.key === status.key);
        const neighbour = statuses[index + direction];
        if (!neighbour || neighbour.key === 'done' || status.key === 'done') return;
        remember(trigger, 'li');
        movePendingRef.current = { key: status.key, direction };
        setError(''); setConflict(false);
        const order = statuses.map(item => item.key);
        [order[index], order[index + direction]] = [order[index + direction], order[index]];
        try {
            await reorder.mutateAsync(order);
            toast(direction < 0 ? sprintf(
                /* translators: %s: status label. */
                __( 'Moved status “%s” up.', 'pandatask' ),
                status.label
            ) : sprintf(
                /* translators: %s: status label. */
                __( 'Moved status “%s” down.', 'pandatask' ),
                status.label
            ));
        } catch (err) {
            setError(memberErrorMessage(err, __( 'The status order could not be saved. Try again.', 'pandatask' )));
        }
    };
    const deleteStatus = async (status, trigger) => {
        remember(trigger, 'li');
        if (!(await askConfirm({
            title: sprintf(
                /* translators: %s: status label. */
                __( 'Delete “%s”?', 'pandatask' ),
                status.label
            ),
            description: __( 'This permanently removes the status. It can only be deleted when no task uses it, and this cannot be undone.', 'pandatask' ),
            confirmLabel: __( 'Delete', 'pandatask' ),
            tone: 'danger',
        }))) {
            return;
        }
        pendingDeleteRef.current = { countBefore: statuses.length };
        setError(''); setConflict(false);
        try {
            await remove.mutateAsync(status.key);
            toast( sprintf(
                /* translators: %s: status label. */
                __( 'Deleted status “%s”.', 'pandatask' ),
                status.label
            ) );
        } catch (err) {
            pendingDeleteRef.current = null;
            restore();
            setError(memberErrorMessage(err, __( 'The status could not be deleted. Try again.', 'pandatask' )));
        }
    };
    if (isLoading) return <p role="status">{__( 'Loading statuses…', 'pandatask' )}</p>;
    if (isError) return <p role="alert">{__( 'Statuses could not be loaded.', 'pandatask' )}{' '}<Button onClick={() => refetch()}>{__( 'Try again', 'pandatask' )}</Button></p>;
    return <div ref={containerRef} className="pandat69-state-manager">
        <p className="pandat69-ui-field-hint">{__( 'Statuses are shared by this board. Custom statuses keep tasks open; Done completes them. Archive a status to remove it from new choices while keeping existing tasks and history. The order can be changed with the move buttons, and Done always stays last.', 'pandatask' )}</p>
        {!canManage && <p className="pandat69-ui-field-hint">{__( 'Only board managers can change these.', 'pandatask' )}</p>}
        {error && <p role="alert" className="pandat69-ui-field-error"><span>{error}</span>{conflict && <Button onClick={async () => { const result = await refetch(); const latest = result.data?.statuses?.find(status => status.key === draft?.key); if (latest) setDraft({ ...latest }); setError(''); setConflict(false); }}>{__( 'Load latest saved status', 'pandatask' )}</Button>}</p>}
        <ul className="pandat69-settings-list">
            {statuses.map((status, index) => {
                const isDone = status.key === 'done';
                const canMoveUp = !isDone && index > 0;
                const canMoveDown = !isDone && index < statuses.length - 2;
                return <li key={status.key} data-status-key={status.key} className={!statusIsActive(status) ? 'is-archived' : ''}>
                {draft?.key === status.key ? <form onSubmit={save} className="pandat69-settings-edit">
                    <label className="pandat69-visually-hidden" htmlFor={`${prefix}-edit`}>{__( 'Status name', 'pandatask' )}</label>
                    <TextInput ref={renameInputRef} id={`${prefix}-edit`}  value={draft.label} maxLength={80} required onChange={event => setDraft({ ...draft, label: event.target.value })} onKeyDown={event => {
                        if (event.key === 'Escape') {
                            event.preventDefault();
                            event.stopPropagation();
                            cancelDraft();
                        }
                    }} />
                    <TextInput type="color" aria-label={__( 'Status colour', 'pandatask' )} value={draft.color} onChange={event => setDraft({ ...draft, color: event.target.value })} />
                    <Button pending={busy} onClick={cancelDraft}>{__( 'Cancel', 'pandatask' )}</Button>
                    <Button type="submit" pending={busy} disabled={!draft.label.trim()}>{__( 'Save', 'pandatask' )}</Button>
                </form> : <>
                    <span className="pandat69-settings-name"><span className="pandat69-state-swatch" style={{ backgroundColor: status.color }} /><strong>{status.label}</strong>{!statusIsActive(status) && <small>{__( 'Archived', 'pandatask' )}</small>}</span>
                    {canManage && <span className="pandat69-settings-actions">
                        <Button pending={busy} disabled={Boolean(draft)} onClick={event => { remember(event.currentTarget, 'li'); setError(''); setDraft({ ...status }); }}>{__( 'Rename', 'pandatask' )}<span className="pandat69-visually-hidden"> {status.label}</span></Button>
                        {!PROTECTED.has(status.key) && <Button pending={busy} disabled={Boolean(draft)} onClick={event => toggle(status, event.currentTarget)}>{statusIsActive(status) ? __( 'Archive', 'pandatask' ) : __( 'Restore', 'pandatask' )}<span className="pandat69-visually-hidden"> {status.label}</span></Button>}
                        {!status.is_system && Number(status.task_count ?? 0) === 0 && <Button pending={busy} disabled={Boolean(draft)} onClick={event => deleteStatus(status, event.currentTarget)}>{__( 'Delete', 'pandatask' )}<span className="pandat69-visually-hidden"> {status.label}</span></Button>}
                        {!isDone && <Button data-status-move="up" pending={busy} disabled={Boolean(draft) || !canMoveUp} onClick={event => move(status, -1, event.currentTarget)}>{__( 'Move up', 'pandatask' )}<span className="pandat69-visually-hidden"> {status.label}</span></Button>}
                        {!isDone && <Button data-status-move="down" pending={busy} disabled={Boolean(draft) || !canMoveDown} onClick={event => move(status, 1, event.currentTarget)}>{__( 'Move down', 'pandatask' )}<span className="pandat69-visually-hidden"> {status.label}</span></Button>}
                    </span>}
                </>}
            </li>;
            })}
        </ul>
        {canManage && <form onSubmit={event => {
            // Success clears the label and disables the focused Add
            // button; keep focus on the stable label field instead.
            createInputRef.current?.focus();
            save(event);
        }} className="pandat69-settings-create">
            <Field label={__( 'New status', 'pandatask' )}>
                {({ id: controlId }) => (
                    <div className="pandat69-settings-edit">
                        <TextInput ref={createInputRef} id={controlId} value={label} onChange={event => setLabel(event.target.value)} maxLength={80} placeholder={__( 'e.g. In review', 'pandatask' )} required disabled={Boolean(draft)} />
                        <TextInput type="color" aria-label={__( 'New status colour', 'pandatask' )} value={color} onChange={event => setColor(event.target.value)} disabled={Boolean(draft)} />
                        <Button variant="primary"  pending={busy} disabled={Boolean(draft) || !label.trim()} type="submit">{__( 'Add status', 'pandatask' )}</Button>
                    </div>
                )}
            </Field>
        </form>}
    </div>;
};
export default TaskStatusManager;
