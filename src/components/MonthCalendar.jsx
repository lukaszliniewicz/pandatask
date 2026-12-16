import React, { useMemo, useRef, useState } from 'react';
import { formatDate, parseDate } from '../utils';
import {
	formatDate as formatTaskDate,
	formatIsoDate,
	formatLongDay,
	formatWeekdayShort,
	getCalendarDate,
	getDateSettings,
} from '../dateFormat.mjs';
import { EmptyState, Popover } from './ui';
import Icon from './Icon';
import { __, _n, sprintf } from '@wordpress/i18n';

const taskRangeLabel = ( task ) => {
	const start = task.start_date || task.deadline;
	const end = task.deadline || task.start_date;
	if ( ! start ) return '';
	if ( ! end || start === end ) return formatTaskDate( start, { timeZone: null } );
	return sprintf(
		/* translators: 1: start date, 2: end date. */
		__( '%1$s to %2$s', 'pandatask' ),
		formatTaskDate( start, { timeZone: null } ),
		formatTaskDate( end, { timeZone: null } )
	);
};

const dayAriaLabel = ( day, taskCount ) => {
	const date = formatLongDay( day.date, { timeZone: null } );
	if ( taskCount === 0 ) {
		return sprintf(
			/* translators: %s: formatted date. */
			__( '%s, no tasks', 'pandatask' ),
			date
		);
	}
	return sprintf(
		/* translators: 1: formatted date, 2: number of tasks. */
		_n( '%1$s, %2$d task', '%1$s, %2$d tasks', taskCount, 'pandatask' ),
		date,
		taskCount
	);
};

