import React from 'react';
import { useActivityTypes } from '../../hooks/useWorkLog';
import { useUserBoards } from '../../hooks/useUserBoards';
import { Button, EmptyState } from '../ui';
import {
	formatWorkDuration,
	normalizeWorkBreakdown,
} from '../../workReportModel.mjs';
import { __, sprintf } from '@wordpress/i18n';

const BreakdownCard = ( { title, rows, totalSeconds, empty } ) => {
	const visibleRows = rows.slice( 0, 6 );
	return (
		<section className="pandat69-work-breakdown-card">
			<h4>{ title }</h4>
			{ visibleRows.length ? (
				<ul>
					{ visibleRows.map( ( row ) => {
						const percentage = totalSeconds
							? Math.min(
									100,
									( row.duration_seconds / totalSeconds ) *
										100
							  )
							: 0;
						return (
							<li key={ row.label }>
								<div>
									<span title={ row.label }>
										{ row.label }
									</span>
									<strong>
										{ formatWorkDuration(
											row.duration_seconds
										) }
									</strong>
								</div>
								<span
									className="pandat69-work-breakdown-track"
									aria-hidden="true"
								>
									<span
										style={ { width: `${ percentage }%` } }
									/>
								</span>
							</li>
						);
					} ) }
				</ul>
			) : (
				<EmptyState>{ empty }</EmptyState>
			) }
			{ rows.length > visibleRows.length && (
				<p className="pandat69-work-breakdown-more">
					{sprintf(
						/* translators: %d: number of further rows. */
						__( '+%d more', 'pandatask' ),
						rows.length - visibleRows.length
					)}
				</p>
			) }
		</section>
	);
};

