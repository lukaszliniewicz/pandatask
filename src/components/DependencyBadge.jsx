import React from 'react';
import Icon from './Icon';
import {
    isDependencyBlocked,
    waitingOnChipText,
    waitingOnLabel,
    waitingStatusText,
} from '../taskDependencyModel.mjs';
import { formatIsoDate } from '../dateFormat.mjs';
import { Chip } from './ui';

const DependencyBadge = ({ task, compact = false }) => {
    if (!isDependencyBlocked(task)) return null;
    const label = waitingOnLabel(task);
    return <Chip
        tone="warning"
        icon={<Icon name="circle-alert" size={14} />}
        title={`${label}. ${waitingStatusText(task, formatIsoDate(new Date()))}`}
        aria-label={label}
    >
        {waitingOnChipText(task, compact)}
        <span className="pandat69-visually-hidden">: {label}</span>
    </Chip>;
};

export default DependencyBadge;
