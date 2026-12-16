import React, { forwardRef, useId, useRef } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import Icon from '../Icon';

const toJumpDate = (value) => {
    if (!value) return null;
    const date = new Date(`${value}T12:00:00`);
    return Number.isNaN(date.getTime()) ? null : date;
};

const DateNavigator = forwardRef(({
    label,
    compactLabel,
    onPrevious,
    onNext,
    onToday,
    onJump,
    previousLabel = __( 'Previous', 'pandatask' ),
    nextLabel = __( 'Next', 'pandatask' ),
    previousAriaLabel,
    nextAriaLabel,
    todayDisabled = false,
    todayTitle,
    disabled = false,
    jumpLabel = __( 'Choose date', 'pandatask' ),
    jumpValue = '',
    compact = false,
    className = '',
    ...props
}, ref) => {
    const generatedId = useId().replace(/[^a-z0-9_-]/gi, '');
    const pickerId = `${generatedId}-jump`;
    const pickerRef = useRef(null);

    const openPicker = () => {
        const input = pickerRef.current;
        if (!input) return;
        if (typeof input.showPicker === 'function') {
            try {
                input.showPicker();
                return;
            } catch {
                // Fall through to focusing the native field.
            }
        }
        input.focus();
        input.click();
    };

    const handleJump = (event) => {
        const date = toJumpDate(event.target.value);
        if (date) onJump?.(date);
    };

    const compactClass = compact ? ' is-compact' : '';

    return (
        <div ref={ref} className={`pandat69-ui-date-nav${compactClass} ${className}`.trim()} {...props}>
            <div className="pandat69-ui-date-nav-controls">
                <button
                    type="button"
                    className="pandat69-ui-date-nav-button"
                    onClick={onPrevious}
                    aria-label={previousAriaLabel || previousLabel}
                    disabled={disabled || !onPrevious}
                >
                    <Icon name="chevron-left" size={16} />
                    {previousLabel && <span>{previousLabel}</span>}
                </button>
                {onToday && (
                    <button
                        type="button"
                        className="pandat69-ui-date-nav-button"
                        onClick={onToday}
                        disabled={disabled || todayDisabled}
                        title={todayTitle}
                    >
                        {__( 'Today', 'pandatask' )}
                    </button>
                )}
                {label !== undefined && label !== null && (
                    <span className="pandat69-ui-date-nav-label-wrap">
                        {onJump ? (
                            <>
                                <button
                                    type="button"
                                    className="pandat69-ui-date-nav-button pandat69-ui-date-nav-label"
                                    aria-label={typeof label === 'string' ? sprintf(
                                        /* translators: 1: date or period label, 2: date picker instruction. */
                                        __( '%1$s. %2$s', 'pandatask' ),
                                        label,
                                        jumpLabel
                                    ) : jumpLabel}
                                    title={jumpLabel}
                                    disabled={disabled}
                                    onClick={openPicker}
                                >
                                    <span className="pandat69-ui-date-nav-label-text pandat69-ui-date-nav-label-full">{label}</span>
                                    {compactLabel !== undefined && compactLabel !== null && (
                                        <span className="pandat69-ui-date-nav-label-text pandat69-ui-date-nav-label-compact">{compactLabel}</span>
                                    )}
                                    <Icon name="chevron-down" size={14} />
                                </button>
                                <input
                                    ref={pickerRef}
                                    id={pickerId}
                                    type="date"
                                    className="pandat69-ui-date-nav-picker"
                                    aria-label={jumpLabel}
                                    value={jumpValue}
                                    disabled={disabled}
                                    tabIndex={-1}
                                    onChange={handleJump}
                                />
                            </>
                        ) : (
                            <span className="pandat69-ui-date-nav-label-text" title={typeof label === 'string' ? label : undefined}>
                                <span className="pandat69-ui-date-nav-label-full">{label}</span>
                                {compactLabel !== undefined && compactLabel !== null && (
                                    <span className="pandat69-ui-date-nav-label-compact">{compactLabel}</span>
                                )}
                            </span>
                        )}
                    </span>
                )}
                <button
                    type="button"
                    className="pandat69-ui-date-nav-button"
                    onClick={onNext}
                    aria-label={nextAriaLabel || nextLabel}
                    disabled={disabled || !onNext}
                >
                    {nextLabel && <span>{nextLabel}</span>}
                    <Icon name="chevron-right" size={16} />
                </button>
            </div>
        </div>
    );
});

export default DateNavigator;
