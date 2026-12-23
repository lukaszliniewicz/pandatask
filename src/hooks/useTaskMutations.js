import { __ as __i18n, sprintf } from '@wordpress/i18n';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useConfig } from '../context/ConfigContext';
import { queryKeys } from '../query/queryKeys';
import { useToast } from '../components/ui';
import {
	applyTaskPatch,
	createTaskToastMessage,
	insertTaskAt,
	removeTaskById,
	restoreTask,
	sameTaskId,
} from '../taskMutationCache.mjs';

export const useTaskMutations = () => {
	const { apiClient, boardName } = useConfig();
	const queryClient = useQueryClient();
	const toast = useToast();

	const createTask = useMutation( {
		mutationFn: async ( data ) => {
			const targetBoard = data.board_name || boardName;
			const payload = { ...data, board_name: targetBoard };
			const response = await apiClient.post(
				`boards/${ targetBoard }/tasks`,
				payload
			);
			// Keep the whole envelope: a public bug submission answers
			// only { id, status: 'received' } with no task (P15-05), and
			// onSuccess still has to confirm it. Callers unwrap the
			// task with taskFromCreateResponse.
			return response;
		},
		onSuccess: ( response, variables ) => {
			const message = createTaskToastMessage( response );
			if ( message ) {
				toast( message );
			}
			const targetBoard = variables.board_name || boardName;
			queryClient.invalidateQueries( {
				queryKey: queryKeys.tasks.board( targetBoard ),
			} );
			if ( targetBoard !== boardName ) {
				queryClient.invalidateQueries( {
					queryKey: queryKeys.tasks.board( boardName ),
				} );
				queryClient.invalidateQueries( {
					queryKey: queryKeys.reports.board( boardName ),
				} );
			}
			queryClient.invalidateQueries( {
				queryKey: queryKeys.reports.board( targetBoard ),
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.projects.all(),
			} );
		},
	} );

	const updateTask = useMutation( {
		mutationFn: async ( { id, data } ) => {
			const response = await apiClient.post( `tasks/${ id }`, data );
			return response.task;
		},
		onSuccess: ( updatedTask, variables ) => {
			// A payload made only of archive, status, parent or board
			// fields is announced by its own caller (with Undo where
			// reversible); every other save announces here, once.
			const keys = Object.keys( variables?.data || {} );
			const specificOnly =
				keys.length > 0 &&
				keys.every( ( key ) =>
					[
						'archived',
						'status',
						'parent_task_id',
						'board_name',
					].includes( key )
				);
			if ( ! specificOnly && updatedTask?.name ) {
				toast(
					sprintf(
						/* translators: %s: task name. */
						__i18n( 'Saved “%s”.', 'pandatask' ),
						updatedTask.name
					)
				);
			}
		},
		onMutate: async ( { id, data } ) => {
			if ( data.board_name && data.board_name !== boardName ) {
				return { rollbackEntries: [] };
			}

			await queryClient.cancelQueries( {
				queryKey: queryKeys.tasks.board( boardName ),
			} );
			const rollbackEntries = [];
			queryClient
				.getQueriesData( {
					queryKey: queryKeys.tasks.board( boardName ),
				} )
				.forEach( ( [ queryKey, tasks ] ) => {
					if ( ! Array.isArray( tasks ) ) {
						return;
					}
					const previousTask = tasks.find( ( task ) =>
						sameTaskId( task.id, id )
					);
					if ( previousTask ) {
						rollbackEntries.push( {
							queryKey,
							task: previousTask,
						} );
					}
				} );

			queryClient.setQueriesData(
				{ queryKey: queryKeys.tasks.board( boardName ) },
				( old ) => applyTaskPatch( old, id, data )
			);

			return { rollbackEntries };
		},
		onError: ( err, variables, context ) => {
			context?.rollbackEntries?.forEach( ( { queryKey, task } ) => {
				queryClient.setQueryData( queryKey, ( old ) =>
					restoreTask( old, variables.id, task )
				);
			} );
		},
		onSettled: ( updatedTask, __, { id, data } ) => {
			queryClient.invalidateQueries( {
				queryKey: [ 'task-recurrence' ],
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.tasks.all(),
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.reports.board( boardName ),
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.inbox.all(),
			} );
			queryClient.invalidateQueries( {
				queryKey: [ ...queryKeys.root, 'task' ],
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.taskHistory( id ),
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.projects.all(),
			} );

			const targetBoard = data.board_name || updatedTask?.board_name;
			if ( targetBoard && targetBoard !== boardName ) {
				queryClient.invalidateQueries( {
					queryKey: queryKeys.tasks.board( targetBoard ),
				} );
				queryClient.invalidateQueries( {
					queryKey: queryKeys.reports.board( targetBoard ),
				} );
			}
		},
	} );

	const completeTask = useMutation( {
		mutationFn: async ( {
			id,
			actualSeconds = null,
			notTracked = false,
			noPersonalWork = false,
			changeComment = '',
			workItems = [],
			residual = {},
		} ) => {
			const response = await apiClient.post( `tasks/${ id }/complete`, {
				actual_seconds: actualSeconds,
				not_tracked: notTracked,
				no_personal_work: noPersonalWork,
				change_comment: changeComment,
				...( workItems.length ? { work_items: workItems } : {} ),
				...( Object.keys( residual || {} ).length ? { residual } : {} ),
			} );
			return response.task;
		},
		onSettled: ( _, __, { id } ) => {
			queryClient.invalidateQueries( {
				queryKey: [ 'task-recurrence' ],
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.tasks.all(),
			} );
			queryClient.invalidateQueries( {
				queryKey: [ ...queryKeys.root, 'task' ],
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.taskWork( id ),
			} );
			queryClient.invalidateQueries( { queryKey: queryKeys.work.all() } );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.reports.board( boardName ),
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.projects.all(),
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.inbox.all(),
			} );
		},
	} );

	const reopenTask = useMutation( {
		mutationFn: async ( { id, status = 'in-progress', reason } ) => {
			const response = await apiClient.post( `tasks/${ id }/reopen`, {
				status,
				reason,
			} );
			return response.task;
		},
		onSettled: ( _, __, { id } ) => {
			queryClient.invalidateQueries( {
				queryKey: [ 'task-recurrence' ],
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.tasks.all(),
			} );
			queryClient.invalidateQueries( {
				queryKey: [ ...queryKeys.root, 'task' ],
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.taskWork( id ),
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.taskHistory( id ),
			} );
			queryClient.invalidateQueries( { queryKey: queryKeys.work.all() } );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.reports.board( boardName ),
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.projects.all(),
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.inbox.all(),
			} );
		},
	} );

	const deleteTask = useMutation( {
		mutationFn: async ( { id, scope } ) => {
			const config = scope ? { params: { delete_scope: scope } } : {};
			await apiClient.delete( `tasks/${ id }`, config );
		},
		onMutate: async ( { id, scope } ) => {
			// Series actions refresh their retained task records.
			if ( scope ) {
				return { rollbackEntries: [] };
			}

			await queryClient.cancelQueries( {
				queryKey: queryKeys.tasks.board( boardName ),
			} );
			const rollbackEntries = [];
			queryClient
				.getQueriesData( {
					queryKey: queryKeys.tasks.board( boardName ),
				} )
				.forEach( ( [ queryKey, tasks ] ) => {
					if ( ! Array.isArray( tasks ) ) {
						return;
					}
					const index = tasks.findIndex( ( task ) =>
						sameTaskId( task.id, id )
					);
					if ( index >= 0 ) {
						rollbackEntries.push( {
							queryKey,
							task: tasks[ index ],
							index,
						} );
					}
				} );

			queryClient.setQueriesData(
				{ queryKey: queryKeys.tasks.board( boardName ) },
				( old ) => removeTaskById( old, id )
			);

			return { rollbackEntries };
		},
		onError: ( err, variables, context ) => {
			context?.rollbackEntries?.forEach(
				( { queryKey, task, index } ) => {
					queryClient.setQueryData( queryKey, ( old ) =>
						insertTaskAt( old, task, index )
					);
				}
			);
		},
		onSettled: ( _, __, { id } ) => {
			queryClient.invalidateQueries( {
				queryKey: [ 'task-recurrence' ],
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.tasks.all(),
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.reports.board( boardName ),
			} );
			queryClient.invalidateQueries( {
				queryKey: [ ...queryKeys.root, 'task' ],
			} );
			queryClient.removeQueries( { queryKey: queryKeys.task( id ) } );
			queryClient.removeQueries( {
				queryKey: queryKeys.taskHistory( id ),
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.projects.all(),
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.inbox.all(),
			} );
		},
	} );

	return { createTask, updateTask, completeTask, reopenTask, deleteTask };
};
