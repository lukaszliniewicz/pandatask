import React, { useEffect, useRef } from 'react';
import Icon from '../Icon';
import Button from '../ui/Button';
import { __ } from '@wordpress/i18n';

const TaskFormActions = ({ activeTab, isEdit, isSubmitting, onCancel, onTabChange, saveError = '' }) => {
    const submitRef = useRef(null);

    // The submit button stays focusable while pending, but if focus
    // still lands on <body> and the save fails, put it back on the
    // submit button once the error is showing. On success the dialog
    // closes and focus returns to the opener instead.
    useEffect(() => {
        if (saveError && document.activeElement === document.body) {
            submitRef.current?.focus();
        }
    }, [saveError]);

    return (
    <div className="pandat69-form-actions pandat69-task-form-actions">
        <div>
            {activeTab !== 'general' && (
                <Button onClick={() => onTabChange(activeTab === 'people' ? 'schedule' : 'general')}>
                    <Icon name="chevron-left" />{' '}{__( 'Previous', 'pandatask' )}
                </Button>
            )}
            {activeTab !== 'people' && (
                <Button onClick={() => onTabChange(activeTab === 'general' ? 'schedule' : 'people')}>
                    {__( 'Next', 'pandatask' )}{' '}<Icon name="chevron-right" />
                </Button>
            )}
        </div>
        <div>
            <Button onClick={onCancel} pending={isSubmitting}>
                {__( 'Cancel', 'pandatask' )}
            </Button>
            <Button ref={submitRef} variant="primary" type="submit" pending={isSubmitting}>
                {isSubmitting ? __( 'Saving…', 'pandatask' ) : (isEdit ? __( 'Save changes', 'pandatask' ) : __( 'Create task', 'pandatask' ))}
            </Button>
        </div>
    </div>
    );
};

export default TaskFormActions;
