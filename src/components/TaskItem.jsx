import React, { useEffect, useRef, useState } from 'react';
import StatusBadge from './StatusBadge';
import { isOverdue } from '../dateModel.mjs';
import Icon from './Icon';
import ChecklistCount from './ChecklistCount';
import DependencyBadge from './DependencyBadge';
import { useTaskDetails } from '../hooks/useTaskDetails';
import TaskActionsMenu from './TaskActionsMenu';
import { OverdueLabel, PriorityLabel } from './TaskMetaLabels';
import { formatDate } from '../dateFormat.mjs';
import { provisionalDeadlineDate, provisionalExplanation } from '../taskDependencyModel.mjs';
import { __, sprintf } from '@wordpress/i18n';

const TaskItem = ({ task, onAction, supportedActions }) => {
    const [showDescription, setShowDescription] = useState(false);
    const descriptionRef = useRef(null);
    const hasDescription = Boolean(task.has_description || task.description_rendered || task.description);
    const needsRenderedDescription = showDescription && task.description_rendered === undefined && hasDescription;
    const details = useTaskDetails(needsRenderedDescription ? task.id : null);
    // DOMPurify loads with the first opened description, not with the board.
    const [sanitizeTaskHtml, setSanitizeTaskHtml] = useState(null);
    const [sanitizerFailed, setSanitizerFailed] = useState(false);
    useEffect(() => {
        if (!showDescription || sanitizeTaskHtml) return undefined;
        let cancelled = false;
        import('../rich-content/sanitizeTaskHtml.mjs')
            .then((module) => { if (!cancelled) setSanitizeTaskHtml(() => module.sanitizeTaskHtml); })
            .catch(() => { if (!cancelled) setSanitizerFailed(true); });
        return () => { cancelled = true; };
    }, [showDescription, sanitizeTaskHtml]);
    const descriptionFailed = details.isError || sanitizerFailed;
    const descriptionReady = (!needsRenderedDescription || Boolean(details.data)) && Boolean(sanitizeTaskHtml);
    const descriptionHtml = sanitizeTaskHtml ? sanitizeTaskHtml(details.data?.description_rendered ?? task.description_rendered ?? details.data?.description ?? task.description ?? '') : '';

    useEffect(() => {
        if (!showDescription || !descriptionReady || !descriptionRef.current) return undefined;
        let cancelled = false;
        const root = descriptionRef.current;

        Promise.all([
            import('../../assets/scss/components/_rich-content.scss'),
            import('../rich-content/renderMermaid'),
        ]).then(([, { renderMermaidFigures }]) => {
            if (!cancelled) return renderMermaidFigures(root);
            return undefined;
        }).catch((error) => {
            if (!cancelled) console.error('Failed to render rich task description:', error);
        });

        return () => {
            cancelled = true;
        };
    }, [descriptionHtml, descriptionReady, showDescription]);

    const isArchived = task.archived == 1;
    const isSubtask = !!task.parent_task_id;
    const isRecurring = task.is_recurring == 1;
    
    const taskOverdue = !isArchived && isOverdue(task.deadline, new Date(), task.status);

    const itemClasses = `pandat69-task-item ${isArchived ? 'pandat69-archived-task' : ''} ${isSubtask ? 'pandat69-subtask' : ''} ${taskOverdue ? 'pandat69-overdue-task' : ''} ${task.isFilterContext ? 'pandat69-filter-context-row' : ''}`;

    const handleAction = (action, e) => {
        e.preventDefault();
        e.stopPropagation();
        if (onAction) onAction(action, task);
    };

    // The menu only gets handlers for actions this surface supports;
    // supportedActions uses the onAction vocabulary plus 'archive'
    // and 'change-status' for the menu-owned fallbacks. Undefined
    // means every action is supported (the board views).
    const supportsMenuAction = (action) => Boolean(onAction) && (!supportedActions || supportedActions.includes(action));
    const menuHandler = (action) => (supportsMenuAction(action) ? () => onAction(action, task) : undefined);

    return (
        <li className={itemClasses} data-task-id={task.id}>
            <div className="pandat69-task-item-details">
                {isSubtask && (
                    <div className="pandat69-subtask-indicator">
                        <Icon name="corner-down-right" />
                    </div>
                )}
                
                <div className="pandat69-task-item-name">
                    <button type="button" className="pandat69-view-task-link" onClick={(e) => handleAction('view', e)}>
                        {isRecurring && (
                            <span className="pandat69-recurring-label">
                                <Icon name="refresh" size={15} />{' '}{__( 'Recurring', 'pandatask' )}
                            </span>
                        )}
                        {task.name}
                        {task.isFilterContext && <span className="pandat69-visually-hidden">{' '}{__( '(parent task, shown for context)', 'pandatask' )}</span>}
                    </button>
                </div>

                <div className="pandat69-task-item-meta">
                    <ChecklistCount task={task} />
                    <StatusBadge task={task} />
                    <DependencyBadge task={task} />
                    <PriorityLabel priority={task.priority} />
                    {task.deadline && <span><strong>{__( 'Deadline:', 'pandatask' )}</strong> {task.deadline}{taskOverdue && <OverdueLabel />}</span>}
                    {!task.deadline && provisionalDeadlineDate(task)?.provisional && <span><strong>{__( 'Deadline:', 'pandatask' )}</strong> <span title={provisionalExplanation(task)}>{sprintf(
                            /* translators: %s: formatted date. */
                            __( '%s (provisional)', 'pandatask' ),
                            formatDate(provisionalDeadlineDate(task).date)
                        )}</span><span className="pandat69-visually-hidden"> {provisionalExplanation(task)}</span></span>}
                    {task.category_name && <span><strong>{__( 'Category:', 'pandatask' )}</strong> {task.category_name}</span>}
                    {task.project_name && (
                        <span className="pandat69-project-label">
                            <strong>{__( 'Project:', 'pandatask' )}</strong> {task.project_name}
                        </span>
                    )}
                    
                    {/* Assigned Users */}
                    {task.assigned_users && task.assigned_users.length > 0 && (
                        <span>
                            <strong>{__( 'Assigned to:', 'pandatask' )}</strong>{' '}
                            <span className="pandat69-meta-user-list">
                                {task.assigned_users.map(user => (
                                    <span key={user.id} className="pandat69-meta-user" title={user.left_group ? `${user.name} (${__( 'Left the group', 'pandatask' )})` : user.name}>
                                        <img src={user.avatar} className="pandat69-meta-user-avatar" alt={user.name} width="20" height="20" loading="lazy" decoding="async" />
                                        {user.name}
                                        {user.left_group && <span className="pandat69-person-left">{__( 'Left the group', 'pandatask' )}</span>}
                                    </span>
                                ))}
                            </span>
                        </span>
                    )}
                </div>

                {showDescription && hasDescription && (
                    <div className="pandat69-task-description" style={{ marginTop: '15px', padding: '15px', background: 'var(--pandatask-color-sunken)', borderRadius: '4px', border: '1px solid var(--pandatask-color-border)' }}>
                        <h4>{__( 'Description', 'pandatask' )}</h4>
                        {!descriptionReady && !descriptionFailed && <p role="status">{__( 'Loading description…', 'pandatask' )}</p>}
                        {!descriptionReady && descriptionFailed && <p role="alert">{__( 'The description could not be loaded.', 'pandatask' )}{' '}<button type="button" onClick={() => { setSanitizerFailed(false); void details.refetch(); }}>{__( 'Retry', 'pandatask' )}</button></p>}
                        {descriptionReady && <div ref={descriptionRef} dangerouslySetInnerHTML={{ __html: descriptionHtml }} />}
                    </div>
                )}
            </div>
            
            <div className="pandat69-task-item-footer">
                <div className="pandat69-footer-left">
                    {hasDescription && (
                        <button
                            type="button"
                            className="pandat69-link-button pandat69-show-description-btn"
                            aria-label={sprintf(
                                /* translators: 1: Hide or Show, 2: task name. */
                                __( '%1$s description for %2$s', 'pandatask' ),
                                showDescription ? __( 'Hide', 'pandatask' ) : __( 'Show', 'pandatask' ),
                                task.name
                            )}
                            aria-expanded={showDescription}
                            onClick={(e) => { e.stopPropagation(); setShowDescription(!showDescription); }}
                        >
                            <Icon name="align-left" size={15} /> {showDescription ? __( 'Hide description', 'pandatask' ) : __( 'Show description', 'pandatask' )}
                        </button>
                    )}
                </div>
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
                    allowArchive={supportsMenuAction('archive')}
                    allowChangeStatus={supportsMenuAction('change-status')}
                />
            </div>
        </li>
    );
};

export default TaskItem;
