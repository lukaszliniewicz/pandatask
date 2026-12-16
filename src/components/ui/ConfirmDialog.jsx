import React, { createContext, useCallback, useContext, useMemo, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import Modal from '../Modal';
import Button from './Button';

const ConfirmContext = createContext(null);

const fallbackAsk = async () => false;

export const useConfirm = () => useContext(ConfirmContext) ?? fallbackAsk;

const ConfirmDialog = ({ open, title, description, confirmLabel = __( 'Confirm', 'pandatask' ), cancelLabel = __( 'Cancel', 'pandatask' ), tone = 'primary', busy = false, onConfirm, onCancel, className = '' }) => (
    // A permanent action must not be one Enter away from happening: with
    // the danger tone focus starts on Cancel instead of the primary.
    <Modal isOpen={open} onClose={onCancel} title={title} size="sm" initialFocusSelector={tone === 'danger' ? '[data-confirm-cancel]' : '[data-confirm-primary]'}>
        <div className={`pandat69-ui-confirm-dialog ${className}`}>
            {description && <p className="pandat69-ui-confirm-description">{description}</p>}
            <div className="pandat69-ui-confirm-actions">
                <Button onClick={onCancel} disabled={busy} data-confirm-cancel>
                    {cancelLabel}
                </Button>
                <Button
                    variant={tone === 'danger' ? 'danger' : 'primary'}
                    filled={tone === 'danger'}
                    data-confirm-primary
                    onClick={onConfirm}
                    disabled={busy}
                >
                    {confirmLabel}
                </Button>
            </div>
        </div>
    </Modal>
);

export const ConfirmProvider = ({ children }) => {
    const [pending, setPending] = useState(null);
    const pendingRef = useRef(null);

    const ask = useCallback((input) => new Promise((resolve) => {
        if (pendingRef.current) {
            pendingRef.current.resolve(false);
        }
        const options = typeof input === 'string' ? { title: input } : input;
        pendingRef.current = { options, resolve };
        setPending(options);
    }), []);

    const settle = useCallback((result) => {
        pendingRef.current?.resolve(result);
        pendingRef.current = null;
        setPending(null);
    }, []);

    const value = useMemo(() => ask, [ask]);

    return (
        <ConfirmContext.Provider value={value}>
            {children}
            {pending && (
                <ConfirmDialog
                    open
                    title={pending.title}
                    description={pending.description}
                    confirmLabel={pending.confirmLabel}
                    cancelLabel={pending.cancelLabel}
                    tone={pending.tone}
                    busy={pending.busy}
                    onConfirm={() => settle(true)}
                    onCancel={() => settle(false)}
                />
            )}
        </ConfirmContext.Provider>
    );
};

export default ConfirmDialog;
