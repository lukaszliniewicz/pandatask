import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useConfig } from '../context/ConfigContext';
import { notesApi } from '../api/notes';

export const useNotes = ( filters = {}, enabled = true ) => {
	const { apiClient, currentUser } = useConfig();
	return useQuery( {
		queryKey: [ 'notes', currentUser?.id, 'list', filters ],
		queryFn: ( { signal } ) =>
			notesApi( apiClient ).list( filters, signal ),
		enabled: enabled && Boolean( currentUser?.id ),
		staleTime: 0,
		gcTime: 0,
		refetchOnWindowFocus: 'always',
	} );
};

// Notes grouped by the text they come from; the filters are those of the plain list.
export const useNoteGroups = ( filters = {}, enabled = true ) => {
	const { apiClient, currentUser } = useConfig();
	return useQuery( {
		queryKey: [ 'notes', currentUser?.id, 'groups', filters ],
		queryFn: ( { signal } ) =>
			notesApi( apiClient ).groups( filters, signal ),
		enabled: enabled && Boolean( currentUser?.id ),
		staleTime: 0,
		gcTime: 0,
		refetchOnWindowFocus: 'always',
	} );
};

export const useNote = ( noteId ) => {
	const { apiClient, currentUser } = useConfig();
	return useQuery( {
		queryKey: [ 'notes', currentUser?.id, 'detail', noteId ],
		queryFn: ( { signal } ) => notesApi( apiClient ).get( noteId, signal ),
		enabled: Boolean( currentUser?.id && noteId ),
		staleTime: 0,
		gcTime: 0,
		refetchOnWindowFocus: 'always',
	} );
};

export const useRefreshNotes = () => {
	const { currentUser } = useConfig();
	const queryClient = useQueryClient();
	return () =>
		queryClient.invalidateQueries( {
			queryKey: [ 'notes', currentUser?.id ],
		} );
};
