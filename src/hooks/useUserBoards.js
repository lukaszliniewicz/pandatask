import { useQuery } from '@tanstack/react-query';
import { useConfig } from '../context/ConfigContext';
import { queryKeys } from '../query/queryKeys';

export const useUserBoards = ( options = {} ) => {
	const { apiClient, currentUser } = useConfig();
	const search = String( options.search || '' ).trim();
	const scope = options.scope || 'mine';
	const limit = options.limit ? Number( options.limit ) : null;

	return useQuery( {
		queryKey: queryKeys.userBoards( currentUser?.id, {
			search,
			scope,
			limit,
		} ),
		queryFn: async ( { signal } ) => {
			const params = {};
			if ( search ) {
				params.search = search;
			}
			if ( limit ) {
				params.limit = limit;
			}
			if ( scope !== 'mine' ) {
				params.scope = scope;
			}
			const response = await apiClient.get( `users/me/boards`, {
				params,
				signal,
			} );
			return response.boards;
		},
		enabled: !! currentUser?.id && options.enabled !== false,
		staleTime: 5 * 60 * 1000,
	} );
};
