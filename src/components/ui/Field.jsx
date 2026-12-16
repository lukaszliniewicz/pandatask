import React, { cloneElement, isValidElement, useId } from 'react';
import { __ } from '@wordpress/i18n';
import Icon from '../Icon';

const Field = ({
    label,
    id,
    controlId: controlIdProp,
    htmlFor,
    hint,
    error,
    required = false,
    marker,
    invalid,
    className = '',
    children,
}) => {
    const generatedId = useId().replace(/[^a-zA-Z0-9_-]/g, '');
    const childId = isValidElement(children) && typeof children.props.id === 'string' ? children.props.id : undefined;
    const controlId = childId || controlIdProp || htmlFor || id || `pandat69-field-${generatedId}`;
    const hintId = hint ? `${controlId}-hint` : undefined;
    const errorId = error ? `${controlId}-error` : undefined;
    const describedBy = [hintId, errorId].filter(Boolean).join(' ') || undefined;
    const isInvalid = invalid !== undefined ? invalid : Boolean(error);
    const markerText = marker === 'required' ? __( 'Required', 'pandatask' ) : marker === 'optional' ? __( 'Optional', 'pandatask' ) : undefined;

    let control = children;
    if (typeof children === 'function') {
        control = children({
            id: controlId,
            controlId,
            hintId,
            errorId,
            describedBy,
            invalid: isInvalid,
        });
    } else if (isValidElement(children)) {
        const existingDescribedBy = children.props['aria-describedby'];
        const mergedDescribedBy =
            [existingDescribedBy, describedBy].filter(Boolean).join(' ') || undefined;
        control = cloneElement(children, {
            id: children.props.id || controlId,
            'aria-describedby': mergedDescribedBy,
            'aria-invalid':
                children.props['aria-invalid'] !== undefined
                    ? children.props['aria-invalid']
                    : isInvalid
                      ? true
                      : undefined,
            'aria-required':
                children.props['aria-required'] !== undefined
                    ? children.props['aria-required']
                    : required
                      ? true
                      : undefined,
        });
    }

    return (
        <div className={`pandat69-ui-field${className ? ` ${className}` : ''}`}>
            {label !== undefined && label !== null && label !== '' && (
                <label htmlFor={controlId} className="pandat69-ui-field-label">
                    {label}
                    {markerText && <span className="pandat69-ui-field-marker">{' '}{markerText}</span>}
                </label>
            )}
            {hint && (
                <p id={hintId} className="pandat69-ui-field-hint">
                    {hint}
                </p>
            )}
            {control}
            {error && (
                <p id={errorId} className="pandat69-ui-field-error">
                    <Icon name="circle-alert" className="pandat69-ui-field-error-icon" />
                    <span>{error}</span>
                </p>
            )}
        </div>
    );
};

export default Field;
