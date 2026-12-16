import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { useConfig } from '../context/ConfigContext';
import { queryKeys } from '../query/queryKeys';
import { TASK_LIST_FIELDS } from '../taskCollectionFields.mjs';
import { getCompleteTaskCollection } from '../api/taskCollection';

export const useTasks = ( filters = {}, overrideBoardName, options = {} ) => {
	const { apiClient, boardName: contextBoardName } = useConfig();
	const activeBoard = overrideBoardName || contextBoardName;

	return useQuery( {
		queryKey: queryKeys.tasks.list( activeBoard, filters ),
		queryFn: async ( { signal } ) => {
			if ( ! activeBoard ) {
				return [];
			}
			const params = new URLSearchParams();

			// Map filters to API params
			if ( filters.search ) {
				params.append( 'search', filters.search );
			}
			if ( filters.sort ) {
				params.append( 'sort', filters.sort );
			}
			if ( filters.status !== undefined ) {
				params.append( 'status_filter', filters.status );
			}
			if ( filters.project && filters.project !== 'all' ) {
				params.append( 'project_filter', filters.project );
			}
			if ( filters.onlyMyTasks ) {
				params.append(
					activeBoard.startsWith( 'user_' )
						? 'private_only'
						: 'assigned_to_me',
					'true'
				);
			}
			if ( filters.archived ) {
				params.append( 'archived', '1' );
			}
			if ( filters.task_type_filter ) {
				params.append( 'task_type_filter', filters.task_type_filter );
			}
			if ( filters.overlapFrom && filters.overlapTo ) {
				params.append( 'overlap_from', filters.overlapFrom );
				params.append( 'overlap_to', filters.overlapTo );
			}

			params.append( 'include_templates', 'true' );
			params.append( 'fields', TASK_LIST_FIELDS.join( ',' ) );

			return getCompleteTaskCollection(
				apiClient,
				`boards/${ activeBoard }/tasks`,
				params,
				signal
			);
		},
		placeholderData: keepPreviousData,
		staleTime: 30000, // 30 seconds
		enabled: !! activeBoard && options.enabled !== false,
	} );
};
