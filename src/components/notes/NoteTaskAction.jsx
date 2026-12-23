import React, {useId,useState} from 'react';
import {createPendingCaptureStore} from '../../../shared/notes/pending-captures.js';
import {createPendingNoteAction} from '../../notes/captureNote.mjs';
import {createRandomId} from '../../utils/randomId';
import {useConfig} from '../../context/ConfigContext';
import {useUserBoards} from '../../hooks/useUserBoards';
import Button from '../ui/Button';
import { Checkbox } from '../ui';
import Select from '../ui/Select';
import TextInput from '../ui/TextInput';
import Field from '../ui/Field';
import { createInterpolateElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {noteName} from '../../notes/noteName.mjs';
const store=createPendingCaptureStore();

const NoteTaskAction=({note,initialCapture,onChanged,onBusyChange,onLockChange,disabled})=>{
  const {apiClient,captureAccount,currentUser}=useConfig(), boards=useUserBoards(),id=useId();
  const [expanded,setExpanded]=useState(Boolean(initialCapture));
  const initial=initialCapture?.payload.actionRequest;
  const [name,setName]=useState(initial?.name || noteName(note)),[board,setBoard]=useState(initial?.board_name || (note.scope==='private'?`user_${currentUser.id}`:note.board_name));
  const [copy,setCopy]=useState(Boolean(initial?.description)),[record,setRecord]=useState(initialCapture || null);
  const [busy,setBusy]=useState(false),[message,setMessage]=useState(''),[result,setResult]=useState(null),[rejected,setRejected]=useState(Boolean(initialCapture?.payload.failure?.definitive));
  const working=(value)=>{setBusy(value);onBusyChange(value);};
  const create=async()=>{
    if(busy || disabled) return;
    const body=record?.payload.actionRequest || {capture_id:createRandomId(),expected_version:note.version,board_name:board,name,...(copy?{description:note.content}:{})};
    const intent=record || {account:captureAccount,captureId:body.capture_id,payload:{kind:'action',phase:'pending',sourceNoteId:note.id,noteTitle:sprintf(
      /* translators: %s: task title. */
      __( 'Create task · %s', 'pandatask' ),
      name
    ),actionRequest:body}};
    working(true);onLockChange(true);setMessage('');
    try {const saved=await createPendingNoteAction({apiClient,store,record:intent,onDurable:setRecord});setRecord(null);setResult(saved.task);onLockChange(false);setMessage( __( 'Task created. Your note is kept and linked to it.', 'pandatask' ) );await onChanged();}
    catch(error){setRejected(Boolean(error.captureFailure?.definitive));setMessage(error.message || __( 'Task creation was not confirmed. Retry sends the same request.', 'pandatask' ));}
    finally{working(false);}
  };
  const release=async()=>{working(true);try{await onChanged();await store.remove(captureAccount,record.captureId);setRecord(null);setRejected(false);onLockChange(false);setMessage( __( 'The rejected request was cleared. Review the current note and task destination.', 'pandatask' ) );}catch(error){setMessage(error.message);}finally{working(false);}};
  return <details className="pandat69-note-organize" open={expanded || Boolean(record)} onToggle={(event)=>setExpanded(event.currentTarget.open)}><summary>{__( 'Create a task from this note', 'pandatask' )}</summary><p>{__( 'The original note is kept and linked to the task.', 'pandatask' )}</p>
    <Field label={__( 'Task title', 'pandatask' )}><TextInput id={`${id}-name`} value={name} maxLength={255} disabled={busy || Boolean(record)} onChange={(event)=>setName(event.target.value)}/></Field>
      <Field label={__( 'Task destination board', 'pandatask' )}><Select id={`${id}-board`} value={board} disabled={busy || Boolean(record)} onChange={(event)=>setBoard(event.target.value)}><option value="">{__( 'Choose a board', 'pandatask' )}</option>{(boards.isError?[]:boards.data || []).map((row)=><option key={row.id} value={row.id}>{row.name}</option>)}</Select></Field>
      <Checkbox label={__( 'Copy note text into the task brief', 'pandatask' )} description={__( 'Everyone who can read the destination task will be able to read the copied text.', 'pandatask' )} checked={copy} disabled={busy || Boolean(record)} onChange={(event)=>setCopy(event.target.checked)} />
      <div className="pandat69-form-actions">
        {rejected && <Button disabled={busy} onClick={release}>{__( 'Review a replacement task request', 'pandatask' )}</Button>}
        <Button variant="primary" disabled={busy || disabled || rejected || !board || !name.trim()} onClick={create}>{record?__( 'Retry task creation', 'pandatask' ):__( 'Create task', 'pandatask' )}</Button>
      </div>
    {message && <p role="status">{message}</p>}{result && <p>{result.frontend_url ? createInterpolateElement(
      sprintf(
        /* translators: %1$s: task number, <taskLink> is the Open task link. */
        __( 'Task #%1$s · <taskLink>Open task</taskLink>', 'pandatask' ),
        result.id
      ),
      { taskLink: <a href={result.frontend_url}>Open task</a> }
    ) : sprintf(
      /* translators: %s: task number. */
      __( 'Task #%s', 'pandatask' ),
      result.id
    )}</p>}
  </details>;
};
export default NoteTaskAction;
