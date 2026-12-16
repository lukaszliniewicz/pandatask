import { __, sprintf } from '@wordpress/i18n';
import { useRef } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useConfig } from '../context/ConfigContext';
import { queryKeys } from '../query/queryKeys';
import { useToast } from '../components/ui';
import { focusHeadingIfFocusLost } from '../utils';
import { moveChangeSummary, sentenceFromClauses } from '../taskMoveModel.mjs';

export const useTaskFollowUps = ( taskId ) => {
	const { apiClient } = useConfig();
	return useQuery( {
		queryKey: queryKeys.taskFollowUps( taskId || 0 ),
		queryFn: async ( { signal } ) => {
			const response = await apiClient.get(
				`tasks/${ taskId }/follow-ups`,
				{ signal }
			);
			return response.tasks || [];
		},
		enabled: Boolean( taskId ),
	} );
};

export const useTaskLifecycleMutations = () => {
	const { apiClient, boardName } = useConfig();
	const queryClient = useQueryClient();
	const toast = useToast();

	const invalidateTask = ( taskId, boards = [] ) => {
		queryClient.invalidateQueries( { queryKey: queryKeys.task( taskId ) } );
		queryClient.invalidateQueries( {
			queryKey: queryKeys.taskHistory( taskId ),
		} );
		queryClient.invalidateQueries( {
			queryKey: queryKeys.taskWork( taskId ),
		} );
		queryClient.invalidateQueries( {
			queryKey: queryKeys.taskFollowUps( taskId ),
		} );
		queryClient.invalidateQueries( { queryKey: queryKeys.work.all() } );
		[ boardName, ...boards ].filter( Boolean ).forEach( ( board ) => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.tasks.board( board ),
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.reports.board( board ),
			} );
		} );
		queryClient.invalidateQueries( { queryKey: queryKeys.inbox.all() } );
	};

	const previewMove = useMutation( {
		mutationFn: ( { taskId, data } ) =>
			apiClient.post( `tasks/${ taskId }/move-preview`, data ),
	} );

	const moveSnapshots = useRef( new Map() );
	const findCachedTask = ( taskId ) => {
		const single = queryClient.getQueryData( queryKeys.task( taskId ) );
		if ( single ) {
			return single;
		}
		for ( const [ , data ] of queryClient.getQueriesData( {
			queryKey: queryKeys.tasks.all(),
		} ) ) {
			if ( Array.isArray( data ) ) {
				const found = data.find(
					( task ) => Number( task.id ) === Number( taskId )
				);
				if ( found ) {
					return found;
				}
			}
		}
		return null;
	};

	const moveTask = useMutation( {
		mutationFn: async ( { taskId, data } ) => {
			const snapshot = findCachedTask( taskId );
			if ( snapshot ) {
				moveSnapshots.current.set( Number( taskId ), snapshot );
			}
			return apiClient.post( `tasks/${ taskId }/move`, data );
		},
		onSuccess: ( response, variables ) => {
			invalidateTask( variables.taskId, [
				response?.plan?.source_board,
				response?.plan?.destination_board,
			] );
			const plan = response?.plan;
			if (
				! plan?.source_board ||
				! plan?.destination_board ||
				plan.source_board === plan.destination_board ||
				plan.noop
			) {
				return;
			}
			const snapshot = moveSnapshots.current.get(
				Number( variables.taskId )
			);
			const taskName = response.task?.name || snapshot?.name || '';
			const moved = taskName
				? sprintf(
						/* translators: %s: task name. */
						__( 'Moved “%s”.', 'pandatask' ),
						taskName
					)
				: __( 'Task moved.', 'pandatask' );
			// A move back cannot restore what this move reset or added, so
			// when anything besides the board changed, say what and offer
			// no Undo (I-01).
			const changed = sentenceFromClauses( moveChangeSummary( plan ) );
			if ( changed ) {
				toast( `${ moved } ${ changed }` );
				return;
			}
			toast( moved, {
				onUndo: async () => {
					const scope = document.body?.ownerDocument?.activeElement;
					try {
						await apiClient.post(
							`tasks/${ variables.taskId }/move`,
							{
								destination_board: plan.source_board,
								mode: 'strict',
								...( snapshot
									? {
											project_id:
												snapshot.project_id ?? 0,
											category_id:
												snapshot.category_id ?? 0,
										}
									: {} ),
							}
						);
						invalidateTask( variables.taskId, [
							plan.source_board,
							plan.destination_board,
						] );
						toast(
							taskName
								? sprintf(
										/* translators: %s: task name. */
										__( 'Restored “%s”.', 'pandatask' ),
										taskName
									)
								: __( 'Task restored.', 'pandatask' )
						);
						focusHeadingIfFocusLost( scope );
					} catch {
						toast(
							taskName
								? sprintf(
										/* translators: %s: task name. */
										__(
											"Couldn't move “%s” back: the task has changed since. Open it to move it back.",
											'pandatask'
										),
										taskName
									)
								: __(
										"Couldn't move the task back: it has changed since. Open it to move it back.",
										'pandatask'
									)
						);
					}
				},
			} );
		},
	} );

	const createFollowUp = useMutation( {
		mutationFn: async ( { taskId, data } ) => {
			const response = await apiClient.post(
				`tasks/${ taskId }/follow-ups`,
				data
			);
			return response.task;
		},
		onSuccess: ( task, variables ) => {
			invalidateTask( variables.taskId, [ task?.board_name ] );
			if ( task?.name ) {
				toast(
					sprintf(
						/* translators: %s: task name. */
						__( 'Created follow-up “%s”.', 'pandatask' ),
						task.name
					)
				);
			}
		},
	} );

	return { previewMove, moveTask, createFollowUp };
};
