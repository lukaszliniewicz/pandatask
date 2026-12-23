import React, {
	createContext,
	useCallback,
	useContext,
	useMemo,
	useRef,
	useState,
} from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { useTaskMutations } from '../hooks/useTaskMutations';
import { useConfig } from './ConfigContext';
import { useToast } from '../components/ui';
import { taskStatusDefinition } from '../hooks/useTaskStatuses';
import { queryKeys } from '../query/queryKeys';
import { focusElementWhenPresent } from '../utils';
import {
	restoreWhenRemoved,
	useFocusAfterRemoval,
} from '../utils/focusNeighbour';
import { STATUS_TRIGGER } from '../utils/statusTrigger';
import { lazyWithRetry } from '../utils/lazyWithRetry';
import LazyLoadBoundary from '../components/LazyLoadBoundary';
import { __, sprintf } from '@wordpress/i18n';

const CompletionContext = createContext( null );
// This provider sits above the board's AppErrorBoundary (and in standalone
// mounts above any boundary at all), so a chunk that fails to load must be
// caught here: each dialog has its own boundary, which shows the reload
// prompt in a dialog that can be closed and leaves the board working. It
// also catches the completion dialog's own lazy parts.
const CompletionDialog = lazyWithRetry(
	() =>
		import(
			/* webpackChunkName: "task-completion-dialog" */ '../components/TaskCompletionDialog'
		)
);
const ReopenDialog = lazyWithRetry(
	() =>
		import(
			/* webpackChunkName: "reopen-task-dialog" */ '../components/ReopenTaskDialog'
		)
);

