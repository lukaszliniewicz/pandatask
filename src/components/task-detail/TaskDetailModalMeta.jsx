import React from 'react';
import StatusBadge from '../StatusBadge';
import { useTaskDetails } from '../../hooks/useTaskDetails';
import { taskStatusDefinition } from '../../hooks/useTaskStatuses';
import { __, sprintf } from '@wordpress/i18n';

const TaskDetailModalMeta = ({ taskId }) => {
    const { data: task } = useTaskDetails(taskId);

    if (!task) return null;

    const statusLabel = taskStatusDefinition(task).label;

    return (
        <div className="pandat69-task-modal-meta" aria-label={sprintf(
            /* translators: 1: task number, 2: status label, 3: project name or no-project label. */
            __( 'Task %1$s, %2$s, %3$s', 'pandatask' ),
            task.id,
            statusLabel,
            task.project_name || __( 'No project', 'pandatask' )
        )}>
            <StatusBadge task={task} />
            <span className="pandat69-task-modal-id">#{task.id}</span>
            {task.project_name && <span className="pandat69-task-modal-project" title={task.project_name}>
                {task.project_name}
            </span>}
        </div>
    );
};

export default TaskDetailModalMeta;
