import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useConfig } from '../context/ConfigContext';
import { queryKeys } from '../query/queryKeys';
import { statusOnColor } from '../statusColor.mjs';
import { humanizeStatusKey } from '../utils';
import { __ } from '@wordpress/i18n';

// Fallback states before the board's own states load. Colours are palette
// tokens, so each appearance resolves its own value (docs/UI_SYSTEM.md).
export const DEFAULT_TASK_STATUSES = [
	{
		key: 'pending',
		label: __( 'Pending', 'pandatask' ),
		color: 'var(--pandatask-status-warning)',
	},
	{
		key: 'in-progress',
		label: __( 'In progress', 'pandatask' ),
		color: 'var(--pandatask-status-progress)',
	},
	{
		key: 'blocked',
		label: __( 'Blocked', 'pandatask' ),
		color: 'var(--pandatask-status-danger)',
	},
	{
		key: 'deferred',
		label: __( 'Deferred', 'pandatask' ),
		color: 'var(--pandatask-status-neutral)',
	},
	{
		key: 'done',
		label: __( 'Done', 'pandatask' ),
		color: 'var(--pandatask-status-success)',
	},
].map( ( status, index ) => ( {
	...status,
	is_active: true,
	is_system: true,
	version: 0,
	sort_order: ( index + 1 ) * 10,
} ) );

export const statusIsActive = ( status ) =>
	status.is_active !== false && status.is_active !== 0;
export const taskStatusDefinition = ( task, statuses = [] ) =>
	statuses.find( ( status ) => status.key === task.status ) ||
	task.status_definition ||
	DEFAULT_TASK_STATUSES.find( ( status ) => status.key === task.status ) || {
		key: task.status,
		label: humanizeStatusKey( task.status ) || __( 'Unknown', 'pandatask' ),
		color: 'var(--pandatask-status-neutral)',
		is_active: false,
	};

// Text on a status fill: black or white, whichever reaches 4.5:1.
export const statusTextColor = ( color ) => statusOnColor( color );

export const useTaskStatuses = (
	overrideBoardName,
	{ enabled = true } = {}
) => {
	const { apiClient, boardName } = useConfig();
	const board = overrideBoardName || boardName;
	const query = useQuery( {
		queryKey: queryKeys.statuses( board ),
		queryFn: ( { signal } ) =>
			apiClient.get( `boards/${ encodeURIComponent( board ) }/statuses`, {
				signal,
			} ),
		enabled: Boolean( board ) && enabled,
		staleTime: 60000,
	} );
	return {
		...query,
		statuses: query.data?.statuses || DEFAULT_TASK_STATUSES,
		canManage: query.data?.can_manage === true,
	};
};

export const useStatusMutations = () => {
	const { apiClient, boardName } = useConfig();
	const client = useQueryClient();
	const refresh = () => {
		client.invalidateQueries( {
			queryKey: queryKeys.statuses( boardName ),
		} );
		client.invalidateQueries( { queryKey: queryKeys.tasks.all() } );
		client.invalidateQueries( { queryKey: [ ...queryKeys.root, 'task' ] } );
		client.invalidateQueries( { queryKey: queryKeys.projects.all() } );
		client.invalidateQueries( { queryKey: queryKeys.inbox.all() } );
		client.invalidateQueries( {
			queryKey: [ ...queryKeys.root, 'visible-tasks' ],
		} );
	};
	const create = useMutation( {
		mutationFn: ( data ) =>
			apiClient.post(
				`boards/${ encodeURIComponent( boardName ) }/statuses`,
				data
			),
		onSuccess: refresh,
	} );
	const update = useMutation( {
		mutationFn: ( { key, ...data } ) =>
			apiClient.post(
				`boards/${ encodeURIComponent(
					boardName
				) }/statuses/${ encodeURIComponent( key ) }`,
				data
			),
		onSuccess: refresh,
		onError: refresh,
	} );
	const reorder = useMutation( {
		mutationFn: ( order ) =>
			apiClient.put(
				`boards/${ encodeURIComponent( boardName ) }/statuses`,
				{ order }
			),
		onSuccess: refresh,
		onError: refresh,
	} );
	const remove = useMutation( {
		mutationFn: ( key ) =>
			apiClient.delete(
				`boards/${ encodeURIComponent(
					boardName
				) }/statuses/${ encodeURIComponent( key ) }`
			),
		onSuccess: refresh,
		onError: refresh,
	} );
	return { create, update, reorder, remove };
};
