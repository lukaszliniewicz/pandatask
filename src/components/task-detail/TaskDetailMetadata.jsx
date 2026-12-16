import React from 'react';
import Icon from '../Icon';
import { isOverdue } from '../../dateModel.mjs';
import { formatDate } from '../../dateFormat.mjs';
import {
    provisionalDeadlineDate,
    provisionalExplanation,
    provisionalStartDate,
} from '../../taskDependencyModel.mjs';
import TaskQuickField from './TaskQuickField';
import { OverdueLabel, PriorityLabel } from '../TaskMetaLabels';
import { __, sprintf } from '@wordpress/i18n';

const MetadataItem = ({ label, children, valueClassName = '' }) => <div className="pandat69-meta-box"><dt>{label}</dt><dd className={`val ${valueClassName}`}>{children}</dd></div>;
const People = ({ users = [] }) => users.map(user => <span className="pandat69-detail-person" key={user.id}>
    {user.avatar && <img src={user.avatar} alt="" width="24" height="24" loading="lazy" decoding="async" />}{user.name}
    {user.left_group && <span className="pandat69-person-left">{__( 'Left the group', 'pandatask' )}</span>}
</span>);
const TaskDetailMetadata = ({ task, onEdit }) => {
    const canEdit = (task.can_edit ?? task.can_edit_checklist) === true;
    const canManage = task.can_manage_roles === true;
    const field = (key, label, value, computed = false) => <TaskQuickField task={task} field={key} label={label} computed={computed} onEditSchedule={() => onEdit?.(task)}>{value}</TaskQuickField>;
    const explanation = provisionalExplanation(task);
    const dateValue = (display, placeholder) => {
        if (!display) return placeholder;
        if (!display.provisional) return display.date;
        return <>
            <span title={explanation}>{sprintf(
                /* translators: %s: formatted date. */
                __( '%s (provisional)', 'pandatask' ),
                formatDate(display.date)
            )}</span>
            <span className="pandat69-visually-hidden"> {explanation}</span>
        </>;
    };
    const startDisplay = provisionalStartDate(task);
    const deadlineDisplay = provisionalDeadlineDate(task);
    return <dl className="pandat69-modern-meta-grid">
        {(task.assigned_users?.length > 0 || canManage) && <MetadataItem label={__( 'Assigned to', 'pandatask' )}>{field('assigned_persons', __( 'Assigned to', 'pandatask' ), task.assigned_users?.length ? <People users={task.assigned_users} /> : __( 'Unassigned', 'pandatask' ))}</MetadataItem>}
        {(task.supervisor_users?.length > 0 || canManage) && <MetadataItem label={__( 'Supervised by', 'pandatask' )}>{field('supervisor_persons', __( 'Supervisors', 'pandatask' ), task.supervisor_users?.length ? <People users={task.supervisor_users} /> : __( 'None', 'pandatask' ))}</MetadataItem>}
        <MetadataItem label={__( 'Priority', 'pandatask' )}>{field('priority', __( 'Priority', 'pandatask' ), <PriorityLabel priority={task.priority} always />)}</MetadataItem>
        {(task.deadline || deadlineDisplay || canEdit) && <MetadataItem label={__( 'Deadline', 'pandatask' )} valueClassName={isOverdue(task.deadline, new Date(), task.status) ? 'overdue' : ''}>
            {field('deadline', __( 'Deadline', 'pandatask' ), <><Icon name="calendar" size={15} />{dateValue(deadlineDisplay, __( 'Set deadline', 'pandatask' ))}{isOverdue(task.deadline, new Date(), task.status) && <OverdueLabel />}</>, Number(task.deadline_days_after_start) > 0 && !deadlineDisplay?.provisional)}
        </MetadataItem>}
        {(task.start_date || startDisplay || canEdit) && <MetadataItem label={__( 'Start', 'pandatask' )}>{field('start_date', __( 'Start date', 'pandatask' ), dateValue(startDisplay, __( 'Set start date', 'pandatask' )), (task.predecessors?.length > 0 || Number(task.restricted_predecessor_count) > 0) && Number(task.deadline_days_after_start) > 0 && !startDisplay?.provisional)}</MetadataItem>}
        {(task.category_name || canEdit) && <MetadataItem label={__( 'Category', 'pandatask' )}>{field('category_id', __( 'Category', 'pandatask' ), task.category_name || __( 'No category', 'pandatask' ))}</MetadataItem>}
    </dl>;
};
export default TaskDetailMetadata;
