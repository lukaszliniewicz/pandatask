import React, { forwardRef, useId, useRef, useState } from 'react';

const TabPanel = forwardRef(({ id, labelledBy, children, className = '', hidden = false, ...props }, ref) => (
    <div
        ref={ref}
        id={id}
        role="tabpanel"
        aria-labelledby={labelledBy}
        hidden={hidden}
        className={`pandat69-ui-tabpanel ${className}`.trim()}
        {...props}
    >
        {children}
    </div>
));

const Tabs = forwardRef(({
    items = [],
    value,
    defaultValue,
    onChange,
    ariaLabel,
    idPrefix,
    className = '',
    ...props
}, ref) => {
    const generatedPrefix = useId().replace(/[^a-z0-9_-]/gi, '');
    const baseId = idPrefix || generatedPrefix;
    const firstEnabled = items.find((item) => !item.disabled);
    const [uncontrolledValue, setUncontrolledValue] = useState(
        defaultValue !== undefined ? defaultValue : firstEnabled?.id
    );
    const activeId = value !== undefined ? value : uncontrolledValue;
    const tabRefs = useRef([]);

    const tabIdFor = (item) => item.tabId || `${baseId}-${item.id}-tab`;
    const panelIdFor = (item) => item.panelId || `${baseId}-${item.id}-panel`;
    const activeItem = items.find((item) => item.id === activeId) || firstEnabled;

    const activate = (item, focus = false) => {
        if (!item || item.disabled) return;
        if (value === undefined) setUncontrolledValue(item.id);
        onChange?.(item.id, items.indexOf(item));
        if (focus) {
            const index = items.indexOf(item);
            tabRefs.current[index]?.focus();
        }
    };

    const handleKeyDown = (event, index) => {
        const enabledIndexes = items
            .map((item, itemIndex) => (item.disabled ? -1 : itemIndex))
            .filter((itemIndex) => itemIndex >= 0);
        if (enabledIndexes.length === 0) return;
        let nextIndex;
        if (event.key === 'ArrowRight') {
            nextIndex = enabledIndexes[(enabledIndexes.indexOf(index) + 1) % enabledIndexes.length];
        } else if (event.key === 'ArrowLeft') {
            const current = enabledIndexes.indexOf(index);
            nextIndex = enabledIndexes[(current - 1 + enabledIndexes.length) % enabledIndexes.length];
        } else if (event.key === 'Home') {
            nextIndex = enabledIndexes[0];
        } else if (event.key === 'End') {
            nextIndex = enabledIndexes[enabledIndexes.length - 1];
        } else {
            return;
        }
        event.preventDefault();
        activate(items[nextIndex], true);
    };

    const hasPanels = activeItem && activeItem.panel !== undefined && activeItem.panel !== null;

    return (
        <div ref={ref} className={`pandat69-ui-tabs ${className}`.trim()} {...props}>
            <div className="pandat69-ui-tablist" role="tablist" aria-label={ariaLabel}>
                {items.map((item, index) => (
                    <button
                        type="button"
                        key={item.id}
                        ref={(node) => { tabRefs.current[index] = node; }}
                        id={tabIdFor(item)}
                        role="tab"
                        className="pandat69-ui-tab"
                        aria-selected={activeItem?.id === item.id}
                        aria-controls={panelIdFor(item)}
                        tabIndex={activeItem?.id === item.id ? 0 : -1}
                        disabled={item.disabled}
                        onClick={() => activate(item)}
                        onKeyDown={(event) => handleKeyDown(event, index)}
                    >
                        {item.label}
                        {item.badge}
                    </button>
                ))}
            </div>
            {hasPanels && (
                <TabPanel id={panelIdFor(activeItem)} labelledBy={tabIdFor(activeItem)}>
                    {activeItem.panel}
                </TabPanel>
            )}
        </div>
    );
});

export default Tabs;
