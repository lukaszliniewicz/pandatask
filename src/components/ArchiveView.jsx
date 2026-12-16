import React from 'react';
import TaskList from './TaskList';
import { useTasks } from '../hooks/useTasks';
import { __ } from '@wordpress/i18n';

const ArchiveView = ({ onTaskAction }) => {
    const { data: tasks, isLoading, isError, error } = useTasks({ archived: true });

    if (isLoading) return <div className="pandat69-loading">{__( 'Loading archived tasks…', 'pandatask' )}</div>;
    if (isError) return <div className="pandat69-error">{__( 'Error:', 'pandatask' )}{' '}{error.message}</div>;

    return (
        <div className="pandat69-archive-container">
            <div className="pandat69-controls">
                <p className="pandat69-archive-info">{__( 'Archived tasks are stored here. They can be restored or permanently deleted.', 'pandatask' )}</p>
            </div>
            <TaskList tasks={tasks} onTaskAction={onTaskAction} />
        </div>
    );
};

export default ArchiveView;
