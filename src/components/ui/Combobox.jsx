import React, { forwardRef, useCallback, useEffect, useId, useRef, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { useFocusAfterRemoval } from '../../utils/focusNeighbour';
import Icon from '../Icon';

const normalizeOption = (option) => {
    if (option === null || option === undefined) return null;
    if (typeof option === 'string' || typeof option === 'number') {
        return { value: option, label: String(option) };
    }
    const value = option.value !== undefined ? option.value : (option.id !== undefined ? option.id : option.label);
    return { ...option, value, label: option.label !== undefined ? option.label : String(value) };
};

const optionKey = (option) => String(option?.value ?? option?.label ?? '');

const Combobox = forwardRef(({
    id,
    label,
    ariaLabel,
    hideLabel = false,
    placeholder,
    value,
    defaultValue = '',
    onChange,
    onQueryChange,
    options = [],
    loadOptions = null,
    loading: loadingProp = false,
    error = null,
    emptyText = __( 'No results found', 'pandatask' ),
    loadingText = __( 'Loading', 'pandatask' ),
    listLabel = __( 'Suggestions', 'pandatask' ),
    open: openProp,
    defaultOpen = false,
    onOpenChange,
    multiple = false,
    selected = [],
    onRemove = null,
    onSelect = null,
    renderOption = null,
    listPlacement = 'overlay',
    requireQuery = false,
    disabled = false,
    debounceMs = 200,
    removeLabel = (option) => sprintf(
        /* translators: %s: selected option label. */
        __( 'Remove %s', 'pandatask' ),
        option.label
    ),
    className = '',
    ...props
}, ref) => {
    const generatedId = useId().replace(/[^a-z0-9_-]/gi, '');
    const inputId = id || `${generatedId}-input`;
    const listId = `${inputId}-listbox`;
    const rootRef = useRef(null);
    const listRef = useRef(null);
    const inputRef = useRef(null);
    const focusAfterRemoval = useFocusAfterRemoval(rootRef);

    const [uncontrolledText, setUncontrolledText] = useState(defaultValue);
    const text = value !== undefined ? value : uncontrolledText;
    const debouncedText = useDebouncedValue(text, debounceMs);

    const [uncontrolledOpen, setUncontrolledOpen] = useState(Boolean(defaultOpen));
    const isOpen = openProp !== undefined ? Boolean(openProp) : uncontrolledOpen;
    const setOpen = useCallback((next) => {
        if (openProp === undefined) setUncontrolledOpen(next);
        onOpenChange?.(next);
    }, [onOpenChange, openProp]);

    const [activeIndex, setActiveIndex] = useState(-1);
    const [asyncOptions, setAsyncOptions] = useState(null);
    const [asyncLoading, setAsyncLoading] = useState(false);
    const requestRef = useRef(0);

    // Notify the caller with the debounced query so it can fetch outside.
    const lastNotifiedRef = useRef(undefined);
    useEffect(() => {
        if (lastNotifiedRef.current === debouncedText) return;
        lastNotifiedRef.current = debouncedText;
        onQueryChange?.(debouncedText);
    }, [debouncedText, onQueryChange]);

    // Callers often pass an inline function; depend on the query, not its identity.
    const loadOptionsRef = useRef(loadOptions);
    loadOptionsRef.current = loadOptions;
    const hasLoader = Boolean(loadOptions);
    useEffect(() => {
        if (!hasLoader) return undefined;
        const request = ++requestRef.current;
        const controller = new AbortController();
        setAsyncLoading(true);
        const result = loadOptionsRef.current(debouncedText, controller.signal);
        if (result && typeof result.then === 'function') {
            result.then((loaded) => {
                if (requestRef.current !== request || controller.signal.aborted) return;
                setAsyncOptions(Array.isArray(loaded) ? loaded : []);
                setAsyncLoading(false);
            }).catch(() => {
                if (requestRef.current !== request) return;
                setAsyncOptions([]);
                setAsyncLoading(false);
            });
        } else {
            setAsyncOptions(Array.isArray(result) ? result : []);
            setAsyncLoading(false);
        }
        return () => controller.abort();
    }, [debouncedText, hasLoader]);

    const effectiveOptions = (loadOptions && asyncOptions !== null ? asyncOptions : options)
        .map(normalizeOption)
        .filter(Boolean);
    const isLoading = Boolean(loadingProp || (loadOptions && asyncLoading));
    const selectedOptions = (selected || []).map(normalizeOption).filter(Boolean);

    // A refetch with the same number of results keeps the keyboard position;
    // a different list while open, or closing, starts again. Opening the
    // list must not wipe the option an arrow key just highlighted.
    const activeResetRef = useRef({ open: isOpen, length: effectiveOptions.length });
    useEffect(() => {
        const previous = activeResetRef.current;
        activeResetRef.current = { open: isOpen, length: effectiveOptions.length };
        if (previous.open && !isOpen) {
            setActiveIndex(-1);
        } else if (isOpen && previous.length !== effectiveOptions.length) {
            setActiveIndex(-1);
        }
    }, [effectiveOptions.length, isOpen]);

    // The pointer highlights an option where it already is. Only keyboard
    // navigation scrolls: a hover that scrolled would make the list jump
    // under the pointer, and the pointer rests over the list after it opens
    // (a synthetic mouse move follows the layout shift), which moved the
    // scrolling dialog body by a timing-dependent amount.
    const activeFromPointerRef = useRef(false);
    useEffect(() => {
        if (activeIndex < 0 || !isOpen) return;
        if (activeFromPointerRef.current) {
            activeFromPointerRef.current = false;
            return;
        }
        const optionNode = listRef.current?.children?.[activeIndex];
        optionNode?.scrollIntoView?.({ block: 'nearest' });
    }, [activeIndex, isOpen]);

    const hasQuery = String(text || '').trim().length > 0;
    const listVisible = Boolean(isOpen && !disabled
        && (!requireQuery || hasQuery)
        && (isLoading || effectiveOptions.length > 0 || hasQuery));

    const setText = (next) => {
        if (value === undefined) setUncontrolledText(next);
        onChange?.(next);
    };

    const selectOption = (option) => {
        if (!option || option.disabled || disabled) return;
        if (multiple) {
            setText('');
        } else {
            setText(String(option.label));
        }
        onSelect?.(option);
        if (multiple) {
            if (!requireQuery) setOpen(true);
        } else {
            setOpen(false);
        }
        setActiveIndex(-1);
        // The input stays mounted in every mode; keep focus there rather
        // than on the option row that is about to unmount.
        inputRef.current?.focus();
    };

    const handleChange = (event) => {
        setText(event.target.value);
        setActiveIndex(-1);
        if (!isOpen) setOpen(true);
    };

    const moveActive = (nextIndex) => {
        if (effectiveOptions.length === 0) return;
        const count = effectiveOptions.length;
        setActiveIndex(((nextIndex % count) + count) % count);
    };

    const handleKeyDown = (event) => {
        activeFromPointerRef.current = false;
        if (event.key === 'Escape') {
            if (isOpen) {
                event.preventDefault();
                event.stopPropagation();
                setOpen(false);
                setActiveIndex(-1);
            }
            return;
        }
        if (disabled) return;
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            if (!isOpen) {
                setOpen(true);
                if (effectiveOptions.length > 0) setActiveIndex(0);
            } else {
                moveActive(activeIndex + 1);
            }
        } else if (event.key === 'ArrowUp') {
            if (!isOpen) {
                if (effectiveOptions.length === 0) return;
                event.preventDefault();
                setOpen(true);
                setActiveIndex(effectiveOptions.length - 1);
                return;
            }
            event.preventDefault();
            moveActive(activeIndex <= 0 ? effectiveOptions.length - 1 : activeIndex - 1);
        } else if (event.key === 'Home' && isOpen && effectiveOptions.length > 0) {
            event.preventDefault();
            setActiveIndex(0);
        } else if (event.key === 'End' && isOpen && effectiveOptions.length > 0) {
            event.preventDefault();
            setActiveIndex(effectiveOptions.length - 1);
        } else if (event.key === 'Enter' && isOpen && activeIndex >= 0) {
            event.preventDefault();
            selectOption(effectiveOptions[activeIndex]);
        }
    };

    const handleBlur = (event) => {
        const nextFocus = event.relatedTarget;
        if (nextFocus && rootRef.current?.contains(nextFocus)) return;
        if (isOpen) setOpen(false);
    };

    const optionId = (index) => `${listId}-option-${index}`;

    return (
        <div
            ref={(node) => {
                rootRef.current = node;
                if (typeof ref === 'function') ref(node);
                else if (ref) ref.current = node;
            }}
            className={`pandat69-ui-combobox ${className}`.trim()}
            onBlur={handleBlur}
            {...props}
        >
            {multiple && selectedOptions.length > 0 && (
                <div className="pandat69-ui-combobox-chips">
                    {selectedOptions.map((option) => (
                        <span key={optionKey(option)} className="pandat69-ui-combobox-chip">
                            <span className="pandat69-ui-combobox-chip-label">{option.label}</span>
                            <button
                                type="button"
                                className="pandat69-ui-combobox-chip-remove"
                                aria-label={removeLabel(option)}
                                disabled={disabled}
                                onClick={(event) => {
                                    // The chip unmounts with this button;
                                    // send focus back to the search input.
                                    focusAfterRemoval.remember(event.currentTarget);
                                    onRemove?.(option);
                                    focusAfterRemoval.restore({ fallbackSelector: 'input', preferFallback: true });
                                }}
                            >
                                <Icon name="x" size={14} />
                            </button>
                        </span>
                    ))}
                </div>
            )}
            {label !== undefined && label !== null && label !== '' && (
                <label
                    htmlFor={inputId}
                    className={hideLabel ? 'pandat69-ui-combobox-label pandat69-visually-hidden' : 'pandat69-ui-combobox-label'}
                >
                    {label}
                </label>
            )}
            <input
                ref={inputRef}
                id={inputId}
                type="text"
                role="combobox"
                aria-autocomplete="list"
                aria-expanded={listVisible}
                aria-controls={listId}
                aria-label={ariaLabel}
                aria-activedescendant={listVisible && activeIndex >= 0 ? optionId(activeIndex) : undefined}
                aria-invalid={error ? true : undefined}
                className="pandat69-ui-combobox-input"
                placeholder={placeholder}
                value={text}
                disabled={disabled}
                autoComplete="off"
                onChange={handleChange}
                onKeyDown={handleKeyDown}
                onFocus={() => { if (!disabled) setOpen(true); }}
            />
            {listVisible && (
                <ul
                    ref={listRef}
                    id={listId}
                    role="listbox"
                    aria-label={listLabel}
                    className={listPlacement === 'inline' ? 'pandat69-ui-combobox-list pandat69-ui-combobox-list-inline' : 'pandat69-ui-combobox-list'}
                    onMouseDown={(event) => event.preventDefault()}
                >
                    {isLoading ? (
                        <li role="option" aria-selected={false} aria-disabled="true" className="pandat69-ui-combobox-status">
                            {typeof loadingText === 'function' ? loadingText() : loadingText}
                        </li>
                    ) : effectiveOptions.length > 0 ? (
                        effectiveOptions.map((option, index) => (
                            <li
                                key={`${optionKey(option)}-${index}`}
                                id={optionId(index)}
                                role="option"
                                aria-selected={index === activeIndex}
                                aria-disabled={option.disabled ? true : undefined}
                                className="pandat69-ui-combobox-option"
                                onMouseEnter={() => {
                                    if (index !== activeIndex) activeFromPointerRef.current = true;
                                    setActiveIndex(index);
                                }}
                                onClick={() => selectOption(option)}
                            >
                                {renderOption ? renderOption(option, { active: index === activeIndex, index }) : (
                                    <>
                                        {option.label}
                                        {option.secondary !== undefined && option.secondary !== null && option.secondary !== '' && (
                                            <span className="pandat69-ui-combobox-option-secondary">{option.secondary}</span>
                                        )}
                                    </>
                                )}
                            </li>
                        ))
                    ) : (
                        <li role="option" aria-selected={false} aria-disabled="true" className="pandat69-ui-combobox-status">
                            {emptyText}
                        </li>
                    )}
                </ul>
            )}
            {error && (
                <p role="alert" className="pandat69-ui-combobox-error">{error}</p>
            )}
        </div>
    );
});

export default Combobox;
