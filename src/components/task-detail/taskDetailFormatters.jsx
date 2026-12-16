import React from 'react';
import Icon from '../Icon';
import { Disclosure } from '../ui';
import { priorityLevelLabel, priorityLevelName } from '../../priorityModel.mjs';
import { createInterpolateElement } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

const FIELD_LABELS = {
    name: __( 'Task name', 'pandatask' ),
    description: __( 'Description', 'pandatask' ),
    status: __( 'Status', 'pandatask' ),
    deadline: __( 'Deadline', 'pandatask' ),
    priority: __( 'Priority', 'pandatask' ),
    start_date: __( 'Start date', 'pandatask' ),
    category_id: __( 'Category', 'pandatask' ),
    project_id: __( 'Project', 'pandatask' ),
    parent_task_id: __( 'Parent task', 'pandatask' ),
    assigned_persons: __( 'Assignee', 'pandatask' ),
    assignee_added: __( 'Assignee added', 'pandatask' ),
    assignee_removed: __( 'Assignee removed', 'pandatask' ),
    supervisor_added: __( 'Supervisor added', 'pandatask' ),
    supervisor_removed: __( 'Supervisor removed', 'pandatask' ),
    dependency_added: __( 'Waiting-on task added', 'pandatask' ),
    dependency_removed: __( 'Waiting-on task removed', 'pandatask' ),
    is_recurring: __( 'Recurrence', 'pandatask' ),
    archived: __( 'Archived status', 'pandatask' ),
    checklist: __( 'Checklist', 'pandatask' ),
};

const formatValue = (key, value) => {
    if (!value) return <em>{__( 'empty', 'pandatask' )}</em>;
    if (key === 'priority') {
        return <strong>{priorityLevelLabel(priorityLevelName(value))}</strong>;
    }
    if (key === 'status') {
        return <strong className="pandat69-history-status-value">{String(value).replace('-', ' ')}</strong>;
    }
    return <strong>{value}</strong>;
};

const getFieldLabel = (key) => (
    FIELD_LABELS[key] || key.replace(/_/g, ' ').replace(/^\w/, (letter) => letter.toUpperCase())
);

export const renderCommentText = (text) => {
    if (!text) return '';

    let offset = 0;
    return text.split(/(@\[[^\]]+\]\([^)]+\))/g).map((part) => {
        const key = `${offset}-${part}`;
        offset += part.length;
        const match = part.match(/@\[([^\]]+)\]\(([^)]+)\)/);
        if (match) {
            return (
                <strong key={key} className="pandat69-mention-display">
                    @{match[1]}
                </strong>
            );
        }
        return <React.Fragment key={key}>{part}</React.Fragment>;
    });
};

const readChecklistItems = (value) => {
    try {
        const items = JSON.parse(value || '[]');
        return Array.isArray(items) ? items.filter(item => item && typeof item.text === 'string') : [];
    } catch {
        return [];
    }
};

const renderChecklistItems = (items) => items.length ? (
    <ul className="pandat69-checklist-history-items">
        {items.map((item, index) => (
            <li key={item.id || index}>
                <span aria-label={item.checked ? __( 'Checked', 'pandatask' ) : __( 'Unchecked', 'pandatask' )}>{item.checked ? '☑' : '☐'}</span>{' '}
                {item.text}
            </li>
        ))}
    </ul>
) : <p>{__( 'No items.', 'pandatask' )}</p>;

