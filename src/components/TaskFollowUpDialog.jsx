import React, { useState } from 'react';
import { useTaskLifecycleMutations } from '../hooks/useTaskLifecycle';
import Modal from './Modal';
import Button from './ui/Button';
import TextInput from './ui/TextInput';
import Textarea from './ui/Textarea';
import Field from './ui/Field';
import { __, sprintf } from '@wordpress/i18n';

const FollowUpForm = ({ task, onClose, onCreated }) => {
    const { createFollowUp } = useTaskLifecycleMutations();
    const [name, setName] = useState(sprintf(
        /* translators: %s: task name. */
        __( 'Follow up: %s', 'pandatask' ),
        task.name
    ));
    const [description, setDescription] = useState('');
    const [trigger, setTrigger] = useState('');
    const [error, setError] = useState('');

    const submit = async event => {
        event.preventDefault();
        if (createFollowUp.isPending) return;
        setError('');
        try {
            const created = await createFollowUp.mutateAsync({
                taskId: task.id,
                data: {
                    name: name.trim(),
                    description,
                    trigger,
                },
            });
            onCreated?.(created);
            onClose();
        } catch (err) {
            setError(err?.message || __( 'Could not create the follow-up task.', 'pandatask' ));
        }
    };

    return (
        <Modal isOpen onClose={onClose} title={__( 'Create follow-up task', 'pandatask' )}>
            <form className="pandat69-form" onSubmit={submit}>
                <p className="pandat69-ui-field-hint">
                    {__( 'The source task remains completed. This new task records a meaningful later deliverable with explicit causal lineage.', 'pandatask' )}
                </p>
                <fieldset className="pandat69-fieldset">
                    <legend>{__( 'Task details', 'pandatask' )}</legend>
                    <Field className="pandat69-form-field" label={__( 'Task name', 'pandatask' )} marker="required">
                        <TextInput value={name} onChange={event => setName(event.target.value)} required />
                    </Field>
                    <Field className="pandat69-form-field" label={__( 'Description', 'pandatask' )}>
                        <Textarea rows="4" value={description} onChange={event => setDescription(event.target.value)} />
                    </Field>
                    <Field className="pandat69-form-field" label={__( 'Trigger / provenance', 'pandatask' )}>
                        <Textarea
                            rows="3"
                            value={trigger}
                            onChange={event => setTrigger(event.target.value)}
                            placeholder={__( 'Requester, date, email/message URL, or short explanation', 'pandatask' )}
                        />
                    </Field>
                </fieldset>
                {error && <div className="pandat69-form-message pandat69-error" role="alert">{error}</div>}
                <div className="pandat69-form-actions">
                    <Button onClick={onClose}>{__( 'Cancel', 'pandatask' )}</Button>
                    <Button variant="primary" type="submit"  pending={createFollowUp.isPending}>
                        {createFollowUp.isPending ? __( 'Creating…', 'pandatask' ) : __( 'Create follow-up', 'pandatask' )}
                    </Button>
                </div>
            </form>
        </Modal>
    );
};

// Each opening/source identity starts a draft; background updates preserve edits.
const TaskFollowUpDialog = ({ task, isOpen, ...props }) => (
    isOpen && task ? <FollowUpForm key={task.id} task={task} {...props} /> : null
);

export default TaskFollowUpDialog;
