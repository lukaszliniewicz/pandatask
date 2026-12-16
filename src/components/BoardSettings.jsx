import React, { useState } from 'react';
import CategoryManager from './CategoryManager';
import TaskStatusManager from './TaskStatusManager';
import { Tabs } from './ui';
import { __ } from '@wordpress/i18n';

// Board-wide settings only. Work types are personal and live in the
// personal Work log view (its Work types button), not here.
const BoardSettings = () => {
    const [tab, setTab] = useState('categories');
    const items = [
        {
            id: 'categories',
            label: __( 'Categories', 'pandatask' ),
            panel: <CategoryManager />,
        },
        {
            id: 'statuses',
            label: __( 'Statuses', 'pandatask' ),
            panel: <TaskStatusManager />,
        },
    ];
    return (
        <div className="pandat69-board-settings">
            <Tabs items={items} value={tab} onChange={setTab} ariaLabel={__( 'Board settings', 'pandatask' )} />
        </div>
    );
};
export default BoardSettings;
