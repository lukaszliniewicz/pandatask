import React, { useRef, useState } from 'react';
import { useTaskStatusTransition } from '../context/CompletionContext';
import { useTaskStatuses, statusIsActive, taskStatusDefinition } from '../hooks/useTaskStatuses';
import Icon from './Icon';
import { Button, Menu, MenuItem, StatusDot, StatusPill } from './ui';
import { restoreWhenRemoved, useFocusAfterRemoval } from '../utils/focusNeighbour';
import { focusHeadingIfFocusLost } from '../utils';
import { STATUS_TRIGGER } from '../utils/statusTrigger';
import { __, sprintf } from '@wordpress/i18n';

const StatusBadge = ({ task, mode = 'pill' }) => {
    const { setStatus, isPending, ownsFocus } = useTaskStatusTransition();
    const [isOpen, setIsOpen] = useState(false);
    const [isFocused, setIsFocused] = useState(false);
    const { statuses, isError, data, refetch } = useTaskStatuses(task.board_name, { enabled: isOpen });
    const [error, setError] = useState('');
    const triggerRef = useRef(null);
    const status = taskStatusDefinition(task, data?.statuses || []);
    const choices = statuses.filter(item => statusIsActive(item) || item.key === task.status);
    // Set synchronously: a quick double click can land before the re-render
    // that would show isPending, so the render closure alone cannot guard it.
    const savingRef = useRef(false);
    // A status the list filter hides takes the row, its trigger and the open
    // menu away together. Focus then goes to the same task's status control
    // if the task was only redrawn elsewhere (a Kanban column), else the
    // next row's, else the previous row's, else this board's heading:
    // never <body>.
    const boardRef = useRef(null);
    const { remember, restore } = useFocusAfterRemoval(boardRef);
    const handleStatusChange = async (key) => {
        if (savingRef.current) return;
        if (isPending || task.status === key) { setIsOpen(false); return; }
        savingRef.current = true;
        setError('');
        const trigger = triggerRef.current;
        boardRef.current = trigger?.closest('.pandat69-container') || null;
        remember(trigger, '[data-task-id]');
        // Installed before the save, since the redraw that removes the row
        // can land before this handler continues.
        const stopWatching = ownsFocus(task, key) ? () => {} : restoreWhenRemoved(trigger, () => {
            // The watch's time-out also lands here; a row that stayed needs nothing.
            if (trigger?.isConnected) return;
            restore({
                fallbackSelector: `[data-task-id="${task.id}"] ${STATUS_TRIGGER}`,
                preferFallback: true,
                focusSelector: STATUS_TRIGGER,
            });
            focusHeadingIfFocusLost(boardRef.current, 0);
        });
        try {
            await setStatus(task, key);
            // The trigger is aria-disabled while saving, not natively disabled,
            // so it can take focus now. Hand it over before the panel unmounts
            // with the focused item (that would leave focus on <body>). A dialog
            // opened instead owns focus: close the panel and leave it alone.
            if (!document.querySelector('dialog[open]')) {
                trigger?.focus({ preventScroll: true });
            }
            setIsOpen(false);
        } catch (err) {
            stopWatching();
            setError(err?.message || __( 'The status could not be saved. Try again.', 'pandatask' ));
        } finally {
            savingRef.current = false;
        }
    };
    // Natively disabled only when the member cannot edit. While a save is
    // pending the trigger stays focusable (aria-disabled, aria-busy) and
    // ignores opening, so focus on it is never dropped.
    const triggerProps = {
        title: status.label,
        'aria-label': sprintf(
            /* translators: %s: status label. */
            __( 'Status: %s. Change status', 'pandatask' ),
            status.label
        ),
        'data-status-trigger': '',
        disabled: task.can_edit === false,
        'aria-disabled': isPending ? true : undefined,
        'aria-busy': isPending ? true : undefined,
        onClick: event => {
            event.stopPropagation();
            if (isPending || savingRef.current) { event.preventDefault(); return; }
            setError('');
        },
    };
    return (
        <span className="pandat69-status-badge-wrapper">
            <Menu
                label={__( 'Change status', 'pandatask' )}
                open={isOpen}
                onOpenChange={(next) => { if (next && (isPending || savingRef.current)) return; setIsOpen(next); }}
                trigger={mode === 'dot' ? (
                    <button type="button" ref={triggerRef} className={`pandat69-ui-status-dot-button ${isFocused ? 'is-focused' : ''}`} onFocus={() => setIsFocused(true)} onBlur={() => setIsFocused(false)} {...triggerProps}>
                        <StatusDot color={status.color} />
                        <span className="pandat69-status-dot-word">{status.label}</span>
                    </button>
                ) : (
                    <StatusPill ref={triggerRef} color={status.color} {...triggerProps}>
                        {status.label}
                        <Icon name="chevron-down" size={14} />
                    </StatusPill>
                )}
            >
                {!data && !isError && <p role="status" className="pandat69-ui-menu-message">{__( 'Loading statuses…', 'pandatask' )}</p>}
                {isError && <p role="alert" className="pandat69-ui-menu-message">{__( 'Statuses could not be loaded.', 'pandatask' )}{' '}<Button onClick={() => void refetch()}>{__( 'Retry', 'pandatask' )}</Button></p>}
                {data && choices.map(item => (
                    <MenuItem
                        key={item.key}
                        icon={<StatusDot color={item.color} />}
                        checked={task.status === item.key}
                        closeOnSelect={false}
                        // Not disabled while saving: a disabled item that holds focus drops it to <body>.
                        // handleStatusChange ignores a second choice while pending.
                        disabled={!statusIsActive(item)}
                        aria-disabled={isPending ? true : undefined}
                        onClick={event => { event.stopPropagation(); void handleStatusChange(item.key); }}
                    >
                        {statusIsActive(item) ? item.label : sprintf(
                            /* translators: %s: status label. */
                            __( '%s (archived)', 'pandatask' ),
                            item.label
                        )}
                    </MenuItem>
                ))}
                {error && <p role="alert" className="pandat69-ui-menu-message">{error}</p>}
            </Menu>
        </span>
    );
};

export default StatusBadge;
