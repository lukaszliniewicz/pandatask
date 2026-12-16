import { __ } from '@wordpress/i18n';
import { useEffect, useRef } from 'react';
import { useConfig } from '../context/ConfigContext';
import { useTaskStatusTransition } from '../context/CompletionContext';
import { useToast } from '../components/ui';
import {
	buildTaskPayload,
	createTaskFormDefaults,
	taskConflictCurrentUpdatedAt,
} from '../taskFormModel.mjs';
import { taskFromCreateResponse } from '../taskMutationCache.mjs';
import { useCategoryMutations } from './useCategoryMutations';
import { useTaskMutations } from './useTaskMutations';
import { useTaskRecurrence } from './useTaskRecurrence';

// The task form's guarded submit flow and small field guards, kept out
// of TaskForm.jsx so the component stays a render-and-wiring surface:
// saving runs through a ref guard and reports success, failure or an
// edit conflict to its caller (the change-reason dialog waits on that
// answer), recurrence is cleared when the schedule switches to
// dynamic (which drops the dates recurrence needs), and a newly
// created category is selected only after the list has refreshed.
export const useTaskFormGuards = ( {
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
} ) => {
	const { apiClient, boardName } = useConfig();
	const { createTask, updateTask } = useTaskMutations();
	const { createCategory } = useCategoryMutations();
	const { setStatus } = useTaskStatusTransition();
	const toast = useToast();
	const recurrence = useTaskRecurrence( task );
	const isEdit = Boolean( task );
	const isUserBoard = boardName?.startsWith( 'user_' );

	const seriesVersion = useRef( null );
	const previousScheduleModeRef = useRef( scheduleMode );
	const submittingRef = useRef( false );
	const expectedUpdatedAtRef = useRef( task?.updated_at ?? null );
	const conflictRetryRef = useRef( null );

	useEffect( () => {
		if ( seriesVersion.current === null && recurrence.data ) {
			seriesVersion.current = recurrence.data.series.version;
			if ( ! recurrence.data.series.active ) {
				setValue( 'is_recurring', false );
			}
		}
	}, [ recurrence.data, setValue ] );

	// Recurrence needs both fixed dates (the server rejects a recurring
	// task without them), and dynamic scheduling drops the deadline
	// from the payload, so switching to dynamic clears recurrence
	// instead of letting the save fail. A waiting-on task on its own
	// is fine: the server copies those links into each new occurrence.
	// Only a switch clears it, never the mount: opening an existing
	// recurring task must leave the form untouched (no dirty state, no
	// discard prompt, and no silent end to the series on an unrelated
	// save). The schedule fields disable the recurrence checkbox in
	// dynamic mode, with the reason shown.
	useEffect( () => {
		const previousScheduleMode = previousScheduleModeRef.current;
		previousScheduleModeRef.current = scheduleMode;
		if (
			previousScheduleMode !== 'dynamic' &&
			scheduleMode === 'dynamic' &&
			isRecurring
		) {
			setValue( 'is_recurring', false, { shouldDirty: true } );
		}
	}, [ scheduleMode, isRecurring, setValue ] );

	async function handleReloadTask() {
		if ( ! task ) {
			return;
		}
		try {
			const freshTask = ( await apiClient.get( `tasks/${ task.id }` ) )
				?.task;
			if ( ! freshTask || Number( freshTask.id ) !== Number( task.id ) ) {
				throw new Error(
					__( 'The latest task could not be loaded.', 'pandatask' )
				);
			}
			expectedUpdatedAtRef.current = freshTask.updated_at ?? null;
			conflictRetryRef.current = null;
			reset(
				createTaskFormDefaults( {
					task: freshTask,
					defaultTaskType,
					defaultValues,
					boardName,
					currentUser,
				} )
			);
			setSaveError( '' );
		} catch {
			setSaveError(
				__(
					'The latest version could not be loaded. Try again.',
					'pandatask'
				)
			);
		}
	}

	async function handleOverwriteTask() {
		const retry = conflictRetryRef.current;
		if ( ! retry || createTask.isPending || updateTask.isPending ) {
			return;
		}
		expectedUpdatedAtRef.current = retry.currentUpdatedAt;
		await processSubmit( retry.data, retry.changeComment );
	}

	async function processSubmit( data, changeComment = '' ) {
		if (
			submittingRef.current ||
			createTask.isPending ||
			updateTask.isPending
		) {
			return false;
		}
		submittingRef.current = true;
		try {
			return await runProcessSubmit( data, changeComment );
		} finally {
			submittingRef.current = false;
		}
	}

	async function runProcessSubmit( data, changeComment = '' ) {
		const payload = buildTaskPayload( data, {
			boardName,
			isUserBoard,
			isEdit,
			task,
			changeComment,
			expectedUpdatedAt: expectedUpdatedAtRef.current,
		} );
		if ( payload.recurrence_scope === 'future' ) {
			if ( seriesVersion.current === null ) {
				setSaveError(
					__(
						'Wait for the series to load before changing future occurrences.',
						'pandatask'
					)
				);
				return false;
			}
			payload.expected_series_version = seriesVersion.current;
		}
		setSaveError( '' );
		const shouldComplete =
			data.status === 'done' && ( ! isEdit || task.status !== 'done' );
		if ( shouldComplete ) {
			payload.status = isEdit ? task.status : 'pending';
		}
		try {
			let savedTask;
			if ( isEdit ) {
				savedTask = await updateTask.mutateAsync( {
					id: task.id,
					data: payload,
				} );
			} else {
				savedTask = taskFromCreateResponse(
					await createTask.mutateAsync( payload )
				);
			}
			if ( isEdit && savedTask?.updated_at ) {
				expectedUpdatedAtRef.current = savedTask.updated_at;
			}
			onClose();
			if ( shouldComplete && savedTask ) {
				await setStatus( savedTask, 'done', { changeComment } );
			}
			return true;
		} catch ( error ) {
			const currentUpdatedAt = isEdit
				? taskConflictCurrentUpdatedAt( error )
				: null;
			if ( currentUpdatedAt && modalControls?.showConflict ) {
				conflictRetryRef.current = {
					data,
					changeComment,
					currentUpdatedAt,
				};
				modalControls.showConflict( {
					onReload: handleReloadTask,
					onOverwrite: handleOverwriteTask,
				} );
				// A distinct result so a waiting change-reason dialog
				// can close and leave the conflict panel reachable;
				// the typed reason rides along in conflictRetryRef for
				// Save anyway.
				return 'conflict';
			}
			setSaveError(
				error.status === 409
					? __(
							'The task or series changed elsewhere. Your draft is still here. Close and reopen the editor to review the latest occurrence before saving.',
							'pandatask'
						)
					: error.message ||
							__(
								'Failed to save task. Please try again.',
								'pandatask'
							)
			);
			return false;
		}
	}

	const handleCreateCategory = async () => {
		if ( ! newCategoryName.trim() || createCategory.isPending ) {
			return;
		}
		try {
			const newCategory = await createCategory.mutateAsync( {
				name: newCategoryName,
				boardName: targetBoard,
			} );
			setShowCategoryInput( false );
			setNewCategoryName( '' );
			// Refresh the list before selecting, so the new option
			// exists when the value is set; setting it first left
			// "No category" showing after the list caught up (PT-UX-025).
			try {
				await refetchCategories();
			} catch {
				// The category was created; the list refresh can be
				// retried by reopening the form.
			}
			setValue( 'category_id', newCategory.id );
		} catch {
			toast( __( 'The category could not be created.', 'pandatask' ) );
		}
	};

	return {
		createCategory,
		createTask,
		handleCreateCategory,
		processSubmit,
		recurrence,
		updateTask,
	};
};
