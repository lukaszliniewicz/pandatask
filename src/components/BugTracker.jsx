import React, { lazy, Suspense, useState } from 'react';
import { useTasks } from '../hooks/useTasks';
import TaskList from './TaskList';
import Modal from './Modal';
import Button from './ui/Button';
import { __ } from '@wordpress/i18n';

const TaskForm = lazy(() => import('./TaskForm'));
const TaskDetail = lazy(() => import('./TaskDetail'));

const BugTracker = ({ defaultAssigneeId }) => {
    const [isFormOpen, setIsFormOpen] = useState(false);
    const [selectedTaskId, setSelectedTaskId] = useState(null);
    
    const { data: tasks, isLoading, isError, error } = useTasks({ 
        task_type_filter: 'bug',
        sort: 'created_at_desc'
    });

    const handleTaskAction = (action, task) => {
        if (action === 'view') {
            setSelectedTaskId(task.id);
        }
    };

    return (
        <div className="pandat69-bug-tracker-container">
            <div className="pandat69-bug-tracker-header">
                <h3>{__( 'Existing issues', 'pandatask' )}</h3>
                <Button
                     className="pandat69-toggle-bug-form-btn"
                    onClick={() => setIsFormOpen(true)}
                >
                    {__( 'Report an issue', 'pandatask' )}
                </Button>
            </div>
            
            <p className="pandat69-description">{__( 'Click on a report to view its details and add comments.', 'pandatask' )}</p>
            
            <div className="pandat69-bug-list-container">
                {isLoading && <div className="pandat69-loading">{__( 'Loading reports…', 'pandatask' )}</div>}
                {isError && <div className="pandat69-error">{__( 'Error:', 'pandatask' )}{' '}{error?.message}</div>}
                {!isLoading && !isError && (
                    <div className="pandat69-bug-list">
                         <TaskList tasks={tasks} onTaskAction={handleTaskAction} supportedActions={[]} />
                    </div>
                )}
            </div>

            <Modal
                isOpen={isFormOpen}
                onClose={() => setIsFormOpen(false)}
                title={__( 'Report an issue', 'pandatask' )}
            >
                <Suspense fallback={<div className="pandat69-loading">{__( 'Loading…', 'pandatask' )}</div>}>
                    <TaskForm
                        onClose={() => setIsFormOpen(false)}
                        defaultTaskType="bug"
                        defaultValues={{
                            assigned_persons: defaultAssigneeId ? [parseInt(defaultAssigneeId, 10)] : []
                        }}
                    />
                </Suspense>
            </Modal>

            <Modal
                isOpen={!!selectedTaskId}
                onClose={() => setSelectedTaskId(null)}
                title={__( 'Issue details', 'pandatask' )}
            >
                {selectedTaskId && (
                    <Suspense fallback={<div className="pandat69-loading">{__( 'Loading…', 'pandatask' )}</div>}>
                        <TaskDetail
                            taskId={selectedTaskId}
                            onNavigate={setSelectedTaskId}
                        />
                    </Suspense>
                )}
            </Modal>
        </div>
    );
};

export default BugTracker;
