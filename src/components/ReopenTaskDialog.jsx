import React, { useEffect, useState } from 'react';
import Modal from './Modal';
import { useTaskMutations } from '../hooks/useTaskMutations';
import { useTaskStatuses, statusIsActive } from '../hooks/useTaskStatuses';
import Button from './ui/Button';
import { useToast } from './ui';
import Select from './ui/Select';
import Textarea from './ui/Textarea';
import Field from './ui/Field';
import { __, sprintf } from '@wordpress/i18n';

const ReopenTaskDialog = ({ task, targetStatus = 'in-progress', onClose, onCompleted }) => {
  const { reopenTask } = useTaskMutations();
  const toast = useToast();
  const { statuses } = useTaskStatuses(task?.board_name);
  const [reason, setReason] = useState('');
  const [status, setStatus] = useState(targetStatus);
  const [error, setError] = useState('');

  useEffect(() => {
    setStatus(targetStatus);
    setReason('');
    setError('');
  }, [task?.id, targetStatus]);

  if (!task) return null;

  const submit = async event => {
    event.preventDefault();
    if (reopenTask.isPending) return;
    setError('');
    if (!reason.trim()) {
      setError( __( 'Explain why this completed task needs to be reopened.', 'pandatask' ) );
      return;
    }
    try {
      await reopenTask.mutateAsync({id: task.id, status, reason: reason.trim()});
      toast( sprintf(
        /* translators: %s: task name. */
        __( 'Reopened “%s”.', 'pandatask' ),
        task.name
      ) );
      onCompleted?.(task);
      onClose();
    } catch (err) {
      setError(err?.message || __( 'Failed to reopen task.', 'pandatask' ));
    }
  };

  return (
    <Modal isOpen onClose={onClose} title={sprintf(
      /* translators: %s: task name. */
      __( 'Reopen: %s', 'pandatask' ),
      task.name
    )}>
      <form className="pandat69-form" onSubmit={submit}>
        <p className="pandat69-ui-field-hint">
          {__( 'Reopen only when the original task was not truly complete or needs corrective rework. Later related requests should be recorded as follow-up work or a follow-up task instead.', 'pandatask' )}
        </p>
        <fieldset className="pandat69-fieldset">
          <legend>{__( 'Reopen details', 'pandatask' )}</legend>
          <Field className="pandat69-form-field" label={__( 'Reopen as', 'pandatask' )}>
            <Select value={status} onChange={event => setStatus(event.target.value)}>
              {statuses.filter(item => item.key !== 'done' && statusIsActive(item)).map(item => <option key={item.key} value={item.key}>{item.label}</option>)}
            </Select>
          </Field>
          <Field className="pandat69-form-field" label={__( 'Reason', 'pandatask' )} marker="required" error={error || undefined}>
            <Textarea
              rows="4"
              value={reason}
              onChange={event => setReason(event.target.value)}
              required
              placeholder={__( 'What was incomplete or what corrective rework is needed?', 'pandatask' )}
            />
          </Field>
        </fieldset>
        <div className="pandat69-form-actions">
          <Button onClick={onClose}>{__( 'Cancel', 'pandatask' )}</Button>
          <Button variant="primary" type="submit"  pending={reopenTask.isPending}>
            {reopenTask.isPending ? __( 'Reopening…', 'pandatask' ) : __( 'Reopen task', 'pandatask' )}
          </Button>
        </div>
      </form>
    </Modal>
  );
};

export default ReopenTaskDialog;
