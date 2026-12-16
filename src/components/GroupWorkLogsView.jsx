import React, { useState } from 'react';
import { useGroupWorkLogs } from '../hooks/useWorkLog';
import { useWorkLogRange } from '../hooks/useWorkLogExplorer';
import { formatWorkDuration } from '../workReportModel.mjs';
import {
	EMPTY_WORK_LOG_SELECTION,
	validWorkLogRange,
	workSelectionParams,
} from '../workLogExplorerModel.mjs';
import { useDebouncedValue } from '../hooks/useDebouncedValue';
import Icon from './Icon';
import { EmptyState } from './ui';
import WorkLogExplorer from './work/WorkLogExplorer';
import '../../assets/scss/components/_group-work-logs.scss';
import Button from './ui/Button';
import { __, _n, sprintf } from '@wordpress/i18n';

const PresenterAvatar = ({ presenter, size = 'normal' }) => (
	<span className={`pandat69-work-presenter-avatar is-${size}`}>
		{presenter.avatar_url ? (
			<img src={presenter.avatar_url} alt="" />
		) : (
			<span aria-hidden="true">
				{String(presenter.name || '?')
					.split(/\s+/)
					.slice(0, 2)
					.map((part) => part.charAt(0))
					.join('')
					.toUpperCase()}
			</span>
		)}
	</span>
);

const GroupWorkLogsView = ({ groupId }) => {
	const range = useWorkLogRange();
	const [selectedUserId, setSelectedUserId] = useState(0);
	const [view, setView] = useState('log');
	// The explorer owns the filter controls; lifting its selection here
	// lets the roster totals follow the same filters (C-09).
	const [selection, setSelection] = useState(EMPTY_WORK_LOG_SELECTION);
	const debouncedSearch = useDebouncedValue(selection.search);
	const rosterFilters = workSelectionParams(
		{ startDate: range.startDate, endDate: range.endDate },
		selection,
		debouncedSearch,
	);
	delete rosterFilters.sort_by;
	delete rosterFilters.order;
	const hasFilters = Object.keys(rosterFilters).some(
		(key) => !['start_date', 'end_date'].includes(key)
	);
	const rosterQuery = useGroupWorkLogs(
		groupId,
		rosterFilters,
		{ enabled: validWorkLogRange(range.startDate, range.endDate) },
	);
	const workLogs = rosterQuery.data?.work_logs;
	const workLogsOff = workLogs && workLogs.enabled === false;
	const presenters = rosterQuery.data?.presenters || [];
	const selected =
		presenters.find((person) => Number(person.id) === selectedUserId) ||
		presenters[0];
	if (rosterQuery.isLoading)
		return (
			<div
				className="pandat69-loading pandat69-work-group-loading"
				role="status"
			>
				{__( 'Loading shared work logs…', 'pandatask' )}
			</div>
		);
	if (rosterQuery.isError)
		return (
			<div className="pandat69-error" role="alert">
				{rosterQuery.error?.message ||
					__( 'This group’s shared work logs could not be loaded.', 'pandatask' )}
				<Button
					onClick={() => rosterQuery.refetch()}
				>
					{__( 'Try again', 'pandatask' )}
				</Button>
			</div>
		);
	return (
		<section className="pandat69-work-log pandat69-group-work-logs">
			<header className="pandat69-work-log-header pandat69-group-work-header">
				<div className="pandat69-work-log-heading">
					<h2>{__( 'Member work logs', 'pandatask' )}</h2>
					<p>
						{sprintf(
							/* translators: %s: group name. */
							__( 'Complete logs and reports shared with %s. Each member chooses whether to share.', 'pandatask' ),
							rosterQuery.data?.group?.name || __( 'this group', 'pandatask' )
						)}
					</p>
				</div>
				<span className="pandat69-work-consent-badge">
					<Icon name="shield" size={16} />{' '}{__( 'Member-controlled', 'pandatask' )}
				</span>
			</header>
			{workLogsOff ? (
				<EmptyState
					title={__( 'Shared work logs are off', 'pandatask' )}
					message={workLogs.message || __( 'This group has not turned them on.', 'pandatask' )}
					action={workLogs.viewer_can_manage && workLogs.admin_url ? (
						<Button href={workLogs.admin_url}>{__( 'Work log settings', 'pandatask' )}</Button>
					) : null}
				/>
			) : (
			<>
			<section
				className="pandat69-work-presenters"
				aria-label={__( 'Members sharing their work', 'pandatask' )}
			>
				<div className="pandat69-work-section-heading">
					<div>
						<h3>{__( 'Who is sharing', 'pandatask' )}</h3>
					</div>
					<small>
						{sprintf(
							/* translators: %d: number of members sharing their work. */
							_n( '%d member', '%d members', presenters.length, 'pandatask' ),
							presenters.length
						)}
					</small>
				</div>
				{presenters.length ? (
					<ul className="pandat69-work-presenter-list">
						{presenters.map((presenter) => (
							<li key={presenter.id}>
								<button
									type="button"
									className={presenter.id === selected?.id ? 'is-selected' : ''}
									onClick={() => setSelectedUserId(Number(presenter.id))}
									aria-pressed={presenter.id === selected?.id}
								>
									<PresenterAvatar presenter={presenter} />
									<span>
										<strong>{presenter.name}</strong>
										<small>
											{sprintf(
												/* translators: %s: shared work duration. */
												hasFilters ? __( '%s with these filters', 'pandatask' ) : __( '%s in this period', 'pandatask' ),
												formatWorkDuration( presenter.total_seconds )
											)}
										</small>
									</span>
									<Icon name="chevron-right" size={15} />
								</button>
							</li>
						))}
					</ul>
				) : (
					<EmptyState
						title={__( 'No one is sharing yet', 'pandatask' )}
						message={__( 'Members can select this group from sharing in their personal work log.', 'pandatask' )}
					/>
				)}
			</section>
			{selected && (
				<>
					<section className="pandat69-shared-work-owner">
						<PresenterAvatar presenter={selected} size="large" />
						<div>
							<h3>{sprintf(
								/* translators: %s: member name. */
								__( '%s\'s work log', 'pandatask' ),
								selected.name
							)}</h3>
							<p>{__( 'Shared voluntarily · read-only for group members', 'pandatask' )}</p>
						</div>
						{selected.profile_url && (
							<Button href={selected.profile_url}>
								{__( 'View profile', 'pandatask' )}
							</Button>
						)}
					</section>
					<WorkLogExplorer
						key={`${groupId}:${selected.id}`}
						scope={{ groupId, userId: selected.id }}
						range={range}
						view={view}
						onViewChange={setView}
						selection={selection}
						onSelectionChange={setSelection}
					/>
				</>
			)}
			</>
			)}
		</section>
	);
};

export default GroupWorkLogsView;
