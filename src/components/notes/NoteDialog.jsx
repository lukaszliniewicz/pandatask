import React, {useCallback,useRef,useState} from 'react';
import {notesApi} from '../../api/notes';
import {useConfig} from '../../context/ConfigContext';
import {useNote,useRefreshNotes} from '../../hooks/useNotes';
import {useUserBoards} from '../../hooks/useUserBoards';
import {useNoteHistory} from '../../hooks/useNoteHistory';
import Modal from '../Modal';
import NoteAssets from './NoteAssets';
import NoteForm from './NoteForm';
import NoteSnapshot from './NoteSnapshot';
import NoteHistory from './NoteHistory';
import NotePublication from './NotePublication';
import NoteTaskAction from './NoteTaskAction';
import NoteLinks from './NoteLinks';
import NoteSourceMove from './NoteSourceMove';
import {safeNoteSourceUrl} from '../../notes/captureNote.mjs';
import '../../../assets/scss/components/_notes.scss';
import Button from '../ui/Button';
import TextInput from '../ui/TextInput';
import Field from '../ui/Field';
import {Menu,MenuItem} from '../ui';
import Icon from '../Icon';
import NoteHeading from './NoteHeading';
import {useQueryClient} from '@tanstack/react-query';
import {formatDateTimeWithZone} from '../../dateFormat.mjs';
import { __, _n, sprintf } from '@wordpress/i18n';
import { interpolateTextParts } from '../../utils.js';

