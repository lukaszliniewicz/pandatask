import React, { useState } from 'react';
import MonthCalendar from './MonthCalendar';
import { DateNavigator } from './ui';
import Button from './ui/Button';
import { addMonths } from '../dateModel.mjs';
import { formatMonthHeading, formatMonthHeadingShort } from '../dateFormat.mjs';
import { __ } from '@wordpress/i18n';

const CalendarView = ({ tasks, onTaskAction, hasActiveFilters = false, isError = false, error = null, onRetry }) => {
    const [currentDate, setCurrentDate] = useState(new Date());

    const displayDate = formatMonthHeading(currentDate);

    const handlePrev = () => {
        setCurrentDate(addMonths(currentDate, -1));
    };

    const handleNext = () => {
        setCurrentDate(addMonths(currentDate, 1));
    };

    return (
        <div className="pandat69-view-container pandat69-calendar-view active">
            <DateNavigator
                label={displayDate}
                compactLabel={formatMonthHeadingShort(currentDate)}
                previousAriaLabel={__( 'Previous month', 'pandatask' )}
                nextAriaLabel={__( 'Next month', 'pandatask' )}
                onPrevious={handlePrev}
                onNext={handleNext}
                onToday={() => setCurrentDate(new Date())}
                onJump={(date) => setCurrentDate(date)}
                jumpValue={`${currentDate.getFullYear()}-${String(currentDate.getMonth() + 1).padStart(2, '0')}-${String(currentDate.getDate()).padStart(2, '0')}`}
                jumpLabel={__( 'Choose month', 'pandatask' )}
            />
            {isError ? (
                <div className="pandat69-error" role="alert">
                    {__( 'Tasks could not be loaded.', 'pandatask' )}{error?.message ? ` ${error.message}` : ''}{' '}
                    {onRetry && <Button onClick={() => void onRetry()}>{__( 'Retry', 'pandatask' )}</Button>}
                </div>
            ) : (
                <div className="pandat69-month-task-container-tasks">
                    <MonthCalendar
                        tasks={tasks || []}
                        currentDate={currentDate}
                        onTaskClick={(task) => onTaskAction('view', task)}
                        hasActiveFilters={hasActiveFilters}
                    />
                </div>
            )}
        </div>
    );
};

export default CalendarView;
