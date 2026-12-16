import React, { useId } from "react";
import { workAreaChoices } from "../../workAreaModel.mjs";
import { getBoardLabel } from "../../workReportModel.mjs";
import {
	WORK_ENTRY_SORTS,
	workCategoryLabel,
	workProjectLabel,
	workProjectsForBoard,
} from "../../workLogExplorerModel.mjs";
import Button from '../ui/Button';
import SearchInput from '../ui/SearchInput';
import Select from '../ui/Select';
import Field from '../ui/Field';
import { __, sprintf } from '@wordpress/i18n';

const WorkLogFilters = ({
	selection,
	onChange,
	onReset,
	options = {},
	activityTypes = [],
	boards = [],
	showSort = true,
  workAreaLabel = __( 'Work area', 'pandatask' ),
  workAreasEnabled = false,
}) => {
	const prefix = useId();
	const field = (name, label, choices) => (
		<Field label={label}>
			<Select
				id={`${prefix}-${name}`}
        value={selection[name] || ""}
				onChange={(event) => onChange(name, event.target.value)}
			>
				<option value="">{__( 'All', 'pandatask' )}</option>
				{selection[name] &&
					!choices.some(
						(choice) => String(choice.value) === String(selection[name]),
					) && (
						<option value={selection[name]}>
							{sprintf(
								/* translators: %s: filter label. */
								__( 'Selected %s', 'pandatask' ),
								label.toLowerCase()
							)}
						</option>
					)}
				{choices.map((choice) => (
					<option key={choice.value} value={choice.value}>
						{choice.label}
					</option>
				))}
			</Select>
		</Field>
	);
	return (
		<div
			className="pandat69-work-filter-panel"
			role="group"
			aria-label={__( 'Filter work entries', 'pandatask' )}
		>
			<Field label={__( 'Search work', 'pandatask' )} className="pandat69-work-search">
				<SearchInput
					id={`${prefix}-search`}
					maxLength={200}
					placeholder={__( 'Titles and notes', 'pandatask' )}
					value={selection.search}
          onChange={(event) => onChange("search", event.target.value)}
				/>
			</Field>
			{field(
        "board_name",
        __( 'Group or board', 'pandatask' ),
				(options.boards || []).map((item) => ({
					value: item.id,
					label: getBoardLabel(item.id, boards),
				})),
			)}
			{field(
        "project_id",
        __( 'Project', 'pandatask' ),
				workProjectsForBoard(options.projects, selection.board_name).map(
					(item) => ({
						value: item.id,
						label: workProjectLabel(item, boards),
					}),
				),
			)}
			{field(
        "category_id",
        __( 'Task category', 'pandatask' ),
				(options.categories || []).map((item) => ({
					value: item.id,
					label: workCategoryLabel(item, boards),
				})),
			)}
      {workAreasEnabled &&
        field(
          "work_area_id",
          workAreaLabel,
          workAreaChoices(options.work_areas || [], selection.work_area_id).map(
            (area) => ({
              value: area.id,
              label: area.active
                ? area.name
                : sprintf(
                    /* translators: %s: work area name. */
                    __( '%s (archived)', 'pandatask' ),
                    area.name
                  ),
            }),
          ),
        )}
			{field(
        "activity_type",
        __( 'Work type', 'pandatask' ),
				activityTypes.map((item) => ({
					value: item.key,
          label:
            item.is_active === false
              ? sprintf(
                  /* translators: %s: work type label. */
                  __( '%s (archived)', 'pandatask' ),
                  item.label
                )
              : item.label,
				})),
			)}
      {field("capacity", __( 'Capacity', 'pandatask' ), [
        { value: "paid", label: __( 'Paid', 'pandatask' ) },
        { value: "volunteer", label: __( 'Volunteer', 'pandatask' ) },
        { value: "other", label: __( 'Other', 'pandatask' ) },
        { value: "unspecified", label: __( 'Unspecified', 'pandatask' ) },
			])}
      {field("kind", __( 'Entry kind', 'pandatask' ), [
        { value: "entry", label: __( 'Recorded work', 'pandatask' ) },
        { value: "residual", label: __( 'Other task time', 'pandatask' ) },
			])}
			{showSort && (
				<Field label={__( 'Sort entries', 'pandatask' )}>
					<Select
						id={`${prefix}-sort`}
						value={selection.sort}
            onChange={(event) => onChange("sort", event.target.value)}
					>
						{WORK_ENTRY_SORTS.map((item) => (
							<option key={item.value} value={item.value}>
								{item.label}
							</option>
						))}
					</Select>
				</Field>
			)}
			<Button onClick={onReset}>
				{__( 'Clear filters', 'pandatask' )}
			</Button>
		</div>
	);
};

export default WorkLogFilters;
