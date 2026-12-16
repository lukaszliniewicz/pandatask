import React, { forwardRef, useCallback, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import Icon from '../Icon';

const SearchInput = forwardRef(
    (
        {
            size = 'md',
            invalid = false,
            className = '',
            value,
            defaultValue,
            onChange,
            onClear,
            disabled = false,
            'aria-invalid': ariaInvalid,
            ...props
        },
        ref
    ) => {
        const innerRef = useRef(null);
        const [internalValue, setInternalValue] = useState(defaultValue ?? '');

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

        const shownValue = value !== undefined ? value : internalValue;
        const hasText = shownValue !== null && shownValue !== undefined && String(shownValue).length > 0;

        const handleChange = (event) => {
            setInternalValue(event.target.value);
            if (onChange) onChange(event);
        };

        const handleClear = () => {
            setInternalValue('');
            if (onClear) {
                onClear();
                return;
            }
            const input = innerRef.current;
            if (input && onChange) {
                const valueSetter = Object.getOwnPropertyDescriptor(
                    Object.getPrototypeOf(input),
                    'value'
                )?.set;
                if (valueSetter) {
                    valueSetter.call(input, '');
                } else {
                    input.value = '';
                }
                input.dispatchEvent(new Event('input', { bubbles: true }));
                return;
            }
            if (onChange) {
                onChange({
                    target: { name: props.name, value: '' },
                    currentTarget: { name: props.name, value: '' },
                });
            }
        };

        return (
            <search
                className={`pandat69-ui-search-input pandat69-ui-search-input-${size}${className ? ` ${className}` : ''}`}
            >
                <Icon name="search" className="pandat69-ui-search-input-icon" />
                <input
                    ref={setRef}
                    type="search"
                    className={`pandat69-ui-text-input pandat69-ui-search-input-field pandat69-ui-text-input-${size}${invalid ? ' pandat69-ui-text-input-invalid' : ''}${disabled ? ' pandat69-ui-text-input-disabled' : ''}`}
                    value={value}
                    defaultValue={defaultValue}
                    disabled={disabled}
                    onChange={handleChange}
                    {...props}
                    aria-invalid={ariaInvalid ?? (invalid ? true : undefined)}
                />
                {hasText && (
                    <button
                        type="button"
                        className="pandat69-ui-search-input-clear"
                        aria-label={__( 'Clear search', 'pandatask' )}
                        disabled={disabled}
                        onClick={handleClear}
                    >
                        <Icon name="x" className="pandat69-ui-search-input-clear-icon" />
                    </button>
                )}
            </search>
        );
    }
);

SearchInput.displayName = 'SearchInput';

export default SearchInput;
