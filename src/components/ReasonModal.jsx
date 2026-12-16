import React, { useId, useRef, useState } from 'react';
import Modal from './Modal';
import Button from './ui/Button';
import Textarea from './ui/Textarea';
import Field from './ui/Field';
import { __ } from '@wordpress/i18n';

// onConfirm may return a promise: the dialog waits for the save it
// starts and only clears the typed reason and closes when that save
// succeeds. A returned false (or a thrown error) keeps the dialog open
// with the reason still in it, so a failed save never loses the text
// the member just wrote (B-04). A returned 'conflict' instead closes
// the dialog without an error: the save hit an edit conflict and the
// conflict panel in the task dialog takes over, reachable only once
// this dialog is out of the way. The typed reason stays in the
// caller's retry data for Save anyway.
const ReasonModal = ({ isOpen, onClose, onConfirm, title, message }) => {
    const [comment, setComment] = useState('');
    const [saving, setSaving] = useState(false);
    const [saveError, setSaveError] = useState('');
    const savingRef = useRef(false);
    const commentId = useId();

    const handleConfirm = async () => {
        if (savingRef.current) {
            return;
        }
        savingRef.current = true;
        setSaving(true);
        setSaveError('');
        try {
            const result = await onConfirm(comment);
            if (result === 'conflict') {
                onClose();
                return;
            }
            if (result === false) {
                setSaveError( __( 'The change could not be saved. Your reason is still here.', 'pandatask' ) );
                return;
            }
            setComment('');
            onClose();
        } catch {
            setSaveError( __( 'The change could not be saved. Your reason is still here.', 'pandatask' ) );
        } finally {
            savingRef.current = false;
            setSaving(false);
        }
    };

    const handleClose = () => {
        if (!savingRef.current) {
            onClose();
        }
    };

    return (
        <Modal isOpen={isOpen} onClose={handleClose} title={title}>
            <div className="pandat69-reason-modal-content">
                <p>{message}</p>
                <Field label={__( 'Reason (optional)', 'pandatask' )} error={saveError || undefined}>
                    <Textarea
                        id={commentId}
                        placeholder={__( 'Add context for this change', 'pandatask' )}
                        value={comment}
                        onChange={(e) => setComment(e.target.value)}
                        rows={3}
                    />
                </Field>
                <div className="pandat69-form-actions" style={{ justifyContent: 'flex-end' }}>
                    <Button onClick={handleClose} pending={saving}>{__( 'Cancel', 'pandatask' )}</Button>
                    <Button className="pandat69-save-btn" onClick={handleConfirm} pending={saving}>
                        {saving ? __( 'Saving…', 'pandatask' ) : __( 'Save changes', 'pandatask' )}
                    </Button>
                </div>
            </div>
        </Modal>
    );
};

export default ReasonModal;
