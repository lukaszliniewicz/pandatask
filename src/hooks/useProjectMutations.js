import { __, sprintf } from '@wordpress/i18n';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useConfig } from '../context/ConfigContext';
import { queryKeys } from '../query/queryKeys';
import { useToast } from '../components/ui';

export const useProjectMutations = () => {
	const { apiClient, boardName } = useConfig();
	const queryClient = useQueryClient();
	const toast = useToast();

	const createProject = useMutation( {
		mutationFn: async ( data ) => {
			// Ensure board_name is present
			const targetBoard = data.board_name || boardName;
			const payload = { ...data, board_name: targetBoard };
			const response = await apiClient.post(
				`boards/${ targetBoard }/projects`,
				payload
			);
			return response.project;
		},
		onSuccess: ( project ) => {
			if ( project?.name ) {
				toast(
					sprintf(
						/* translators: %s: project name. */
						__( 'Created project “%s”.', 'pandatask' ),
						project.name
					)
				);
			}
			queryClient.invalidateQueries( {
				queryKey: queryKeys.projects.all(),
			} );
		},
	} );

	const updateProject = useMutation( {
		mutationFn: async ( { id, data } ) => {
			const response = await apiClient.post( `projects/${ id }`, data );
			return response.project;
		},
		onSuccess: ( project, { id, data } ) => {
			const name = project?.name || data?.name;
			if ( name ) {
				toast(
					sprintf(
						/* translators: %s: project name. */
						__( 'Saved project “%s”.', 'pandatask' ),
						name
					)
				);
			}
			queryClient.invalidateQueries( {
				queryKey: queryKeys.projects.all(),
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.tasks.board( boardName ),
			} );
			queryClient.removeQueries( {
				queryKey: [ ...queryKeys.projects.all(), 'detail', id ],
			} );
		},
	} );

	const deleteProject = useMutation( {
		mutationFn: async ( id ) => {
			await apiClient.delete( `projects/${ id }` );
		},
		onSuccess: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.projects.all(),
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.tasks.board( boardName ),
			} );
		},
	} );

	return { createProject, updateProject, deleteProject };
};
