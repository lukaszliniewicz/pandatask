import { useAppearanceBoundary } from '../appearance/AppearanceContext';
import React, { createContext, useCallback, useContext, useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from 'react';
import ReactDOM from 'react-dom';
import Icon from './Icon';
import Button from './ui/Button';
import { consumeFocusReturnCandidate, pickNeighbour, restoreWhenRemoved } from '../utils/focusNeighbour';
import { openModalLayer } from '../utils/modalLayers';
import { __ } from '@wordpress/i18n';

const openModals = new Set();
const focusableSelector = [
    'a[href]',
    'button:not([disabled])',
    'input:not([disabled])',
    'select:not([disabled])',
    'textarea:not([disabled])',
    '[tabindex]:not([tabindex="-1"])',
].join(',');

const ModalControlsContext = createContext(null);

export const useModalControls = () => useContext(ModalControlsContext);

const Modal = ({ isOpen, onClose, title, headerMeta = null, initialFocusSelector = null, isDirty = false, size = 'md', fixedHeight = false, children }) => {
    const dialogRef = useRef(null);
    useAppearanceBoundary(dialogRef, isOpen);
    const returnFocusRef = useRef(null);
    const openerRowRef = useRef(null);
    const onCloseRef = useRef(onClose);
    const initialFocusRef = useRef(initialFocusSelector);
    initialFocusRef.current = initialFocusSelector;
    const modalTokenRef = useRef({});
    const titleId = useId();
    const discardHeadingId = `${titleId}-discard-heading`;
    const discardTextId = `${titleId}-discard-text`;
    const conflictHeadingId = `${titleId}-conflict-heading`;
    const conflictTextId = `${titleId}-conflict-text`;
    const [isDiscardConfirmationOpen, setIsDiscardConfirmationOpen] = useState(false);
    const [conflictPanel, setConflictPanel] = useState(null);
    // Dirty state lives in refs so a keystroke followed at once by Escape is never missed.
    const registeredDirtyRef = useRef(false);
    const dirtyPropRef = useRef(false);
    dirtyPropRef.current = Boolean(isDirty);
    const isDirtyNow = useCallback(() => dirtyPropRef.current || registeredDirtyRef.current, []);
    const discardConfirmationOpenRef = useRef(false);
    discardConfirmationOpenRef.current = isDiscardConfirmationOpen;
    const conflictPanelOpenRef = useRef(false);
    conflictPanelOpenRef.current = Boolean(conflictPanel);
    const conflictReturnFocusRef = useRef(null);
    const conflictDialogRef = useRef(null);
    const saveAnywayButtonRef = useRef(null);
    const suspendedRef = useRef(false);
    const suspensionFocusRef = useRef(null);
    const discardReturnFocusRef = useRef(null);
    const discardDialogRef = useRef(null);
    const keepEditingButtonRef = useRef(null);
    // Set when a child (a combobox list, a menu, a popover) already handled
    // an Escape keydown, so this dialog does not also act on it.
    const childHandledEscapeRef = useRef(false);
    // Outside this dialog the page is inert and silent to screen readers,
    // so toasts raised while it is open are announced here (I-01). The
    // region is in the dialog from the start: one mounted together with
    // its first message is often not announced. Cleared first, then set on
    // the next tick, so the same message twice is announced twice.
    const [announcement, setAnnouncement] = useState('');
    const announceTimerRef = useRef(null);
    const announce = useCallback((message) => {
        window.clearTimeout(announceTimerRef.current);
        setAnnouncement('');
        announceTimerRef.current = window.setTimeout(() => setAnnouncement(message), 0);
    }, []);

    useEffect(() => {
        onCloseRef.current = onClose;
    }, [onClose]);

    const openDiscardConfirmation = useCallback(() => {
        discardReturnFocusRef.current = document.activeElement;
        setIsDiscardConfirmationOpen(true);
    }, []);

    const closeDiscardConfirmation = useCallback(() => {
        setIsDiscardConfirmationOpen(false);
        if (discardReturnFocusRef.current?.isConnected) {
            discardReturnFocusRef.current.focus();
        }
    }, []);

    const closeConflictPanel = useCallback(() => {
        setConflictPanel(null);
        if (conflictReturnFocusRef.current?.isConnected) {
            conflictReturnFocusRef.current.focus();
        }
    }, []);

    const showConflict = useCallback(({ onReload, onOverwrite } = {}) => {
        conflictReturnFocusRef.current = document.activeElement;
        setConflictPanel({ onReload, onOverwrite });
    }, []);

    const runConflictAction = useCallback((action) => {
        setConflictPanel(null);
        if (conflictReturnFocusRef.current?.isConnected) {
            conflictReturnFocusRef.current.focus();
        }
        if (typeof action === 'function') {
            void action();
        }
    }, []);

    const requestClose = useCallback(() => {
        if (isDirtyNow()) {
            openDiscardConfirmation();
        } else {
            onCloseRef.current();
        }
    }, [isDirtyNow, openDiscardConfirmation]);

    const confirmDiscard = useCallback(() => {
        setIsDiscardConfirmationOpen(false);
        onCloseRef.current();
    }, []);

    const setDirty = useCallback((dirty) => {
        registeredDirtyRef.current = Boolean(dirty);
    }, []);

    const suspendDialog = useCallback((focusTarget = null) => {
        const dialog = dialogRef.current;
        if (!dialog || !dialog.open) return false;
        suspendedRef.current = true;
        if (focusTarget) suspensionFocusRef.current = focusTarget;
        dialog.close();
        return true;
    }, []);

    const resumeDialog = useCallback((focusTarget = null) => {
        const dialog = dialogRef.current;
        if (!dialog || dialog.open || !suspendedRef.current) return;
        suspendedRef.current = false;
        dialog.showModal();
        const target = focusTarget || suspensionFocusRef.current;
        suspensionFocusRef.current = null;
        if (target?.isConnected) target.focus();
    }, []);

    const controls = useMemo(
        () => ({ requestClose, setDirty, suspendDialog, resumeDialog, showConflict }),
        [requestClose, setDirty, suspendDialog, resumeDialog, showConflict]
    );

    useEffect(() => {
        if (!isOpen) return undefined;

        const dialog = dialogRef.current;
        if (!dialog) return undefined;

        const token = modalTokenRef.current;
        // A candidate from an earlier popover is stale once a new dialog
        // opens; this dialog records a fresh one only if a popover that
        // opened it closes underneath it (see Popover.jsx).
        consumeFocusReturnCandidate();
        returnFocusRef.current = document.activeElement;
        const openerRow = returnFocusRef.current?.closest?.( '[data-task-id]' );
        const rowContainer = openerRow?.closest?.( 'section, form, ul, ol' ) || null;
        if ( openerRow && rowContainer ) {
            const rows = Array.from( rowContainer.querySelectorAll( '[data-task-id]' ) );
            openerRowRef.current = { container: rowContainer, index: rows.indexOf( openerRow ) };
        } else {
            openerRowRef.current = null;
        }
        openModals.add(token);
        document.body.classList.add('pandat69-modal-open');
        if (!dialog.open) dialog.showModal();
        // Where the browser put focus on opening: the first frame may move
        // it from here to the first field, but not from anywhere else.
        const focusAfterOpen = dialog.ownerDocument.activeElement;
        const closeLayer = openModalLayer({ dialog, announce });

        // Content that renders late (a lazy chunk behind Suspense) is not there
        // at the first frame. Focus then waits on the dialog itself, and moves
        // to the first field or control as soon as one appears, unless the
        // member has already moved it.
        let lateContentObserver = null;
        const stopWatchingLateContent = () => {
            lateContentObserver?.disconnect();
            lateContentObserver = null;
        };
        const focusFrame = window.requestAnimationFrame(() => {
            // Focus moved inside the dialog before this first frame (a fast
            // keyboard user on a slow device) stays where it was put.
            const active = dialog.ownerDocument.activeElement;
            if (active && active !== dialog && active !== focusAfterOpen && dialog.contains(active)) return;
            // First field first: the header close button used to win because
            // it precedes the body in the dialog. Tabs and other controls
            // before the first field are skipped; hidden tab panels,
            // roving-tabindex controls and controls in a closed <details> do
            // not count. Everything is looked up on each call, because late
            // content changes the answer: the preferred target (which can sit
            // in the footer) may not exist yet.
            const fieldSelector = 'input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [contenteditable="true"]';
            // Chrome keeps client rects for the content of a closed <details>,
            // so getClientRects() alone counts it as visible.
            const isShown = (element) => (typeof element.checkVisibility === 'function'
                ? element.checkVisibility({ visibilityProperty: true })
                : element.getClientRects().length > 0);
            const shownIn = (scope, selector) => (scope
                ? [...scope.querySelectorAll(selector)].filter((element) => (element.tabIndex >= 0 || element.isContentEditable) && isShown(element))
                : []);
            // focus() on an element that cannot take it (inside a disabled
            // fieldset, an inert or hidden subtree) does nothing and reports
            // nothing, so each candidate in order is checked until one holds
            // focus.
            const focusFirstCandidate = () => {
                const preferred = initialFocusRef.current ? dialog.querySelector(initialFocusRef.current) : null;
                const body = dialog.querySelector('.pandat69-modal-body');
                return [preferred, ...shownIn(body, fieldSelector), ...shownIn(body, focusableSelector)].some((element) => {
                    if (!element) return false;
                    element.focus();
                    return dialog.ownerDocument.activeElement === element;
                });
            };
            if (focusFirstCandidate()) return;
            dialog.focus();
            lateContentObserver = new window.MutationObserver(() => {
                if (dialog.ownerDocument.activeElement !== dialog) {
                    stopWatchingLateContent();
                    return;
                }
                if (focusFirstCandidate()) stopWatchingLateContent();
            });
            lateContentObserver.observe(dialog, { childList: true, subtree: true });
        });

        // Runs after every handler in the event path, so it can tell whether
        // a child already claimed this Escape (it calls preventDefault).
        // The flag resets on the next tick: a child that handled the key
        // stops the native cancel from firing, so without the reset the
        // stale flag would swallow the following Escape as well.
        let escapeResetTimer = null;
        const handleDocumentKeyDown = (event) => {
            if (event.key === 'Escape') {
                childHandledEscapeRef.current = event.defaultPrevented;
                window.clearTimeout(escapeResetTimer);
                escapeResetTimer = window.setTimeout(() => {
                    childHandledEscapeRef.current = false;
                }, 0);
            }
        };

        const handleCancel = (event) => {
            event.preventDefault();
            if (suspendedRef.current) return;
            if (childHandledEscapeRef.current) {
                childHandledEscapeRef.current = false;
                return;
            }
            // Escape belongs to the innermost dialog only. The browser
            // fires cancel at the topmost dialog, and this guard keeps a
            // cancel aimed at a nested dialog from reaching its parent.
            if ([...openModals].at(-1) !== token) return;
            if (conflictPanelOpenRef.current) {
                closeConflictPanel();
            } else if (discardConfirmationOpenRef.current) {
                closeDiscardConfirmation();
            } else if (isDirtyNow()) {
                openDiscardConfirmation();
            } else {
                onCloseRef.current();
            }
        };

        // A press that starts in a field and is released over the backdrop
        // (selecting text by dragging) fires click on the dialog itself, so
        // the backdrop closes the dialog only when the press began there too.
        // Recorded in the capture phase, before any child can stop it.
        let pressStartedOnBackdrop = false;
        const handleBackdropPress = (event) => {
            pressStartedOnBackdrop = event.target === dialog;
        };
        const handleBackdropClick = (event) => {
            const startedOnBackdrop = pressStartedOnBackdrop;
            pressStartedOnBackdrop = false;
            if (event.target !== dialog || !startedOnBackdrop) return;
            if (conflictPanelOpenRef.current || discardConfirmationOpenRef.current) return;
            requestClose();
        };

        dialog.addEventListener('cancel', handleCancel);
        dialog.addEventListener('pointerdown', handleBackdropPress, true);
        dialog.addEventListener('click', handleBackdropClick);
        document.addEventListener('keydown', handleDocumentKeyDown);

        return () => {
            window.cancelAnimationFrame(focusFrame);
            stopWatchingLateContent();
            window.clearTimeout(escapeResetTimer);
            dialog.removeEventListener('cancel', handleCancel);
            dialog.removeEventListener('pointerdown', handleBackdropPress, true);
            dialog.removeEventListener('click', handleBackdropClick);
            document.removeEventListener('keydown', handleDocumentKeyDown);
            if (dialog.open) dialog.close();
            // A dialog closed while a media frame had it suspended must not
            // come back suspended: Escape would do nothing after it reopens.
            suspendedRef.current = false;
            suspensionFocusRef.current = null;
            openModals.delete(token);
            closeLayer();
            window.clearTimeout(announceTimerRef.current);
            setAnnouncement('');
            if (openModals.size === 0) document.body.classList.remove('pandat69-modal-open');
            setIsDiscardConfirmationOpen(false);
            setConflictPanel(null);
        };
    }, [isOpen, announce, closeConflictPanel, closeDiscardConfirmation, isDirtyNow, openDiscardConfirmation, requestClose]);

    // Return focus to the opener in a layout cleanup: it runs in the same
    // commit that removes the dialog, before the browser can paint or run a
    // timer. A passive cleanup runs after the dialog and its focused control
    // have gone, which left focus on <body> for a frame or more on a slow
    // device, and a screen reader announces that drop. When the opener has
    // unmounted (a menu item, a row action), use the popover trigger that
    // opened this dialog, else a dialog still open beneath this one, else
    // the board container. Never leave focus on <body>.
    useLayoutEffect(() => {
        if (!isOpen) return undefined;
        const dialog = dialogRef.current;
        return () => {
            // Close first: while a modal dialog is open the rest of the page
            // is inert and cannot take focus.
            if (dialog?.open) dialog.close();
            const candidate = consumeFocusReturnCandidate();
            const opener = returnFocusRef.current;
            const openerRow = openerRowRef.current;
            const focusOpenerNeighbour = () => {
                if (!openerRow || openerRow.index < 0 || !openerRow.container?.isConnected) return false;
                const rows = Array.from(openerRow.container.querySelectorAll('[data-task-id]'));
                const neighbour = pickNeighbour(rows, openerRow.index);
                const target = neighbour?.matches?.(focusableSelector)
                    ? neighbour
                    : neighbour?.querySelector?.(focusableSelector);
                if (!target || target.closest('[inert]')) return false;
                target.focus();
                return true;
            };
            const focusFallback = () => {
                if (candidate?.isConnected) {
                    candidate.focus();
                    return;
                }
                const beneath = document.querySelector('dialog.pandat69-react-modal[open]');
                const bodyFocusableSelector = focusableSelector.split(',').map((part) => `.pandat69-modal-body ${part.trim()}`).join(',');
                const beneathTarget = beneath?.querySelector(bodyFocusableSelector) || beneath;
                if (beneathTarget) {
                    beneathTarget.focus();
                    return;
                }
                if (focusOpenerNeighbour()) return;
                const board = document.querySelector('.pandat69-container');
                if (board) {
                    if (!board.hasAttribute('tabindex')) board.setAttribute('tabindex', '-1');
                    board.focus({ preventScroll: true });
                }
            };
            if (opener?.isConnected && opener !== document.body) {
                opener.focus();
                // What was done in the dialog can take the opener's row off the
                // list once the list has been read again (an inbox item that was
                // filed). Focus then moves to the row that took its place.
                if (openerRow) restoreWhenRemoved(opener, focusFallback);
            } else {
                focusFallback();
            }
            // The opener can still be in the page here and be removed later in
            // this same commit (a row that unmounts with its dialog). Look again
            // once the commit is done, still before a paint or a timer, and
            // only where focus fell to <body>: never take it from elsewhere.
            queueMicrotask(() => {
                const active = document.activeElement;
                if (!active || active === document.body || active === document.documentElement) focusFallback();
            });
        };
    }, [isOpen]);

    useEffect(() => {
        if (!isDiscardConfirmationOpen || !isOpen) return;
        keepEditingButtonRef.current?.focus();
    }, [isDiscardConfirmationOpen, isOpen]);

    useEffect(() => {
        if (!conflictPanel || !isOpen) return undefined;
        saveAnywayButtonRef.current?.focus();
        // A dialog opened over this one (the change-reason dialog)
        // leaves this subtree inert until it closes, so the focus
        // above can land nowhere; retry on the next frame, by when
        // the dialog over this one has closed and returning focus
        // to its opener has already run.
        const frame = window.requestAnimationFrame(() => {
            saveAnywayButtonRef.current?.focus();
        });
        return () => window.cancelAnimationFrame(frame);
    }, [conflictPanel, isOpen]);

    const handleDiscardConfirmationKeyDown = (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            closeDiscardConfirmation();
            return;
        }
        if (event.key !== 'Tab') return;
        const focusable = Array.from(discardDialogRef.current?.querySelectorAll('button:not([disabled])') || []);
        if (focusable.length === 0) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    };

    const handleConflictPanelKeyDown = (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            closeConflictPanel();
            return;
        }
        if (event.key !== 'Tab') return;
        const focusable = Array.from(conflictDialogRef.current?.querySelectorAll('button:not([disabled])') || []);
        if (focusable.length === 0) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    };

    if (!isOpen) return null;

    return ReactDOM.createPortal(
        <ModalControlsContext.Provider value={controls}>
            <dialog
                className="pandat69-react-modal active"
                ref={dialogRef}
                aria-labelledby={titleId}
            >
                <div className="pandat69-visually-hidden" role="status" aria-live="polite" aria-atomic="true" data-pandatask-modal-announcer="">{announcement}</div>
                <div
                    className={`pandat69-modal-container ${size === 'sm' ? 'pandat69-modal-size-sm' : size === 'lg' ? 'pandat69-modal-size-lg' : size === 'viewer' ? 'pandat69-modal-size-viewer' : 'pandat69-modal-size-md'}${fixedHeight ? ' pandat69-modal-fixed-height' : ''}`}
                >
                    <div className="pandat69-modal-content">
                        <div className="pandat69-modal-header">
                            <div className="pandat69-modal-heading">
                                <h1 id={titleId}>{title}</h1>
                                {headerMeta}
                            </div>
                            <button
                                type="button"
                                className="pandat69-modal-close"
                                onClick={requestClose}
                                aria-label={__( 'Close modal', 'pandatask' )}
                            >
                                <Icon name="x" />
                            </button>
                        </div>
                        <div className="pandat69-modal-body">
                            {children}
                        </div>
                    </div>
                </div>
                {isDiscardConfirmationOpen && (
                    <div
                        ref={discardDialogRef}
                        className="pandat69-modal-discard"
                        role="alertdialog"
                        aria-modal="true"
                        aria-labelledby={discardHeadingId}
                        aria-describedby={discardTextId}
                        onKeyDown={handleDiscardConfirmationKeyDown}
                    >
                        <div className="pandat69-modal-discard-box">
                            <h2 id={discardHeadingId}>{__( 'Discard your changes?', 'pandatask' )}</h2>
                            <p id={discardTextId}>{__( 'Your changes have not been saved.', 'pandatask' )}</p>
                            <div className="pandat69-modal-discard-actions">
                                <Button
                                    ref={keepEditingButtonRef}
                                    variant="primary"
                                    onClick={closeDiscardConfirmation}
                                >
                                    {__( 'Keep editing', 'pandatask' )}
                                </Button>
                                <Button
                                    variant="danger"
                                    filled
                                    onClick={confirmDiscard}
                                >
                                    {__( 'Discard', 'pandatask' )}
                                </Button>
                            </div>
                        </div>
                    </div>
                )}
                {conflictPanel && (
                    <div
                        ref={conflictDialogRef}
                        className="pandat69-modal-discard"
                        role="alertdialog"
                        aria-modal="true"
                        aria-labelledby={conflictHeadingId}
                        aria-describedby={conflictTextId}
                        onKeyDown={handleConflictPanelKeyDown}
                    >
                        <div className="pandat69-modal-discard-box">
                            <h2 id={conflictHeadingId}>{__( 'This task changed while you were editing', 'pandatask' )}</h2>
                            <p id={conflictTextId}>{__( 'Someone else saved it after you opened it. Reload to see their version, or save yours over it.', 'pandatask' )}</p>
                            <div className="pandat69-modal-discard-actions">
                                <Button
                                    onClick={() => runConflictAction(conflictPanel.onReload)}
                                >
                                    {__( 'Reload', 'pandatask' )}
                                </Button>
                                <Button
                                    ref={saveAnywayButtonRef}
                                    variant="primary"
                                    onClick={() => runConflictAction(conflictPanel.onOverwrite)}
                                >
                                    {__( 'Save anyway', 'pandatask' )}
                                </Button>
                            </div>
                        </div>
                    </div>
                )}
            </dialog>
        </ModalControlsContext.Provider>,
        document.body
    );
};

export default Modal;
