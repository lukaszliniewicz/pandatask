import { useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useConfig } from '../context/ConfigContext';
import { queryKeys } from '../query/queryKeys';
import { workLogRangeForPreset } from '../workLogUiModel.mjs';
import {
	useActivityTypes,
	useInfiniteSharedWorkLog,
	useInfiniteWorkEntries,
	useWorkReport,
} from './useWorkLog';
import { useUserBoards } from './useUserBoards';

export const useWorkLogRange = () => {
	const initial = useMemo(
		() => workLogRangeForPreset( 'last_30_days' ),
		[]
	);
	const [ startDate, setStartDate ] = useState( initial.startDate );
	const [ endDate, setEndDate ] = useState( initial.endDate );
	const [ preset, setPreset ] = useState( 'last_30_days' );
	const changePreset = ( value ) => {
		setPreset( value );
		if ( value !== 'custom' ) {
			const next = workLogRangeForPreset( value );
			setStartDate( next.startDate );
			setEndDate( next.endDate );
		}
	};
	return {
		startDate,
		endDate,
		preset,
		setStartDate,
		setEndDate,
		changePreset,
	};
};

export const useWorkLogExplorerData = (
	filters,
	scope,
	enabled,
	loadEntries
) => {
	const { apiClient } = useConfig();
	const shared = Boolean( scope?.groupId && scope?.userId );
	const reportFilters = useMemo(
		() =>
			Object.fromEntries(
				Object.entries( filters ).filter(
					( [ key ] ) => ! [ 'sort_by', 'order' ].includes( key )
				)
			),
		[ filters ]
	);
	const personalEntries = useInfiniteWorkEntries( filters, 40, {
		enabled: enabled && loadEntries && ! shared,
	} );
	const sharedEntries = useInfiniteSharedWorkLog(
		scope?.groupId,
		scope?.userId,
		filters,
		40,
		{ enabled: enabled && loadEntries && shared }
	);
	const personalReport = useWorkReport( reportFilters, {
		enabled: enabled && ! shared,
	} );
	const sharedReport = useQuery( {
		queryKey: queryKeys.work.groupReport(
			scope?.groupId || 0,
			scope?.userId || 0,
			reportFilters
		),
		queryFn: ( { signal } ) =>
			apiClient.get(
				`groups/${ scope.groupId }/work-logs/${ scope.userId }/report`,
				{ params: reportFilters, signal }
			),
		enabled: enabled && shared,
		staleTime: 0,
		refetchOnMount: 'always',
	} );
	const personalTypes = useActivityTypes( { enabled: ! shared } );
	const boardQuery = useUserBoards();
	const entriesQuery = shared ? sharedEntries : personalEntries;
	const reportQuery = shared ? sharedReport : personalReport;
	const entries = useMemo(
		() =>
			entriesQuery.data?.pages.flatMap( ( page ) =>
				Array.isArray( page ) ? page : page.entries || []
			) || [],
		[ entriesQuery.data ]
	);
	return {
		entriesQuery,
		reportQuery,
		entries,
		report: shared ? sharedReport.data?.report : personalReport.data,
		owner: sharedReport.data?.owner,
		activityTypes: shared
			? sharedReport.data?.activity_types || []
			: personalTypes.data || [],
		boards: boardQuery.data || [],
		route: shared
			? `groups/${ scope.groupId }/work-logs/${ scope.userId }`
			: 'users/me/work-entries',
	};
};
