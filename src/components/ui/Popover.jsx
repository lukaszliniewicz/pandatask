import { useAppearanceBoundary } from '../../appearance/AppearanceContext';
import React, { forwardRef, useCallback, useLayoutEffect, useRef } from 'react';
import { createPortal } from 'react-dom';
import { setFocusReturnCandidate } from '../../utils/focusNeighbour';

// The browser's top layer keeps popovers out of scrolling/overflow containers,
// including native task dialogs. Keep the portal in the owning dialog so its
// contents remain interactive while that dialog makes the rest of the page inert.
const Popover = forwardRef(({ anchorRef, onClose, children, label, labelledBy, className = '', role = 'dialog', align = 'start', autoFocus = true, onKeyDown }, forwardedRef) => {
    const internalRef = useRef(null);
    const setPanelRef = useCallback((node) => {
        internalRef.current = node;
        if (typeof forwardedRef === 'function') {
            forwardedRef(node);
        } else if (forwardedRef) {
            forwardedRef.current = node;
        }
    }, [forwardedRef]);
    useAppearanceBoundary(internalRef, true, anchorRef);
    const closeRef = useRef(onClose);
    closeRef.current = onClose;
    useLayoutEffect(() => {
        const panel = internalRef.current;
        const anchor = anchorRef.current;
        if (!panel || !anchor) return undefined;
        // Touch sizing is driven from the board root (see _ui-controls.scss);
        // carry it into this portal so menu items stay 44 px targets. The
        // width fallback covers anchors whose board root carries no touch
        // attribute (standalone fixtures, dialogs).
        const board = anchor.closest('.pandat69-container');
        const dialog = anchor.closest('dialog');
        const narrowHost = board || dialog;
        if (anchor.closest('[data-pandatask-touch="true"]') || (narrowHost && narrowHost.getBoundingClientRect().width < 600)) {
            panel.dataset.pandataskTouch = 'true';
        } else {
            delete panel.dataset.pandataskTouch;
        }
        panel.showPopover?.();
        const position = () => {
            const bounds = anchor.getBoundingClientRect();
            const width = panel.offsetWidth;
            const height = panel.offsetHeight;
            const left = align === 'end' ? bounds.right - width : bounds.left;
            const top = bounds.bottom + height + 8 > window.innerHeight && bounds.top > height + 8
                ? bounds.top - height - 6 : bounds.bottom + 6;
            panel.style.left = `${Math.max(8, Math.min(left, window.innerWidth - width - 8))}px`;
            panel.style.top = `${Math.max(8, Math.min(top, window.innerHeight - height - 8))}px`;
        };
        const controls = () => [...panel.querySelectorAll('button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled)')];
        // A dialog opened from this popover (other than the dialog that
        // owns the anchor) owns focus from now on: this popover must not
        // steal it back on close, and Escape belongs to that dialog.
        const newDialogOpen = () => [...document.querySelectorAll('dialog[open]')].some((node) => node !== dialog);
        position();
        if (autoFocus) {
            controls()[0]?.focus({ preventScroll: true });
        }
        const outside = event => {
            if (!panel.contains(event.target) && !anchor.contains(event.target)) closeRef.current();
        };
        const keydown = event => {
            if (event.key === 'Escape' && !newDialogOpen()) {
                event.preventDefault();
                event.stopPropagation();
                closeRef.current();
                anchor.focus({ preventScroll: true });
            }
        };
        const focus = event => {
            if (!panel.contains(event.target) && !anchor.contains(event.target)) closeRef.current();
        };
        const observer = new ResizeObserver(position);
        observer.observe(panel);
        window.addEventListener('resize', position);
        document.addEventListener('scroll', position, true);
        document.addEventListener('pointerdown', outside, true);
        document.addEventListener('keydown', keydown, true);
        document.addEventListener('focusin', focus);
        return () => {
            observer.disconnect();
            window.removeEventListener('resize', position);
            document.removeEventListener('scroll', position, true);
            document.removeEventListener('pointerdown', outside, true);
            document.removeEventListener('keydown', keydown, true);
            document.removeEventListener('focusin', focus);
            if (newDialogOpen()) {
                // The new dialog captured a menu item or panel element as
                // its return focus, which is about to unmount. Record the
                // anchor so the dialog returns focus here on close.
                setFocusReturnCandidate(anchor);
            } else if (panel.contains(document.activeElement) && anchor.isConnected) {
                anchor.focus({ preventScroll: true });
            }
            panel.hidePopover?.();
        };
    }, [anchorRef, align, autoFocus]);
    const naming = labelledBy ? { 'aria-labelledby': labelledBy } : { 'aria-label': label };
    return createPortal(
        <div ref={setPanelRef} popover="manual" role={role} {...naming} className={`pandat69-popover pandat69-ui-popover ${className}`} onKeyDown={onKeyDown}>
            {children}
        </div>,
        anchorRef.current?.closest('dialog') || document.body
    );
});

Popover.displayName = 'Popover';

export default Popover;
