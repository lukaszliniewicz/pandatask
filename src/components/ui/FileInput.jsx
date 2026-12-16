import React, { forwardRef, useCallback, useId, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';

// The button is the keyboard target; the hidden input takes its accessible
// name from a surrounding Field label or an explicit aria-label prop.
const FileInput = forwardRef(
    (
        {
            size = 'md',
            className = '',
            buttonLabel,
            label,
            fileName,
            id,
            disabled = false,
            onChange,
            children,
            ...props
        },
        ref
    ) => {
        const innerRef = useRef(null);
        const generatedId = useId().replace(/[^a-zA-Z0-9_-]/g, '');
        const inputId = id || `pandat69-ui-file-${generatedId}`;
        const [chosenNames, setChosenNames] = useState([]);
        const visibleLabel = buttonLabel || label || __( 'Add image', 'pandatask' );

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

        const handleChange = (event) => {
            const names = Array.from(event.target.files || []).map((file) => file.name);
            setChosenNames(names);
            if (onChange) onChange(event);
        };

        const shownName = fileName !== undefined ? fileName : chosenNames.join(', ');

        return (
            <span className={`pandat69-ui-file-input${className ? ` ${className}` : ''}`}>
                <button
                    type="button"
                    className={`pandat69-ui-file-input-button pandat69-ui-file-input-button-${size}`}
                    disabled={disabled}
                    onClick={() => innerRef.current?.click()}
                >
                    {visibleLabel}
                </button>
                <input
                    ref={setRef}
                    id={inputId}
                    type="file"
                    className="pandat69-ui-file-input-hidden"
                    tabIndex={-1}
                    disabled={disabled}
                    onChange={handleChange}
                    {...props}
                />
                {shownName && (
                    <span className="pandat69-ui-file-input-name" title={shownName}>
                        {shownName}
                    </span>
                )}
                {children}
            </span>
        );
    }
);

FileInput.displayName = 'FileInput';

export default FileInput;
