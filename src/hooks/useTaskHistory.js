import { useInfiniteQuery } from '@tanstack/react-query';
import { useConfig } from '../context/ConfigContext';
import { queryKeys } from '../query/queryKeys';

const TASK_HISTORY_PAGE_SIZE = 50;

// The cursor for the next older page is the last entry id of this page,
// handed back by the server as next_before_id (I-20). Responses without
// paging fields (older fixtures and servers) simply have no next page.
const getTaskHistoryNextPageParam = ( lastPage ) =>
	lastPage?.next_before_id ?? undefined;

export const useTaskHistory = ( taskId ) => {
	const { apiClient } = useConfig();

	return useInfiniteQuery( {
		queryKey: queryKeys.taskHistory( taskId ),
		queryFn: async ( { pageParam, signal } ) => {
			if ( ! taskId ) {
				return { history: [], has_more: false, next_before_id: null };
			}
			const params = { limit: TASK_HISTORY_PAGE_SIZE };
			if ( pageParam ) {
				params.before_id = pageParam;
			}
			return apiClient.get( `tasks/${ taskId }/history`, {
				params,
				signal,
			} );
		},
		initialPageParam: undefined,
		getNextPageParam: getTaskHistoryNextPageParam,
		enabled: !! taskId,
	} );
};