// Net effect of a burst of checklist saves, as sent by the history buffer
// (I-20), for example "checked 7 items, unchecked 3".
const checklistSummaryText = (summary) => {
    if (!summary || typeof summary !== 'object') return null;
    const counts = [
        {
            count: Number(summary.checked) || 0,
            text: (count) => sprintf( /* translators: %d: number of checklist items. */ _n( 'checked %d item', 'checked %d items', count, 'pandatask' ), count ),
        },
        {
            count: Number(summary.unchecked) || 0,
            text: (count) => sprintf( /* translators: %d: number of checklist items. */ _n( 'unchecked %d item', 'unchecked %d items', count, 'pandatask' ), count ),
        },
        {
            count: Number(summary.added) || 0,
            text: (count) => sprintf( /* translators: %d: number of checklist items. */ _n( 'added %d item', 'added %d items', count, 'pandatask' ), count ),
        },
        {
            count: Number(summary.removed) || 0,
            text: (count) => sprintf( /* translators: %d: number of checklist items. */ _n( 'removed %d item', 'removed %d items', count, 'pandatask' ), count ),
        },
        {
            count: Number(summary.edited) || 0,
            text: (count) => sprintf( /* translators: %d: number of checklist items. */ _n( 'edited %d item', 'edited %d items', count, 'pandatask' ), count ),
        },
    ];
    const parts = counts.filter((entry) => entry.count > 0).map((entry) => entry.text(entry.count));
    return parts.length ? parts.join(', ') : null;
};

const renderChecklistDisclosure = (previous, next, isReset) => (
    <Disclosure variant="inline" headingLevel={0} title={isReset ? __( 'Previous occurrence checklist', 'pandatask' ) : __( 'View checklist changes', 'pandatask' )}>
        {!isReset && <strong>{__( 'Before', 'pandatask' )}</strong>}
        {renderChecklistItems(previous)}
        {!isReset && <><strong>{__( 'After', 'pandatask' )}</strong>{renderChecklistItems(next)}</>}
    </Disclosure>
);