export const CompletionProvider = ( { children } ) => {
	const { features } = useConfig();
	const workLogEnabled = features?.workLog !== false;
	const [ request, setRequest ] = useState( null );
	// The board (a descendant) registers how to open a task, so the
	// completion dialog can link to an open subtask or back to its own
	// task detail without this provider knowing any navigation.
	const taskOpenerRef = useRef( null );
	// Reactive mirror of the ref: the dialog renders plain text instead
	// of links when no board has registered an opener (standalone
	// widgets under the outer provider in index.jsx), so the state, not
	// just the ref, must change on registration and on cleanup.
	const [ canOpenTask, setCanOpenTask ] = useState( false );
	const registerTaskOpener = useCallback( ( opener ) => {
		taskOpenerRef.current = typeof opener === 'function' ? opener : null;
		setCanOpenTask( taskOpenerRef.current !== null );
		return () => {
			if ( taskOpenerRef.current === opener ) {
				taskOpenerRef.current = null;
				setCanOpenTask( false );
			}
		};
	}, [] );
	const openTaskById = useCallback( ( taskId ) => {
		taskOpenerRef.current?.( Number( taskId ) );
	}, [] );
	const requestTransition = useCallback( ( kind, nextTask, options = {} ) => {
		setRequest( {
			kind,
			task: nextTask,
			...( kind === 'complete'
				? { changeComment: options.changeComment || '' }
				: { targetStatus: options.status || 'in-progress' } ),
		} );
	}, [] );
	// A completion can take its row out of the filtered list just after
	// the dialog returns focus to that row's control. Remember the
	// control at success time and, if it disconnects, land on the
	// neighbour row instead of dropping focus to <body>.
	const { remember, restore } = useFocusAfterRemoval();
	const rememberTaskFocus = useCallback(
		( task ) => {
			const row = document.querySelector(
				`[data-task-id="${ task.id }"]`
			);
			if ( ! row ) return;
			const trigger =
				row.querySelector( STATUS_TRIGGER ) ||
				row.querySelector( '.pandat69-compact-title, .pandat69-inbox-item-title, [tabindex]' ) ||
				row;
			const remembered = remember( trigger, '[data-task-id]' ) || trigger;
			// Restore in the same task as the removal: no frame on <body>.
			restoreWhenRemoved( remembered, () => restore() );
		},
		[ remember, restore ]
	);
	// After the reopen dialog closes (reopened or cancelled) the toast that
	// opened it is gone and the dialog's opener with it. A reopened task
	// comes back with the next refetch: focus its row or card once it is
	// there, armed only after the dialog has returned focus, so a member who
	// moves on in the meantime keeps their focus. A cancelled one: if focus
	// ended up on the board container or <body>, put it on the task's row or
	// card, else on the neighbour remembered when the task was completed.
	const reopenedRef = useRef( null );
	const settleFocusAfterDialog = useCallback(
		( task ) => {
			const reopened = Boolean( task ) && reopenedRef.current === task.id;
			reopenedRef.current = null;
			// Pressing anything before the timer runs means the member has
			// already moved on, to a menu for example. Looking only at where
			// focus is by then would mistake that place for the old one.
			let movedOn = false;
			const noteMove = () => {
				movedOn = true;
			};
			window.addEventListener( 'pointerdown', noteMove, true );
			window.addEventListener( 'keydown', noteMove, true );
			window.setTimeout( () => {
				window.removeEventListener( 'pointerdown', noteMove, true );
				window.removeEventListener( 'keydown', noteMove, true );
				if ( ! task ) return;
				const rowSelector = `[data-task-id="${ task.id }"] .pandat69-compact-title, [data-task-id="${ task.id }"] .pandat69-kanban-drag-handle, [data-task-id="${ task.id }"] .pandat69-inbox-item-title`;
				if ( reopened ) {
					if ( ! movedOn ) focusElementWhenPresent( rowSelector );
					return;
				}
				const active = document.activeElement;
				const lost =
					! active ||
					active === document.body ||
					active.classList?.contains( 'pandat69-container' );
				if ( ! lost ) return;
				const row = document.querySelector( rowSelector );
				if ( row ) {
					row.focus( { preventScroll: true } );
					return;
				}
				restore();
			}, 150 );
		},
		[ restore ]
	);
	const closeReopen = () => {
		const task = request?.task;
		setRequest( null );
		settleFocusAfterDialog( task );
	};
	const value = useMemo(
		() => ( {
			requestTransition,
			rememberTaskFocus,
			registerTaskOpener,
			canOpenTask,
		} ),
		[
			requestTransition,
			rememberTaskFocus,
			registerTaskOpener,
			canOpenTask,
		]
	);
	return (
		<CompletionContext.Provider value={ value }>
			{ children }
			{ workLogEnabled && request?.kind === 'complete' && (
				<LazyLoadBoundary
					dialogTitle={ __( 'Complete task', 'pandatask' ) }
					onClose={ () => setRequest( null ) }
				>
					<React.Suspense
						fallback={
							<div
								className="pandat69-loading"
								role="status"
								aria-live="polite"
							>
								{ __(
									'Loading completion options…',
									'pandatask'
								) }
							</div>
						}
					>
						<CompletionDialog
							task={ request?.task || null }
							changeComment={ request?.changeComment || '' }
							onClose={ () => setRequest( null ) }
							onCompleted={ rememberTaskFocus }
							onReopenRequest={ ( updatedTask, targetStatus ) =>
								requestTransition( 'reopen', updatedTask, {
									status: targetStatus,
								} )
							}
							onOpenTask={ openTaskById }
							canOpenTask={ canOpenTask }
						/>
					</React.Suspense>
				</LazyLoadBoundary>
			) }
			{ request?.kind === 'reopen' && (
				<LazyLoadBoundary
					dialogTitle={ __( 'Reopen task', 'pandatask' ) }
					onClose={ closeReopen }
				>
					<React.Suspense fallback={ null }>
						<ReopenDialog
							task={ request?.task || null }
							targetStatus={
								request?.targetStatus || 'in-progress'
							}
							onClose={ closeReopen }
							onCompleted={ ( task ) => {
								reopenedRef.current = task.id;
							} }
						/>
					</React.Suspense>
				</LazyLoadBoundary>
			) }
		</CompletionContext.Provider>
	);
};

