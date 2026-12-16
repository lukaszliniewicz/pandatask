import React, { useId, useState } from 'react';
import { useReports } from '../hooks/useReports';
import { useBoardWorkReport, useWorkReport } from '../hooks/useWorkLog';
import { useConfig } from '../context/ConfigContext';
import { formatDate, formatDateTime } from '../dateFormat.mjs';
import Icon from './Icon';
import { EmptyState } from './ui';
import WorkReportSummary from './work/WorkReportSummary';
import { formatWorkDuration } from '../workReportModel.mjs';
import { reportSectionCount, reportSectionTruncation } from '../taskReportModel.mjs';
import Button from './ui/Button';
import DateField from './ui/DateField';
import Select from './ui/Select';
import Field from './ui/Field';
import { __, _n, sprintf } from '@wordpress/i18n';

const formatReportDate = value => {
    if (!value) return '';
    if (/^\d{4}-\d{2}-\d{2}$/.test(value)) return formatDate(value);
    return formatDateTime(value);
};

const CollapsibleReportSection = ({ title, children, defaultExpanded = false }) => {
    const [expanded, setExpanded] = useState(defaultExpanded);
    const contentId = useId();

    return (
        <section className={`pandat69-report-section ${expanded ? 'is-expanded' : 'is-collapsed'}`}>
            <h4>
                <button
                    type="button"
                    className="pandat69-report-section-toggle"
                    onClick={() => setExpanded(open => !open)}
                    aria-expanded={expanded}
                    aria-controls={contentId}
                >
                    <span>{title}</span>
                    <Icon name={expanded ? 'chevron-down' : 'chevron-right'} />
                </button>
            </h4>
            {expanded && (
                <div id={contentId} className="pandat69-report-section-content">
                    {children}
                </div>
            )}
        </section>
    );
};

const ReportSection = ({ title, items, icon, metaPrefix, showOverdue, defaultExpanded, truncation, emptyMessage }) => (
    <CollapsibleReportSection title={title} defaultExpanded={defaultExpanded}>
        {truncation && (
            <p className="pandat69-ui-field-hint">
                {sprintf(
                    /* translators: 1: number of items shown, 2: total number of items. */
                    __( 'Showing the first %1$s of %2$s.', 'pandatask' ),
                    truncation.shown,
                    truncation.total
                )}
            </p>
        )}
        {items.length > 0 ? (
            <ul className="pandat69-report-list">
                {items.map(task => (
                    <li key={task.occurrence_id ? `occurrence-${task.occurrence_id}` : task.id}>
                        <span className="pandat69-report-item-title">{task.name}</span>
                        <div className="pandat69-report-item-meta">
                            <Icon name={icon} size={15} /> {metaPrefix}:{' '}
                            {formatReportDate(task.created_at || task.completed_at || task.deadline)}
                            {showOverdue && sprintf(
                                /* translators: %d: number of days overdue. */
                                _n( ' (%d day overdue)', ' (%d days overdue)', task.days_overdue, 'pandatask' ),
                                task.days_overdue
                            )}
                        </div>
                        {task.assigned_user_names && (
                            <div className="pandat69-report-assigned">
                                <Icon name="users" size={15} />{' '}{sprintf(
                                    /* translators: %s: names of assigned people. */
                                    __( 'Assigned to: %s', 'pandatask' ),
                                    task.assigned_user_names
                                )}
                            </div>
                        )}
                    </li>
                ))}
            </ul>
        ) : (
            <EmptyState>{emptyMessage}</EmptyState>
        )}
    </CollapsibleReportSection>
);

