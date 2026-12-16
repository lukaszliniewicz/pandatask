import React, { cloneElement, createContext, useCallback, useContext, useId, useLayoutEffect, useRef, useState } from 'react';
import Icon from '../Icon';
import Popover from './Popover';

const MenuContext = createContext(null);

const ITEM_SELECTOR = '[role="menuitem"]:not(:disabled), [role="menuitemradio"]:not(:disabled), [role="menuitemcheckbox"]:not(:disabled)';
const FOCUSABLE_SELECTOR = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

const Menu = ({ label, trigger, open, onOpenChange, defaultOpen = false, align = 'start', className = '', children }) => {
    const [uncontrolledOpen, setUncontrolledOpen] = useState(defaultOpen);
    const triggerRef = useRef(null);
    const panelRef = useRef(null);
    const typeAheadRef = useRef({ buffer: '', timer: null });
    const menuId = useId().replace(/[^a-zA-Z0-9_-]/g, '');
    const isOpen = open !== undefined ? open : uncontrolledOpen;

    const setIsOpen = useCallback((next) => {
        onOpenChange?.(next);
        if (open === undefined) {
            setUncontrolledOpen(next);
        }
    }, [onOpenChange, open]);

    const closeMenu = useCallback((returnFocus = true) => {
        setIsOpen(false);
        if (!returnFocus) return;
        const trigger = triggerRef.current;
        if (!trigger) return;
        // A dialog opened from a menu item owns focus once it has taken
        // it; returning focus to the trigger here would steal it back.
        const activeDialog = document.activeElement?.closest?.('dialog');
        if (activeDialog && activeDialog !== trigger.closest('dialog')) return;
        trigger.focus({ preventScroll: true });
    }, [setIsOpen]);

    const items = useCallback(() => Array.from(panelRef.current?.querySelectorAll(ITEM_SELECTOR) || []), []);

    // Opening focuses the checked item, or the first one. Items that arrive
    // after opening (loading states) take focus only while focus is outside.
    useLayoutEffect(() => {
        if (!isOpen) return;
        const panel = panelRef.current;
        if (!panel || panel.contains(document.activeElement)) return;
        const all = items();
        (all.find((item) => item.getAttribute('aria-checked') === 'true') || all[0])?.focus({ preventScroll: true });
    });

    // Tab leaves the menu for the control after the trigger (Shift+Tab
    // for the one before) and closes without returning focus to the
    // trigger, so a keyboard user keeps moving through the page. Focus
    // moves before the panel unmounts, which keeps the popover cleanup
    // from claiming focus back for the trigger.
    const focusAfterTrigger = (shiftKey) => {
        const trigger = triggerRef.current;
        if (!trigger) return false;
        const scope = trigger.closest('.pandat69-container') || trigger.closest('dialog') || document.body;
        const panel = panelRef.current;
        const focusables = [...scope.querySelectorAll(FOCUSABLE_SELECTOR)]
            .filter((element) => element.getClientRects().length > 0 && !(panel && panel.contains(element)));
        const index = focusables.indexOf(trigger);
        if (index < 0) return false;
        const target = shiftKey ? focusables[index - 1] : focusables[index + 1];
        if (!target) return false;
        target.focus({ preventScroll: true });
        return true;
    };

    const handleKeyDown = (event) => {
        if (event.key === 'Tab') {
            event.preventDefault();
            if (!focusAfterTrigger(event.shiftKey)) {
                triggerRef.current?.focus({ preventScroll: true });
            }
            setIsOpen(false);
            return;
        }
        if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) {
            event.preventDefault();
            const all = items();
            if (!all.length) return;
            const current = all.indexOf(document.activeElement);
            let next = event.key === 'End' ? all.length - 1 : 0;
            if (event.key === 'ArrowDown') next = (current + 1) % all.length;
            if (event.key === 'ArrowUp') next = (current - 1 + all.length) % all.length;
            all[next]?.focus({ preventScroll: true });
            return;
        }
        if (event.key.length === 1 && !event.ctrlKey && !event.altKey && !event.metaKey) {
            const state = typeAheadRef.current;
            window.clearTimeout(state.timer);
            state.buffer += event.key.toLowerCase();
            state.timer = window.setTimeout(() => { state.buffer = ''; }, 500);
            const all = items();
            if (!all.length) return;
            const repeated = [...state.buffer].every((character) => character === state.buffer[0]);
            const needle = repeated ? state.buffer[0] : state.buffer;
            const current = all.indexOf(document.activeElement);
            for (let step = 1; step <= all.length; step++) {
                const candidate = all[(current + step) % all.length];
                if (candidate.textContent.trim().toLowerCase().startsWith(needle)) {
                    candidate.focus({ preventScroll: true });
                    break;
                }
            }
        }
    };

    const composeRef = useCallback((node) => {
        triggerRef.current = node;
        const originalRef = trigger.ref;
        if (typeof originalRef === 'function') {
            originalRef(node);
        } else if (originalRef) {
            originalRef.current = node;
        }
    }, [trigger]);

    const triggerElement = cloneElement(trigger, {
        ref: composeRef,
        'aria-haspopup': 'menu',
        'aria-expanded': isOpen,
        'aria-controls': menuId,
        onClick: (event) => {
            trigger.props.onClick?.(event);
            if (event.defaultPrevented) return;
            setIsOpen(!isOpen);
        },
        onKeyDown: (event) => {
            trigger.props.onKeyDown?.(event);
            if (event.defaultPrevented) return;
            if (event.key === 'ArrowDown' && !isOpen) {
                event.preventDefault();
                setIsOpen(true);
            }
        },
    });

    return (
        <MenuContext.Provider value={closeMenu}>
            {triggerElement}
            {isOpen && (
                <Popover
                    ref={panelRef}
                    anchorRef={triggerRef}
                    onClose={() => setIsOpen(false)}
                    label={label}
                    role="menu"
                    align={align}
                    autoFocus={false}
                    className={`pandat69-ui-menu ${className}`}
                    onKeyDown={handleKeyDown}
                >
                    {children}
                </Popover>
            )}
        </MenuContext.Provider>
    );
};

