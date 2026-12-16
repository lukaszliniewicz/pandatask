import React, { forwardRef, useCallback, useLayoutEffect, useRef } from 'react';

const Textarea = forwardRef(
    (
        {
            size = 'md',
            invalid = false,
            className = '',
            maxRows = 8,
            disabled = false,
            'aria-invalid': ariaInvalid,
            onChange,
            value,
            defaultValue,
            children,
            ...props
        },
        ref
    ) => {
        const innerRef = useRef(null);

        const setRef = useCallback(
            (node) => {
                innerRef.current = node;
                if (typeof ref === 'function') {
                    ref(node);
                } else if (ref) {
                    ref.current = node;
                }
            },
            [ref]
        );

        const grow = useCallback(() => {
            const element = innerRef.current;
            if (!element) return;
            element.style.height = 'auto';
            const style = window.getComputedStyle(element);
            const lineHeight = Number.parseFloat(style.lineHeight);
            const padding =
                (Number.parseFloat(style.paddingTop) || 0) +
                (Number.parseFloat(style.paddingBottom) || 0);
            const border =
                (Number.parseFloat(style.borderTopWidth) || 0) +
                (Number.parseFloat(style.borderBottomWidth) || 0);
            const rowHeight = Number.isFinite(lineHeight) && lineHeight > 0 ? lineHeight : 21;
            const maxHeight = padding + border + rowHeight * maxRows;
            // scrollHeight can under-report before a dialog is shown, so the
            // rows attribute sets the floor.
            const minHeight = padding + border + rowHeight * (element.rows || 2);
            const contentHeight = Math.max(element.scrollHeight, minHeight);
            element.style.height = `${Math.min(contentHeight, maxHeight)}px`;
        }, [maxRows]);

        useLayoutEffect(() => {
            grow();
        }, [value, defaultValue, grow]);

        const handleChange = (event) => {
            if (onChange) onChange(event);
            grow();
        };

        return (
            <textarea
                ref={setRef}
                className={`pandat69-ui-textarea pandat69-ui-textarea-${size}${invalid ? ' pandat69-ui-textarea-invalid' : ''}${disabled ? ' pandat69-ui-textarea-disabled' : ''}${className ? ` ${className}` : ''}`}
                disabled={disabled}
                value={value}
                defaultValue={defaultValue}
                onChange={handleChange}
                {...props}
                aria-invalid={ariaInvalid ?? (invalid ? true : undefined)}
            >
                {children}
            </textarea>
        );
    }
);

Textarea.displayName = 'Textarea';

export default Textarea;
