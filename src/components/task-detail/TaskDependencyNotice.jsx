import React from 'react';
import Icon from '../Icon';
import Button from '../ui/Button';
import {
    blockingPredecessors,
    hiddenWaitingText,
    isDependencyBlocked,
    waitingOnLabel,
    waitingStatusText,
} from '../../taskDependencyModel.mjs';
import { formatIsoDate } from '../../dateFormat.mjs';
import { __, sprintf } from '@wordpress/i18n';

const TaskDependencyNotice = ({ task, onNavigate }) => {
    if (!isDependencyBlocked(task)) return null;
    const blockers = blockingPredecessors(task);
    const restricted = Number(task.restricted_blocking_predecessor_count || 0);
    return <aside className="pandat69-dependency-notice" aria-label={waitingOnLabel(task)}>
        <div className="pandat69-dependency-notice-title"><Icon name="circle-alert" size={17} /><strong>{waitingOnLabel(task)}</strong></div>
        <p>{waitingStatusText(task, formatIsoDate(new Date()))}</p>
        {(blockers.length > 0 || restricted > 0) && <ul>
            {blockers.map(predecessor => <li key={predecessor.id}><Button variant="quiet" size="sm" onClick={() => onNavigate(predecessor.id)}>{predecessor.name}</Button></li>)}
            {restricted > 0 && <li>{sprintf(
                /* translators: %s: summary of hidden tasks this task waits on. */
                __( 'Waiting on %s', 'pandatask' ),
                hiddenWaitingText( restricted )
            )}</li>}
        </ul>}
    </aside>;
};

export default TaskDependencyNotice;
