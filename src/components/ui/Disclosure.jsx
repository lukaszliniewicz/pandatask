import React, { forwardRef, useId, useState } from 'react';
import Icon from '../Icon';

const Disclosure = forwardRef(({
    title,
    hint,
    children,
    defaultOpen = false,
    open,
    onOpenChange,
    disabled = false,
    variant = 'section',
    headingLevel = 3,
    id,
    className = '',
    ...props
}, ref) => {
    const generatedId = useId().replace(/[^a-z0-9_-]/gi, '');
    const triggerId = `${id || generatedId}-trigger`;
    const panelId = `${id || generatedId}-panel`;
    const [uncontrolledOpen, setUncontrolledOpen] = useState(Boolean(defaultOpen));
    const isOpen = open !== undefined ? Boolean(open) : uncontrolledOpen;

    const toggle = () => {
        if (disabled) return;
        const next = !isOpen;
        if (open === undefined) setUncontrolledOpen(next);
        onOpenChange?.(next);
    };

    const variantClass = variant === 'inline' ? ' pandat69-ui-disclosure-inline' : '';
    const Heading = headingLevel ? `h${headingLevel}` : 'span';

    return (
        <div
            ref={ref}
            className={`pandat69-ui-disclosure${variantClass} ${className}`.trim()}
            {...props}
        >
            <Heading className="pandat69-ui-disclosure-heading">
                <button
                    type="button"
                    id={triggerId}
                    className="pandat69-ui-disclosure-trigger"
                    aria-expanded={isOpen}
                    aria-controls={panelId}
                    disabled={disabled}
                    onClick={toggle}
                >
                    <span className="pandat69-ui-disclosure-title">
                        {title}
                        {hint !== undefined && hint !== null && hint !== '' && (
                            <span className="pandat69-ui-disclosure-hint">{hint}</span>
                        )}
                    </span>
                    <Icon name="chevron-down" className="pandat69-ui-disclosure-chevron" size={18} />
                </button>
            </Heading>
            {isOpen && (
                <div id={panelId} className="pandat69-ui-disclosure-panel">
                    {children}
                </div>
            )}
        </div>
    );
});

export default Disclosure;
