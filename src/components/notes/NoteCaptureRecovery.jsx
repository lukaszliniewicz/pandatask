import React from 'react';
import Button from '../ui/Button';
import { __, sprintf } from '@wordpress/i18n';
/** Actions are offered only after the shared protocol classified a rejected write. */
const NoteCaptureRecovery=({record,busy,onRepair,onSkip,onOpen})=>{
  if(!record)return null;
  const savedId=record.payload.savedNoteId || record.payload.failure?.savedNoteId;
  const definitive=record.payload.failure?.definitive;
  return <aside className="pandat69-note-recovery" aria-label={__( 'Capture recovery', 'pandatask' )}>
    {savedId && <p><strong>{sprintf(
      /* translators: %s: saved note number. */
      __( 'Note #%s is saved.', 'pandatask' ),
      savedId
    )}</strong>{' '}{__( 'Accepted content and images are kept.', 'pandatask' )}{' '}{onOpen && <button type="button" disabled={busy} onClick={onOpen}>{__( 'Open saved note', 'pandatask' )}</button>}</p>}
    <p>{definitive?__( 'The server rejected the remaining request. You can repair it before trying again.', 'pandatask' ):__( 'This capture is kept on this device until every save is confirmed. Retry sends the same capture.', 'pandatask' )}</p>
    {definitive && <div className="pandat69-note-actions"><Button disabled={busy} onClick={onRepair}>{savedId?__( 'Repair remaining images', 'pandatask' ):__( 'Repair rejected capture', 'pandatask' )}</Button>{savedId && onSkip && <button type="button" disabled={busy} onClick={onSkip}>{__( 'Continue without remaining images', 'pandatask' )}</button>}</div>}
  </aside>;
};
export default NoteCaptureRecovery;
