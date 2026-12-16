import React, { forwardRef } from 'react';

const TextInput = forwardRef(
    (
        {
            size = 'md',
            invalid = false,
            className = '',
            type = 'text',
            disabled = false,
            'aria-invalid': ariaInvalid,
            ...props
        },
        ref
    ) => (
        <input
            ref={ref}
            type={type}
            className={`pandat69-ui-text-input pandat69-ui-text-input-${size}${invalid ? ' pandat69-ui-text-input-invalid' : ''}${disabled ? ' pandat69-ui-text-input-disabled' : ''}${className ? ` ${className}` : ''}`}
            disabled={disabled}
            {...props}
            aria-invalid={ariaInvalid ?? (invalid ? true : undefined)}
        />
    )
);

TextInput.displayName = 'TextInput';

export default TextInput;
