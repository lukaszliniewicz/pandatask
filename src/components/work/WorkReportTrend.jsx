import React, { useId, useMemo } from 'react';
import { workTrendBuckets } from '../../workLogExplorerModel.mjs';
import { formatWorkDuration } from '../../workReportModel.mjs';
import { formatWeekdayLong, getDateSettings } from '../../dateFormat.mjs';
import { __, sprintf } from '@wordpress/i18n';

const WorkReportTrend = ({ report }) => {
	const titleId = useId();
	const { startOfWeek } = getDateSettings();
	// 1 January 2023 was a Sunday; offsetting by the start day names it.
	const weekStartLabel = formatWeekdayLong(
		new Date(Date.UTC(2023, 0, 1 + startOfWeek, 12)),
		{ timeZone: 'UTC' }
	);
	const { rows, unit, stride } = useMemo(
		() =>
			workTrendBuckets(
				report.daily_breakdown,
				report.start_date,
				report.end_date,
			),
		[report],
	);
	const maximum = Math.max(1, ...rows.map((row) => row.seconds));
	return (
		<figure className="pandat69-work-trend">
			<figcaption id={titleId}>
				<strong>{__( 'Work over time', 'pandatask' )}</strong>
				<span>
					{unit === 'day'
						? __( 'Daily totals', 'pandatask' )
						: unit === 'week'
							? sprintf(
								/* translators: %s: weekday name the week starts on. */
								__( 'Weekly totals, weeks start on %s', 'pandatask' ),
								weekStartLabel
							)
							: stride === 1
								? __( 'Monthly totals', 'pandatask' )
								: sprintf(
									/* translators: %d: number of months between totals. */
									__( 'Totals every %d months', 'pandatask' ),
									stride
								)}
				</span>
			</figcaption>
			{Number(report.total_seconds) > 0 ? (
				<>
					<svg
						viewBox={`0 0 ${Math.max(1, rows.length) * 20} 120`}
						preserveAspectRatio="none"
						role="img"
						aria-labelledby={titleId}
					>
						{rows.map((row, index) => (
							<rect
								key={row.date}
								x={index * 20 + 2}
								y={116 - (row.seconds / maximum) * 108}
								width="16"
								height={(row.seconds / maximum) * 108}
								rx="2"
							>
								<title>{`${row.date}: ${formatWorkDuration(row.seconds)}`}</title>
							</rect>
						))}
					</svg>
					<div className="pandat69-work-trend-axis">
						<span>{rows[0].date}</span>
						<span>{sprintf(
							/* translators: %s: maximum duration. */
							__( '%s peak', 'pandatask' ),
							formatWorkDuration(maximum)
						)}</span>
						<span>{rows.at(-1).date}</span>
					</div>
					<details>
						<summary>{__( 'Read chart values', 'pandatask' )}</summary>
						<div className="pandat69-work-table-scroll">
							<table>
								<caption>{sprintf(
									/* translators: %s: chart grouping unit, day, week or month. */
									__( 'Work totals by %s', 'pandatask' ),
									unit === 'day' ? __( 'day', 'pandatask' ) : unit === 'week' ? __( 'week', 'pandatask' ) : __( 'month', 'pandatask' )
								)}</caption>
								<thead>
									<tr>
										<th scope="col">{__( 'Period starting', 'pandatask' )}</th>
										<th scope="col">{__( 'Time', 'pandatask' )}</th>
									</tr>
								</thead>
								<tbody>
									{rows.map((row) => (
										<tr key={row.date}>
											<th scope="row">{row.date}</th>
											<td>{formatWorkDuration(row.seconds)}</td>
										</tr>
									))}
								</tbody>
							</table>
						</div>
					</details>
				</>
			) : (
				<p>{__( 'No work matches these filters.', 'pandatask' )}</p>
			)}
		</figure>
	);
};

export default WorkReportTrend;
