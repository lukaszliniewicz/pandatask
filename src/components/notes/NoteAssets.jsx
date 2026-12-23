import React, {useId,useState} from 'react';
import {createPendingCaptureStore} from '../../../shared/notes/pending-captures.js';
import {capturePendingNote,prepareCaptureRepair,readNoteImage,noteImagePreview} from '../../notes/captureNote.mjs';
import {createRandomId} from '../../utils/randomId';
import {useConfig} from '../../context/ConfigContext';
import NoteCaptureRecovery from './NoteCaptureRecovery';
import Button from '../ui/Button';
import TextInput from '../ui/TextInput';
import Field from '../ui/Field';
import FileInput from '../ui/FileInput';
import ImageViewer from '../ui/ImageViewer';
import {noteImages} from '../../notes/noteImages.mjs';
import { __, sprintf } from '@wordpress/i18n';
import {noteName} from '../../notes/noteName.mjs';
const store=createPendingCaptureStore();

const AssetAlternativeText=({asset,disabled,onSave})=>{
  const id=useId(),[alt,setAlt]=useState(asset.alt || '');
  return <div className="pandat69-note-alt-editor"><Field label={__( 'Alternative text', 'pandatask' )}><TextInput id={id} value={alt} maxLength={1000} disabled={disabled} onChange={(event)=>setAlt(event.target.value)}/></Field><button type="button" disabled={disabled || alt===(asset.alt || '')} onClick={()=>onSave(alt)}>{__( 'Save alternative text', 'pandatask' )}</button></div>;
};
const NoteAssets=({note,onChanged,initialCapture=null,disabled=false,onBusyChange})=>{
  const {apiClient,captureAccount}=useConfig(),id=useId();
  const [pending,setPending]=useState(initialCapture),[busy,setBusy]=useState(false),[error,setError]=useState(''),[viewing,setViewing]=useState(null);
  const images=noteImages(note);
  const working=(value)=>{setBusy(value);onBusyChange?.(value);};
  const draft=pending?.payload.phase==='draft';
  const editable=note.can_edit && !note.trashed_at;
  const upload=async(record)=>{
    working(true);setError('');
    try{await capturePendingNote({apiClient,store,record,onDurable:setPending});setPending(null);await onChanged();}
    catch(err){setError(err.message || __( 'The image save was not confirmed. It is kept for retry.', 'pandatask' ));}
    finally{working(false);}
  };
  const changeDraft=async(assets)=>{
    const next={...pending,payload:{...pending.payload,assets}};
    setPending(next);
    try{await store.put(next);}catch(err){setError(err.message);}
  };
  const repair=async()=>{
    working(true);
    try{const next=prepareCaptureRepair(pending,{captureId:createRandomId()});await store.replace(captureAccount,pending.captureId,next);setPending(next);setError('');}
    catch(err){setError(err.message);}finally{working(false);}
  };
  const skip=async()=>{
    working(true);
    try{await onChanged();await store.remove(captureAccount,pending.captureId);setPending(null);setError('');}
    catch(err){setError(err.message);}finally{working(false);}
  };
  const choose=async(event)=>{
    const file=event.target.files[0];event.target.value='';
    if(!file || busy || disabled)return;
    working(true);setError('');
    try{
      const asset=await readNoteImage(file);
      const record=pending || {account:captureAccount,captureId:createRandomId(),payload:{kind:'assets',phase:'draft',savedNoteId:note.id,noteTitle:noteName(note),assets:[]}};
      const next={...record,payload:{...record.payload,assets:[...record.payload.assets,asset]}};
      await store.put(next);setPending(next);
    }catch(err){setError(err.message);}finally{working(false);}
  };
  const mutate=async(method,asset,body)=>{
    if(busy || disabled)return;
    working(true);setError('');
    try{await apiClient[method](`notes/${note.id}/assets/${asset.id}`,method==='delete'?{data:body}:body);await onChanged();}
    catch(err){setError(err.message || __( 'The image change was not confirmed. Reload before trying again.', 'pandatask' ));}
    finally{working(false);}
  };
  return <section className="pandat69-note-assets" aria-label={__( 'Note assets', 'pandatask' )}>
    {note.assets?.length>0 && <div className="pandat69-note-gallery">{note.assets.map((asset)=><figure key={asset.id}>
      {asset.kind==='audio' ? <>
        <audio controls preload="none" src={asset.download_url} aria-label={sprintf(
          /* translators: %s: audio filename. */
          __( 'Voice note: %s', 'pandatask' ),
          asset.filename
        )}/>
        <p>{Math.floor((asset.duration_ms || 0)/60000)}:{String(Math.floor((asset.duration_ms || 0)/1000)%60).padStart(2,'0')}{' · '}{asset.description ? sprintf(
          /* translators: %s: audio description. */
          __( 'Original WAV · %s', 'pandatask' ),
          asset.description
        ) : __( 'Original WAV', 'pandatask' )}</p>
        <a href={asset.download_url} download={asset.filename}>{__( 'Download original recording', 'pandatask' )}</a>
      </> : <button type="button" className="pandat69-note-image-button" onClick={()=>setViewing(asset.id)} aria-label={sprintf(
            /* translators: %s: image description or filename. */
            __( 'View image: %s', 'pandatask' ),
            asset.alt || asset.filename
          )}><img src={asset.download_url} loading="lazy" alt={asset.alt || ''} width={asset.width} height={asset.height}/></button>}
      <figcaption><span>{asset.filename}</span>{editable && <button type="button" disabled={busy || disabled || Boolean(pending)} onClick={()=>mutate('delete',asset,{expected_version:note.version})}>{__( 'Remove', 'pandatask' )}</button>}</figcaption>
      {editable && asset.kind!=='audio' && <AssetAlternativeText key={`${asset.id}-${asset.alt}`} asset={asset} disabled={busy || disabled || Boolean(pending)} onSave={(alt)=>mutate('patch',asset,{expected_version:note.version,alt})}/>}</figure>)}</div>}
    {draft && <section className="pandat69-note-gallery" aria-label={__( 'Images ready to save', 'pandatask' )}>{pending.payload.assets.map((asset)=><figure key={asset.asset_capture_id}>{noteImagePreview(asset) && <img src={noteImagePreview(asset)} alt={asset.alt || ''}/>}<figcaption>{asset.filename}<button type="button" disabled={busy || disabled} onClick={()=>changeDraft(pending.payload.assets.filter((row)=>row!==asset))}>{__( 'Remove', 'pandatask' )}</button></figcaption><AssetAlternativeText asset={asset} disabled={busy || disabled} onSave={(alt)=>changeDraft(pending.payload.assets.map((row)=>row===asset?{...row,alt}:row))}/></figure>)}</section>}
    {editable && <FileInput id={id} className="pandat69-note-image-input" buttonLabel={__( 'Add image', 'pandatask' )} aria-label={__( 'Add image', 'pandatask' )} accept="image/png,image/jpeg,image/webp" onChange={choose} disabled={busy || disabled || Boolean(pending && !draft) || (note.assets?.length || 0)+(pending?.payload.assets?.length || 0)>=20}/>}
    {pending && <><NoteCaptureRecovery record={pending} busy={busy} onRepair={repair} onSkip={skip}/><Button disabled={busy || disabled || !editable || Boolean(pending.payload.failure?.definitive)} onClick={()=>upload(pending)}>{draft?__( 'Save images', 'pandatask' ):__( 'Retry unfinished images', 'pandatask' )}</Button></>}
    {error && <p className="pandat69-error" role="alert">{error}</p>}
    {viewing!==null && images.length>0 && <ImageViewer images={images} initialId={viewing} title={noteName(note)} onClose={()=>setViewing(null)}/>}
  </section>;
};
export default NoteAssets;
