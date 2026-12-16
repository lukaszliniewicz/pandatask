import React, { useMemo } from "react";
import {
	formatWorkDuration,
	getWorkAllocationLabel,
	getWorkEntryPresentation,
} from "../../workReportModel.mjs";
import { EmptyState } from "../ui";
import { workAreaChoices, workAreaDisplayName } from "../../workAreaModel.mjs";
import { formatLongDay } from "../../dateFormat.mjs";
import Button from '../ui/Button';
import Select from '../ui/Select';
import { __, sprintf } from '@wordpress/i18n';

const formatDay = (value) => formatLongDay(value);

const WorkEntryTimeline = ({
	entries,
	activityTypes = [],
	boards = [],
  workAreas = null,
  workAreaLabel = __( 'Work area', 'pandatask' ),
  onClassify = null,
  isClassifying = false,
	editable = false,
	onEdit,
	onDelete,
	onAddDetail,
	isDeleting = false,
  emptyTitle = __( 'No work recorded for these dates', 'pandatask' ),
  emptyText = __( 'Nothing has been recorded in the selected period.', 'pandatask' ),
	groupByDate = true,
}) => {
  const groupedEntries = useMemo(() => {
    if (!groupByDate) return entries.length ? [[null, entries]] : [];
		const groups = new Map();
    entries.forEach((entry) => {
      if (!groups.has(entry.work_date)) {
        groups.set(entry.work_date, []);
			}
      groups.get(entry.work_date).push(entry);
    });
    return Array.from(groups.entries());
  }, [entries, groupByDate]);

  if (!groupedEntries.length) {
		return (
			<EmptyState title={emptyTitle} message={emptyText} />
		);
	}

	return (
		<div className="pandat69-work-entry-groups">
      {groupedEntries.map(([date, dateEntries]) => (
        <section key={date || "sorted"} className="pandat69-work-entry-day">
          {date && (
            <h4>
              <span>{formatDay(date)}</span>
						<strong>
                {formatWorkDuration(
								dateEntries.reduce(
                    (total, entry) =>
                      total +
                      Number(
                        entry.reported_seconds ?? entry.duration_seconds ?? 0,
                      ),
                    0,
                  ),
                )}
						</strong>
            </h4>
          )}
					<ol className="pandat69-work-entry-list">
            {dateEntries.map((entry) => {
              const presentation = getWorkEntryPresentation(entry, {
								activityTypes,
								boards,
              });
							return (
								<li
                  key={entry.id}
                  className={presentation.isResidual ? "is-residual" : ""}
								>
                  <div className="pandat69-work-entry-type" aria-hidden="true">
										<span />
									</div>
									<div className="pandat69-work-entry-main">
										<div className="pandat69-work-entry-title-row">
                      <strong>{presentation.title}</strong>
											<span>
                        {formatWorkDuration(
                          entry.reported_seconds ?? entry.duration_seconds,
                        )}
											</span>
										</div>
										<div className="pandat69-work-entry-meta">
                      {!groupByDate && (
                        <span>{formatDay(entry.work_date)}</span>
                      )}
                      {entry.reported_seconds !== undefined &&
                        Number(entry.reported_seconds) !==
                          Number(entry.duration_seconds) && (
                          <span>
                            {sprintf(
                              /* translators: %s: duration of the full work entry. */
                              __( '%s in the full entry', 'pandatask' ),
                              formatWorkDuration( entry.duration_seconds )
                            )}
                          </span>
                        )}
											<span
												className={
                          presentation.isResidual ? "is-attention" : ""
												}
											>
                        {presentation.typeLabel}
											</span>
                      {entry.capacity && <span>{entry.capacity}</span>}
                      {!onClassify && workAreas && (
                        <span>
                          {sprintf(
                            /* translators: 1: work area label, 2: work area name. */
                            __( '%1$s: %2$s', 'pandatask' ),
                            workAreaLabel,
                            workAreaDisplayName( entry.work_area_id, workAreas )
                          )}
                        </span>
                      )}
                      {!presentation.isResidual &&
												entry.allocations?.length > 0 && (
													<span>
                            {entry.allocations
                              .map((allocation) =>
                                getWorkAllocationLabel(allocation, boards),
																)
                              .join(" · ")}
													</span>
                        )}
										</div>
                    {entry.notes && <p>{entry.notes}</p>}
                    {presentation.isResidual && (
											<small>
                        {__( 'Included in the declared task total but not assigned to a more specific work entry.', 'pandatask' )}
											</small>
                    )}
									</div>
                  {(editable || Boolean(onClassify)) && (
										<div className="pandat69-work-entry-actions">
                      {onClassify && workAreas && (
                        <label className="pandat69-work-entry-classification">
                          <span>{workAreaLabel}</span>
                          <Select
                            aria-label={sprintf(
                              /* translators: 1: work area label, 2: work entry title. */
                              __( '%1$s for %2$s', 'pandatask' ),
                              workAreaLabel,
                              entry.title
                            )}
                            value={entry.work_area_id || ""}
                            disabled={isClassifying}
                            onChange={(event) =>
                              onClassify(entry, event.target.value)
                            }
                          >
                            <option value="">{__( 'Unclassified', 'pandatask' )}</option>
                            {workAreaChoices(workAreas, entry.work_area_id).map(
                              (area) => (
                                <option
                                  key={area.id}
                                  value={area.id}
                                  disabled={!area.active}
                                >
                                  {area.active
                                    ? area.name
                                    : sprintf(
                                        /* translators: %s: work area name. */
                                        __( '%s (archived)', 'pandatask' ),
                                        area.name
                                      )}
                                </option>
                              ),
                            )}
                          </Select>
                        </label>
                      )}
                      {!editable ? null : presentation.isResidual ? (
												presentation.task &&
												onAddDetail && (
													<Button
														 className="pandat69-compact-control"
                            onClick={() => onAddDetail(presentation.task)}
													>
														{__( 'Add detail', 'pandatask' )}
													</Button>
												)
											) : (
												<>
													<Button
														 className="pandat69-compact-control"
                            onClick={() => onEdit?.(entry)}
													>
														{__( 'Edit', 'pandatask' )}
													</Button>
													<Button variant="danger"
														 className="pandat69-compact-control"
                            disabled={isDeleting}
                            onClick={() => onDelete?.(entry)}
													>
														{__( 'Delete', 'pandatask' )}
													</Button>
												</>
                      )}
										</div>
                  )}
								</li>
							);
            })}
					</ol>
				</section>
      ))}
		</div>
	);
};

export default WorkEntryTimeline;
