import React, { useId, useState } from 'react';
import {createPendingCaptureStore} from '../../../shared/notes/pending-captures.js';
import {capturePendingNote} from '../../notes/captureNote.mjs';
import {createRandomId} from '../../utils/randomId';
import {useConfig} from '../../context/ConfigContext';
import {useUserBoards} from '../../hooks/useUserBoards';
import Button from '../ui/Button';
import { Checkbox } from '../ui';
import Select from '../ui/Select';
import Field from '../ui/Field';
import { __, sprintf } from '@wordpress/i18n';
import {noteName} from '../../notes/noteName.mjs';
const store = createPendingCaptureStore();

const NotePublication = ({note,initialCapture,onPublished,onChanged,onBusyChange,onLockChange,disabled}) => {
  const {apiClient,captureAccount} = useConfig();
  const id = useId(), boards = useUserBoards();
  const [expanded,setExpanded]=useState(Boolean(initialCapture));
  const [record,setRecord] = useState(initialCapture || null);
  const [board,setBoard] = useState(initialCapture?.payload.publicationRequest.board_name || '');
  const [instructions,setInstructions] = useState(initialCapture?.payload.publicationRequest.include_instructions || false);
  const [deviceContext,setDeviceContext] = useState(initialCapture?.payload.publicationRequest.include_device_context || false);
  const desktopSources = (note.sources || []).filter((source)=>source.namespace==='pandatask-capture:v1');
  const [busy,setBusy] = useState(false), [message,setMessage] = useState(''), [rejected,setRejected] = useState(Boolean(initialCapture?.payload.failure?.definitive));
  const working = (value) => {setBusy(value);onBusyChange(value);};
  const publish = async () => {
    if (busy || disabled) return;
    const body = record?.payload.publicationRequest || {expected_version:note.version,capture_id:createRandomId(),board_name:board,include_instructions:instructions,include_device_context:deviceContext};
    const intent = record || {account:captureAccount,captureId:body.capture_id,payload:{kind:'publish',phase:'pending',sourceNoteId:note.id,noteTitle:sprintf(
        /* translators: %s: note title. */
        __( 'Board snapshot · %s', 'pandatask' ),
        noteName(note)
      ),publicationRequest:body}};
    working(true);setMessage('');onLockChange(true);
    try {
      const saved = await capturePendingNote({apiClient,store,record:intent,onDurable:setRecord});
      setRecord(null);onLockChange(false);await onPublished(saved);
    } catch(error) {
      const failure = error.captureFailure;
      setRejected(Boolean(failure?.definitive));
      setMessage(failure?.definitive ? sprintf(
        /* translators: %s: error message. */
        __( '%s Review the current note and destination before starting a replacement snapshot.', 'pandatask' ),
        error.message
      ) : error.message || __( 'Publication was not confirmed. Retry sends the same snapshot request.', 'pandatask' ));
    } finally {working(false);}
  };
  const release = async () => {
    working(true);
    try {await onChanged();if(record) await store.remove(captureAccount,record.captureId);setRecord(null);setRejected(false);onLockChange(false);setMessage( __( 'The rejected request was cleared. Review the current snapshot before publishing.', 'pandatask' ) );}
    catch(error){setMessage(error.message);}finally{working(false);}
  };
  return <details className="pandat69-note-organize" open={expanded || Boolean(record)} onToggle={(event)=>setExpanded(event.currentTarget.open)}><summary>{__( 'Publish a board snapshot', 'pandatask' )}</summary><p>{__( 'Your original note and its history stay with you only. This creates a new board note with the current text, sources and assets.', 'pandatask' )}</p>
    <Field label={__( 'Destination board', 'pandatask' )}><Select id={id} value={board} disabled={busy || Boolean(record)} onChange={(event)=>setBoard(event.target.value)}><option value="">{__( 'Choose a board', 'pandatask' )}</option>{(boards.isError?[]:boards.data || []).filter((row)=>!row.id.startsWith('user_')).map((row)=><option key={row.id} value={row.id}>{row.name}</option>)}</Select></Field>
      <Checkbox label={__( 'Include my agent instructions', 'pandatask' )} checked={instructions} disabled={busy || Boolean(record)} onChange={(event)=>setInstructions(event.target.checked)} />
      {desktopSources.length>0 && <>
        <Checkbox label={__( 'Share desktop app and document context', 'pandatask' )} description={__( 'App names, window titles and local document paths stay private by default. Text in the note body is copied as written.', 'pandatask' )} checked={deviceContext} disabled={busy || Boolean(record)} onChange={(event)=>setDeviceContext(event.target.checked)} />
        <details><summary>{__( 'Review desktop context before sharing', 'pandatask' )}</summary>{desktopSources.map((source)=><dl className="pandat69-note-device-preview" key={source.id}>{Object.entries(source.locator?.observation || {}).filter(([key,value])=>['application','window','document_title','document_uri','file_locator'].includes(key) && value).map(([key,value])=><React.Fragment key={key}><dt>{({application:__( 'Application', 'pandatask' ),window:__( 'Window', 'pandatask' ),document_title:__( 'Document', 'pandatask' ),document_uri:__( 'Document address', 'pandatask' ),file_locator:__( 'Local location', 'pandatask' )})[key]}</dt><dd>{String(value)}</dd></React.Fragment>)}</dl>)}</details>
      </>}
      <div className="pandat69-note-actions">{rejected && <Button disabled={busy} onClick={release}>{__( 'Review a replacement snapshot', 'pandatask' )}</Button>}<Button variant="primary" onClick={publish} disabled={busy || disabled || !board || rejected}>{record?__( 'Retry publication', 'pandatask' ):__( 'Publish snapshot', 'pandatask' )}</Button></div>
    {message && <p role="status">{message}</p>}
  </details>;
};
export default NotePublication;
