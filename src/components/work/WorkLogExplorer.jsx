import React, { useEffect, useId, useMemo, useState } from "react";
import { useConfig } from "../../context/ConfigContext";
import { useWorkMutations } from "../../hooks/useWorkLog";
import {
	useWorkLogExplorerData,
	useWorkLogRange,
} from "../../hooks/useWorkLogExplorer";
import {
	EMPTY_WORK_LOG_SELECTION,
	changeWorkLogSelection,
	validWorkLogRange,
	workSelectionParams,
} from "../../workLogExplorerModel.mjs";
import Icon from "../Icon";
import WorkEntryTimeline from "./WorkEntryTimeline";
import WorkLogFilters from "./WorkLogFilters";
import WorkLogToolbar from "./WorkLogToolbar";
import WorkReportSummary from "./WorkReportSummary";
import WorkReportView from "./WorkReportView";
import WorkSuggestionsPanel from "./WorkSuggestionsPanel";
import { collectWorkLogCsv, downloadWorkText } from "./workLogExport.mjs";
import { Tabs, useConfirm, useToast } from "../ui";
import { focusHeadingIfFocusLost } from "../../utils";
import "../../../assets/scss/components/_work-reporting.scss";
import Button from '../ui/Button';
import { __, sprintf } from '@wordpress/i18n';

const EMPTY_SELECTION = EMPTY_WORK_LOG_SELECTION;