const NoteDialog=({noteId=null,initialCapture=null,defaults={},keepWith:chosenSource=null,onClose,onSaved,onShowSavedNote})=>{
  const {apiClient,currentUser}=useConfig();
  const queryClient=useQueryClient();
  const initialKind=initialCapture?.payload?.kind;
  const keepWith=chosenSource || initialCapture?.payload?.keepWith || null;
  const [activeId,setActiveId]=useState(noteId || (initialKind==='assets'?initialCapture.payload.savedNoteId:['publish','action'].includes(initialKind)?initialCapture.payload.sourceNoteId:null));
  const [editing,setEditing]=useState(!activeId),[editNote,setEditNote]=useState(null);
  const [busy,setBusy]=useState(false),[notice,setNotice]=useState(''),[locked,setLocked]=useState(['publish','action'].includes(initialKind)?initialKind:null);
  const [confirmation,setConfirmation]=useState('');
  const [justSaved,setJustSaved]=useState(null),[moving,setMoving]=useState(false);
  const [assetCapture,setAssetCapture]=useState(initialKind==='assets'?initialCapture:null);
  const [deletedId,setDeletedId]=useState(null);
  const beforeClose=useRef(null), registerClose=useCallback((callback)=>{beforeClose.current=callback;},[]);
  const query=useNote(deletedId?null:activeId),refresh=useRefreshNotes(),history=useNoteHistory(activeId),boards=useUserBoards();
  const note=deletedId===activeId?null:(query.isError?null:query.data?.note);
  const savedBoardName=note?(boards.data||[]).find((row)=>row.id===note.board_name)?.name:null;
  const disabled=busy || locked || history.busy;
  const changed=async()=>{await refresh();await query.refetch();history.clear();};
  const close=async()=>{
    if(busy){setNotice( __( 'Wait for the current request to finish before closing.', 'pandatask' ) );return;}
    try{await beforeClose.current?.();onClose();}catch(error){setNotice(error.message);}
  };
  const mutate=async(method,path,body)=>{
    if(disabled)return;
    setBusy(true);setNotice('');setJustSaved(null);
    try{await apiClient[method](path,body);await changed();}
    catch(error){setNotice(error.message || __( 'The change was not confirmed. Reload before trying again.', 'pandatask' ));}
    finally{setBusy(false);}
  };
  const openNote=(value)=>{setActiveId(value);setEditNote(null);setEditing(false);setConfirmation('');setJustSaved(null);setMoving(false);history.clear();};
  // A source without an address is only known by its notes, so the new note joins them once it is saved.
  const keepTogether=async(saved)=>{
    if(!keepWith || saved.source_group?.key===keepWith.source.key)return true;
    try{await notesApi(apiClient).moveToSource(saved.id,saved.version,keepWith.latest.id);await refresh();return true;}catch{return false;}
  };
  const showSaved=async(saved,options)=>{
    // Closing now would leave the note outside its group without a word.
    setBusy(true);
    const kept=await keepTogether(saved);
    setBusy(false);
    setAssetCapture(options?.capture || null);openNote(saved.id);setJustSaved(saved);
    setNotice(!kept?__( 'The note is saved, but it is not grouped with the others from this source. You can move it from the note’s menu.', 'pandatask' ):saved.scope==='private'?__( 'Saved to notes only you can see.', 'pandatask' ):__( 'Saved to the board.', 'pandatask' ));
    onSaved?.(saved);
  };
  const move=async(likeNoteId)=>{setMoving(false);await mutate('post',`notes/${note.id}/source`,{expected_version:note.version,like_note_id:likeNoteId});};
  const keepWithUrl=safeNoteSourceUrl(keepWith?.source.url);
  const formDefaults=keepWithUrl?{...defaults,sources:[{kind:'web',namespace:'web',url:keepWithUrl,title:keepWith.source.title}]}:defaults;
  const exportNote=async()=>{
    setBusy(true);setNotice('');setJustSaved(null);
    try{
      const snapshot=await notesApi(apiClient).export(note.id);
      const url=URL.createObjectURL(new Blob([JSON.stringify(snapshot,null,2)],{type:'application/json'}));
      const link=document.createElement('a');link.href=url;link.download=`pandatask-note-${note.id}-v${note.version}.json`;link.click();setTimeout(()=>URL.revokeObjectURL(url),1000);
      setNotice( __( 'Current note exported. The JSON includes image metadata; original image files and history are in your backups.', 'pandatask' ) );
    }catch(error){setNotice(error.message || __( 'The note could not be exported.', 'pandatask' ));}finally{setBusy(false);}
  };
  const purge=async()=>{
    if(disabled || confirmation!=='DELETE')return;
    setBusy(true);setNotice('');setJustSaved(null);
    try{
      const purgedId=note.id;
      await notesApi(apiClient).purge(note.id,note.version,'delete_permanently');
      // The note is gone: stop its detail query and drop its cache entry
      // before refreshing the lists, so the refresh cannot request the
      // deleted note again (I-15, PT-UX-061).
      setDeletedId(purgedId);
      await queryClient.cancelQueries({queryKey:['notes',currentUser?.id,'detail',purgedId],exact:true});
      queryClient.removeQueries({queryKey:['notes',currentUser?.id,'detail',purgedId],exact:true});
      await refresh();onClose();
    }
    catch(error){setNotice(error.message || __( 'Permanent deletion was not confirmed. Reload to check the note.', 'pandatask' ));}finally{setBusy(false);}
  };
  return <Modal isOpen onClose={close} title={activeId?__( 'Note', 'pandatask' ):__( 'Capture a note', 'pandatask' )} initialFocusSelector={activeId?null:initialCapture?.payload?.phase==='pending'?'button[type="submit"]':'[contenteditable="true"]'}>
    {notice && <p role="status" className="pandat69-ui-field-hint">{notice}{justSaved&&!editing&&onShowSavedNote&&<>{' '}<Button onClick={()=>onShowSavedNote(justSaved)}>{__( 'Show', 'pandatask' )}</Button></>}</p>}
    {activeId && !deletedId && query.isPending && <p role="status">{__( 'Opening note…', 'pandatask' )}</p>}
    {activeId && !deletedId && query.isError && <p className="pandat69-error" role="alert">{__( 'This note is unavailable. It may have been removed or your access may have changed.', 'pandatask' )}{' '}<button type="button" onClick={()=>query.refetch()}>{__( 'Try again', 'pandatask' )}</button></p>}
    {editing && note && (!note.can_edit || note.trashed_at) && <p role="alert">{__( 'This note can no longer be edited. Reload before continuing.', 'pandatask' )}</p>}
    {keepWith && !activeId && <p className="pandat69-ui-field-hint">{defaults.combined ? sprintf(
      /* translators: %d: number of notes put together. */
      _n( 'A draft made from %d note. It stays as it is; its images and files are not copied.', 'A draft made from %d notes. They stay as they are; their images and files are not copied.', defaults.combined, 'pandatask' ),
      defaults.combined
    ) : sprintf(
      /* translators: %s: title of the page or document the note is about. */
      __( 'Kept with your notes from “%s”.', 'pandatask' ),
      keepWith.source.title
    )}</p>}
    {editing && (!activeId || (note?.can_edit && !note.trashed_at)) && <NoteForm key={activeId || initialCapture?.captureId || 'new'} note={editNote} initialCapture={activeId?null:initialCapture} defaults={formDefaults} registerClose={registerClose} keepWith={keepWith} onSaved={showSaved}/>}
    {note && !editing && <article className="pandat69-note-detail"><header><NoteHeading note={note} as="h2"/><p className="pandat69-ui-field-hint">{interpolateTextParts(
        note.trashed_at ? (
            /* translators: 1: note visibility or destination, 2: note version number, 3: date the note was moved to trash. */
            __( '%1$s · version %2$s · in trash since %3$s', 'pandatask' )
        ) : (
            /* translators: 1: note visibility or destination, 2: note version number. */
            __( '%1$s · version %2$s', 'pandatask' )
        ),
        [
            note.scope==='private'?__( 'Only me', 'pandatask' ):savedBoardName?sprintf(
                /* translators: %s: board name. */
                __( 'Board · %s', 'pandatask' ),
                savedBoardName
            ):__( 'Board', 'pandatask' ),
            note.version,
            note.trashed_at ? formatDateTimeWithZone(note.trashed_at) : '',
        ]
      )}</p>
      <div className="pandat69-note-actions">
        {note.can_edit && !note.trashed_at && <Button disabled={disabled} onClick={()=>{setEditNote(note);setEditing(true);}}>{__( 'Edit note', 'pandatask' )}</Button>}
        <Button disabled={busy || history.busy} onClick={()=>history.load()}>{__( 'History', 'pandatask' )}</Button>
        <Menu label={__( 'More', 'pandatask' )} trigger={<Button disabled={busy}>{__( 'More', 'pandatask' )}{' '}<Icon name="chevron-down" size={16}/></Button>}><MenuItem icon="download" disabled={busy} onClick={exportNote}>{__( 'Export JSON', 'pandatask' )}</MenuItem>{note.can_edit && !note.trashed_at && <MenuItem icon="link" disabled={disabled} onClick={()=>setMoving(true)}>{__( 'Move to another source', 'pandatask' )}</MenuItem>}</Menu>
        {note.can_edit && <Button disabled={disabled} onClick={()=>mutate('post',`notes/${note.id}/${note.trashed_at?'restore':'trash'}`,{expected_version:note.version})}>{note.trashed_at?__( 'Restore note', 'pandatask' ):__( 'Move to trash', 'pandatask' )}</Button>}
      </div></header>
      {moving && note.can_edit && !note.trashed_at && <NoteSourceMove note={note} disabled={disabled} onMove={move} onClose={()=>setMoving(false)}/>}
      <NoteSnapshot note={note} showAssets={false}><NoteAssets key={note.id} note={note} disabled={disabled} onBusyChange={setBusy} onChanged={changed} initialCapture={assetCapture?.payload.savedNoteId===note.id?assetCapture:null}/></NoteSnapshot>
      <NoteLinks note={note} disabled={disabled} onOpen={openNote} onMutation={mutate}/>
      {note.can_edit && !note.trashed_at && <NoteTaskAction key={`action-${note.id}`} note={note} initialCapture={initialKind==='action' && initialCapture.payload.sourceNoteId===note.id?initialCapture:null} onChanged={changed} onBusyChange={setBusy} onLockChange={(value)=>setLocked(value?'action':null)} disabled={busy || Boolean(locked && locked!=='action')}/>}
      {note.scope==='private' && !note.trashed_at && <NotePublication onChanged={changed} key={`publish-${note.id}`} note={note} initialCapture={initialKind==='publish' && initialCapture.payload.sourceNoteId===note.id?initialCapture:null} onBusyChange={setBusy} onLockChange={(value)=>setLocked(value?'publish':null)} disabled={busy || Boolean(locked && locked!=='publish')} onPublished={async(saved)=>{await refresh();openNote(saved.id);setNotice( __( 'Board snapshot saved. Your original note is kept.', 'pandatask' ) );}}/>}
      <NoteHistory history={history} note={note} disabled={disabled} onRestore={(version)=>mutate('post',`notes/${note.id}/revisions/${version}/restore`,{expected_version:note.version})}/>
      {note.trashed_at && note.can_purge && <details className="pandat69-note-organize"><summary>{__( 'Delete permanently', 'pandatask' )}</summary><p>{__( 'This removes the note, its history and its links. Tasks created from it are kept. This cannot be undone.', 'pandatask' )}</p><Field label={__( 'Type DELETE to confirm', 'pandatask' )}><TextInput id={`purge-note-${note.id}`} value={confirmation} onChange={(event)=>setConfirmation(event.target.value)} autoComplete="off"/></Field><Button disabled={disabled || confirmation!=='DELETE'} onClick={purge}>{__( 'Delete permanently', 'pandatask' )}</Button></details>}
    </article>}
  </Modal>;
};
export default NoteDialog;
