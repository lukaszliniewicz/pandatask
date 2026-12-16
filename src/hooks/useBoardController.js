import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useConfig } from '../context/ConfigContext';
import { useBoardFullscreen } from './useBoardFullscreen';
import { useBoardNavigation } from './useBoardNavigation';
import { useContainerMode } from './useContainerMode';
import { useDebouncedValue } from './useDebouncedValue';
import { useTaskMutations } from './useTaskMutations';
import { useTasks } from './useTasks';
import { useConfirm, useToast } from '../components/ui';
import { useTaskStatusTransition } from '../context/CompletionContext';
import { focusHeadingIfFocusLost, memberErrorMessage } from '../utils';
import { DEFAULT_FILTERS } from '../filterModel.mjs';
import { __, sprintf } from '@wordpress/i18n';

const INITIAL_FILTERS = DEFAULT_FILTERS;

export const useBoardController = () => {
	const { boardName, features } = useConfig();
	const askConfirm = useConfirm();
	const toast = useToast();
	const isUserBoard = boardName?.startsWith( 'user_' );
	const workLogEnabled = features?.workLog !== false;
	const navigation = useBoardNavigation( isUserBoard, workLogEnabled );
	const {
		containerRef,
		containerMode,
		containerWidth,
		narrow,
		medium,
		wide,
	} = useContainerMode();
	// The board's own container, kept for focus fallbacks: after a row
	// leaves, focus lands on this board's heading, never on the host page.
	const boardElementRef = useRef( null );
	const attachBoardElement = useCallback(
		( element ) => {
			boardElementRef.current = element;
			containerRef( element );
		},
		[ containerRef ]
	);
	const fullscreen = useBoardFullscreen();
	const [ filters, setFilters ] = useState( INITIAL_FILTERS );
	const [ allSubtasksExpanded, setAllSubtasksExpanded ] = useState( false );
	const [ groupByProject, setGroupByProject ] = useState( true );
	const [ isSidebarOpen, setIsSidebarOpen ] = useState( false );
	const sidebarDefaultApplied = useRef( false );
	const [ dialog, setDialog ] = useState( null );
	const [ noteFocus, setNoteFocus ] = useState( null );
	const debouncedSearch = useDebouncedValue( filters.search );
	const { deleteTask, updateTask } = useTaskMutations();
	const { setStatus, registerTaskOpener } = useTaskStatusTransition();

	// The completion dialog (mounted by the provider above the board)
	// opens a subtask, or this task's detail for a checklist item, by
	// id: route those links through this board's navigation.
	const { openTask } = navigation;
	useEffect(
		() => registerTaskOpener?.( ( taskId ) => openTask( taskId ) ),
		[ openTask, registerTaskOpener ]
	);

	// The sidebar is inline in medium and wide containers and a drawer in
	// narrow ones (see useContainerMode for why this needs JS at all).
	// Default it open on first measurement outside narrow containers, and
	// close it whenever the container becomes narrow.
	useEffect( () => {
		if ( containerWidth > 0 && ! sidebarDefaultApplied.current ) {
			sidebarDefaultApplied.current = true;
			setIsSidebarOpen( ! narrow );
		}
		if ( narrow ) {
			setIsSidebarOpen( false );
		}
	}, [ containerWidth, narrow ] );

	const activeFilters = useMemo( () => {
		const queryFilters = {
			...filters,
			project: navigation.selectedProjectId,
			search: debouncedSearch,
		};
		delete queryFilters.dependencyBlockedOnly;
		if (
			navigation.currentTab === 'tasks' &&
			[ 'kanban', 'gantt' ].includes( navigation.currentView )
		) {
			queryFilters.status = '';
		}
		return queryFilters;
	}, [
		debouncedSearch,
		filters,
		navigation.currentTab,
		navigation.currentView,
		navigation.selectedProjectId,
	] );
	const taskQuery = useTasks( activeFilters, undefined, {
		enabled: navigation.currentTab === 'tasks',
	} );

	const setFilter = ( key, value ) => {
		if ( key === 'project' ) {
			navigation.setSelectedProject( value );
			return;
		}
		if ( isUserBoard && key === 'onlyMyTasks' && value ) {
			navigation.setSelectedProject( 'all' );
		}
		setFilters( ( current ) => ( {
			...current,
			[ key ]: value,
		} ) );
	};

	const closeDialogs = () => {
		if ( navigation.selectedNoteId ) {
			navigation.closeNote();
		}
		if ( navigation.isDetailModalOpen ) {
			navigation.closeTask();
		}
		setDialog( null );
	};

	const focusNote = useCallback( ( id ) => {
		const noteId = Number( id );
		if ( Number.isInteger( noteId ) && noteId > 0 ) {
			setNoteFocus( { noteId } );
		}
	}, [] );

	const clearNoteFocus = useCallback( () => setNoteFocus( null ), [] );

	const handleTaskAction = async ( action, task ) => {
		const taskId = task.id;

		if ( action === 'view' ) {
			navigation.openTask( taskId );
			return;
		}
		if ( action === 'edit' ) {
			setDialog( { kind: 'task', task, defaults: {} } );
			return;
		}
		if ( action === 'add-subtask' ) {
			setDialog( {
				kind: 'task',
				task: null,
				defaults: {
					parent_task_id: taskId,
					project_id: task.project_id || '',
					target_board: task.board_name || '',
				},
			} );
			return;
		}
		if ( action === 'gcal-export' ) {
			setDialog( { kind: 'calendar-export', task } );
			return;
		}
		if ( action === 'complete' || action === 'reopen' ) {
			try {
				await setStatus(
					task,
					action === 'complete' ? 'done' : 'in-progress'
				);
			} catch ( error ) {
				toast(
					memberErrorMessage(
						error,
						__(
							'The status could not be saved. Try again.',
							'pandatask'
						)
					)
				);
			}
			return;
		}
		if ( action === 'move' ) {
			setDialog( { kind: 'move', task } );
			return;
		}
		if ( action === 'follow-up' ) {
			setDialog( { kind: 'follow-up', task } );
			return;
		}
		if ( action === 'delete' ) {
			if (
				task.recurrence_series_id ||
				Number( task.is_recurring ) === 1
			) {
				setDialog( { kind: 'recurring-delete', task } );
				return;
			}
			if ( deleteTask.isPending ) {
				return;
			}
			const confirmed = await askConfirm( {
				title: sprintf(
					/* translators: %s: task name. */
					__( 'Delete “%s”?', 'pandatask' ),
					task.name
				),
				description: __(
					'This permanently deletes the task, its checklist, comments, attachments and history. Subtasks stay and move to the top level. Time recorded on it stays in the work log.',
					'pandatask'
				),
				confirmLabel: __( 'Delete', 'pandatask' ),
				tone: 'danger',
			} );
			if ( ! confirmed ) {
				return;
			}
			try {
				await deleteTask.mutateAsync( { id: task.id } );
				toast(
					sprintf(
						/* translators: %s: task name. */
						__( 'Deleted “%s”.', 'pandatask' ),
						task.name
					)
				);
				focusHeadingIfFocusLost( boardElementRef );
			} catch ( error ) {
				toast(
					memberErrorMessage(
						error,
						__(
							'Failed to delete the task. Try again.',
							'pandatask'
						)
					)
				);
			}
			return;
		}
		if ( action === 'archive' || action === 'unarchive' ) {
			const archived = action === 'archive';
			if ( updateTask.isPending ) {
				return;
			}
			try {
				await updateTask.mutateAsync( {
					id: task.id,
					data: { archived: archived ? 1 : 0 },
				} );
				toast(
					archived
						? sprintf(
								/* translators: %s: task name. */
								__( 'Archived “%s”.', 'pandatask' ),
								task.name
							)
						: sprintf(
								/* translators: %s: task name. */
								__( 'Unarchived “%s”.', 'pandatask' ),
								task.name
							),
					{
						onUndo: async () => {
							try {
								await updateTask.mutateAsync( {
									id: task.id,
									data: { archived: archived ? 0 : 1 },
								} );
								toast(
									sprintf(
										/* translators: %s: task name. */
										__( 'Restored “%s”.', 'pandatask' ),
										task.name
									)
								);
								focusHeadingIfFocusLost( boardElementRef );
							} catch {
								toast(
									sprintf(
										/* translators: %s: task name. */
										__(
											"Couldn't undo “%s”: the task has changed since. Open it to change it back.",
											'pandatask'
										),
										task.name
									)
								);
							}
						},
					}
				);
				focusHeadingIfFocusLost( boardElementRef );
			} catch ( error ) {
				toast(
					memberErrorMessage(
						error,
						archived
							? __(
									'The task could not be archived. Try again.',
									'pandatask'
								)
							: __(
									'The task could not be restored. Try again.',
									'pandatask'
								)
					)
				);
			}
		}
	};

	const addSubtask = ( parentId, projectId = '', targetBoard = '' ) => {
		navigation.closeTask( { replace: true } );
		setDialog( {
			kind: 'task',
			task: null,
			defaults: {
				parent_task_id: parentId,
				project_id: projectId,
				target_board: targetBoard,
			},
		} );
	};

	const confirmRecurringDelete = async ( scope ) => {
		if ( dialog?.kind !== 'recurring-delete' || deleteTask.isPending ) {
			return;
		}
		const { name } = dialog.task;
		try {
			await deleteTask.mutateAsync( { id: dialog.task.id, scope } );
			closeDialogs();
			let message = sprintf(
				/* translators: %s: task name. */
				__( 'Skipped “%s”.', 'pandatask' ),
				name
			);
			if ( scope === 'following' || scope === 'future' ) {
				message = sprintf(
					/* translators: %s: task name. */
					__( 'Stopped repeating “%s”.', 'pandatask' ),
					name
				);
			} else if ( scope === 'all' || scope === 'series' ) {
				message = sprintf(
					/* translators: %s: task name. */
					__( 'Skipped “%s” and stopped repeating it.', 'pandatask' ),
					name
				);
			}
			toast( message );
		} catch ( error ) {
			toast(
				memberErrorMessage(
					error,
					__( 'Failed to delete the task. Try again.', 'pandatask' )
				)
			);
		}
	};

	return {
		...fullscreen,
		...navigation,
		...taskQuery,
		addSubtask,
		allSubtasksExpanded,
		clearNoteFocus,
		closeDialogs,
		confirmRecurringDelete,
		focusNote,
		isDeleting: deleteTask.isPending,
		containerRef: attachBoardElement,
		dialog,
		filters: { ...filters, project: navigation.selectedProjectId },
		groupByProject,
		handleTaskAction,
		containerMode,
		containerWidth,
		narrow,
		medium,
		wide,
		isContainerNarrow: narrow,
		isSidebarOpen,
		isUserBoard,
		noteFocus,
		workLogEnabled,
		navigateTask: ( taskId ) => navigation.openTask( taskId ),
		openCategoryDialog: () => setDialog( { kind: 'category' } ),
		openWorkTypesDialog: () => setDialog( { kind: 'work-types' } ),
		openWorkDialog: ( options = {} ) => {
			if ( ! workLogEnabled ) {
				return;
			}
			const initialValues =
				options.initialValues ||
				( ! isUserBoard && ! options.entry && ! options.task
					? {
							duration_seconds: 1800,
							allocations: [
								{ board_name: boardName, seconds: 1800 },
							],
						}
					: null );
			setDialog( {
				kind: 'work',
				entry: options.entry || null,
				task: options.task || null,
				initialValues,
			} );
		},
		openProjectDialog: ( project = null ) =>
			setDialog( { kind: 'project', project } ),
		openTaskDialog: () =>
			setDialog( { kind: 'task', task: null, defaults: {} } ),
		openNoteDialog: () => setDialog( { kind: 'note' } ),
		setFilter,
		setIsSidebarOpen,
		toggleAllSubtasks: () =>
			setAllSubtasksExpanded( ( expanded ) => ! expanded ),
		toggleProjectGrouping: () =>
			setGroupByProject( ( grouped ) => ! grouped ),
		toggleSidebar: () => setIsSidebarOpen( ( open ) => ! open ),
	};
};
