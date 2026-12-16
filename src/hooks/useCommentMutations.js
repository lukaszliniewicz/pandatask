import { __ } from '@wordpress/i18n';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useConfig } from '../context/ConfigContext';
import { queryKeys } from '../query/queryKeys';
import { useToast } from '../components/ui';

export const useCommentMutations = ( taskId ) => {
	const { apiClient } = useConfig();
	const queryClient = useQueryClient();
	const toast = useToast();

	const addComment = useMutation( {
		mutationFn: async ( commentText ) => {
			const response = await apiClient.post(
				`tasks/${ taskId }/comments`,
				{ comment_text: commentText }
			);
			return response.comment;
		},
		onSuccess: () => {
			toast( __( 'Comment posted.', 'pandatask' ) );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.task( taskId ),
			} );
		},
	} );

	const deleteComment = useMutation( {
		mutationFn: async ( commentId ) => {
			await apiClient.delete( `comments/${ commentId }` );
		},
		onSuccess: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.task( taskId ),
			} );
		},
	} );

	const updateComment = useMutation( {
		mutationFn: async ( { commentId, commentText } ) => {
			const response = await apiClient.put( `comments/${ commentId }`, {
				comment_text: commentText,
			} );
			return response.comment;
		},
		onSuccess: () => {
			toast( __( 'Comment saved.', 'pandatask' ) );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.task( taskId ),
			} );
		},
	} );

	return { addComment, deleteComment, updateComment };
};
