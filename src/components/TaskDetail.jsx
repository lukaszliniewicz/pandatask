import '../../assets/scss/components/_task-details.scss';
import React, { useRef, useState } from 'react';
import { useTaskDetails } from '../hooks/useTaskDetails';
import TaskComments from './task-detail/TaskComments';
import TaskDetailDescription from './task-detail/TaskDetailDescription';
import TaskDetailHeader from './task-detail/TaskDetailHeader';
import TaskDetailMetadata from './task-detail/TaskDetailMetadata';
import TaskDetailSubtasks from './task-detail/TaskDetailSubtasks';
import TaskHistory from './task-detail/TaskHistory';
import TaskTimeCard from './work/TaskTimeCard';
import { useConfig } from '../context/ConfigContext';
import { useTaskStatusTransition } from '../context/CompletionContext';
import Modal from './Modal';
import TaskCalendarExport from './TaskCalendarExport';
import TaskMoveDialog from './TaskMoveDialog';
import TaskChecklist from './task-detail/TaskChecklist';
import TaskRecurrenceCard from './task-detail/TaskRecurrenceCard';
import TaskPrivateNote from './task-detail/TaskPrivateNote';
import TaskDetailRelationships from './task-detail/TaskDetailRelationships';
import TaskDependencyNotice from './task-detail/TaskDependencyNotice';
import NoteCollection from './notes/NoteCollection';
import { Disclosure, useToast } from './ui';
import { memberErrorMessage } from '../utils';
import { lazyWithRetry } from '../utils/lazyWithRetry';
import LazyLoadBoundary from './LazyLoadBoundary';
import { __, sprintf } from '@wordpress/i18n';

const TaskFollowUpDialog = lazyWithRetry(() => import(/* webpackChunkName: "task-follow-up-dialog" */ './TaskFollowUpDialog'));