export const useTaskStatusTransition = () => {
	const context = useContext( CompletionContext );
	const { features, boardName } = useConfig();
	const { updateTask, completeTask } = useTaskMutations();
	const toast = useToast();
	// No statuses subscription here: every StatusBadge and Kanban card uses
	// this hook, and a board load must not fetch /statuses (performance-ui
	// guards it). The label is read from the cache when the toast is shown.
	const queryClient = useQueryClient();
	if ( ! context )
		throw new Error(
			'useTaskStatusTransition must be used inside CompletionProvider'
		);
	return {
		// The board registers its task opener once (useBoardController);
		// the completion dialog calls it for subtask and checklist links.
		registerTaskOpener: context.registerTaskOpener,
		canOpenTask: Boolean( context.canOpenTask ),
		isPending: updateTask.isPending || completeTask.isPending,
		// Completing and reopening run their own focus handling (the dialogs,
		// rememberTaskFocus); a caller handles focus only for the rest.
		ownsFocus: ( task, status ) =>
			status === 'done' || task.status === 'done',
		setStatus: async ( task, status, options = {} ) => {
			if ( task.status === status ) return;
			if ( status === 'done' ) {
				if ( features?.workLog === false ) {
					await completeTask.mutateAsync( {
						id: task.id,
						noPersonalWork: true,
						changeComment: options.changeComment || '',
					} );
					context.rememberTaskFocus?.( task );
					// Reopening needs a reason, so the toast offers Reopen (which
					// opens the reopen dialog) rather than a one-click Undo.
					toast(
						sprintf(
							/* translators: %s: task name. */
							__( 'Completed “%s”.', 'pandatask' ),
							task.name
						),
						{
							undoLabel: __( 'Reopen', 'pandatask' ),
							onUndo: () =>
								context.requestTransition(
									'reopen',
									{ ...task, status: 'done' },
									{
										status:
											task.status &&
											task.status !== 'done'
												? task.status
												: 'in-progress',
									}
								),
						}
					);
					return;
				}
				context.requestTransition( 'complete', task, options );
				return;
			}
			if ( task.status === 'done' ) {
				context.requestTransition( 'reopen', task, { status } );
				return;
			}
			const previousStatus = task.status;
			await updateTask.mutateAsync( { id: task.id, data: { status } } );
			// The menu that offered this status loaded the task's board statuses;
			// without them this falls back to the defaults and the humanised key.
			const cached = queryClient.getQueryData(
				queryKeys.statuses( task.board_name || boardName )
			)?.statuses;
			const statusLabel = taskStatusDefinition(
				{ status },
				cached
			).label;
			toast(
				sprintf(
					/* translators: 1: task name, 2: status label. */
					__( 'Moved “%1$s” to %2$s.', 'pandatask' ),
					task.name,
					statusLabel
				),
				{
					onUndo: async () => {
						// Where focus is when Undo runs: the restored row takes it only
						// if the member has not moved on while the request was out.
						const armedFocus = document.activeElement;
						try {
							await updateTask.mutateAsync( {
								id: task.id,
								data: { status: previousStatus },
							} );
							toast(
								sprintf(
									/* translators: %s: task name. */
									__( 'Restored “%s”.', 'pandatask' ),
									task.name
								)
							);
							focusElementWhenPresent(
								`[data-task-id="${ task.id }"] ${ STATUS_TRIGGER }`,
								{ armedFocus }
							);
						} catch ( error ) {
							// Completed in the meantime: the server only lets a reopen
							// (with its reason) take a task out of Done, so retrying the
							// same Undo can never work.
							toast(
								error?.code === 'pandatask_reopen_required'
									? sprintf(
											/* translators: %s: task name. */
											__(
												'“%s” has been completed since. Reopen it first to change its status.',
												'pandatask'
											),
											task.name
										)
									: sprintf(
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
		},
	};
};
