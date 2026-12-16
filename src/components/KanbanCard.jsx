import React from 'react';
import { useDraggable, useDroppable } from '@dnd-kit/core';
import { CSS } from '@dnd-kit/utilities';
import { isOverdue } from '../dateModel.mjs';
import Icon from './Icon';
import ChecklistCount from './ChecklistCount';
import DependencyBadge from './DependencyBadge';
import StatusBadge from './StatusBadge';
import TaskActionsMenu from './TaskActionsMenu';
import { OverdueLabel, PriorityLabel } from './TaskMetaLabels';
import { useAdjustedStatusColor } from './ui/StatusDot';
import { formatDate } from '../dateFormat.mjs';
import { provisionalDeadlineDate, provisionalExplanation } from '../taskDependencyModel.mjs';
import { cleanBoardLabel } from '../utils';
import { __, sprintf } from '@wordpress/i18n';

const KanbanCard = ({ task, statusColor, onAction, showBoardLabel = false }) => {
    const { attributes, listeners, setNodeRef: setDragRef, setActivatorNodeRef, transform, isDragging } = useDraggable({
        id: task.id,
        data: { type: 'Task', task }
    });

    const { setNodeRef: setDropRef, isOver } = useDroppable({
        id: task.id,
        data: { type: 'Task', task },
        disabled: isDragging
    });

    const setNodeRef = (node) => {
        setDragRef(node);
        setDropRef(node);
    };

    // No handler reaches the menu when this surface has no onAction.
    const menuHandler = (action) => (onAction ? () => onAction(action, task) : undefined);

    const adjustedStatusColor = useAdjustedStatusColor(statusColor);
    const style = {
        transform: CSS.Translate.toString(transform),
        opacity: isDragging ? 0.5 : 1,
        zIndex: isDragging ? 9999 : undefined,
        cursor: 'grab',
        borderLeft: adjustedStatusColor ? `4px solid ${adjustedStatusColor}` : undefined,
    };

    const isRecurring = task.is_recurring == 1;
    const isSubtask = !!task.parent_task_id;
    
    const taskOverdue = isOverdue(task.deadline, new Date(), task.status);
    const boardLabel = cleanBoardLabel(task.board_display_name);

    let cardClasses = `pandat69-kanban-card pandat69-status-${task.status}`;
    if (isOver && !isDragging) cardClasses += ' pandat69-kanban-drop-target';
    if (isSubtask) cardClasses += ' pandat69-kanban-subtask';
    if (taskOverdue) cardClasses += ' pandat69-overdue-task';

    // Subtask Info
    let subtaskInfo = null;
    if (isSubtask) {
        subtaskInfo = (
            <div className="pandat69-kanban-subtask-label">
                <Icon name="corner-down-right" size={15} />{' '}{sprintf(
                    /* translators: %s: parent task name. */
                    __( 'Subtask of: %s', 'pandatask' ),
                    task.parent_task_name || __( 'task', 'pandatask' )
                )}
            </div>
        );
    }

    const handleButtonClick = (action, e) => {
        e.stopPropagation();
        // MouseDown can trigger drag even on button click sometimes, prevent default might help
        // but pointer-events: none on children of button is safer or just this stopPropagation.
        if (onAction) onAction(action, task);
    };

    // The card itself carries no role and is not in the tab order: it
    // holds real buttons (title, status, the task-actions menu), so
    // dnd-kit's button attributes live on the drag handle instead (I-21).
    // Listeners stay on the card so pointer and touch dragging can still
    // start from the card body, while the handle is the activator node:
    // dnd-kit's keyboard sensor only picks a card up when the keypress
    // lands on its activator, so Enter or Space on any other control
    // inside the card keeps doing that control's own job.
    return (
        <div
            ref={setNodeRef}
            style={style}
            {...listeners}
            className={cardClasses}
            data-task-id={task.id}
        >
            {subtaskInfo}

            <div className="pandat69-kanban-card-title">
                <button
                    type="button"
                    ref={setActivatorNodeRef}
                    className="pandat69-kanban-drag-handle"
                    aria-label={sprintf(
                        /* translators: %s: task name. */
                        __( 'Move %s', 'pandatask' ),
                        task.name
                    )}
                    title={sprintf(
                        /* translators: %s: task name. */
                        __( 'Move %s', 'pandatask' ),
                        task.name
                    )}
                    {...attributes}
                >
                    <Icon name="grip" size={16} />
                </button>
                <button
                    type="button"
                    className="pandat69-kanban-card-title-button"
                    title={task.name}
                    onClick={(e) => handleButtonClick('view', e)}
                >
                    {isRecurring && (
                        <span className="pandat69-recurring-label">
                            <Icon name="refresh" size={15} />
                        </span>
                    )}
                    {task.name}
                </button>
            </div>

            <div className="pandat69-kanban-card-meta">
                <DependencyBadge task={task} />
                <ChecklistCount task={task} />
                <PriorityLabel priority={task.priority} />
                {task.deadline && (
                    <span title={__( 'Deadline', 'pandatask' )}>
                        <Icon name="calendar" size={15} /> {task.deadline}
                        {taskOverdue && <OverdueLabel />}
                    </span>
                )}
                {!task.deadline && provisionalDeadlineDate(task)?.provisional && (
                    <span title={sprintf(
                        /* translators: %s: explanation of the provisional deadline. */
                        __( 'Deadline. %s', 'pandatask' ),
                        provisionalExplanation(task)
                    )}>
                        <Icon name="calendar" size={15} /> {formatDate(provisionalDeadlineDate(task).date)}{' '}{__( '(provisional)', 'pandatask' )}
                        <span className="pandat69-visually-hidden"> {provisionalExplanation(task)}</span>
                    </span>
                )}
                {task.attachment_type && (
                    <span title={__( 'Attachment', 'pandatask' )}>
                        <Icon name="paperclip" size={15} />
                    </span>
                )}
                {showBoardLabel && boardLabel && (
                    <span className="pandat69-board-label" title={sprintf(
                        /* translators: %s: board display name. */
                        __( 'Board: %s', 'pandatask' ),
                        boardLabel
                    )}>
                        <Icon name="layers" size={15} /> {boardLabel}
                    </span>
                )}
            </div>

            {task.assigned_users && task.assigned_users.length > 0 && (
                <div className="pandat69-kanban-card-users">
                    <div className="pandat69-meta-user-list">
                        {task.assigned_users.map(u => (
                            <img 
                                key={u.id} 
                                src={u.avatar} 
                                title={u.left_group ? sprintf(
                                    /* translators: %s: assignee name. */
                                    __( '%s (left the group)', 'pandatask' ),
                                    u.name
                                ) : u.name} 
                                className="pandat69-meta-user-avatar" 
                                loading="lazy"
                                decoding="async"
                                width="20"
                                height="20"
                                alt={u.name}
                            />
                        ))}
                    </div>
                </div>
            )}

            <div className="pandat69-kanban-card-footer">
                <span onPointerDown={(e) => e.stopPropagation()}>
                    <StatusBadge task={task} mode="dot" />
                </span>
                <TaskActionsMenu
                    task={task}
                    stopPointerDown
                    onEdit={menuHandler('edit')}
                    onComplete={menuHandler('complete')}
                    onReopen={menuHandler('reopen')}
                    onAddSubtask={menuHandler('add-subtask')}
                    onFollowUp={menuHandler('follow-up')}
                    onAddToCalendar={menuHandler('gcal-export')}
                    onMove={menuHandler('move')}
                    onDelete={menuHandler('delete')}
                    allowArchive={Boolean(onAction)}
                    allowChangeStatus={Boolean(onAction)}
                />
            </div>
        </div>
    );
};

export default KanbanCard;
