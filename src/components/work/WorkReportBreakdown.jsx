import React, { useId, useMemo, useState } from "react";
import {
	WORK_REPORT_DIMENSIONS,
	workBreakdownCsvRows,
	workBreakdownRows,
} from "../../workLogExplorerModel.mjs";
import { formatWorkDuration } from "../../workReportModel.mjs";
import { workLogCsv } from "../../workLogUiModel.mjs";
import { downloadWorkText } from "./workLogExport.mjs";
import { EmptyState } from "../ui";
import Button from '../ui/Button';
import Select from '../ui/Select';
import Field from '../ui/Field';
import { __, sprintf } from '@wordpress/i18n';

const WorkReportBreakdown = ({ report, activityTypes, boards }) => {
	const prefix = useId();
  const [dimension, setDimension] = useState("board");
  const [sort, setSort] = useState("duration_seconds:desc");
	const [page, setPage] = useState(0);
  const dimensions = WORK_REPORT_DIMENSIONS.filter(
    (item) =>
      report?.work_area_breakdown ||
      !["work-area", "work-subarea"].includes(item.value),
  ).map((item) =>
    item.value === "work-area"
      ? { ...item, label: report.work_area_label || __( 'Work area', 'pandatask' ) }
      : item.value === "work-subarea"
        ? { ...item, label: sprintf(
            /* translators: %s: work area label. */
            __( '%s detail', 'pandatask' ),
            report.work_area_label || __( 'Work area', 'pandatask' )
          ) }
        : item,
  );
	const rows = useMemo(
		() => workBreakdownRows(report, dimension, { activityTypes, boards, sort }),
		[report, dimension, activityTypes, boards, sort],
	);
	const lastPage = Math.max(0, Math.ceil(rows.length / 25) - 1);
	const currentPage = Math.min(page, lastPage);
	const visible = rows.slice(currentPage * 25, (currentPage + 1) * 25);
	const total = Number(report.total_seconds || 0);
  const label =
    dimensions.find((item) => item.value === dimension)?.label ?? __( 'Breakdown', 'pandatask' );
	return (
		<section
			className="pandat69-work-report-breakdown"
			aria-labelledby={`${prefix}-title`}
		>
			<div className="pandat69-work-section-heading">
				<div>
					<h3 id={`${prefix}-title`}>{__( 'Where the time went', 'pandatask' )}</h3>
				</div>
				<Button
					disabled={!rows.length}
					onClick={() =>
						downloadWorkText(
							workLogCsv(workBreakdownCsvRows(rows)),
							`pandatask-${dimension}-${report.user_id}-${report.start_date}-${report.end_date}.csv`,
						)
					}
				>
					{__( 'Download breakdown', 'pandatask' )}
				</Button>
			</div>
			<div className="pandat69-work-breakdown-controls">
				<Field label={__( 'Group work by', 'pandatask' )}>
					<Select
						id={`${prefix}-dimension`}
						value={dimension}
						onChange={(event) => {
							setDimension(event.target.value);
							setPage(0);
						}}
					>
            {dimensions.map((item) => (
							<option key={item.value} value={item.value}>
								{item.label}
							</option>
						))}
					</Select>
				</Field>
				<Field label={__( 'Sort breakdown', 'pandatask' )}>
					<Select
						id={`${prefix}-sort`}
						value={sort}
						onChange={(event) => {
							setSort(event.target.value);
							setPage(0);
						}}
					>
						<option value="duration_seconds:desc">{__( 'Most time first', 'pandatask' )}</option>
						<option value="duration_seconds:asc">{__( 'Least time first', 'pandatask' )}</option>
						<option value="name:asc">{__( 'Name A–Z', 'pandatask' )}</option>
						<option value="name:desc">{__( 'Name Z–A', 'pandatask' )}</option>
					</Select>
				</Field>
			</div>
			<p className="pandat69-work-selection-note">
				{__( 'Groups, projects and task categories show allocated time. Work types and capacity exclude other task time. Work areas include all work, including residual and taskless entries. Unallocated work stays in the report total.', 'pandatask' )}
			</p>
			{visible.length ? (
				<div className="pandat69-work-table-scroll">
					<table>
						<caption>{sprintf(
							/* translators: %s: breakdown dimension label. */
							__( '%s for the selected period and filters', 'pandatask' ),
							label
						)}</caption>
						<thead>
							<tr>
								<th scope="col">{label}</th>
								<th scope="col">{__( 'Time', 'pandatask' )}</th>
								<th scope="col">{__( 'Share of total', 'pandatask' )}</th>
							</tr>
						</thead>
						<tbody>
							{visible.map((row) => {
								const share = total ? (row.duration_seconds / total) * 100 : 0;
								return (
									<tr key={row.key}>
										<th scope="row">{row.label}</th>
										<td>{formatWorkDuration(row.duration_seconds)}</td>
										<td>
											<div className="pandat69-work-report-share">
												<span
													className="pandat69-work-report-bar"
													aria-hidden="true"
												>
													<span style={{ width: `${Math.min(100, share)}%` }} />
												</span>
												<span>{share.toFixed(1)}%</span>
											</div>
										</td>
									</tr>
								);
							})}
						</tbody>
					</table>
				</div>
			) : (
				<EmptyState>
					{sprintf(
						/* translators: %s: breakdown dimension label. */
						__( 'No %s in this selection.', 'pandatask' ),
						label.toLowerCase()
					)}
				</EmptyState>
			)}
			{rows.length > 25 && (
				<div className="pandat69-work-table-pagination">
					<Button
						onClick={() => setPage(currentPage - 1)}
						disabled={currentPage === 0}
					>
						{__( 'Previous', 'pandatask' )}
					</Button>
					<span>
						{sprintf(
							/* translators: 1: current page number, 2: total number of pages. */
							__( 'Page %1$s of %2$s', 'pandatask' ),
							currentPage + 1,
							lastPage + 1
						)}
					</span>
					<Button
						onClick={() => setPage(currentPage + 1)}
						disabled={currentPage === lastPage}
					>
						{__( 'Next', 'pandatask' )}
					</Button>
				</div>
			)}
		</section>
	);
};

export default WorkReportBreakdown;
