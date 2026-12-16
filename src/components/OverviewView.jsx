import React, { useState } from 'react';
import TimelineCalendar from './TimelineCalendar';
import MonthCalendar from './MonthCalendar';
import { parseDate } from '../utils';
import { addMonths } from '../dateModel.mjs';
import {
    addCalendarDays,
    formatDate,
    formatDayMonth,
    formatIsoDate,
    formatMonthHeading,
    formatMonthHeadingShort,
    startOfWeek,
} from '../dateFormat.mjs';
import { useTasks } from '../hooks/useTasks';
import { SegmentedControl } from './ui';
import Button from './ui/Button';
import { DateNavigator } from './ui';
import { __ } from '@wordpress/i18n';

const OverviewView = ({ onTaskAction }) => {
    const [period, setPeriod] = useState('week'); // 'week' or 'month'
    const [currentDate, setCurrentDate] = useState(new Date());
    
    // Fetch only tasks overlapping the visible period: the current week, or
    // the six-week grid behind the month calendar. Boundaries are site
    // calendar dates, then converted to local dates for the local grids below.
    const weekStartInstant = startOfWeek(currentDate);
    const currentWeekStart = parseDate(formatIsoDate(weekStartInstant));
    const currentWeekEnd = parseDate(formatIsoDate(addCalendarDays(weekStartInstant, 6)));
    const localCalendar = { timeZone: null };

    const monthStartInstant = startOfWeek(new Date(currentDate.getFullYear(), currentDate.getMonth(), 1, 12));
    const visibleFrom = period === 'week' ? formatIsoDate(weekStartInstant) : formatIsoDate(monthStartInstant);
    const visibleTo = period === 'week'
        ? formatIsoDate(addCalendarDays(weekStartInstant, 6))
        : formatIsoDate(addCalendarDays(monthStartInstant, 41));

    const { data: tasks, isLoading, isError, refetch } = useTasks({
        archived: false,
        overlapFrom: visibleFrom,
        overlapTo: visibleTo,
    });

    const displayString = period === 'week'
        ? `${formatDate(currentWeekStart, localCalendar)} - ${formatDate(currentWeekEnd, localCalendar)}`
        : formatMonthHeading(currentDate);
    const compactDisplayString = period === 'week'
        ? (currentWeekStart.getMonth() === currentWeekEnd.getMonth()
            ? `${currentWeekStart.getDate()}–${formatDayMonth(currentWeekEnd, localCalendar)}`
            : `${formatDayMonth(currentWeekStart, localCalendar)} – ${formatDate(currentWeekEnd, localCalendar)}`)
        : formatMonthHeadingShort(currentDate);

    const handlePrev = () => {
        if (period === 'week') {
            const newDate = new Date(currentDate);
            newDate.setDate(newDate.getDate() - 7);
            setCurrentDate(newDate);
        } else {
            setCurrentDate(addMonths(currentDate, -1));
        }
    };

    const handleNext = () => {
        if (period === 'week') {
            const newDate = new Date(currentDate);
            newDate.setDate(newDate.getDate() + 7);
            setCurrentDate(newDate);
        } else {
            setCurrentDate(addMonths(currentDate, 1));
        }
    };

    if (isLoading) return <div className="pandat69-loading">{__( 'Loading overview…', 'pandatask' )}</div>;

    if (isError) return (
        <div className="pandat69-error" role="alert">
            {__( 'Tasks could not be loaded.', 'pandatask' )}{' '}<Button onClick={() => void refetch()}>{__( 'Retry', 'pandatask' )}</Button>
        </div>
    );

    const visibleTasks = tasks || [];

    return (
        <div className="pandat69-tab-overview">
            <div className="pandat69-overview-controls" style={{ marginBottom: '15px' }}>
                <SegmentedControl
                    ariaLabel={__( 'Overview period', 'pandatask' )}
                    value={period}
                    onChange={setPeriod}
                    options={[
                        { value: 'week', label: __( 'Week', 'pandatask' ) },
                        { value: 'month', label: __( 'Month', 'pandatask' ) },
                    ]}
                />
            </div>

            <DateNavigator
                label={displayString}
                compactLabel={compactDisplayString}
                previousAriaLabel={period === 'week' ? __( 'Previous week', 'pandatask' ) : __( 'Previous month', 'pandatask' )}
                nextAriaLabel={period === 'week' ? __( 'Next week', 'pandatask' ) : __( 'Next month', 'pandatask' )}
                onPrevious={handlePrev}
                onNext={handleNext}
                onToday={() => setCurrentDate(new Date())}
                onJump={(date) => setCurrentDate(date)}
                jumpValue={formatIsoDate(currentDate)}
                jumpLabel={__( 'Choose date', 'pandatask' )}
            />

            <div className="pandat69-overview-content" style={{ marginTop: '20px' }}>
                {period === 'week' ? (
                    <TimelineCalendar 
                        tasks={visibleTasks} 
                        startDate={currentWeekStart} 
                        endDate={currentWeekEnd} 
                        onTaskClick={(task) => onTaskAction('view', task)}
                    />
                ) : (
                    <MonthCalendar 
                        tasks={visibleTasks} 
                        currentDate={currentDate} 
                        onTaskClick={(task) => onTaskAction('view', task)}
                    />
                )}
            </div>
        </div>
    );
};

export default OverviewView;
