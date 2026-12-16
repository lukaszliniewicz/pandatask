import React from 'react';
import { formatWorkDuration } from '../../workReportModel.mjs';
import WorkReportBreakdown from './WorkReportBreakdown';
import WorkReportTrend from './WorkReportTrend';
import { __, sprintf } from '@wordpress/i18n';

const WorkReportView = ({ report, activityTypes, boards }) => (
	<div className="pandat69-work-report-view">
		<div className="pandat69-work-report-metrics">
			<div>
				<span>{__( 'Recorded time', 'pandatask' )}</span>
				<strong>{formatWorkDuration(report.total_seconds)}</strong>
			</div>
			<div>
				<span>{__( 'Work entries', 'pandatask' )}</span>
				<strong>{Number(report.entry_count || 0)}</strong>
			</div>
			<div>
				<span>{__( 'Days with work', 'pandatask' )}</span>
				<strong>{Number(report.active_days || 0)}</strong>
			</div>
			<div>
				<span>{__( 'Unallocated time', 'pandatask' )}</span>
				<strong>{formatWorkDuration(report.unallocated_seconds)}</strong>
			</div>
		</div>
		<p className="pandat69-work-selection-note">
			{report.duration_basis === 'allocation'
				? __( 'This selection counts only time allocated to the chosen group, project or task category. The original entries retain their complete allocation history.', 'pandatask' )
				: __( 'Each entry is counted once, including any unallocated time.', 'pandatask' )}
			{Number(report.residual_seconds) > 0 &&
				` ${sprintf(
					/* translators: %s: duration of other task time. */
					__( 'Includes %s of other task time.', 'pandatask' ),
					formatWorkDuration(report.residual_seconds)
				)}`}
		</p>
		<WorkReportTrend report={report} />
		<WorkReportBreakdown
			report={report}
			activityTypes={activityTypes}
			boards={boards}
		/>
	</div>
);

export default WorkReportView;