const TaskDetail = ({ taskId, onEdit, onNavigate, onDelete, contextInModalHeader = false }) => {
    const { features } = useConfig();
    const detailRef = useRef(null);
    const { data: task, isLoading, isError } = useTaskDetails(taskId);
    const { setStatus } = useTaskStatusTransition();
    const toast = useToast();
    const [isMoveOpen, setIsMoveOpen] = useState(false);
    const [isFollowUpOpen, setIsFollowUpOpen] = useState(false);
    const [isCalendarOpen, setIsCalendarOpen] = useState(false);
    const [subtaskAddSignal, setSubtaskAddSignal] = useState(0);

    if (isLoading)
        return (
            <div className="pandat69-loading" role="status">
                {__( 'Loading details…', 'pandatask' )}
            </div>
        );
    if (isError || !task)
        return (
            <div className="pandat69-error" role="alert">
                {__( 'Failed to load task details.', 'pandatask' )}
            </div>
        );

    // A failed Complete or Reopen from the detail menu says so, with
    // the same toast the board controller shows for list actions.
    const handleStatusFromMenu = (status) => {
        void setStatus(task, status).catch((error) => {
            toast(memberErrorMessage(error, __( 'The status could not be saved. Try again.', 'pandatask' )));
        });
    };

    const handleNavigate = id => {
        if (onNavigate) {
            onNavigate(id);
        } else if (onEdit) {
            onEdit({ id });
        }
    };

    const jumpTo = selector => {
        const target = detailRef.current?.querySelector(selector);
        if (!target) return;
        const trigger = target.querySelector('.pandat69-ui-disclosure-trigger[aria-expanded="false"]');
        if (trigger) trigger.click();
        const heading = target.querySelector('.pandat69-ui-disclosure-heading') || target.querySelector('h3, h4') || target;
        if (heading === target) heading.tabIndex = -1;
        heading.focus({ preventScroll: true });
        target.scrollIntoView({ block: 'start', behavior: 'instant' });
    };

    return (
        <article className="pandat69-task-detail-view" ref={detailRef}>
            <TaskDetailHeader
                task={task}
                onNavigate={handleNavigate}
                onEdit={onEdit}
                onComplete={() => handleStatusFromMenu('done')}
                onReopen={() => handleStatusFromMenu('in-progress')}
                onAddSubtask={task.status === 'done' ? undefined : () => setSubtaskAddSignal((signal) => signal + 1)}
                onFollowUp={() => setIsFollowUpOpen(true)}
                onAddToCalendar={() => setIsCalendarOpen(true)}
                onMove={() => setIsMoveOpen(true)}
                onDelete={onDelete ? () => onDelete(task) : undefined}
                contextInModalHeader={contextInModalHeader}
            />
            <TaskDependencyNotice task={task} onNavigate={handleNavigate} />
            <nav className="pandat69-detail-shortcuts" aria-label={__( 'Task sections', 'pandatask' )}>
                {(task.description || task.description_rendered || task.attachment_url) && <button type="button" className="pandat69-detail-shortcut" onClick={() => jumpTo('.pandat69-detail-description-box')}>{__( 'Brief', 'pandatask' )}</button>}
                {(task.checklist?.length > 0 || task.can_edit_checklist) && <button type="button" className="pandat69-detail-shortcut" onClick={() => jumpTo('.pandat69-checklist')}>{__( 'Checklist', 'pandatask' )}</button>}
                {features?.workLog !== false && <button type="button" className="pandat69-detail-shortcut" onClick={() => jumpTo('.pandat69-task-time-card')}>{__( 'Time', 'pandatask' )}</button>}
                <button type="button" className="pandat69-detail-shortcut pandat69-note-shortcut" onClick={() => jumpTo('.pandat69-private-note')}>{__( 'Working note', 'pandatask' )}</button>
				<button type="button" className="pandat69-detail-shortcut" onClick={() => jumpTo('.pandat69-task-notes')}>{__( 'Notes', 'pandatask' )}</button>
                <button type="button" className="pandat69-detail-shortcut" onClick={() => jumpTo('.pandat69-discussion')}>{__( 'Discussion', 'pandatask' )}</button>
            </nav>
            <TaskDetailMetadata task={task} onEdit={onEdit} />
            <TaskDetailDescription task={task} />
            <TaskChecklist key={task.id} task={task} />
            {features?.workLog !== false && <TaskTimeCard key={`time-${task.id}`} task={task} />}
            <TaskPrivateNote key={`note-${task.id}`} task={task} onEditTask={onEdit} />
			<Disclosure className="pandat69-task-notes" title={__( 'Notes & sources', 'pandatask' )}><NoteCollection targetType="task" targetId={task.id} /></Disclosure>
            <TaskDetailRelationships task={task} onNavigate={handleNavigate} />
            <TaskDetailSubtasks task={task} onNavigate={handleNavigate} addFormSignal={subtaskAddSignal} />
            {task.recurrence_series_id && (
                <Disclosure key={`series-${task.id}`} title={__( 'Repeating task', 'pandatask' )}>
                    <TaskRecurrenceCard task={task} onNavigate={handleNavigate} embedded />
                </Disclosure>
            )}
            <Disclosure className="pandat69-discussion" key={`discussion-${task.id}`} title={task.comments?.length ? sprintf(
                /* translators: %d: number of comments. */
                __( 'Discussion · %d', 'pandatask' ),
                task.comments.length
            ) : __( 'Discussion', 'pandatask' )}>
                <TaskComments task={task} embedded />
            </Disclosure>
            <TaskHistory taskId={task.id} />
            <TaskMoveDialog
                task={task}
                isOpen={isMoveOpen}
                onClose={() => setIsMoveOpen(false)}
            />
            {isFollowUpOpen && (
                <LazyLoadBoundary dialogTitle={__( 'Create follow-up task', 'pandatask' )} onClose={() => setIsFollowUpOpen(false)}>
                    <React.Suspense fallback={null}>
                        <TaskFollowUpDialog
                            task={task}
                            isOpen={isFollowUpOpen}
                            onClose={() => setIsFollowUpOpen(false)}
                            onCreated={(created) => { if (created?.id) handleNavigate(created.id); }}
                        />
                    </React.Suspense>
                </LazyLoadBoundary>
            )}
            <Modal isOpen={isCalendarOpen} onClose={() => setIsCalendarOpen(false)} title={__( 'Add to calendar', 'pandatask' )}>
                <TaskCalendarExport task={task} />
            </Modal>
        </article>
    );
};

export default TaskDetail;
