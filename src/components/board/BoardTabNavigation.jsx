import React, { useRef } from 'react';
import { getBoardTabs } from '../../boardTabs.mjs';
import { prefetchBoardTab } from './viewLoaders';
import { __ } from '@wordpress/i18n';

const BoardTabNavigation = ({ currentTab, onChange, isUserBoard = false, workLogEnabled = true, id }) => {
    const tabs = getBoardTabs(isUserBoard, { workLogEnabled });
    const tabRefs = useRef([]);

    // Roving tabindex like the shared Tabs component: the selected
    // tab is the only tab stop, arrow keys move focus and activate
    // the neighbouring tab, Home and End jump to the ends.
    const handleKeyDown = (event, index) => {
        let nextIndex;
        if (event.key === 'ArrowRight') {
            nextIndex = (index + 1) % tabs.length;
        } else if (event.key === 'ArrowLeft') {
            nextIndex = (index - 1 + tabs.length) % tabs.length;
        } else if (event.key === 'Home') {
            nextIndex = 0;
        } else if (event.key === 'End') {
            nextIndex = tabs.length - 1;
        } else {
            return;
        }
        event.preventDefault();
        onChange(tabs[nextIndex].id);
        tabRefs.current[nextIndex]?.focus();
    };

    const selectedIndex = tabs.findIndex(tab => tab.id === currentTab);

    return (
        <nav className="pandat69-desktop-nav" aria-label={__( 'Board sections', 'pandatask' )}>
            <ul
                className="pandat69-tab-navigation"
                role="tablist"
                id={id}
                tabIndex={id ? -1 : undefined}
            >
                {tabs.map((tab, index) => (
                    <li key={tab.id} role="presentation">
                        <button
                            type="button"
                            ref={(node) => { tabRefs.current[index] = node; }}
                            id={`pandatask-${tab.id}-tab`}
                            role="tab"
                            aria-selected={currentTab === tab.id}
                            aria-controls="pandatask-current-tabpanel"
                            tabIndex={(selectedIndex >= 0 ? index === selectedIndex : index === 0) ? 0 : -1}
                            className={`pandat69-tab-item ${currentTab === tab.id ? 'active' : ''}`}
                            onClick={() => onChange(tab.id)}
                            onMouseEnter={() => prefetchBoardTab(tab.id)}
                            onFocus={() => prefetchBoardTab(tab.id)}
                            onKeyDown={(event) => handleKeyDown(event, index)}
                        >
                            {tab.label}
                        </button>
                    </li>
                ))}
            </ul>
        </nav>
    );
};

export default BoardTabNavigation;
