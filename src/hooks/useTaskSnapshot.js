import { __ } from '@wordpress/i18n';
import { useId } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useConfig } from '../context/ConfigContext';

// Each editor/export gets one full response. Focus changes must not replace a draft.
export const useTaskSnapshot = ( taskId ) => {
	const { apiClient } = useConfig();
	const instanceId = useId();
	return useQuery( {
		queryKey: [ 'task-snapshot', taskId, instanceId ],
		queryFn: async ( { signal } ) => {
			const response = await apiClient.get( `tasks/${ taskId }`, {
				signal,
			} );
			if ( Number( response.task?.id ) !== Number( taskId ) ) {
				throw new Error(
					__( 'The task could not be loaded.', 'pandatask' )
				);
			}
			return response.task;
		},
		enabled: !! taskId,
		staleTime: Infinity,
		gcTime: 0,
		retry: false,
		refetchOnWindowFocus: false,
		refetchOnReconnect: false,
	} );
};
