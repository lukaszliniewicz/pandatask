import React, { createContext, useContext, useLayoutEffect } from 'react';
import { getAppearanceState, subscribeAppearance } from './preference';

const AppearanceContext = createContext(null);

export const AppearanceProvider = ({ owner, children }) => (
    <AppearanceContext.Provider value={owner}>{children}</AppearanceContext.Provider>
);

const COPIED_STYLE_PROPERTIES = ['--pandatask-font-family', '--pandatask-radius'];

const getAdapter = () => (
    typeof window !== 'undefined' ? window.PandataskAppearanceAdapter : null
);

// Portals retain their logical mount's palette, locale and type metrics even
// when their DOM sits under a light host body or in the browser's top layer.
export function useAppearanceBoundary(ref, enabled = true, anchorRef = null) {
    const contextOwner = useContext(AppearanceContext);
    useLayoutEffect(() => {
        const target = ref.current;
        if (!target || !enabled) return undefined;
        const owner = anchorRef?.current?.closest('[data-pandatask-mode]:not(html)') || contextOwner || target;
        const adapter = getAdapter();
        if (typeof adapter?.bind === 'function') {
            return adapter.bind(target, owner);
        }
        const originalMode = target.getAttribute('data-pandatask-mode');
        const originals = new Map(['lang', 'dir'].map(name => [name, target.getAttribute(name)]));
        const styles = new Map();
        const refresh = () => {
            for (const name of ['lang', 'dir']) {
                const value = owner.closest(`[${name}]`)?.getAttribute(name) || document.documentElement.getAttribute(name);
                if (value && target.getAttribute(name) !== value) target.setAttribute(name, value);
            }
            if (target === owner) return;
            const mode = owner.getAttribute('data-pandatask-mode') ||
                document.documentElement.getAttribute('data-pandatask-mode') ||
                getAppearanceState().mode;
            if (mode && target.getAttribute('data-pandatask-mode') !== mode) {
                target.setAttribute('data-pandatask-mode', mode);
            }
            const computed = getComputedStyle(owner);
            for (const name of COPIED_STYLE_PROPERTIES) {
                if (!styles.has(name)) styles.set(name, target.style.getPropertyValue(name));
                const value = computed.getPropertyValue(name);
                if (value) target.style.setProperty(name, value);
                else target.style.removeProperty(name);
            }
        };
        refresh();
        const observer = new MutationObserver(refresh);
        observer.observe(owner, { attributes: true, attributeFilter: ['style', 'class', 'lang', 'dir', 'data-pandatask-mode'] });
        const unsubscribe = subscribeAppearance(refresh);
        return () => {
            observer.disconnect();
            unsubscribe();
            for (const [name, value] of originals) {
                if (value === null) target.removeAttribute(name);
                else target.setAttribute(name, value);
            }
            for (const [name, value] of styles) {
                if (value) target.style.setProperty(name, value);
                else target.style.removeProperty(name);
            }
            if (originalMode === null) target.removeAttribute('data-pandatask-mode');
            else target.setAttribute('data-pandatask-mode', originalMode);
        };
    }, [ref, enabled, anchorRef, contextOwner]);
}
