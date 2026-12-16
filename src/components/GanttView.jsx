import React, { useEffect, useId, useRef, useState } from 'react';
import GanttLegend from './gantt/GanttLegend';
import GanttSummary from './gantt/GanttSummary';
import GanttTimeline from './gantt/GanttTimeline';
import GanttToolbar from './gantt/GanttToolbar';
import GanttUnscheduled from './gantt/GanttUnscheduled';
import {
    GANTT_HEADER_HEIGHT,
    GANTT_LABEL_WIDTH,
    GANTT_ROW_HEIGHT
} from './gantt/ganttViewConfig';
import { useGanttViewModel } from './gantt/useGanttViewModel';
import { EmptyState } from './ui';
import { __ } from '@wordpress/i18n';

const GanttView = ({ tasks, onTaskAction }) => {
    const [zoom, setZoom] = useState('month');
    const [showCompleted, setShowCompleted] = useState(false);
    const [collapsedIds, setCollapsedIds] = useState(new Set());
    const [isViewportExpanded, setIsViewportExpanded] = useState(false);
    const rootRef = useRef(null);
    const expandToggleRef = useRef(null);
    const shouldRestoreExpandFocus = useRef(false);
    const scrollRef = useRef(null);
    const didCentreVertically = useRef(false);
    const centredWindowSignature = useRef(null);
    const dependencyMarkerId = `pandat69-gantt-arrow-${useId().replace(/[^a-z0-9_-]/gi, '')}`;
    const view = useGanttViewModel(tasks, showCompleted, collapsedIds, zoom);

    useEffect(() => {
        if (!isViewportExpanded) return undefined;

        document.body.classList.add('pandat69-gantt-viewport-open');
        const handleKeyDown = (event) => {
            if (event.key !== 'Escape' || event.defaultPrevented) return;
            // Escape belongs to the innermost layer first: a dialog, then
            // an open popover or menu. Only a further Escape, with
            // nothing open, leaves expanded mode.
            if (
                document.querySelector('.pandat69-react-modal[open]') ||
                document.querySelector('.pandat69-popover:popover-open')
            ) {
                return;
            }
            event.preventDefault();
            setIsViewportExpanded(false);
        };
        document.addEventListener('keydown', handleKeyDown);

        return () => {
            document.removeEventListener('keydown', handleKeyDown);
            document.body.classList.remove('pandat69-gantt-viewport-open');
        };
    }, [isViewportExpanded]);

    useEffect(() => {
        if (isViewportExpanded) {
            shouldRestoreExpandFocus.current = true;
            return;
        }
        if (shouldRestoreExpandFocus.current) {
            shouldRestoreExpandFocus.current = false;
            expandToggleRef.current?.focus();
        }
    }, [isViewportExpanded]);

    // Centre on today whenever today is inside the shown range, and
    // again after the range changes (a zoom change, or a new bounded
    // window): the day width and window start move, so a scroll
    // position kept from before would strand today off screen (A-18).
    // When today is outside the window, centre on the focus date the
    // model picks instead. Manual scrolling does not retrigger this:
    // it changes none of these values.
    const windowStartTime = view.timelineWindow.start?.getTime();
    const windowEndTime = view.timelineWindow.end?.getTime();
    const windowSignature = `${zoom}|${windowStartTime}|${windowEndTime}`;
    useEffect(() => {
        if (!scrollRef.current || !view.scheduledRows.length) {
            return;
        }
        if (centredWindowSignature.current === windowSignature) {
            return;
        }
        centredWindowSignature.current = windowSignature;

        const offset = view.timelineWindow.todayIsVisible
            ? view.todayOffset
            : view.initialFocusOffset;
        scrollRef.current.scrollLeft = Math.max(
            0,
            offset - (scrollRef.current.clientWidth - GANTT_LABEL_WIDTH) / 2
        );
        if (!didCentreVertically.current) {
            didCentreVertically.current = true;
            scrollRef.current.scrollTop = Math.max(
                0,
                GANTT_HEADER_HEIGHT +
                    view.initialFocusRowIndex * GANTT_ROW_HEIGHT -
                    scrollRef.current.clientHeight / 2
            );
        }
    }, [
        windowSignature,
        view.timelineWindow.todayIsVisible,
        view.todayOffset,
        view.initialFocusOffset,
        view.initialFocusRowIndex,
        view.scheduledRows.length
    ]);

    const toggleCollapsed = (id) => {
        setCollapsedIds((current) => {
            const next = new Set(current);
            if (next.has(id)) next.delete(id);
            else next.add(id);
            return next;
        });
    };

    const scrollTimeline = (direction) => {
        scrollRef.current?.scrollBy({
            left: direction * scrollRef.current.clientWidth * 0.7,
            behavior: 'smooth'
        });
    };

    const scrollToToday = () => {
        if (!scrollRef.current || !view.timelineWindow.todayIsVisible) return;
        scrollRef.current.scrollTo({
            left: Math.max(
                0,
                view.todayOffset -
                    (scrollRef.current.clientWidth - GANTT_LABEL_WIDTH) / 2
            ),
            behavior: 'smooth'
        });
    };

    const scrollToFirstWarning = () => {
        if (!scrollRef.current || view.firstWarningScheduledIndex < 0) return;
        scrollRef.current.scrollTo({
            top: Math.max(
                0,
                GANTT_HEADER_HEIGHT +
                    view.firstWarningScheduledIndex * GANTT_ROW_HEIGHT -
                    scrollRef.current.clientHeight / 2
            ),
            behavior: 'smooth'
        });
    };

    const toggleAllRows = () => {
        if (collapsedIds.size) {
            setCollapsedIds(new Set());
            return;
        }
        const collapsibleIds = new Set();
        for (const row of view.model.rows) {
            if (row.children.length) collapsibleIds.add(row.id);
        }
        setCollapsedIds(collapsibleIds);
    };

    return (
        <div
            ref={rootRef}
            className={`pandat69-gantt-view ${isViewportExpanded ? 'is-viewport-expanded' : ''}`}
            data-pandatask-gantt-viewport={isViewportExpanded ? 'active' : 'inline'}
        >
            <GanttToolbar
                collapsedIds={collapsedIds}
                onCollapseToggle={toggleAllRows}
                onCompletedChange={setShowCompleted}
                onScroll={scrollTimeline}
                onToday={scrollToToday}
                onZoomChange={setZoom}
                showCompleted={showCompleted}
                todayIsVisible={view.timelineWindow.todayIsVisible}
                zoom={zoom}
                isViewportExpanded={isViewportExpanded}
                onViewportToggle={() => setIsViewportExpanded((expanded) => !expanded)}
                viewportToggleRef={expandToggleRef}
            />
            <GanttSummary
                conflictCount={view.conflictCount}
                dayCount={view.timelineWindow.dayCount}
                excludedRowCount={view.timelineWindow.excludedRowCount}
                onWarningJump={
                    view.firstWarningScheduledIndex >= 0
                        ? scrollToFirstWarning
                        : undefined
                }
                scheduledCount={view.allScheduledRows.length}
                unscheduledCount={view.unscheduledRows.length}
                wasBounded={view.timelineWindow.wasBounded}
            />

            {view.scheduledRows.length ? (
                <GanttTimeline
                    canvasHeight={view.canvasHeight}
                    canvasWidth={view.canvasWidth}
                    collapsedIds={collapsedIds}
                    dependencyMarkerId={dependencyMarkerId}
                    headerPeriods={view.headerPeriods}
                    onTaskAction={onTaskAction}
                    onToggleCollapsed={toggleCollapsed}
                    rowIndexes={view.rowIndexes}
                    rowsById={view.rowsById}
                    scheduledRows={view.scheduledRows}
                    scrollRef={scrollRef}
                    timelineWidth={view.timelineWidth}
                    timelineWindow={view.timelineWindow}
                    todayOffset={view.todayOffset}
                    visibleEdges={view.visibleEdges}
                    zoomConfig={view.zoomConfig}
                />
            ) : (
                <EmptyState className="pandat69-gantt-empty">
                    {__( 'No scheduled tasks match the current filters. Show completed tasks, or clear a filter, to see more of the timeline.', 'pandatask' )}
                </EmptyState>
            )}

            <GanttUnscheduled rows={view.unscheduledRows} onTaskAction={onTaskAction} />
            <GanttLegend />
        </div>
    );
};

export default GanttView;