const WorkReportSummary = ( {
	report,
	isUserBoard = true,
	compact = false,
	onOpenTask = null,
	activityTypes: activityTypesOverride = null,
	boards: boardsOverride = null,
} ) => {
	const { data: personalActivityTypes = [] } = useActivityTypes( { enabled: activityTypesOverride === null } );
	const { data: personalBoards = [] } = useUserBoards( { enabled: boardsOverride === null } );
	const activityTypes = activityTypesOverride || personalActivityTypes;
	const boards = boardsOverride || personalBoards;
	if ( ! report ) return null;

	const breakdowns = [
		{
			title: __( 'Work types', 'pandatask' ),
			dimension: 'activity',
			rows: report.activity_breakdown || report.breakdown || [],
			empty: __( 'No classified work in this period.', 'pandatask' ),
		},
		{
			title: __( 'Tasks', 'pandatask' ),
			dimension: 'task',
			rows: report.task_breakdown || [],
			empty: __( 'No task-linked work in this period.', 'pandatask' ),
		},
		...( isUserBoard
			? [
					{
						title: __( 'Boards', 'pandatask' ),
						dimension: 'board',
						rows: report.board_breakdown || [],
						empty: __( 'No board-allocated work in this period.', 'pandatask' ),
					},
			  ]
			: [] ),
		{
			title: __( 'Projects', 'pandatask' ),
			dimension: 'project',
			rows: report.project_breakdown || [],
			empty: __( 'No project-attributed work in this period.', 'pandatask' ),
		},
		{
			title: __( 'Task categories', 'pandatask' ),
			dimension: 'category',
			rows: report.category_breakdown || [],
			empty: __( 'No task-category data in this period.', 'pandatask' ),
		},
		{
			title: __( 'Capacity', 'pandatask' ),
			dimension: 'capacity',
			rows: report.capacity_breakdown || [],
			empty: __( 'No capacity data in this period.', 'pandatask' ),
		},
	].map( ( breakdown ) => ( {
		...breakdown,
		rows: normalizeWorkBreakdown( breakdown.rows, {
			dimension: breakdown.dimension,
			activityTypes,
			boards,
		} ),
	} ) );

	const unresolved = Number( report.unresolved_occurrences || 0 );
	const residual = Number( report.residual_seconds || 0 );
	return (
		<div
			className={ `pandat69-work-report-summary${
				compact ? ' is-compact' : ''
			}` }
		>
			<div className="pandat69-work-summary-hero">
				<div>
					<span>
						{ isUserBoard
							? __( 'Recorded in this period', 'pandatask' )
							: __( 'Allocated to this board', 'pandatask' ) }
					</span>
					<strong>
						{ formatWorkDuration( report.total_seconds ) }
					</strong>
				</div>
				<p>
					{__( 'Each entry is counted once. The figures alongside it explain where that time went.', 'pandatask' )}
				</p>
			</div>

			<div className="pandat69-work-classification-grid">
				<div>
					<strong>
						{ formatWorkDuration( report.task_linked_seconds ) }
					</strong>
					<span>{__( 'Linked to tasks', 'pandatask' )}</span>
				</div>
				<div>
					<strong>
						{ formatWorkDuration( report.board_only_seconds ) }
					</strong>
					<span>{__( 'Board-only work', 'pandatask' )}</span>
				</div>
				{ isUserBoard && (
					<div>
						<strong>
							{ formatWorkDuration( report.unallocated_seconds ) }
						</strong>
						<span>{__( 'Personal, not allocated', 'pandatask' )}</span>
					</div>
				) }
			</div>

			{ ( residual > 0 || unresolved > 0 ) && (
				<div className="pandat69-work-attention" role="status">
					{ residual > 0 && (
						<div>
							<strong>{ formatWorkDuration( residual ) }</strong>
							<span>{__( 'Other task time', 'pandatask' )}</span>
							<small>
								{__( 'Part of declared task totals that is not represented by specific work entries.', 'pandatask' )}
							</small>
						</div>
					) }
					{ unresolved > 0 && (
						<div>
							<strong>{ unresolved }</strong>
							<span>{__( 'Completions awaiting a time decision', 'pandatask' )}</span>
							<small>
								{__( 'This is your all-time backlog, not limited to the selected dates.', 'pandatask' )}
							</small>
						</div>
					) }
				</div>
			) }

			{ isUserBoard && report.unresolved?.length > 0 && (
				<details className="pandat69-work-unresolved-preview">
					<summary>
						{sprintf(
							/* translators: %d: number of completions awaiting a decision. */
							__( 'Review completions awaiting a decision (%d)', 'pandatask' ),
							unresolved
						)}
					</summary>
					<ul>
						{ report.unresolved.slice( 0, 5 ).map( ( item ) => (
							<li key={ item.occurrence_id }>
								{ onOpenTask ? (
									<Button
										variant="quiet"
										size="sm"
										className="pandat69-work-unresolved-link"
										onClick={ () =>
											onOpenTask( item.task_id )
										}
									>
										{ item.task_name_snapshot }
									</Button>
								) : (
									<strong>{ item.task_name_snapshot }</strong>
								) }
								<span>
									{sprintf(
										/* translators: 1: completion date, 2: duration of detailed work. */
										__( 'Completed %1$s · %2$s detailed', 'pandatask' ),
										String( item.completed_at || '' ).slice( 0, 10 ),
										formatWorkDuration( item.specific_seconds )
									)}
								</span>
							</li>
						) ) }
					</ul>
					{ unresolved > Math.min( 5, report.unresolved.length ) && (
						<small>
							{sprintf(
								/* translators: 1: number of completions shown, 2: total completions awaiting a decision. */
								__( 'Showing %1$s of %2$s.', 'pandatask' ),
								Math.min( 5, report.unresolved.length ),
								unresolved
							)}
						</small>
					) }
				</details>
			) }

			<div className="pandat69-work-breakdown-grid">
				{ breakdowns.map( ( breakdown ) => (
					<BreakdownCard
						key={ breakdown.dimension }
						title={ breakdown.title }
						rows={ breakdown.rows }
						totalSeconds={ Number( report.total_seconds || 0 ) }
						empty={ breakdown.empty }
					/>
				) ) }
			</div>
		</div>
	);
};

export default WorkReportSummary;
