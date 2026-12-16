import React, { useMemo } from 'react';
import { parseDate } from '../utils';
import { startOfDay } from '../dateModel.mjs';
import { formatDate as formatTaskDate, formatDayMonth, formatIsoDate, formatShortDay, formatWeekdayShort } from '../dateFormat.mjs';
import { EmptyState } from './ui';
import Icon from './Icon';
import { __, sprintf } from '@wordpress/i18n';

const TimelineCalendar = ({ tasks, startDate, endDate, onTaskClick }) => {
    const { days, taskRows, gridHeight } = useMemo(() => {
        const start = startOfDay(startDate);
        const end = startOfDay(endDate);
        const dayList = [];
        let curr = new Date(start);
        while (curr <= end) {
            dayList.push(new Date(curr));
            curr.setDate(curr.getDate() + 1);
        }

        const totalDays = dayList.length;
        const dayWidth = 100 / totalDays;

        // Task distribution
        const rows = [];
        // Sort
        const sortedTasks = Array.from(tasks).sort((a, b) => {
            const startA = a.start_date ? parseDate(a.start_date) : parseDate(a.deadline);
            const startB = b.start_date ? parseDate(b.start_date) : parseDate(b.deadline);
            if (!startA || !startB) return 0;
            if (startA.getTime() === startB.getTime()) {
                const endA = a.deadline ? parseDate(a.deadline) : startA;
                const endB = b.deadline ? parseDate(b.deadline) : startB;
                return (endB - endA); // Longer first
            }
            return startA - startB;
        });

        sortedTasks.forEach(task => {
            let tStart = task.start_date ? parseDate(task.start_date) : null;
            let tEnd = task.deadline ? parseDate(task.deadline) : null;
            if (!tStart && !tEnd) return;
            if (!tStart) tStart = tEnd;
            if (!tEnd) tEnd = tStart;

            if (tEnd < start || tStart > end) return;

            const visStart = tStart < start ? start : tStart;
            const visEnd = tEnd > end ? end : tEnd;

            // Difference in days
            const diffTimeStart = Math.abs(visStart - start);
            const startIndex = Math.floor(diffTimeStart / (1000 * 60 * 60 * 24));

            const diffTimeDur = Math.abs(visEnd - visStart);
            const duration = Math.floor(diffTimeDur / (1000 * 60 * 60 * 24)) + 1;

            const leftOffset = startIndex * dayWidth;
            const width = Math.max(duration * dayWidth, dayWidth * 0.1);

            const taskInfo = { task, startIndex, duration, leftOffset, width };

            // Find row
            let placed = false;
            for (let i = 0; i < rows.length; i++) {
                let overlap = false;
                for (const existing of rows[i]) {
                    const existEnd = existing.startIndex + existing.duration;
                    const thisEnd = startIndex + duration;
                    if (!(startIndex >= existEnd || thisEnd <= existing.startIndex)) {
                        overlap = true;
                        break;
                    }
                }
                if (!overlap) {
                    rows[i].push(taskInfo);
                    placed = true;
                    break;
                }
            }
            if (!placed) rows.push([taskInfo]);
        });

        const height = Math.max(400, 50 + (rows.length * 40));

        return { days: dayList, taskRows: rows, gridHeight: height };
    }, [tasks, startDate, endDate]);

    const todayIso = formatIsoDate(new Date(), { timeZone: null });
    const isToday = (day) => formatIsoDate(day, { timeZone: null }) === todayIso;
    // Header and body share this one column template: the header is a grid
    // with these fractions and the body cells sit at the same percentages,
    // so the headings stay over their columns at every container width
    // instead of the header overflowing past a minimum width.
    const columnTemplate = `repeat(${days.length}, minmax(0, 1fr))`;
    const visibleTaskCount = taskRows.reduce((count, row) => count + row.length, 0);

    return (
        <div className="pandat69-calendar-view">
            <div className="pandat69-calendar-header" role="row" style={{ gridTemplateColumns: columnTemplate }}>
                {days.map((day) => {
                    // Grid days are browser-local calendar dates. The
                    // month fragment is the part of the en-GB day-month
                    // label after the day number; narrow boards hide it
                    // (see _calendar.scss) while the accessible name
                    // below stays the full date.
                    const dayMonth = formatDayMonth(day, { timeZone: null });
                    const monthPart = dayMonth.slice(String(day.getDate()).length);
                    return (
                        <div
                            key={day.toISOString()}
                            role="columnheader"
                            aria-label={formatShortDay(day, { timeZone: null })}
                            className={`pandat69-calendar-day-column${isToday(day) ? ' pandat69-today' : ''}`}
                        >
                            <span className="pandat69-calendar-day-weekday">{formatWeekdayShort(day, { timeZone: null })}</span>{' '}
                            <span className="pandat69-calendar-day-date">{day.getDate()}<span className="pandat69-calendar-day-month">{monthPart}</span></span>
                        </div>
                    );
                })}
            </div>
            <div className="pandat69-calendar-body">
                {visibleTaskCount === 0 ? (
                    <EmptyState
                        title={__( 'No tasks this week', 'pandatask' )}
                        message={__( 'Tasks appear here when they have a start date or a deadline.', 'pandatask' )}
                    />
                ) : (
                    <div className="pandat69-calendar-grid" style={{ height: `${gridHeight}px`, position: 'relative' }}>
                        {days.map((day, i) => (
                            <div
                                key={day.toISOString()}
                                className={`pandat69-calendar-day-cell${isToday(day) ? ' pandat69-today' : ''}`}
                                style={{ left: `${i * (100/days.length)}%`, width: `${100/days.length}%`, height: '100%' }}
                            />
                        ))}

                        {taskRows.map((row, rowIndex) => (
                            row.map((tInfo) => (
                                <button
                                    type="button"
                                    key={tInfo.task.id}
                                    className={`pandat69-improved-task-bar pandat69-status-${tInfo.task.status}`}
                                    style={{
                                        left: `${tInfo.leftOffset}%`,
                                        width: `${tInfo.width}%`,
                                        top: `${40 + (rowIndex * 40)}px`
                                    }}
                                    title={tInfo.task.name}
                                    aria-label={(() => {
                                        const rangeStart = tInfo.task.start_date || tInfo.task.deadline;
                                        const rangeEnd = tInfo.task.deadline || tInfo.task.start_date;
                                        if (!rangeStart || rangeStart === rangeEnd) return sprintf(
                                            /* translators: 1: task name, 2: date. */
                                            __( '%1$s, %2$s', 'pandatask' ),
                                            tInfo.task.name,
                                            formatTaskDate(rangeStart, { timeZone: null })
                                        );
                                        return sprintf(
                                            /* translators: 1: task name, 2: start date, 3: end date. */
                                            __( '%1$s, %2$s to %3$s', 'pandatask' ),
                                            tInfo.task.name,
                                            formatTaskDate(rangeStart, { timeZone: null }),
                                            formatTaskDate(rangeEnd, { timeZone: null })
                                        );
                                    })()}
                                    onClick={(e) => { e.stopPropagation(); onTaskClick(tInfo.task); }}
                                >
                                    <span className="pandat69-task-bar-text">
                                        {tInfo.task.is_recurring == 1 && <Icon name="refresh" size={13} />}
                                        {tInfo.task.name}
                                    </span>
                                </button>
                            ))
                        ))}
                    </div>
                )}
            </div>
        </div>
    );
};

export default TimelineCalendar;
