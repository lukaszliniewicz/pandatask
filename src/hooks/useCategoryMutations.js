import { __, sprintf } from '@wordpress/i18n';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useConfig } from '../context/ConfigContext';
import { queryKeys } from '../query/queryKeys';
import { useToast } from '../components/ui';

export const useCategoryMutations = () => {
	const { apiClient, boardName } = useConfig();
	const queryClient = useQueryClient();
	const toast = useToast();
	const refresh = () => {
		queryClient.invalidateQueries( {
			queryKey: queryKeys.categories( boardName ),
		} );
		queryClient.invalidateQueries( { queryKey: queryKeys.tasks.all() } );
		queryClient.invalidateQueries( {
			queryKey: [ ...queryKeys.root, 'task' ],
		} );
	};
	const updateCategory = useMutation( {
		mutationFn: ( { id, name } ) =>
			apiClient.post( `categories/${ id }`, {
				board_name: boardName,
				name,
			} ),
		onSuccess: ( _, variables ) => {
			if ( variables?.name ) {
				toast(
					sprintf(
						/* translators: %s: category name. */
						__( 'Saved category “%s”.', 'pandatask' ),
						variables.name
					)
				);
			}
			refresh();
		},
	} );
	const seedCategories = useMutation( {
		mutationFn: () =>
			apiClient.post( `boards/${ boardName }/categories/defaults`, {} ),
		onSuccess: refresh,
		onError: refresh,
	} );

	const createCategory = useMutation( {
		mutationFn: async ( variables ) => {
			const name =
				typeof variables === 'string' ? variables : variables.name;
			const targetBoard =
				typeof variables === 'string'
					? boardName
					: variables.boardName || boardName;
			const response = await apiClient.post(
				`boards/${ targetBoard }/categories`,
				{ name }
			);
			return response.category;
		},
		onSuccess: ( category, variables ) => {
			const name =
				category?.name ||
				( typeof variables === 'string' ? variables : variables?.name );
			if ( name ) {
				toast(
					sprintf(
						/* translators: %s: category name. */
						__( 'Created category “%s”.', 'pandatask' ),
						name
					)
				);
			}
			const targetBoard =
				typeof variables === 'string'
					? boardName
					: variables.boardName || boardName;
			queryClient.invalidateQueries( {
				queryKey: queryKeys.categories( targetBoard ),
			} );
		},
	} );

	const deleteCategory = useMutation( {
		mutationFn: async ( id ) => {
			await apiClient.delete( `categories/${ id }`, {
				params: { board_name: boardName },
			} );
		},
		onSuccess: refresh,
	} );

	return { createCategory, deleteCategory, updateCategory, seedCategories };
};
