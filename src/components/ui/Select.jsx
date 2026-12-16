import React, { forwardRef } from 'react';

const Select = forwardRef(
    (
        {
            size = 'md',
            invalid = false,
            className = '',
            disabled = false,
            'aria-invalid': ariaInvalid,
            children,
            ...props
        },
        ref
    ) => (
        <select
            ref={ref}
            className={`pandat69-ui-select pandat69-ui-select-${size}${invalid ? ' pandat69-ui-select-invalid' : ''}${disabled ? ' pandat69-ui-select-disabled' : ''}${className ? ` ${className}` : ''}`}
            disabled={disabled}
            {...props}
            aria-invalid={ariaInvalid ?? (invalid ? true : undefined)}
        >
            {children}
        </select>
    )
);

Select.displayName = 'Select';

export default Select;
