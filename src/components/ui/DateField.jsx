import React, { forwardRef } from 'react';
import { formatWeekdayDate } from '../../dateFormat.mjs';

const DateField = forwardRef(
    (
        {
            size = 'md',
            invalid = false,
            className = '',
            value,
            defaultValue,
            showReadout = true,
            disabled = false,
            'aria-invalid': ariaInvalid,
            ...props
        },
        ref
    ) => {
        const readoutValue = value !== undefined ? value : defaultValue;
        const formatted = showReadout && readoutValue ? formatWeekdayDate(readoutValue) : '';

        return (
            <span className={`pandat69-ui-date-field${className ? ` ${className}` : ''}`}>
                <input
                    ref={ref}
                    type="date"
                    className={`pandat69-ui-text-input pandat69-ui-date-field-input pandat69-ui-text-input-${size}${invalid ? ' pandat69-ui-text-input-invalid' : ''}${disabled ? ' pandat69-ui-text-input-disabled' : ''}`}
                    disabled={disabled}
                    value={value}
                    defaultValue={defaultValue}
                    {...props}
                    aria-invalid={ariaInvalid ?? (invalid ? true : undefined)}
                />
                {formatted && (
                    <span className="pandat69-ui-date-field-readout" aria-hidden="true">
                        {formatted}
                    </span>
                )}
            </span>
        );
    }
);

DateField.displayName = 'DateField';

export default DateField;
