import React from 'react';
import { useDraggable, useDroppable } from '@dnd-kit/core';
import { CSS } from '@dnd-kit/utilities';
import StatusBadge from './StatusBadge';
import TaskActionsMenu from './TaskActionsMenu';
import { OverdueLabel, PriorityLabel } from './TaskMetaLabels';
import { isOverdue } from '../dateModel.mjs';
import Icon from './Icon';
import ChecklistCount from './ChecklistCount';
import DependencyBadge from './DependencyBadge';
import { formatDate } from '../dateFormat.mjs';
import { provisionalDeadlineDate, provisionalExplanation } from '../taskDependencyModel.mjs';
import { __, sprintf } from '@wordpress/i18n';

const CompactTaskItem = ({ task, hasChildren, isExpanded, onToggleExpand, onAction }) => {
    const { attributes, listeners, setNodeRef: setDragRef, transform, isDragging } = useDraggable({
        id: task.id,
        data: { type: 'Task', task }
    });

    const { setNodeRef: setDropRef, isOver } = useDroppable({
        id: task.id,
        data: { type: 'Task', task },
        disabled: isDragging
    });

    const setNodeRef = (node) => { setDragRef(node); setDropRef(node); };

    // No handler reaches the menu when this surface has no onAction.
    const menuHandler = (action) => (onAction ? () => onAction(action, task) : undefined);

    const style = {
        transform: CSS.Translate.toString(transform),
        opacity: isDragging ? 0.5 : 1,
        zIndex: isDragging ? 9999 : undefined,
    };

    const isArchived = task.archived == 1;
    const isSubtask = !!task.parent_task_id && task.parent_task_id !== "0";
    const itemClass = `pandat69-compact-item ${isOver && !isDragging ? 'pandat69-dnd-over' : ''} ${isArchived ? 'pandat69-archived-row' : ''} ${task.isFilterContext ? 'pandat69-filter-context-row' : ''}`;

    const taskOverdue = isOverdue(task.deadline, new Date(), task.status);

    return (
        <li ref={setNodeRef} style={style} className={itemClass} data-task-id={task.id}>
            <div
                className="pandat69-drag-handle"
                title={__( 'Drag onto another task to make this a subtask', 'pandatask' )}
                aria-label={__( 'Drag task to change its parent', 'pandatask' )}
                {...listeners}
                {...attributes}
            >
                <Icon name="grip" size={17} />
            </div>

            <div className="pandat69-compact-status-col">
                <StatusBadge task={task} mode="dot" />
            </div>

            <div className="pandat69-compact-name-cell">
                
                {/* Expand Toggle or Spacer */}
                <div className={`pandat69-compact-expander ${hasChildren ? '' : 'is-empty'}`}>
                    {hasChildren ? (
                        <button 
                            type="button"
                            className={`pandat69-expand-btn ${isExpanded ? 'expanded' : ''}`} 
                            onClick={(e) => { e.stopPropagation(); onToggleExpand(); }}
                            aria-label={isExpanded ? __( 'Collapse subtasks', 'pandatask' ) : __( 'Expand subtasks', 'pandatask' )}
                            aria-expanded={isExpanded}
                            style={{ 
                                background: 'none', 
                                border: 'none', 
                                cursor: 'pointer', 
                                padding: 0, 
                                display: 'flex', 
                                alignItems: 'center' 
                            }}
                        >
                            <Icon name={isExpanded ? 'chevron-down' : 'chevron-right'} size={16} />
                        </button>
                    ) : (
                        <span className="pandat69-expand-spacer" style={{width:'20px', display:'inline-block'}}></span>
                    )}
                </div>

                <button type="button" className="pandat69-compact-title" title={task.name} onClick={() => onAction('view', task)}>
                    {isSubtask && (
                        <Icon name="corner-down-right" size={15} />
                    )}
                    <span style={{ textDecoration: isArchived ? 'line-through' : 'none', color: isArchived ? 'var(--pandatask-color-muted)' : 'inherit' }}>
                        {task.name}
                    </span>
                    {task.isFilterContext && <span className="pandat69-visually-hidden">{' '}{__( '(parent task, shown for context)', 'pandatask' )}</span>}
                </button>
            </div>

            <div className="pandat69-compact-meta">
                <DependencyBadge task={task} compact />
                <ChecklistCount task={task} />
                {task.deadline && (
                    <span title={__( 'Deadline', 'pandatask' )} className={taskOverdue ? 'pandat69-meta-overdue' : ''}>
                        <Icon name="calendar" size={15} /> {formatDate(task.deadline)}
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
                <PriorityLabel priority={task.priority} />
            </div>

            <div className="pandat69-compact-avatar">
                {task.assigned_users && task.assigned_users[0] && (
                    <img 
                        src={task.assigned_users[0].avatar} 
                        alt={task.assigned_users[0].name} 
                        title={task.assigned_users[0].left_group ? sprintf(
                            /* translators: %s: assignee name. */
                            __( '%s (left the group)', 'pandatask' ),
                            task.assigned_users[0].name
                        ) : task.assigned_users[0].name}
                        width="24"
                        height="24"
                        loading="lazy"
                        decoding="async"
                    />
                )}
            </div>

            <div className="pandat69-kebab-menu-container">
                <TaskActionsMenu
                    task={task}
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
        </li>
    );
};

export default CompactTaskItem;
