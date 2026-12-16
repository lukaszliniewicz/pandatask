import React from 'react';
import { Tabs } from '../ui';
import { __ } from '@wordpress/i18n';

const TABS = [
    { id: 'general', label: __( 'General details', 'pandatask' ) },
    { id: 'schedule', label: __( 'Schedule & rules', 'pandatask' ) },
    { id: 'people', label: __( 'People & files', 'pandatask' ) }
];

const TaskFormTabs = ({ activeTab, errors, fieldPrefix, onChange }) => {
    const items = TABS.map((tab) => {
        const hasError = (
            tab.id === 'general' && Boolean(errors.name || errors.task_type || errors.description)
        ) || (
            tab.id === 'schedule' && Boolean(
                errors.deadline_days_after_start ||
                errors.start_date ||
                errors.deadline ||
                errors.recurrence_interval ||
                errors.recurrence_days ||
                errors.recurrence_ends_on
            )
        );

        return {
            ...tab,
            badge: hasError ? (
                <>
                    <span className="pandat69-ui-tab-error-dot" aria-hidden="true" />
                    <span className="pandat69-visually-hidden">{' '}{__( 'contains errors', 'pandatask' )}</span>
                </>
            ) : null,
        };
    });

    return (
        <Tabs
            items={items}
            value={activeTab}
            onChange={onChange}
            ariaLabel={__( 'Task form sections', 'pandatask' )}
            idPrefix={fieldPrefix}
        />
    );
};

export default TaskFormTabs;