const WorkLogExplorer = ({
	scope = null,
	range: rangeOverride = null,
  initialView = "log",
	view: viewOverride = null,
	onViewChange = null,
	selection: selectionOverride = null,
	onSelectionChange = null,
	onLogWork = null,
	onOpenTask = null,
}) => {
	const ownRange = useWorkLogRange();
	const range = rangeOverride || ownRange;
	const [ownView, setOwnView] = useState(initialView);
	const view = viewOverride || ownView;
	const setView = (next) => {
		setOwnView(next);
		onViewChange?.(next);
	};
	const [ownSelection, setOwnSelection] = useState(EMPTY_SELECTION);
	const selection = selectionOverride || ownSelection;
	const setSelection = (updater) => {
		const next = typeof updater === "function" ? updater(selection) : updater;
		setOwnSelection(next);
		onSelectionChange?.(next);
	};
  const [search, setSearch] = useState("");
	const [exportBusy, setExportBusy] = useState(false);
  const [exportError, setExportError] = useState("");
  const [deleteError, setDeleteError] = useState("");
	const askConfirm = useConfirm();
	const toast = useToast();
	const prefix = useId();
	const shared = Boolean(scope);
  const { apiClient, features } = useConfig();
  const { deleteEntry, classifyEntry } = useWorkMutations();
	useEffect(() => {
		const timer = window.setTimeout(() => setSearch(selection.search), 300);
		return () => window.clearTimeout(timer);
	}, [selection.search]);
	const filters = useMemo(
		() =>
			workSelectionParams(
				{ startDate: range.startDate, endDate: range.endDate },
				selection,
				search,
			),
		[range.startDate, range.endDate, selection, search],
	);
	const validRange = validWorkLogRange(range.startDate, range.endDate);
	const data = useWorkLogExplorerData(
		filters,
		scope,
		validRange,
    view === "log",
	);
	const { report, reportQuery, entries, entriesQuery, boards, activityTypes } =
		data;
  const workAreasEnabled =
    features?.workAreas === true && !!report?.work_area_breakdown;
  const workAreaLabel =
    report?.work_area_label || features?.workAreaLabel || __( 'Work area', 'pandatask' );
  const workAreas = report?.filter_options?.work_areas || [];
	const searching = search.trim() !== selection.search.trim();

	const exportCsv = async () => {
		setExportBusy(true);
    setExportError("");
		try {
			const parts = await collectWorkLogCsv(
				apiClient,
				data.route,
				filters,
				activityTypes,
				boards,
        workAreas,
        workAreasEnabled,
			);
			const owner = shared
        ? `${String(data.owner?.name || "member")
						.toLowerCase()
            .replace(/[^a-z0-9]+/g, "-")}-${scope.userId}-`
        : "";
			downloadWorkText(
				parts,
				`pandatask-work-${owner}${range.startDate}-${range.endDate}.csv`,
			);
		} catch (error) {
			setExportError(
        error?.message || __( 'The complete CSV export could not be prepared.', 'pandatask' ),
			);
		} finally {
			setExportBusy(false);
		}
	};

  const classify = async (entry, areaId) => {
    setDeleteError("");
    try {
      await classifyEntry.mutateAsync({ id: entry.id, workAreaId: areaId });
    } catch (error) {
      setDeleteError(error?.message || __( 'Unable to update the work area.', 'pandatask' ));
    }
  };

	const remove = async (entry) => {
		// The control that asked, to find this board for the focus fallback.
		const scope = document.activeElement;
		const confirmed = await askConfirm({
			title: sprintf(
				/* translators: %s: work entry title. */
				__( 'Delete work entry “%s”?', 'pandatask' ),
				entry.title
			),
			description: __( 'This removes the work entry from the work log. It cannot be restored.', 'pandatask' ),
			confirmLabel: __( 'Delete', 'pandatask' ),
			tone: 'danger',
		});
		if (!confirmed) return;
    setDeleteError("");
		try {
			await deleteEntry.mutateAsync({ id: entry.id });
			toast(entry.title ? sprintf(
				/* translators: %s: work entry title. */
				__( 'Deleted work entry “%s”.', 'pandatask' ),
				entry.title
			) : __( 'Deleted the work entry.', 'pandatask' ));
			focusHeadingIfFocusLost(scope);
		} catch (error) {
      setDeleteError(error?.message || __( 'The work entry could not be deleted.', 'pandatask' ));
		}
	};

	const tabPrefix = prefix.replace(/[^a-zA-Z0-9_-]/g, "");
	return (
		<div className="pandat69-work-explorer">
			<Tabs
				className="pandat69-work-view-toggle"
				ariaLabel={__( 'Work log or work report', 'pandatask' )}
				idPrefix={tabPrefix}
				value={view}
				onChange={setView}
				items={[
					{ id: "log", label: (<><Icon name="history" size={16} />{` ${__( 'Work log', 'pandatask' )}`}</>) },
					{ id: "report", label: (<><Icon name="bar-chart" size={16} />{` ${__( 'Work report', 'pandatask' )}`}</>) },
				]}
			/>
			<div
				role="tabpanel"
				id={`${tabPrefix}-${view}-panel`}
				aria-labelledby={`${tabPrefix}-${view}-tab`}
				className="pandat69-work-explorer-panel"
			>
			<WorkLogToolbar
				startDate={range.startDate}
				endDate={range.endDate}
				preset={range.preset}
				onPresetChange={range.changePreset}
				onStartDateChange={range.setStartDate}
				onEndDateChange={range.setEndDate}
				onExportCsv={exportCsv}
				onPrint={() => window.print()}
				canExport={
					validRange &&
					!searching &&
					!reportQuery.isError &&
					Boolean(report?.entry_count)
				}
				exportBusy={exportBusy}
			/>
			<WorkLogFilters
				selection={selection}
				onChange={(key, value) =>
					setSelection((current) =>
						changeWorkLogSelection(current, key, value, report?.filter_options),
					)
				}
				onReset={() => {
					setSelection(EMPTY_SELECTION);
          setSearch("");
				}}
				options={report?.filter_options}
				activityTypes={activityTypes}
				boards={boards}
        showSort={view === "log"}
        workAreasEnabled={workAreasEnabled}
        workAreaLabel={workAreaLabel}
			/>
			{exportError && (
				<div className="pandat69-error" role="alert">
					{exportError}
				</div>
			)}
			{!validRange ? (
				<div className="pandat69-error" role="alert">
					{__( 'Choose a valid start and end date. The end must be on or after the start.', 'pandatask' )}
				</div>
			) : reportQuery.isError || (shared && entriesQuery.isError) ? (
				<div className="pandat69-error" role="alert">
					{reportQuery.error?.message ||
						entriesQuery.error?.message ||
            __( 'The work report could not be loaded.', 'pandatask' )}
					<Button
						onClick={() => {
							reportQuery.refetch();
              if (view === "log") entriesQuery.refetch();
						}}
					>
						{__( 'Try again', 'pandatask' )}
					</Button>
				</div>
			) : (
				<>
					{(searching || reportQuery.isFetching) && (
						<p className="pandat69-work-refreshing" role="status">
							{__( 'Updating work selection…', 'pandatask' )}
						</p>
					)}
					{reportQuery.isLoading ? (
						<div className="pandat69-loading" role="status">
							{__( 'Calculating work report…', 'pandatask' )}
						</div>
					) : (
						report &&
            (view === "report" ? (
							<WorkReportView
								report={report}
								activityTypes={activityTypes}
								boards={boards}
							/>
						) : (
							<section
								className="pandat69-work-insights"
								aria-labelledby={`${prefix}-summary`}
							>
								<div className="pandat69-work-section-heading">
									<div>
										<h3 id={`${prefix}-summary`}>{__( 'Where the time went', 'pandatask' )}</h3>
									</div>
								</div>
                {report.duration_basis === "allocation" && (
									<p className="pandat69-work-selection-note">
										{__( 'Only time allocated to the selected group, project or category is counted below.', 'pandatask' )}
									</p>
								)}
								<WorkReportSummary
									report={report}
									activityTypes={activityTypes}
									boards={boards}
									onOpenTask={onOpenTask}
								/>
							</section>
						))
					)}
          {view === "log" && (
						<>
							{!shared && (
								<WorkSuggestionsPanel
									filters={{
										start_date: range.startDate,
										end_date: range.endDate,
										...(search.trim() ? { search: search.trim() } : {}),
									}}
								/>
							)}
							<section
								className="pandat69-work-history-panel"
								aria-labelledby={`${prefix}-history`}
							>
								<div className="pandat69-work-section-heading">
									<div>
										<h3 id={`${prefix}-history`}>{__( 'Recorded work', 'pandatask' )}</h3>
									</div>
									<small>
										{report ? sprintf(
											/* translators: 1: number of loaded work entries, 2: total number of work entries. */
											__( '%1$s loaded of %2$s', 'pandatask' ),
											entries.length,
											Number(report.entry_count)
										) : sprintf(
											/* translators: %s: number of loaded work entries. */
											__( '%s loaded', 'pandatask' ),
											entries.length
										)}
									</small>
								</div>
								{deleteError && (
									<div className="pandat69-error" role="alert">
										{deleteError}
									</div>
								)}
								{entriesQuery.isLoading ? (
									<div className="pandat69-loading" role="status">
										{__( 'Loading work…', 'pandatask' )}
									</div>
								) : entriesQuery.isError ? (
									<div className="pandat69-error" role="alert">
										{__( 'Your work entries could not be loaded.', 'pandatask' )}
										<Button
											onClick={() => entriesQuery.refetch()}
										>
											{__( 'Try again', 'pandatask' )}
										</Button>
									</div>
								) : (
									<WorkEntryTimeline
										entries={entries}
										activityTypes={activityTypes}
										boards={boards}
                    workAreas={workAreasEnabled ? workAreas : null}
                    workAreaLabel={workAreaLabel}
                    onClassify={!shared && workAreasEnabled ? classify : null}
                    isClassifying={classifyEntry.isPending}
										editable={!shared && Boolean(onLogWork)}
										onEdit={(entry) => onLogWork({ entry })}
										onDelete={remove}
										onAddDetail={(task) => onLogWork({ task })}
										isDeleting={deleteEntry.isPending}
                    groupByDate={selection.sort.startsWith("work_date:")}
										emptyText={__( 'No work entries match the selected period and filters.', 'pandatask' )}
									/>
								)}
								{entriesQuery.hasNextPage && (
									<Button
										 className="pandat69-work-load-more"
										onClick={() => entriesQuery.fetchNextPage()}
										pending={entriesQuery.isFetchingNextPage}
									>
										{entriesQuery.isFetchingNextPage
                      ? __( 'Loading…', 'pandatask' )
                      : __( 'Load more entries', 'pandatask' )}
									</Button>
								)}
							</section>
						</>
					)}
				</>
			)}
			</div>
		</div>
	);
};

export default WorkLogExplorer;
