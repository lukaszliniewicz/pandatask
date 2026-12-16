import React from 'react';
import Icon from '../Icon';
import { Button, SegmentedControl, Switch } from '../ui';
import { DateNavigator } from '../ui';
import { GANTT_ZOOM_LEVELS } from './ganttViewConfig';
import { __ } from '@wordpress/i18n';

const GanttToolbar = ({
    collapsedIds,
    onCollapseToggle,
    onCompletedChange,
    onScroll,
    onToday,
    onZoomChange,
    showCompleted,
    todayIsVisible,
    zoom,
    isViewportExpanded,
    onViewportToggle,
    viewportToggleRef
}) => (
    <div className="pandat69-gantt-toolbar">
        <DateNavigator
            className="pandat69-gantt-navigation"
            previousLabel=""
            nextLabel=""
            previousAriaLabel={__( 'Earlier dates', 'pandatask' )}
            nextAriaLabel={__( 'Later dates', 'pandatask' )}
            onPrevious={() => onScroll(-1)}
            onNext={() => onScroll(1)}
            onToday={onToday}
            todayDisabled={!todayIsVisible}
            todayTitle={todayIsVisible ? __( 'Scroll to today', 'pandatask' ) : __( 'Today is outside the bounded timeline window', 'pandatask' )}
        />

        <SegmentedControl
            className="pandat69-gantt-zoom"
            ariaLabel={__( 'Timeline scale', 'pandatask' )}
            value={zoom}
            onChange={onZoomChange}
            options={Object.entries(GANTT_ZOOM_LEVELS).map(([id, config]) => ({ value: id, label: config.label }))}
        />

        <div className="pandat69-gantt-toolbar-group pandat69-gantt-options">
            <Button
                ref={viewportToggleRef}
                variant="secondary"
                size="sm"
                iconOnly
                label={isViewportExpanded ? __( 'Exit Gantt focus mode', 'pandatask' ) : __( 'Gantt focus mode', 'pandatask' )}
                icon={<Icon name={isViewportExpanded ? 'minimize' : 'maximize'} />}
                onClick={onViewportToggle}
                aria-pressed={isViewportExpanded}
                title={isViewportExpanded ? __( 'Exit Gantt focus mode', 'pandatask' ) : __( 'Gantt focus mode', 'pandatask' )}
            />
            <Button variant="secondary" size="sm" className="is-text" onClick={onCollapseToggle}>
                {collapsedIds.size ? __( 'Expand all', 'pandatask' ) : __( 'Collapse all', 'pandatask' )}
            </Button>
            <Switch
                label={__( 'Show completed tasks', 'pandatask' )}
                checked={showCompleted}
                onChange={(checked) => onCompletedChange(checked)}
            >
                {__( 'Show completed', 'pandatask' )}
            </Switch>
        </div>
    </div>
);

export default GanttToolbar;
