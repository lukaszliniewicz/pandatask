import React from 'react';
import { hiddenWaitingText } from '../../taskDependencyModel.mjs';
import { useTaskFollowUps } from '../../hooks/useTaskLifecycle';
import { createInterpolateElement } from '@wordpress/element';
import Button from '../ui/Button';
import { __, sprintf } from '@wordpress/i18n';

const statusText = (status) => {
    const text = String(status || '').replace('-', ' ');
    return text ? `${text[0].toUpperCase()}${text.slice(1)}` : '';
};

const TaskDetailRelationships = ({ task, onNavigate }) => {
    const predecessors = task.predecessors || [];
    const successors = task.successors || [];
    const { data: followUps = [] } = useTaskFollowUps(task.id);
    const hasRelationships = task.parent_task_id
        || task.follow_up_of_task_id
        || predecessors.length
        || successors.length
        || followUps.length
        || Number(task.restricted_predecessor_count) > 0;
    if (!hasRelationships) return null;
    const link = (id, label) => (
        <Button variant="quiet" size="sm" onClick={() => onNavigate(id)}>{label}</Button>
    );
    return (
        <section className="pandat69-detail-relationships" aria-label={__( 'Relationships', 'pandatask' )}>
            <h3>{__( 'Relationships', 'pandatask' )}</h3>
            <ul>
                {task.parent_task_id && task.parent_task_name && <li>{createInterpolateElement(
                    /* translators: <taskLink/> is a link to the parent task. */
                    __( 'Parent: <taskLink/>', 'pandatask' ),
                    { taskLink: link(task.parent_task_id, task.parent_task_name) }
                )}</li>}
                {task.follow_up_of_task_id && <li>{task.follow_up_source_restricted ? __( 'Follow-up to a task you cannot see', 'pandatask' ) : createInterpolateElement(
                    /* translators: <taskLink/> is a link to the task this one follows up. */
                    __( 'Follow-up to: <taskLink/>', 'pandatask' ),
                    { taskLink: link(task.follow_up_of_task_id, task.follow_up_of_task_name || sprintf(
                        /* translators: %s: task number. */
                        __( 'Task #%s', 'pandatask' ),
                        task.follow_up_of_task_id
                    )) }
                )}</li>}
                {predecessors.map(predecessor => <li key={predecessor.id}>{createInterpolateElement(
                    predecessor.status === 'done'
                        ? /* translators: <taskLink/> is a link to the task this one waits on. */
                          __( 'Waiting on: <taskLink/> · Done', 'pandatask' )
                        : /* translators: <taskLink/> is a link to the task this one waits on. */
                          __( 'Waiting on: <taskLink/>', 'pandatask' ),
                    { taskLink: link(predecessor.id, predecessor.name) }
                )}</li>)}
                {Number(task.restricted_predecessor_count) > 0 && <li>{sprintf(
                    /* translators: %s: summary of hidden tasks this task waits on. */
                    __( 'Waiting on %s', 'pandatask' ),
                    hiddenWaitingText(Number(task.restricted_predecessor_count))
                )}</li>}
                {successors.map(successor => <li key={successor.id}>{createInterpolateElement(
                    successor.status === 'done'
                        ? /* translators: <taskLink/> is a link to the task that waits on this one. */
                          __( 'Waiting on this task: <taskLink/> · Done', 'pandatask' )
                        : /* translators: <taskLink/> is a link to the task that waits on this one. */
                          __( 'Waiting on this task: <taskLink/>', 'pandatask' ),
                    { taskLink: link(successor.id, successor.name) }
                )}</li>)}
                {followUps.map(followUp => (
                    <li key={followUp.id}>
                        {createInterpolateElement(
                            followUp.status
                                ? sprintf(
                                    /* translators: %1$s: follow-up task status, <taskLink/> is a link to the follow-up task. */
                                    __( 'Follow-up: <taskLink/> · %1$s', 'pandatask' ),
                                    statusText(followUp.status)
                                )
                                : /* translators: <taskLink/> is a link to the follow-up task. */
                                  __( 'Follow-up: <taskLink/>', 'pandatask' ),
                            { taskLink: link(followUp.id, `#${followUp.id} · ${followUp.name}`) }
                        )}
                    </li>
                ))}
            </ul>
        </section>
    );
};

export default TaskDetailRelationships;
