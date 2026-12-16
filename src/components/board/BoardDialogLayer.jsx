import React, { Suspense } from 'react';
import Modal from '../Modal';
import LazyLoadBoundary from '../LazyLoadBoundary';
import TaskDetailModalMeta from '../task-detail/TaskDetailModalMeta';
import { lazyWithRetry } from '../../utils/lazyWithRetry';
import { __, sprintf } from '@wordpress/i18n';

const BoardSettings = lazyWithRetry(() => import(/* webpackChunkName: "board-settings" */ '../BoardSettings'));
const ProjectForm = lazyWithRetry(() => import(/* webpackChunkName: "project-form" */ '../ProjectForm'));
const TaskDetail = lazyWithRetry(() => import(/* webpackChunkName: "task-detail" */ '../TaskDetail'));
const TaskForm = lazyWithRetry(() => import(/* webpackChunkName: "task-form" */ '../TaskForm'));
const TaskCalendarExport = lazyWithRetry(() => import(/* webpackChunkName: "task-calendar-export" */ '../TaskCalendarExport'));
const TaskMoveDialog = lazyWithRetry(() => import(/* webpackChunkName: "task-move-dialog" */ '../TaskMoveDialog'));
const TaskFollowUpDialog = lazyWithRetry(() => import(/* webpackChunkName: "task-follow-up-dialog" */ '../TaskFollowUpDialog'));
const BoardWorkEntryForm = lazyWithRetry(() => import(/* webpackChunkName: "work-entry-form" */ '../work/BoardWorkEntryForm'));
const WorkTypeManager = lazyWithRetry(() => import(/* webpackChunkName: "work-type-manager" */ '../work/WorkTypeManager'));
const NoteDialog = lazyWithRetry(() => import(/* webpackChunkName: "note-dialog" */ '../notes/NoteDialog'));
const RecurringDeleteModal = lazyWithRetry(() => import(/* webpackChunkName: "recurring-delete-dialog" */ '../RecurringDeleteModal'));
const LoadingDialog = () => (
    <div className="pandat69-loading" role="status">
        {__( 'Loading dialog…', 'pandatask' )}
    </div>
);

