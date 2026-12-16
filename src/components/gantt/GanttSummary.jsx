import React from 'react';
import Icon from '../Icon';
import { createInterpolateElement } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

const GanttSummary = ({
    conflictCount,
    dayCount,
    excludedRowCount,
    onWarningJump,
    scheduledCount,
    unscheduledCount,
    wasBounded
}) => (
    <div className="pandat69-gantt-summary" aria-live="polite">
        <span>{createInterpolateElement(
            sprintf(
                /* translators: %d: number of scheduled tasks. */
                __( '<count>%d</count> scheduled', 'pandatask' ),
                scheduledCount
            ),
            { count: <strong /> }
        )}</span>
        <span>{createInterpolateElement(
            sprintf(
                /* translators: %d: number of unscheduled tasks. */
                __( '<count>%d</count> unscheduled', 'pandatask' ),
                unscheduledCount
            ),
            { count: <strong /> }
        )}</span>
        {conflictCount > 0 && (
            onWarningJump ? (
                <button
                    type="button"
                    className="pandat69-gantt-warning-jump has-warning"
                    onClick={onWarningJump}
                    title={__( 'Show the first task with a schedule warning', 'pandatask' )}
                >
                    <Icon name="circle-alert" size={15} />
                    <span>{createInterpolateElement(
                        sprintf(
                            /* translators: %d: number of schedule warnings. */
                            _n(
                                '<count>%d</count> schedule warning',
                                '<count>%d</count> schedule warnings',
                                conflictCount,
                                'pandatask'
                            ),
                            conflictCount
                        ),
                        { count: <strong /> }
                    )}</span>
                </button>
            ) : (
                <span className="has-warning">
                    <Icon name="circle-alert" size={15} />
                    {createInterpolateElement(
                        sprintf(
                            /* translators: %d: number of schedule warnings. */
                            _n(
                                '<count>%d</count> schedule warning',
                                '<count>%d</count> schedule warnings',
                                conflictCount,
                                'pandatask'
                            ),
                            conflictCount
                        ),
                        { count: <strong /> }
                    )}
                </span>
            )
        )}
        {wasBounded && (
            <span className="has-warning">
                <Icon name="circle-alert" size={15} />
                {sprintf(
                    /* translators: 1: number of days in the timeline, 2: optional clause naming excluded scheduled tasks. */
                    __( 'Timeline limited to %1$s days%2$s', 'pandatask' ),
                    dayCount,
                    excludedRowCount > 0
                        ? sprintf(
                            /* translators: %d: number of scheduled tasks outside the timeline window. */
                            _n(
                                '; %d scheduled task is outside this window',
                                '; %d scheduled tasks are outside this window',
                                excludedRowCount,
                                'pandatask'
                            ),
                            excludedRowCount
                        )
                        : ''
                )}
            </span>
        )}
        <span className="pandat69-gantt-semantics">
            {__( 'Arrows show tasks that wait on other tasks; subtask order is never assumed.', 'pandatask' )}
        </span>
    </div>
);

export default GanttSummary;
