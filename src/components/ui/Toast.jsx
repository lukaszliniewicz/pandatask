import React, { createContext, useCallback, useContext, useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { createPortal } from 'react-dom';
import { __, sprintf } from '@wordpress/i18n';
import { useAppearanceBoundary } from '../../appearance/AppearanceContext';
import { LIVE_LAYER_ATTRIBUTE } from '../../utils/liveLayer';
import { interpolateTextParts } from '../../utils.js';
import { BOARD_SELECTOR } from '../../utils/focusState';
import { innermostModalLayer, isOpenDialog, openModalDialogs, subscribeModalLayers } from '../../utils/modalLayers';
import { eventTargetIsEditable, undoKeyMatches } from '../../utils/undoShortcut';

const ToastContext = createContext(null);

const fallbackToast = () => {};

export const useToast = () => useContext(ToastContext) ?? fallbackToast;

const MAX_VISIBLE = 3;
const DEFAULT_DURATION = 6000;
const UNDO_DURATION = 10000;

const innermostDialog = () => innermostModalLayer()?.dialog || null;
const useInnermostDialog = () => useSyncExternalStore(subscribeModalLayers, innermostDialog, () => null);
// A key per dialog, so the stack mounts afresh in each one it moves into.
const dialogKeys = new WeakMap();
let nextDialogKey = 0;
const keyForDialog = (dialog) => {
    if (!dialog) return 'page';
    if (!dialogKeys.has(dialog)) dialogKeys.set(dialog, `dialog-${(nextDialogKey += 1)}`);
    return dialogKeys.get(dialog);
};

// Undo by keyboard (I-01): the toast sits at the end of the page, far from the
// row that was changed, so Ctrl+Z (Cmd+Z on Apple platforms) runs the newest
// Undo while focus is anywhere except an editable field, where the browser's
// own text undo keeps the key.
const isApplePlatform = () => {
    const platform = window.navigator?.userAgentData?.platform || window.navigator?.platform || '';
    return /mac|iphone|ipad|ipod/i.test(platform);
};
const undoShortcut = () => (isApplePlatform()
    ? { label: 'Cmd+Z', aria: 'Meta+Z' }
    : { label: 'Ctrl+Z', aria: 'Control+Z' });
// Whether the key is the Undo key on this layout, and whether the member
// is typing (including inside a host page's shadow root), lives in
// utils/undoShortcut.js so both halves are unit tested (I-22).

// A toast belongs to the dialog it was raised in, or to the page when no
// dialog was open. Most outcomes close their own dialog straight away
// (Complete, Save, Delete), so the dialogs open at the time are kept, and
// when the toast's dialog closes it belongs to the one beneath, or to the
// page. The shortcut acts only for toasts that belong where the member is
// now: a change made on the board is never undone from behind a form opened
// afterwards.
const ownerOf = (toast) => {
    for (let index = toast.owners.length - 1; index >= 0; index -= 1) {
        if (isOpenDialog(toast.owners[index])) return toast.owners[index];
    }
    return null;
};
const shortcutApplies = (toast, dialog) => ownerOf(toast) === dialog;

// Every mounted provider registers a function listing its Undo toasts; one
// document listener picks among them across all boards on the page.
const undoSources = new Set();
let undoSequence = 0;
// An Undo whose request is still out: further presses wait for it, or the
// next-older Undo would start and the two could land out of order.
let undoInFlight = 0;
const handleUndoShortcut = (event) => {
    if (event.defaultPrevented || event.repeat || event.isComposing || event.altKey || event.shiftKey) return;
    if (!undoKeyMatches(event.key, event.code)) return;
    const apple = isApplePlatform();
    if (apple ? !event.metaKey || event.ctrlKey : !event.ctrlKey || event.metaKey) return;
    if (eventTargetIsEditable(event, document)) return;
    const candidates = [];
    undoSources.forEach((source) => candidates.push(...source()));
    // Focus on a toast's own Undo button means that toast, not the newest.
    const focusedSequence = Number(document.activeElement?.closest?.('[data-pandatask-undo]')?.getAttribute('data-pandatask-undo'));
    const dialog = innermostDialog();
    const chosen = candidates.find((candidate) => candidate.sequence === focusedSequence)
        || candidates
            .filter((candidate) => candidate.owner === dialog)
            .reduce((newest, candidate) => (!newest || candidate.sequence > newest.sequence ? candidate : newest), null);
    if (!chosen && !undoInFlight) return;
    event.preventDefault();
    if (undoInFlight || !chosen) return;
    chosen.run();
};
const registerUndoSource = (source) => {
    if (undoSources.size === 0) document.addEventListener('keydown', handleUndoShortcut);
    undoSources.add(source);
    return () => {
        undoSources.delete(source);
        if (undoSources.size === 0) document.removeEventListener('keydown', handleUndoShortcut);
    };
};

const ToastItem = ({ toast, onUndo, onDismiss, shortcutActive }) => {
    // Hover and focus each hold the toast: leaving with the mouse must not
    // restart the timer while keyboard focus is still inside (WCAG 2.2.1).
    const [hovered, setHovered] = useState(false);
    const [focused, setFocused] = useState(false);
    const paused = hovered || focused;

    useEffect(() => {
        if (paused || !toast.duration) return undefined;
        const timer = window.setTimeout(() => onDismiss(toast.id), toast.duration);
        return () => window.clearTimeout(timer);
    }, [paused, toast.duration, toast.id, onDismiss]);

    return (
        <div
            className="pandat69-ui-toast"
            onMouseEnter={() => setHovered(true)}
            onMouseLeave={() => setHovered(false)}
            onFocus={() => setFocused(true)}
            onBlur={(event) => {
                if (!event.currentTarget.contains(event.relatedTarget)) setFocused(false);
            }}
        >
            <span className="pandat69-ui-toast-message">{toast.message}</span>
            {toast.onUndo && (
                <>
                    <button
                        type="button"
                        className="pandat69-ui-toast-action"
                        data-pandatask-undo={toast.sequence}
                        aria-keyshortcuts={shortcutActive ? toast.shortcut.aria : undefined}
                        onClick={() => onUndo(toast, true)}
                    >
                        {toast.undoLabel}
                    </button>
                    {/* The announcement already says it; this is the visible
                        half. Shown only where the shortcut would act. */}
                    {shortcutActive && (
                        <span className="pandat69-ui-toast-shortcut" aria-hidden="true">
                            {interpolateTextParts(
                                /* translators: %s: keyboard shortcut for undo. */
                                __( 'with %s', 'pandatask' ),
                                [ toast.shortcut.label ]
                            )}
                        </span>
                    )}
                </>
            )}
        </div>
    );
};

// One stack per place it is shown: under <body>, or inside the innermost open
// dialog. Keyed by that place, so each mount binds the board palette and
// enters the top layer above what is already open there.
const ToastRegion = ({ toasts, dialog, onUndo, onDismiss }) => {
    const regionRef = useRef(null);
    useAppearanceBoundary(regionRef, true);
    useEffect(() => {
        const region = regionRef.current;
        if (!region?.showPopover) return;
        try {
            if (region.matches(':popover-open')) {
                // Under <body>, a native dialog opened after the stack (one
                // Modal does not manage) would cover it: show it again to
                // lift it above.
                if (dialog || !document.querySelector('dialog[open]')) return;
                region.hidePopover();
            }
            region.showPopover();
        } catch {
            // A popover can refuse to show while another is already open in
            // some engines; the fixed region still renders in place.
        }
    }, [toasts, dialog]);
    return (
        <div ref={regionRef} className="pandat69-ui-toast-region" popover="manual">
            {toasts.map((toast) => (
                <ToastItem
                    key={toast.id}
                    toast={toast}
                    onUndo={onUndo}
                    onDismiss={onDismiss}
                    shortcutActive={shortcutApplies(toast, dialog)}
                />
            ))}
        </div>
    );
};

const ToastProvider = ({ children }) => {
    const [toasts, setToasts] = useState([]);
    const toastsRef = useRef(toasts);
    toastsRef.current = toasts;
    // A persistent announcer present in the DOM before any message: a live
    // region mounted together with its first message is often not
    // announced, so the visible toast stack stays non-live and each
    // message is written here (cleared first, then set on the next tick,
    // so the same message twice is announced twice). While a dialog is
    // open, the page outside it is inert and silent, so messages go to
    // that dialog's own announcer instead (see Modal.jsx).
    const [announcement, setAnnouncement] = useState('');
    const announceTimerRef = useRef(null);
    const nextIdRef = useRef(0);
    const dialog = useInnermostDialog();

    // Where the last message went. A dialog that closes straight after its
    // outcome takes its announcer with it before the message is heard, so
    // a message sent there under a second ago is sent again where the
    // member is next: the dialog beneath, or the page.
    const lastAnnouncementRef = useRef(null);
    const announce = useCallback((message) => {
        const layer = innermostModalLayer();
        lastAnnouncementRef.current = { message, layer, at: Date.now() };
        if (layer) {
            layer.announce(message);
            return;
        }
        window.clearTimeout(announceTimerRef.current);
        setAnnouncement('');
        announceTimerRef.current = window.setTimeout(() => setAnnouncement(message), 0);
    }, []);
    useEffect(() => {
        const last = lastAnnouncementRef.current;
        if (!last?.layer || isOpenDialog(last.layer.dialog)) return;
        lastAnnouncementRef.current = null;
        if (Date.now() - last.at < 1000) announce(last.message);
    }, [dialog, announce]);

    const dismiss = useCallback((id) => {
        setToasts((current) => current.filter((toast) => toast.id !== id));
    }, []);

    // From the button, activating Undo removes the focused button with its
    // toast, which would leave focus on <body> until the action's own focus
    // step lands: hand focus back first, in the same task, to the control
    // that was focused when the toast appeared if it is still there, else
    // its dialog, else its board. From the shortcut, focus stays where it is.
    const runUndo = useCallback((toast, fromToast) => {
        if (fromToast) {
            // Never an inert board (behind Focus mode or Kanban focus mode)
            // and never anything behind the open dialog: neither can take
            // focus.
            const openDialog = innermostDialog();
            const usable = (element) => element?.isConnected
                && !element.closest('[inert]')
                && (!openDialog || openDialog.contains(element));
            const target = [toast.returnTo, ownerOf(toast), toast.returnBoard, ...document.querySelectorAll(BOARD_SELECTOR), openDialog]
                .find(usable);
            if (target) {
                if (!target.hasAttribute('tabindex') && !target.matches('a[href], button, input, select, textarea, dialog')) {
                    target.setAttribute('tabindex', '-1');
                }
                target.focus({ preventScroll: true });
            }
        }
        dismiss(toast.id);
        const result = toast.onUndo?.();
        if (result && typeof result.then === 'function') {
            undoInFlight += 1;
            const settle = () => {
                undoInFlight -= 1;
            };
            result.then(settle, settle);
        }
    }, [dismiss]);

    useEffect(() => registerUndoSource(() => toastsRef.current
        .filter((toast) => toast.onUndo)
        .map((toast) => ({
            sequence: toast.sequence,
            owner: ownerOf(toast),
            // Pressed while focus is on a toast, the focused button goes
            // with it: take the button path so focus is handed back first.
            run: () => runUndo(toast, Boolean(document.activeElement?.closest?.('.pandat69-ui-toast-region'))),
        }))), [runUndo]);

    const show = useCallback((input, options = {}) => {
        const merged = typeof input === 'string' ? { message: input, ...options } : { ...input, ...options };
        nextIdRef.current += 1;
        const onUndo = merged.onUndo ?? merged.onAction ?? null;
        // The control focused when the outcome happened (not the toast stack
        // itself): where the member was, and where Undo returns focus.
        const opener = document.activeElement;
        const returnTo = opener && opener !== document.body && !opener.closest?.('.pandat69-ui-toast-region')
            ? opener
            : null;
        const undoLabel = merged.undoLabel ?? merged.actionLabel ?? __( 'Undo', 'pandatask' );
        const shortcut = undoShortcut();
        // The dialogs open now, outermost first, ending at the one the
        // outcome came from.
        const open = openModalDialogs();
        const raisedIn = open.indexOf(returnTo?.closest?.('dialog'));
        const toast = {
            returnTo,
            owners: raisedIn >= 0 ? open.slice(0, raisedIn + 1) : open,
            returnBoard: returnTo?.closest?.(BOARD_SELECTOR) || null,
            id: nextIdRef.current,
            sequence: onUndo ? (undoSequence += 1) : 0,
            message: merged.message ?? '',
            onUndo,
            undoLabel,
            shortcut,
            duration: merged.duration ?? (onUndo ? UNDO_DURATION : DEFAULT_DURATION),
        };
        // The shortcut is offered only where it will act.
        const offerShortcut = onUndo && shortcutApplies(toast, innermostDialog());
        announce(offerShortcut ? sprintf(
            /* translators: 1: toast message, 2: undo button label, 3: keyboard shortcut. */
            __( '%1$s %2$s with %3$s.', 'pandatask' ),
            toast.message,
            undoLabel,
            shortcut.label
        ) : toast.message);
        setToasts((current) => [...current.slice(-(MAX_VISIBLE - 1)), toast]);
        return toast.id;
    }, [announce]);

    const region = toasts.length > 0 && (
        <ToastRegion key={keyForDialog(dialog)} toasts={toasts} dialog={dialog} onUndo={runUndo} onDismiss={dismiss} />
    );

    // The announcer and, with no dialog open, the stack live directly under
    // <body>, outside the board, so Focus mode and the other surfaces that
    // make the page inert can leave them out (see utils/liveLayer.js).
    // While a dialog is open the stack moves inside it, as Popover does:
    // outside, it would be inert, unreachable by Tab, and a press on it
    // would land on the dialog or on the control beneath.
    const layerProps = { [LIVE_LAYER_ATTRIBUTE]: '' };
    return (
        <ToastContext.Provider value={show}>
            {children}
            {createPortal(
                <div {...layerProps}>
                    <div className="pandat69-visually-hidden" role="status" aria-live="polite" aria-atomic="true">{announcement}</div>
                    {!dialog && region}
                </div>,
                document.body
            )}
            {dialog && region && createPortal(region, dialog)}
        </ToastContext.Provider>
    );
};

export default ToastProvider;