const BoardDialogLayer = ({ controller }) => {
    const taskDialog = controller.dialog?.kind === 'task' ? controller.dialog : null;
    const projectDialog = controller.dialog?.kind === 'project' ? controller.dialog : null;
    const workDialog = controller.dialog?.kind === 'work' ? controller.dialog : null;

    return (
        <>
			<Modal isOpen={controller.dialog?.kind === 'calendar-export'} onClose={controller.closeDialogs} title={__( 'Add to calendar', 'pandatask' )}>
				{controller.dialog?.kind === 'calendar-export' && <LazyLoadBoundary><Suspense fallback={<LoadingDialog />}><TaskCalendarExport key={controller.dialog.task.id} task={controller.dialog.task} /></Suspense></LazyLoadBoundary>}
			</Modal>
			{controller.dialog?.kind === 'move' && <LazyLoadBoundary dialogTitle={__( 'Move task', 'pandatask' )} onClose={controller.closeDialogs}><Suspense fallback={<LoadingDialog />}><TaskMoveDialog key={controller.dialog.task.id} task={controller.dialog.task} isOpen onClose={controller.closeDialogs} /></Suspense></LazyLoadBoundary>}
			{controller.dialog?.kind === 'follow-up' && <LazyLoadBoundary dialogTitle={__( 'Create follow-up task', 'pandatask' )} onClose={controller.closeDialogs}><Suspense fallback={<LoadingDialog />}><TaskFollowUpDialog task={controller.dialog.task} isOpen onClose={controller.closeDialogs} onCreated={(created) => { controller.closeDialogs(); if (created?.id) controller.navigateTask(created.id); }} /></Suspense></LazyLoadBoundary>}
			{(controller.dialog?.kind === 'note' || controller.selectedNoteId) && <LazyLoadBoundary dialogTitle={__( 'Note', 'pandatask' )} onClose={controller.closeDialogs}><Suspense fallback={<LoadingDialog />}><NoteDialog noteId={controller.selectedNoteId} onSaved={(saved) => controller.focusNote(saved.id)} onShowSavedNote={(saved) => { controller.focusNote(saved.id); controller.setCurrentTab('notes'); controller.closeDialogs(); }} onClose={controller.closeDialogs} /></Suspense></LazyLoadBoundary>}
            <Modal
                isOpen={Boolean(taskDialog)}
                onClose={controller.closeDialogs}
                fixedHeight
                title={
                    taskDialog?.task
                        ? __( 'Edit task', 'pandatask' )
                        : taskDialog?.defaults.parent_task_id
                        ? __( 'Add subtask', 'pandatask' )
                        : __( 'Create task', 'pandatask' )
                }
            >
                {taskDialog && (
                    <LazyLoadBoundary>
                    <Suspense fallback={<LoadingDialog />}>
                        <TaskForm
                            task={taskDialog.task}
                            defaultValues={taskDialog.defaults}
                            onClose={controller.closeDialogs}
                        />
                    </Suspense>
                    </LazyLoadBoundary>
                )}
            </Modal>

            <Modal
                isOpen={Boolean(workDialog)}
                onClose={controller.closeDialogs}
                title={
                    workDialog?.entry
                        ? __( 'Edit work entry', 'pandatask' )
                        : workDialog?.task
                        ? sprintf(
                            /* translators: %s: task name. */
                            __( 'Add detail · %s', 'pandatask' ),
                            workDialog.task.name
                        )
                        : __( 'Log work', 'pandatask' )
                }
            >
                {workDialog && (
                    <LazyLoadBoundary>
                    <Suspense fallback={<LoadingDialog />}>
                        <BoardWorkEntryForm
                            task={workDialog.task}
                            entry={workDialog.entry}
                            initialValues={workDialog.initialValues}
                            onSaved={controller.closeDialogs}
                        />
                    </Suspense>
                    </LazyLoadBoundary>
                )}
            </Modal>

            <Modal
                isOpen={controller.dialog?.kind === 'work-types'}
                onClose={controller.closeDialogs}
                title={__( 'Manage work types', 'pandatask' )}
            >
                <LazyLoadBoundary>
                <Suspense fallback={<LoadingDialog />}>
                    <WorkTypeManager />
                </Suspense>
                </LazyLoadBoundary>
            </Modal>

            <Modal
                isOpen={controller.isDetailModalOpen}
                onClose={controller.closeDialogs}
                size="lg"
                title={__( 'Task details', 'pandatask' )}
                headerMeta={<TaskDetailModalMeta taskId={controller.selectedTaskId} />}
            >
                {controller.selectedTaskId && (
                    <LazyLoadBoundary>
                    <Suspense fallback={<LoadingDialog />}>
                        <TaskDetail
                            taskId={controller.selectedTaskId}
                            onEdit={task => {
                                controller.closeDialogs();
                                controller.handleTaskAction('edit', task);
                            }}
                            onNavigate={controller.navigateTask}
                            onDelete={(task) => { controller.closeDialogs(); void controller.handleTaskAction('delete', task); }}
                            contextInModalHeader
                        />
                    </Suspense>
                    </LazyLoadBoundary>
                )}
            </Modal>

            <Modal
                isOpen={Boolean(projectDialog)}
                onClose={controller.closeDialogs}
                title={projectDialog?.project?.id ? __( 'Edit project', 'pandatask' ) : __( 'Create project', 'pandatask' )}
            >
                {projectDialog && (
                    <LazyLoadBoundary>
                    <Suspense fallback={<LoadingDialog />}>
                        <ProjectForm project={projectDialog.project} onClose={controller.closeDialogs} />
                    </Suspense>
                    </LazyLoadBoundary>
                )}
            </Modal>

            <Modal
                isOpen={controller.dialog?.kind === 'category'}
                onClose={controller.closeDialogs}
                fixedHeight
                title={__( 'Board settings', 'pandatask' )}
            >
                {controller.dialog?.kind === 'category' && <LazyLoadBoundary><Suspense fallback={<LoadingDialog />}><BoardSettings /></Suspense></LazyLoadBoundary>}
            </Modal>

            <Modal
                isOpen={controller.dialog?.kind === 'recurring-delete'}
                onClose={controller.closeDialogs}
                title={__( 'Manage repeating task', 'pandatask' )}
                initialFocusSelector="[data-confirm-cancel]"
            >
                {controller.dialog?.kind === 'recurring-delete' && (
                    <LazyLoadBoundary>
                    <Suspense fallback={<LoadingDialog />}>
                        <RecurringDeleteModal
                            onClose={controller.closeDialogs}
                            onConfirm={controller.confirmRecurringDelete}
                            isPending={controller.isDeleting}
                        />
                    </Suspense>
                    </LazyLoadBoundary>
                )}
            </Modal>
        </>
    );
};

export default BoardDialogLayer;
