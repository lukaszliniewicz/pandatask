import { useCallback, useMemo } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useConfig } from '../context/ConfigContext';
import { queryKeys } from '../query/queryKeys';

export const useProjectFlowLayout = ( projectId ) => {
	const { apiClient, currentUser } = useConfig();
	const queryClient = useQueryClient();
	const id = Number( projectId );
	const layoutKey = useMemo(
		() => queryKeys.projects.flowLayout( id ),
		[ id ]
	);
	const draftKey = useMemo(
		() => queryKeys.projects.flowDraft( id, currentUser?.id || 0 ),
		[ currentUser?.id, id ]
	);
	const save = useMutation( {
		mutationFn: ( body ) =>
			apiClient.post( `projects/${ id }/flow-layout`, body ),
		onMutate: async () => {
			const draftAtSave = queryClient.getQueryData( draftKey );
			await queryClient.cancelQueries( {
				queryKey: layoutKey,
				exact: true,
			} );
			return { draftAtSave };
		},
		onSuccess: async ( layout, variables, context ) => {
			await queryClient.cancelQueries( {
				queryKey: layoutKey,
				exact: true,
			} );
			queryClient.setQueryData( layoutKey, layout );
			// A reopened view may contain newer edits while this request finishes.
			if (
				queryClient.getQueryData( draftKey ) === context?.draftAtSave
			) {
				queryClient.removeQueries( {
					queryKey: draftKey,
					exact: true,
				} );
			}
		},
	} );
	const query = useQuery( {
		queryKey: layoutKey,
		queryFn: ( { signal } ) =>
			apiClient.get( `projects/${ id }/flow-layout`, { signal } ),
		enabled: Number.isInteger( id ) && id > 0,
		staleTime: 0,
		refetchInterval: save.isPending ? false : 30_000,
	} );
	const storeDraft = useCallback(
		( editor ) => {
			if ( editor.active ) {
				queryClient.setQueryDefaults( draftKey, { gcTime: Infinity } );
				queryClient.setQueryData( draftKey, editor );
			} else {
				queryClient.removeQueries( {
					queryKey: draftKey,
					exact: true,
				} );
			}
		},
		[ draftKey, queryClient ]
	);
	return {
		query,
		save,
		draft: queryClient.getQueryData( draftKey ),
		storeDraft,
	};
};