export const renderHistoryItem = (entry) => {
    const user = <strong>{entry.user_name || __( 'System', 'pandatask' )}</strong>;

    const recurrenceEvents = {
        recurrence_series_created: /* translators: <user/> is the name of the member who made the change. */ __( '<user/> started a recurring series.', 'pandatask' ),
        recurrence_defaults_updated: /* translators: <user/> is the name of the member who made the change. */ __( '<user/> updated this occurrence and the defaults for future occurrences.', 'pandatask' ),
        recurrence_checklist_updated: /* translators: <user/> is the name of the member who made the change. */ __( '<user/> updated the checklist steps for future occurrences.', 'pandatask' ),
        recurrence_skipped: /* translators: <user/> is the name of the member who made the change. */ __( '<user/> skipped this occurrence and archived it, preserving its work history.', 'pandatask' ),
        recurrence_stopped: /* translators: <user/> is the name of the member who made the change. */ __( '<user/> stopped future occurrences.', 'pandatask' ),
        recurrence_successor_created: /* translators: <user/> is the name of the member who made the change. */ __( '<user/> created the next occurrence as a separate task.', 'pandatask' ),
        recurrence_occurrence_created: /* translators: <user/> is the name of the member who made the change. */ __( '<user/> created this occurrence from its recurring series.', 'pandatask' ),
    };
    if (recurrenceEvents[entry.field_changed]) {
        return <span>{createInterpolateElement( recurrenceEvents[entry.field_changed], { user } )}</span>;
    }

    if (entry.field_changed === 'checklist_updated' || entry.field_changed === 'checklist_reset') {
        const isReset = entry.field_changed === 'checklist_reset';
        const previous = readChecklistItems(entry.old_value);
        const next = readChecklistItems(entry.new_value);

        return (
            <div>
                <div>{createInterpolateElement(
                    isReset
                        ? /* translators: <user/> is the name of the member who made the change. */ __( '<user/> reset the checklist for the next occurrence.', 'pandatask' )
                        : /* translators: <user/> is the name of the member who made the change. */ __( '<user/> updated the checklist.', 'pandatask' ),
                    { user }
                )}</div>
                {renderChecklistDisclosure(previous, next, isReset)}
                {entry.change_comment && <div className="history-comment">{entry.change_comment}</div>}
            </div>
        );
    }

    if (entry.field_changed === 'task_updated_multiple') {
        let changes = {};
        try {
            changes = JSON.parse(entry.new_value);
        } catch {
            return <span>{createInterpolateElement( /* translators: <user/> is the name of the member who made the change. */ __( '<user/> updated multiple fields.', 'pandatask' ), { user } )}</span>;
        }

        return (
            <div className="history-complex-item">
                <div>{createInterpolateElement( /* translators: <user/> is the name of the member who made the change. */ __( '<user/> updated the task:', 'pandatask' ), { user } )}</div>
                <ul className="history-sub-list">
                    {Object.keys(changes).map((field) => {
                        const changeData = changes[field];
                        const label = getFieldLabel(field);

                        if (field === 'checklist') {
                            const summaryText = checklistSummaryText(changeData.summary);
                            return (
                                <li key={field}>
                                    <span>
                                        {summaryText
                                            ? sprintf(
                                                /* translators: 1: checklist field label, 2: checklist change summary. */
                                                __( '%1$s: %2$s.', 'pandatask' ),
                                                label,
                                                summaryText
                                            )
                                            : sprintf(
                                                /* translators: %s: checklist field label. */
                                                __( '%s: updated.', 'pandatask' ),
                                                label
                                            )}
                                    </span>{' '}
                                    {renderChecklistDisclosure(
                                        readChecklistItems(changeData.from),
                                        readChecklistItems(changeData.to),
                                        false,
                                    )}
                                </li>
                            );
                        }

                        if (changeData.values && Array.isArray(changeData.values)) {
                            return (
                                <li key={field}>
                                    {createInterpolateElement(
                                        sprintf(
                                            /* translators: %s: field label. */
                                            /* translators: <values/> is the list of selected values. */ __( '%s: <values/>', 'pandatask' ),
                                            label
                                        ),
                                        { values: <strong>{changeData.values.join(', ')}</strong> }
                                    )}
                                </li>
                            );
                        }

                        if (field === 'description') {
                            return <li key={field}>{__( 'Description updated', 'pandatask' )}</li>;
                        }

                        const fromValue = changeData.from
                            ? (field === 'priority' ? priorityLevelLabel(priorityLevelName(changeData.from)) : changeData.from)
                            : __( 'empty', 'pandatask' );
                        const toValue = changeData.to
                            ? (field === 'priority' ? priorityLevelLabel(priorityLevelName(changeData.to)) : changeData.to)
                            : __( 'empty', 'pandatask' );
                        return (
                            <li key={field}>
                                {createInterpolateElement(
                                    sprintf(
                                        /* translators: %s: field label. */
                                        /* translators: <from/> and <to/> are the previous and new values. */ __( '%s changed from <from/> to <to/>', 'pandatask' ),
                                        label
                                    ),
                                    {
                                        from: <em>{fromValue}</em>,
                                        to: <strong>{toValue}</strong>,
                                    }
                                )}
                            </li>
                        );
                    })}
                </ul>
                {entry.change_comment && (
                    <div className="history-comment">
                        <Icon name="quote" size={15} /> {entry.change_comment}
                    </div>
                )}
            </div>
        );
    }

    if (entry.field_changed === 'task_created') {
        return <span>{createInterpolateElement( /* translators: <user/> is the name of the member who made the change. */ __( '<user/> created this task.', 'pandatask' ), { user } )}</span>;
    }

    const label = getFieldLabel(entry.field_changed);
    const line = entry.field_changed === 'description'
        ? createInterpolateElement( /* translators: <user/> is the name of the member who made the change. */ __( '<user/> updated the description', 'pandatask' ), { user } )
        : createInterpolateElement(
            sprintf(
                /* translators: %s: field label. */
                /* translators: <user/> is the member, <from/> and <to/> are the previous and new values. */ __( '<user/> changed %s from <from/> to <to/>', 'pandatask' ),
                label
            ),
            {
                user,
                from: formatValue(entry.field_changed, entry.old_value),
                to: formatValue(entry.field_changed, entry.new_value),
            }
        );

    return (
        <div>
            {line}
            {entry.change_comment && <div className="history-comment">{entry.change_comment}</div>}
        </div>
    );
};
