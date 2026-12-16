import React from 'react';
import { __ } from '@wordpress/i18n';

const GanttLegend = () => (
    <div className="pandat69-gantt-legend" aria-label={__( 'Schedule legend', 'pandatask' )}>
        <span><i className="status-pending" aria-hidden="true" />{' '}{__( 'Pending', 'pandatask' )}</span>
        <span><i className="status-in-progress" aria-hidden="true" />{' '}{__( 'In progress', 'pandatask' )}</span>
        <span><i className="status-done" aria-hidden="true" />{' '}{__( 'Done', 'pandatask' )}</span>
        <span><i className="is-rollup" aria-hidden="true" />{' '}{__( 'Parent/subtask roll-up', 'pandatask' )}</span>
        <span><i className="has-warning" aria-hidden="true" />{' '}{__( 'Schedule warning', 'pandatask' )}</span>
    </div>
);

export default GanttLegend;
