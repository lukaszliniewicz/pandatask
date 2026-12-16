import { isDependencyBlocked } from '../../taskDependencyModel.mjs';
import React from 'react';
import Icon from '../Icon';
import { Button } from '../ui';
import { __ } from '@wordpress/i18n';

const GanttUnscheduled = ({ rows, onTaskAction }) => {
    if (!rows.length) return null;

    return (
        <section className="pandat69-gantt-unscheduled">
            <div className="pandat69-gantt-unscheduled-heading">
                <div>
                    <h3>{__( 'Unscheduled', 'pandatask' )}</h3>
                    <p>{__( 'These tasks stay visible without fabricated dates.', 'pandatask' )}</p>
                </div>
                <span>{rows.length}</span>
            </div>
            <ul>
                {rows.map((row) => (
                    <li key={row.id}>
						{row.task.restricted ? (
							<span className="pandat69-gantt-unscheduled-name is-restricted">{row.task.name}</span>
						) : (
							<button type="button" className="pandat69-gantt-unscheduled-name" onClick={() => onTaskAction('view', row.task)}>
								{row.task.name}
							</button>
						)}
                        <span>
							{row.task.origin === 'external' ? <>{__( 'External', 'pandatask' )}{' · '}</> : ''}
							{row.task.restricted
								? __( 'Source hidden', 'pandatask' )
								: row.task.project_name || row.task.board_display_name || __( 'No project', 'pandatask' )}
                            {isDependencyBlocked(row.task) ? <>{' · '}{__( 'waiting on another task', 'pandatask' )}</> : ''}
                        </span>
						{row.task.origin !== 'external' && !row.task.restricted && (
							<Button
								variant="secondary"
								size="sm"
								icon={<Icon name="calendar-plus" size={15} />}
								onClick={() => onTaskAction('edit', row.task)}
							>
								{__( 'Set dates', 'pandatask' )}
							</Button>
						)}
                    </li>
                ))}
            </ul>
        </section>
    );
};

export default GanttUnscheduled;
