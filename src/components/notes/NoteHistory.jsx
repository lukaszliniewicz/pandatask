import React from 'react';
import NoteSnapshot from './NoteSnapshot';
import Button from '../ui/Button';
import { formatDateTimeWithZone } from '../../dateFormat.mjs';
import { __, sprintf } from '@wordpress/i18n';
import NoteHeading from './NoteHeading';

const NoteHistory = ({history,note,disabled,onRestore}) => <>
  {history.error && <p role="alert">{history.error}</p>}
  {history.revisions && <section aria-label={__( 'Note history', 'pandatask' )}><h3>{__( 'History', 'pandatask' )}</h3>
    {note.trashed_at && <p className="pandat69-ui-field-hint">{sprintf(
      /* translators: %s: date and time the note was moved to trash. */
      __( 'In trash since %s', 'pandatask' ),
      formatDateTimeWithZone(note.trashed_at)
    )}</p>}
    <ul className="pandat69-note-history">{history.revisions.map((revision) => <li key={revision.version}><button type="button" disabled={disabled || history.busy} onClick={() => history.load(revision.version)}>{revision.origin === 'agent' ? sprintf(
        /* translators: 1: version number, 2: revision event, 3: date and time. */
        __( 'Version %1$s · %2$s · Agent · %3$s', 'pandatask' ),
        revision.version,
        revision.event?.replaceAll('_',' ') || __( 'change', 'pandatask' ),
        formatDateTimeWithZone(revision.created_at)
      ) : revision.origin === 'import' ? sprintf(
        /* translators: 1: version number, 2: revision event, 3: date and time. */
        __( 'Version %1$s · %2$s · Import · %3$s', 'pandatask' ),
        revision.version,
        revision.event?.replaceAll('_',' ') || __( 'change', 'pandatask' ),
        formatDateTimeWithZone(revision.created_at)
      ) : sprintf(
        /* translators: 1: version number, 2: revision event, 3: date and time. */
        __( 'Version %1$s · %2$s · %3$s', 'pandatask' ),
        revision.version,
        revision.event?.replaceAll('_',' ') || __( 'change', 'pandatask' ),
        formatDateTimeWithZone(revision.created_at)
      )}</button></li>)}</ul>
    {history.pages > 1 && <nav className="pandat69-note-pagination" aria-label={__( 'History pages', 'pandatask' )}><button type="button" disabled={disabled || history.busy || history.page<=1} onClick={() => history.load(null,history.page-1)}>{__( 'Previous', 'pandatask' )}</button><span>{sprintf(
        /* translators: 1: current page number, 2: total number of pages. */
        __( 'Page %1$s of %2$s', 'pandatask' ),
        history.page,
        history.pages
      )}</span><button type="button" disabled={disabled || history.busy || history.page>=history.pages} onClick={() => history.load(null,history.page+1)}>{__( 'Next', 'pandatask' )}</button></nav>}
  </section>}
  {history.past && <section className="pandat69-note-past" aria-label={sprintf(
      /* translators: %s: version number. */
      __( 'Version %s', 'pandatask' ),
      history.past.version
    )}><h3>{sprintf(
      /* translators: %s: version number. */
      __( 'Version %s', 'pandatask' ),
      history.past.version
    )}</h3><NoteHeading note={history.past.note} as="h4" /><NoteSnapshot note={history.past.note} />{note.can_edit && !note.trashed_at && <Button disabled={disabled || history.busy} onClick={() => onRestore(history.past.version)}>{__( 'Restore as a new version', 'pandatask' )}</Button>}</section>}
</>;
export default NoteHistory;