export const MenuItem = React.forwardRef(({ icon, hint, trailing, danger = false, disabled = false, checked, toggle = false, closeOnSelect = true, className = '', onClick, children, ...props }, ref) => {
    const closeMenu = useContext(MenuContext);
    const role = toggle ? 'menuitemcheckbox' : checked !== undefined ? 'menuitemradio' : 'menuitem';
    const iconNode = typeof icon === 'string'
        ? <Icon name={icon} size={16} aria-hidden="true" />
        : icon;
    const trailingNode = trailing || (checked && !toggle ? <Icon name="check" size={16} aria-hidden="true" /> : null);
    const classes = [
        'pandat69-ui-menu-item',
        danger ? 'is-danger' : '',
        checked ? 'is-checked' : '',
        className,
    ].filter(Boolean).join(' ');

    return (
        <button
            ref={ref}
            type="button"
            role={role}
            aria-checked={checked !== undefined ? Boolean(checked) : undefined}
            className={classes}
            disabled={disabled}
            onClick={(event) => {
                onClick?.(event);
                if (event.defaultPrevented || disabled) return;
                if (closeOnSelect) {
                    closeMenu?.(true);
                }
            }}
            {...props}
        >
            {iconNode && <span className="pandat69-ui-menu-item-icon" aria-hidden="true">{iconNode}</span>}
            <span className="pandat69-ui-menu-item-text">
                <span>{children}</span>
                {hint && <span className="pandat69-ui-menu-item-hint">{hint}</span>}
            </span>
            {trailingNode && <span className="pandat69-ui-menu-item-trailing" aria-hidden="true">{trailingNode}</span>}
        </button>
    );
});

MenuItem.displayName = 'MenuItem';

export const MenuDivider = ({ className = '' }) => (
    <hr className={`pandat69-ui-menu-divider ${className}`} />
);

export default Menu;
