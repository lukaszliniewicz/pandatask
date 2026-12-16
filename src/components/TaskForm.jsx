import React, { useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { useForm } from 'react-hook-form';
import { useProjects } from '../hooks/useProjects';
import { useCategories } from '../hooks/useCategories';
import { useTaskStatuses } from '../hooks/useTaskStatuses';
import { useConfig } from '../context/ConfigContext';
import { useUserBoards } from '../hooks/useUserBoards';
import {
    createTaskFormDefaults,
    requiresTaskChangeReason,
    validationErrorTab
} from '../taskFormModel.mjs';
import ReasonModal from './ReasonModal';
import { useModalControls } from './Modal';
import TaskFormActions from './task-form/TaskFormActions';
import TaskFormTabs from './task-form/TaskFormTabs';
import TaskGeneralFields from './task-form/TaskGeneralFields';
import TaskPeopleFields from './task-form/TaskPeopleFields';
import TaskScheduleFields from './task-form/TaskScheduleFields';
import { useTaskFormGuards } from '../hooks/useTaskFormGuards';
import { useTaskSnapshot } from '../hooks/useTaskSnapshot';
import { Button, Radio } from './ui';
import { __ } from '@wordpress/i18n';

const EMPTY_DEFAULT_VALUES = {};

const TaskFormFields = ({ task = null, onClose, defaultTaskType = 'task', defaultValues = EMPTY_DEFAULT_VALUES }) => {
    const isEdit = Boolean(task);
    const [saveError, setSaveError] = useState('');
    const { boardName, currentUser } = useConfig();
    const isUserBoard = boardName?.startsWith('user_');
    const fieldPrefix = useId().replace(/[^a-z0-9_-]/gi, '');
    const [activeTab, setActiveTab] = useState('general');
    const [reasonModalConfig, setReasonModalConfig] = useState({ isOpen: false, message: '', pendingData: null });
    const [showCategoryInput, setShowCategoryInput] = useState(false);
    const [newCategoryName, setNewCategoryName] = useState('');
    const { data: userBoards } = useUserBoards();

    const initialValues = useMemo(
        () => createTaskFormDefaults({ task, defaultTaskType, defaultValues, boardName, currentUser }),
        [task, defaultTaskType, defaultValues, boardName, currentUser]
    );
    const {
        register,
        handleSubmit,
        control,
        watch,
        setValue,
        getValues,
        reset,
        formState: { errors, isSubmitting, isDirty }
    } = useForm({ defaultValues: initialValues });

    const modalControls = useModalControls();

    // A layout effect, so the dialog knows before the next key press.
    useLayoutEffect(() => {
        modalControls?.setDirty(isDirty);
    }, [modalControls, isDirty]);

    useEffect(() => () => {
        modalControls?.setDirty(false);
    }, [modalControls]);

    const taskType = watch('task_type');
    const scheduleMode = watch('schedule_mode');
    const targetBoard = watch('target_board') || task?.board_name || boardName;
    const previousTargetBoardRef = useRef(targetBoard);
    const notifyDeadline = watch('notify_deadline');
    const isRecurring = watch('is_recurring');
    const recurrenceScope = watch('recurrence_scope');
    const recurrenceFrequency = watch('recurrence_frequency');
    const recurrenceInterval = watch('recurrence_interval');
    const recurrenceDays = watch('recurrence_days');
    const recurrenceWeekday = watch('recurrence_weekday');
    const recurrenceMonthWeek = watch('recurrence_month_week');
    const recurrenceEndsOn = watch('recurrence_ends_on');
    const startDate = watch('start_date');
    const deadline = watch('deadline');
    const parentTaskId = watch('parent_task_id');
    const projectId = watch('project_id');
    const { data: projects } = useProjects(targetBoard);
    const { data: categories, refetch: refetchCategories } = useCategories(targetBoard);
    const { statuses, canManage: canManageCategories } = useTaskStatuses(targetBoard);

    useEffect(() => {
        const previousTargetBoard = previousTargetBoardRef.current;
        if (targetBoard && previousTargetBoard && targetBoard !== previousTargetBoard) {
            setValue('project_id', '');
            setValue('category_id', '');
            setValue('parent_task_id', '');
            setValue('predecessors', []);
            setValue('assigned_persons', []);
            setValue('supervisor_persons', []);
        }
        previousTargetBoardRef.current = targetBoard;
    }, [targetBoard, setValue]);

    const { createCategory, createTask, handleCreateCategory, processSubmit, recurrence, updateTask } = useTaskFormGuards({
        currentUser,
        defaultTaskType,
        defaultValues,
        isRecurring,
        modalControls,
        newCategoryName,
        onClose,
        refetchCategories,
        reset,
        scheduleMode,
        setNewCategoryName,
        setSaveError,
        setShowCategoryInput,
        setValue,
        targetBoard,
        task,
    });
    const onSubmit = async (data) => {
        if (requiresTaskChangeReason(task, data)) {
            setReasonModalConfig({
                isOpen: true,
                message: __( 'You are changing sensitive task details. Add a brief reason if useful.', 'pandatask' ),
                pendingData: data
            });
            return;
        }
        await processSubmit(data);
    };

    const onValidationError = (formErrors) => {
        const errorTab = validationErrorTab(formErrors);
        if (errorTab) setActiveTab(errorTab);
    };

    const closeReasonModal = () => {
        setReasonModalConfig({ isOpen: false, message: '', pendingData: null });
    };

    return (
        <>
            <form onSubmit={handleSubmit(onSubmit, onValidationError)} className="pandat69-form">
                {task?.recurrence_series_id && <fieldset className="pandat69-form-field pandat69-fieldset pandat69-recurrence-scope"><legend>{__( 'Apply changes to', 'pandatask' )}</legend>
                    <Radio label={__( 'This occurrence', 'pandatask' )} value="this" {...register('recurrence_scope')} />
                    {recurrence.data?.series.can_edit && Number(recurrence.data.series.current_task_id) === Number(task.id) && <Radio label={__( 'This and future occurrences', 'pandatask' )} value="future" {...register('recurrence_scope')} />}
                    <p className="pandat69-ui-field-hint">{recurrenceScope === 'future' ? __( 'These details become the defaults for new occurrences. Earlier tasks keep their own details.', 'pandatask' ) : __( 'Future occurrences keep their existing defaults.', 'pandatask' )}</p>
                    {recurrence.isLoading && <p role="status">{__( 'Loading future editing options…', 'pandatask' )}</p>}
                    {recurrence.isError && <p role="alert">{__( 'Future editing options could not be loaded.', 'pandatask' )}{' '}<button type="button" className="pandat69-link-button" onClick={() => recurrence.refetch()}>{__( 'Try again', 'pandatask' )}</button></p>}
                </fieldset>}
                {saveError && <p className="pandat69-form-message pandat69-error" role="alert">{saveError}</p>}
                <TaskFormTabs activeTab={activeTab} errors={errors} fieldPrefix={fieldPrefix} onChange={setActiveTab} />
                <TaskGeneralFields
                    active={activeTab === 'general'}
                    canManageCategories={canManageCategories}
                    categories={categories}
                    statuses={statuses}
                    control={control}
                    createCategory={createCategory}
                    errors={errors}
                    fieldPrefix={fieldPrefix}
                    isEdit={isEdit}
                    isUserBoard={isUserBoard}
                    newCategoryName={newCategoryName}
                    onCancelCategory={() => {
                        setShowCategoryInput(false);
                        setNewCategoryName('');
                    }}
                    onCreateCategory={handleCreateCategory}
                    onNewCategoryNameChange={setNewCategoryName}
                    onShowCategoryInput={() => setShowCategoryInput(true)}
                    parentTaskId={parentTaskId}
                    projects={projects}
                    register={register}
                    showCategoryInput={showCategoryInput}
                    targetBoard={targetBoard}
                    task={task}
                    taskType={taskType}
                    userBoards={userBoards}
                />
                <TaskScheduleFields
                    active={activeTab === 'schedule'}
                    control={control}
                    deadline={deadline}
                    errors={errors}
                    fieldPrefix={fieldPrefix}
                    getValues={getValues}
                    isRecurring={isRecurring}
                    notifyDeadline={notifyDeadline}
                    projectId={projectId}
                    recurrenceDays={recurrenceDays}
                    recurrenceEndsOn={recurrenceEndsOn}
                    recurrenceFrequency={recurrenceFrequency}
                    recurrenceInterval={recurrenceInterval}
                    recurrenceMonthWeek={recurrenceMonthWeek}
                    recurrenceScope={recurrenceScope}
                    recurrenceWeekday={recurrenceWeekday}
                    register={register}
                    scheduleMode={scheduleMode} setValue={setValue}
                    startDate={startDate}
                    targetBoard={targetBoard}
                    task={task}
                />
                <TaskPeopleFields
                    active={activeTab === 'people'}
                    control={control}
                    fieldPrefix={fieldPrefix}
                    targetBoard={targetBoard}
                />
                <TaskFormActions saveError={saveError} activeTab={activeTab}
                    isEdit={isEdit}
                    isSubmitting={isSubmitting || createTask.isPending || updateTask.isPending}
                    onCancel={modalControls ? modalControls.requestClose : onClose}
                    onTabChange={setActiveTab}
                />
            </form>

            <ReasonModal
                isOpen={reasonModalConfig.isOpen}
                onClose={closeReasonModal}
                onConfirm={(comment) => processSubmit(reasonModalConfig.pendingData, comment)}
                title={__( 'Reason for change', 'pandatask' )}
                message={reasonModalConfig.message}
            />
        </>
    );
};

const EditTaskForm = ({ task, ...props }) => {
    const snapshot = useTaskSnapshot(task.id);
    if (!snapshot.data) {
        return snapshot.isError ? (
            <div role="alert">
                <p>{__( 'The task could not be loaded. Your task has not been changed.', 'pandatask' )}</p>
                <Button onClick={() => void snapshot.refetch()}>{__( 'Try again', 'pandatask' )}</Button>
            </div>
        ) : <p role="status">{__( 'Loading task for editing…', 'pandatask' )}</p>;
    }
    return <TaskFormFields {...props} task={snapshot.data} />;
};

const TaskForm = ({ task = null, ...props }) => task
    ? <EditTaskForm key={task.id} {...props} task={task} />
    : <TaskFormFields {...props} />;

export default TaskForm;