const MonthCalendar = ( { tasks, currentDate, onTaskClick, hasActiveFilters = false } ) => {
	const { startOfWeek: weekStartDay } = getDateSettings();
	const calendarDate = getCalendarDate( currentDate );
	const year = calendarDate?.year ?? currentDate.getFullYear();
	const month = calendarDate ? calendarDate.month - 1 : currentDate.getMonth();
	const todayIso = formatIsoDate( new Date() );
	// 1 January 2023 was a Sunday, so this walks the weekdays in order
	// through the shared (L-03) formatter instead of a fixed label list.
	const weekdayLabels = Array.from(
		{ length: 7 },
		( _, i ) => formatWeekdayShort( new Date( 2023, 0, 1 + ( ( weekStartDay + i ) % 7 ) ), { timeZone: null } )
	);

	const [ openDayIndex, setOpenDayIndex ] = useState( null );
	const dayRefs = useRef( [] );
	const popoverAnchorRef = useRef( null );

	const { days, taskSpans, tasksByDay, maxTasksPerDay } = useMemo( () => {
		const firstDayOfMonth = new Date( year, month, 1 );
		// Get the first day of the calendar grid on the site start of week.
		const firstWeekday = new Date( Date.UTC( year, month, 1 ) ).getUTCDay();
		const firstDayOfGrid = new Date( firstDayOfMonth );
		firstDayOfGrid.setDate( firstDayOfGrid.getDate() - ( ( firstWeekday - weekStartDay + 7 ) % 7 ) );

		// Grid covers 42 days (6 weeks)
		const lastDayOfGrid = new Date( firstDayOfGrid );
		lastDayOfGrid.setDate( lastDayOfGrid.getDate() + 41 );

		const daysArr = [];
		const dateToPosition = new Map();
		let curr = new Date( firstDayOfGrid );
		let pos = 0;

		while ( curr <= lastDayOfGrid ) {
			const dateStr = formatDate( curr );
			daysArr.push( {
				date: new Date( curr ),
				dateStr,
				dayNumber: curr.getDate(),
				isCurrentMonth: curr.getMonth() === month,
				isToday: dateStr === todayIso,
				index: pos
			} );
			dateToPosition.set( dateStr, pos );
			curr.setDate( curr.getDate() + 1 );
			pos++;
		}

		// Calculate Task Spans
		const spans = [];
		// Sort tasks: start date, then length (desc)
		const visibleTasks = tasks.filter( ( t ) => t.start_date || t.deadline );
		visibleTasks.sort( ( a, b ) => {
			const startA = a.start_date ? parseDate( a.start_date ) : parseDate( a.deadline );
			const startB = b.start_date ? parseDate( b.start_date ) : parseDate( b.deadline );
			if ( startA.getTime() !== startB.getTime() ) return startA - startB;

			const endA = a.deadline ? parseDate( a.deadline ) : startA;
			const endB = b.deadline ? parseDate( b.deadline ) : startB;
			return ( endB - startB ) - ( endA - startA ); // Longer first
		} );

		const rowOccupancy = new Map(); // "row-pos" -> taskId

		visibleTasks.forEach( ( task ) => {
			let start = task.start_date ? parseDate( task.start_date ) : null;
			let end = task.deadline ? parseDate( task.deadline ) : null;
			if ( ! start && ! end ) return;
			if ( ! start ) start = end;
			if ( ! end ) end = start;

			// Clamp to grid
			if ( end < firstDayOfGrid || start > lastDayOfGrid ) return;
			const visibleStart = start < firstDayOfGrid ? firstDayOfGrid : start;
			const visibleEnd = end > lastDayOfGrid ? lastDayOfGrid : end;

			const startPos = dateToPosition.get( formatDate( visibleStart ) );
			const endPos = dateToPosition.get( formatDate( visibleEnd ) );

			if ( startPos === undefined || endPos === undefined ) return;

			let row = 0;
			let rowFound = false;
			while ( ! rowFound ) {
				rowFound = true;
				for ( let p = startPos; p <= endPos; p++ ) {
					if ( rowOccupancy.has( `${ row }-${ p }` ) ) {
						rowFound = false;
						break;
					}
				}
				if ( ! rowFound ) row++;
			}

			for ( let p = startPos; p <= endPos; p++ ) {
				rowOccupancy.set( `${ row }-${ p }`, task.id );
			}

			spans.push( { task, startPos, endPos, row } );
		} );

		// One pass over the spans: tasks per day for the cells, and the
		// deepest row touched by any day for the cell height.
		const byDay = new Map();
		const dayCounts = new Map();
		spans.forEach( ( span ) => {
			for ( let p = span.startPos; p <= span.endPos; p++ ) {
				if ( ! byDay.has( p ) ) byDay.set( p, [] );
				byDay.get( p ).push( span );
				dayCounts.set( p, Math.max( dayCounts.get( p ) || 0, span.row + 1 ) );
			}
		} );
		const maxRows = Math.max( ...Array.from( dayCounts.values() ), 0 );

		return { days: daysArr, taskSpans: spans, tasksByDay: byDay, maxTasksPerDay: maxRows };
	}, [ tasks, year, month, weekStartDay, todayIso ] );

	const cellHeight = Math.max( 120, 80 + ( maxTasksPerDay * 25 ) );
	const openDay = openDayIndex !== null ? days[ openDayIndex ] : null;
	const openDayTasks = openDay ? ( tasksByDay.get( openDayIndex ) || [] ) : [];
	if ( openDay ) {
		popoverAnchorRef.current = dayRefs.current[ openDayIndex ] || null;
	}

	// One tab stop per day with tasks, not one per task segment: the bars
	// are mouse-only visuals, arrow keys move between days, and Enter or
	// Space opens the day popover listing the tasks as buttons.
	const focusDay = ( index ) => {
		const target = Math.max( 0, Math.min( days.length - 1, index ) );
		dayRefs.current[ target ]?.focus();
	};

	const handleDayKeyDown = ( event, idx ) => {
		switch ( event.key ) {
			case 'ArrowRight':
				event.preventDefault();
				focusDay( idx + 1 );
				break;
			case 'ArrowLeft':
				event.preventDefault();
				focusDay( idx - 1 );
				break;
			case 'ArrowDown':
				event.preventDefault();
				focusDay( idx + 7 );
				break;
			case 'ArrowUp':
				event.preventDefault();
				focusDay( idx - 7 );
				break;
			case 'Home':
				event.preventDefault();
				focusDay( idx - ( idx % 7 ) );
				break;
			case 'End':
				event.preventDefault();
				focusDay( idx + ( 6 - ( idx % 7 ) ) );
				break;
			case 'Enter':
			case ' ':
				if ( tasksByDay.get( idx )?.length ) {
					event.preventDefault();
					setOpenDayIndex( idx );
				}
				break;
			default:
				break;
		}
	};

	return (
		<div className="pandat69-month-calendar-view">
			<div className="pandat69-month-calendar-header">
				{ weekdayLabels.map( ( d, i ) => (
					<div key={ `${ weekStartDay }-${ i }` } className="pandat69-month-day-header">{ d }</div>
				) ) }
			</div>
			<div className="pandat69-month-calendar-body">
				{ taskSpans.length === 0 && (
					<EmptyState
						title={__( 'No tasks this month', 'pandatask' )}
						message={ hasActiveFilters
							? __( 'Tasks appear here when they have a start date or a deadline. Filters may hide some tasks.', 'pandatask' )
							: __( 'Tasks appear here when they have a start date or a deadline.', 'pandatask' ) }
					/>
				) }
				<div className="pandat69-month-grid-container">
						{ days.map( ( day, idx ) => {
							const weekIndex = Math.floor( idx / 7 );
							const dayIndex = idx % 7;
							const cellTasks = tasksByDay.get( idx ) || [];

							return (
								<div
									key={ day.dateStr }
									ref={ ( element ) => { dayRefs.current[ idx ] = element; } }
									role="button"
									tabIndex={ cellTasks.length ? 0 : -1 }
									aria-label={ dayAriaLabel( day, cellTasks.length ) }
									aria-haspopup={ cellTasks.length ? 'dialog' : undefined }
									aria-expanded={ cellTasks.length ? openDayIndex === idx : undefined }
									className={ `pandat69-month-day-cell ${ ! day.isCurrentMonth ? 'pandat69-other-month' : '' } ${ day.isToday ? 'pandat69-today' : '' }` }
									style={ {
										gridRow: weekIndex + 1,
										gridColumn: dayIndex + 1,
										minHeight: `${ cellHeight }px`
									} }
									onKeyDown={ ( event ) => handleDayKeyDown( event, idx ) }
									onClick={ () => { if ( cellTasks.length ) setOpenDayIndex( idx ); } }
								>
									<div className="pandat69-month-day-number">{ day.dayNumber }</div>
									{ cellTasks.map( ( span ) => {
										const isStart = span.startPos === idx;
										const isEnd = span.endPos === idx;

										const style = {
											marginTop: `${ 35 + ( span.row * 25 ) }px`,
											marginLeft: isStart ? '0' : '-10px',
											marginRight: isEnd ? '0' : '-10px',
											borderRadius: `${ isStart ? '4px' : '0' } ${ isEnd ? '4px' : '0' } ${ isEnd ? '4px' : '0' } ${ isStart ? '4px' : '0' }`
										};

										return (
											<span
												key={ `${ span.task.id }-${ day.dateStr }` }
												className={ `pandat69-month-task-bar pandat69-status-${ span.task.status }` }
												style={ style }
												title={ span.task.name }
												aria-hidden="true"
												onClick={ ( e ) => { e.stopPropagation(); setOpenDayIndex( null ); onTaskClick( span.task ); } }
											>
												{ isStart && (
													<span className="pandat69-task-name">
														{ span.task.is_recurring == 1 && <Icon name="refresh" size={ 13 } /> }
														{ span.task.name }
													</span>
												) }
											</span>
										);
									} ) }
								</div>
							);
						} ) }
					</div>
			</div>
			{ openDay && openDayTasks.length > 0 && (
				<Popover
					anchorRef={ popoverAnchorRef }
					onClose={ () => setOpenDayIndex( null ) }
					label={ sprintf(
						/* translators: %s: formatted date. */
						__( 'Tasks on %s', 'pandatask' ),
						formatLongDay( openDay.date, { timeZone: null } )
					) }
				>
					<div className="pandat69-month-day-popover">
						<p className="pandat69-month-day-popover-title">{ formatLongDay( openDay.date, { timeZone: null } ) }</p>
						{ openDayTasks.map( ( span ) => (
							<button
								type="button"
								key={ span.task.id }
								className="pandat69-month-day-task"
								onClick={ () => { setOpenDayIndex( null ); onTaskClick( span.task ); } }
							>
								<span className="pandat69-month-day-task-name">{ span.task.name }</span>
								<span className="pandat69-month-day-task-dates">{ taskRangeLabel( span.task ) }</span>
							</button>
						) ) }
					</div>
				</Popover>
			) }
		</div>
	);
};

export default MonthCalendar;