const TaskReportView = ({ onLogWork, onOpenTask, workLogEnabled = true }) => {
    const { boardName } = useConfig();
    const isUserBoard = boardName?.startsWith('user_');
    const [period, setPeriod] = useState('this_week');
    const [customRange, setCustomRange] = useState({ start: '', end: '' });
    const fieldPrefix = useId();

    // A custom range needs both dates, in the right order. Until then
    // there is nothing to show, so say what is missing instead of
    // leaving a blank results area (A-23).
    const missingStart = period === 'custom' && !customRange.start;
    const missingEnd = period === 'custom' && !customRange.end;
    const reversedRange =
        period === 'custom' &&
        customRange.start &&
        customRange.end &&
        customRange.end < customRange.start;
    const customRangeGuidance =
        missingStart && missingEnd
            ? __( 'Enter a start date and an end date to show this report.', 'pandatask' )
            : missingStart
              ? __( 'Enter a start date to show this report.', 'pandatask' )
              : missingEnd
                ? __( 'Enter an end date to show this report.', 'pandatask' )
                : reversedRange
                  ? __( 'The end date is before the start date. Change the dates so that the end is after the start.', 'pandatask' )
                  : null;
    const isCustomValid = !customRangeGuidance;

    const filters = { period };
    if (period === 'custom' && isCustomValid) {
        filters.start_date = customRange.start;
        filters.end_date = customRange.end;
    }

    const { data, isLoading, isError, error, refetch } = useReports(filters);
    const {
        data: personalWorkReport,
        isError: isPersonalWorkError,
        isLoading: isPersonalWorkLoading,
        refetch: refetchPersonalWork,
    } = useWorkReport(filters, {
        enabled: workLogEnabled && isUserBoard && isCustomValid,
    });
    const {
        data: boardWorkReport,
        isError: isBoardWorkError,
        isLoading: isBoardWorkLoading,
        refetch: refetchBoardWork,
    } = useBoardWorkReport(filters, {
        enabled: workLogEnabled && !isUserBoard && isCustomValid,
    });
    const workReport = isUserBoard ? personalWorkReport : boardWorkReport;
    const isWorkError = isUserBoard ? isPersonalWorkError : isBoardWorkError;
    const isWorkLoading = isUserBoard ? isPersonalWorkLoading : isBoardWorkLoading;
    const refetchWork = isUserBoard ? refetchPersonalWork : refetchBoardWork;

    const handleGenerate = () => {
        if (!isCustomValid) return;
        refetch();
        if (workLogEnabled) refetchWork();
    };

    return (
        <div className="pandat69-tab-report">
            <div className="pandat69-report-controls">
                <Field className="pandat69-report-field" label={__( 'Select period', 'pandatask' )}>
                    <Select
                        id={`${fieldPrefix}-period`}
                        value={period}
                        onChange={e => setPeriod(e.target.value)}
                    >
                        <option value="this_week">{__( 'This week', 'pandatask' )}</option>
                        <option value="last_week">{__( 'Last week', 'pandatask' )}</option>
                        <option value="last_7_days">{__( 'Last 7 days', 'pandatask' )}</option>
                        <option value="this_month">{__( 'This month', 'pandatask' )}</option>
                        <option value="last_month">{__( 'Last month', 'pandatask' )}</option>
                        <option value="last_30_days">{__( 'Last 30 days', 'pandatask' )}</option>
                        <option value="custom">{__( 'Custom date range', 'pandatask' )}</option>
                    </Select>
                </Field>

                {period === 'custom' && (
                    <div className="pandat69-report-custom-dates">
                        <Field
                            className="pandat69-report-field"
                            label={__( 'From', 'pandatask' )}
                            error={missingStart ? __( 'Enter a start date.', 'pandatask' ) : undefined}
                        >
                            <DateField
                                id={`${fieldPrefix}-start`}
                                value={customRange.start}
                                onChange={e =>
                                    setCustomRange(prev => ({
                                        ...prev,
                                        start: e.target.value,
                                    }))
                                }
                            />
                        </Field>
                        <Field
                            className="pandat69-report-field"
                            label={__( 'To', 'pandatask' )}
                            error={
                                missingEnd
                                    ? __( 'Enter an end date.', 'pandatask' )
                                    : reversedRange
                                      ? __( 'The end date is before the start date.', 'pandatask' )
                                      : undefined
                            }
                        >
                            <DateField
                                id={`${fieldPrefix}-end`}
                                value={customRange.end}
                                onChange={e =>
                                    setCustomRange(prev => ({
                                        ...prev,
                                        end: e.target.value,
                                    }))
                                }
                            />
                        </Field>
                    </div>
                )}

                <div className="pandat69-report-actions">
                    <Button variant="primary"
                         className="pandat69-generate-report-btn"
                        onClick={handleGenerate}
                        pending={isLoading}
                        disabled={!isCustomValid}
                    >
                        <Icon name="bar-chart" />
                        {__( 'Show report', 'pandatask' )}
                    </Button>
                </div>
            </div>

            <div className="pandat69-report-results">
                {isError && (
                    <div className="pandat69-error" role="alert">
                        {__( 'Error:', 'pandatask' )}{' '}{error.message}
                    </div>
                )}

                {isLoading && (
                    <div className="pandat69-loading" role="status">
                        {__( 'Loading report…', 'pandatask' )}
                    </div>
                )}

                {!isLoading && customRangeGuidance && (
                    <EmptyState>{customRangeGuidance}</EmptyState>
                )}

                {!isLoading && data && (
                    <>
                        <ReportSection
                            title={sprintf(
                                /* translators: %d: number of tasks added. */
                                __( 'Tasks added (%d)', 'pandatask' ),
                                reportSectionCount(data, 'tasks_added')
                            )}
                            items={data.tasks_added}
                            truncation={reportSectionTruncation(data, 'tasks_added')}
                            icon="circle-plus"
                            metaPrefix={__( 'Added', 'pandatask' )}
                            emptyMessage={__( 'No tasks were added in this period. Change the period to see tasks from another time.', 'pandatask' )}
                            defaultExpanded
                        />
                        <ReportSection
                            title={sprintf(
                                /* translators: %d: number of tasks completed. */
                                __( 'Tasks completed (%d)', 'pandatask' ),
                                reportSectionCount(data, 'tasks_completed')
                            )}
                            items={data.tasks_completed}
                            truncation={reportSectionTruncation(data, 'tasks_completed')}
                            icon="circle-check"
                            metaPrefix={__( 'Completed', 'pandatask' )}
                            emptyMessage={__( 'No tasks were completed in this period. Change the period to see completions from another time.', 'pandatask' )}
                        />
                        <ReportSection
                            title={sprintf(
                                /* translators: %d: number of missed deadlines. */
                                __( 'Missed deadlines (%d)', 'pandatask' ),
                                reportSectionCount(data, 'missed_deadlines')
                            )}
                            items={data.missed_deadlines}
                            truncation={reportSectionTruncation(data, 'missed_deadlines')}
                            icon="calendar"
                            metaPrefix={__( 'Deadline', 'pandatask' )}
                            emptyMessage={__( 'No deadlines were missed in this period.', 'pandatask' )}
                            showOverdue={true}
                        />

                        {workLogEnabled && isWorkLoading && (
                            <div className="pandat69-loading" role="status">
                                {__( 'Loading recorded work…', 'pandatask' )}
                            </div>
                        )}
                        {workLogEnabled && isWorkError && (
                            <div className="pandat69-error" role="alert">
                                {__( 'The work section of this report could not be loaded.', 'pandatask' )}
                            </div>
                        )}
                        {workLogEnabled && workReport && (
                            <CollapsibleReportSection
                                title={sprintf(
                                    /* translators: %s: total work duration. */
                                    __( 'Work recorded (%s)', 'pandatask' ),
                                    formatWorkDuration(workReport.total_seconds)
                                )}
                            >
                                <div className="pandat69-report-work-header">
                                    <p>
                                        {isUserBoard
                                            ? __( 'A compact view of recorded time, its context, and anything that still needs attention.', 'pandatask' )
                                            : __( 'Only work explicitly allocated to this board is included.', 'pandatask' )}
                                    </p>
                                    {onLogWork && (
                                        <Button variant="primary"
                                             className="pandat69-compact-control"
                                            onClick={() => onLogWork()}
                                        >
                                            <Icon name="clock" size={16} />{' '}{__( 'Log work', 'pandatask' )}
                                        </Button>
                                    )}
                                </div>
                                <WorkReportSummary
                                    report={workReport}
                                    isUserBoard={isUserBoard}
                                    compact
                                    onOpenTask={onOpenTask}
                                />
                            </CollapsibleReportSection>
                        )}

                        <CollapsibleReportSection title={__( 'Current open tasks per person', 'pandatask' )}>
                            {data.tasks_per_person.length > 0 ? (
                                <ul className="pandat69-report-list">
                                    {data.tasks_per_person.map(person => (
                                        <li key={person.id || person.user_id || person.display_name}>
                                            <strong>{person.display_name}:</strong> {sprintf(
                                                /* translators: %d: number of open tasks. */
                                                _n( '%d task', '%d tasks', person.task_count, 'pandatask' ),
                                                person.task_count
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            ) : (
                                <EmptyState>{__( 'No users have open tasks on this board.', 'pandatask' )}</EmptyState>
                            )}
                        </CollapsibleReportSection>
                    </>
                )}

                {!isLoading && !data && !isError && !customRangeGuidance && (
                    <EmptyState>
                        {__( 'There is no report to show for this period. Change the period and try again.', 'pandatask' )}
                    </EmptyState>
                )}
            </div>
        </div>
    );
};

export default TaskReportView;
