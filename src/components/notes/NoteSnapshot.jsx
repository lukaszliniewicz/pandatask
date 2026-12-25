import React from 'react';
import { useCategories } from '../../hooks/useCategories';
import RichTaskDescription from '../rich-text/RichTaskDescription';
import NoteAssets from './NoteAssets';
import NoteDesktopSource from './NoteDesktopSource';
import { formatDateTimeWithZone } from '../../dateFormat.mjs';
import { htmlText } from '../../notes/noteName.mjs';
import { __, sprintf } from '@wordpress/i18n';
import { interpolateTextParts } from '../../utils.js';

const isDesktopCapture = (source) => source.namespace === 'pandatask-capture:v1';

/**
 * Words typed or pasted into Capture are the note itself. Only a selection in another application is a quotation,
 * and it is not repeated when the note already holds it.
 */
const quotation = (source, text) => {
  const quoted = !isDesktopCapture(source) || [ 'accessibility', 'primary' ].includes(source.locator?.observation?.method) ? source.excerpt : '';
  return quoted && text.includes(quoted.replace(/\s+/gu, ' ').trim()) ? '' : quoted;
};

/** One complete presentation for current, historical and conflict snapshots. */
const NoteSnapshot = ({ note, children, showAssets = true }) => {
  const categories = useCategories(note.board_name);
  const category = categories.data?.find((row) => Number(row.id) === Number(note.category_id));
  const text = htmlText(note.content);
  return <div className="pandat69-note-snapshot">
    {note.category_id && <p className="pandat69-ui-field-hint">{interpolateTextParts(
      /* translators: %s: category name or number. */
      __( 'Category: %s', 'pandatask' ),
      [ category?.name || `#${note.category_id}` ]
    )}</p>}
    <RichTaskDescription className="pandat69-description-content" html={note.content} />
    {showAssets && <NoteAssets note={{...note, can_edit:false}} />}
    {children}
    {note.sources?.length > 0 && <section aria-label={__( 'Sources', 'pandatask' )}><h3>{__( 'Sources', 'pandatask' )}</h3>
      {note.sources.map((source,index) => <blockquote key={source.id || index}>
        {quotation(source, text) && <p className="pandat69-note-plain-text">{quotation(source, text)}</p>}
        <cite>{source.url ? <a href={source.url} target="_blank" rel="noopener noreferrer">{source.title || source.url}</a> : source.title || (isDesktopCapture(source) ? __( 'Desktop capture', 'pandatask' ) : source.external_id)}</cite>
        {(source.source_version || source.captured_at) && <p className="pandat69-ui-field-hint">{source.source_version}{source.source_version && source.captured_at ? ' · ' : ''}{formatDateTimeWithZone(source.captured_at)}</p>}
        {isDesktopCapture(source) ? <NoteDesktopSource source={source}/> : source.locator && Object.keys(source.locator).length > 0 && <details><summary>{__( 'Source location', 'pandatask' )}</summary><pre>{JSON.stringify(source.locator,null,2)}</pre></details>}
      </blockquote>)}
    </section>}
    {note.references?.length > 0 && <section aria-label={__( 'Linked material', 'pandatask' )}><h3>{__( 'Linked material', 'pandatask' )}</h3><ul className="pandat69-note-upload-list">
      {note.references.map((row) => <li key={`${row.target_type}-${row.target_id}-${row.relation_type}`}><span>{sprintf(
        /* translators: 1: linked item type, 2: linked item name. */
        __( '%1$s · %2$s', 'pandatask' ),
        row.target_type === 'project' ? __( 'project', 'pandatask' ) : row.target_type === 'task' ? __( 'task', 'pandatask' ) : row.target_type === 'note' ? __( 'note', 'pandatask' ) : row.target_type,
        row.name || row.title || `#${row.target_id}`
      )}{row.relation_type === 'published_from' ? <>{' · '}{__( 'Original note', 'pandatask' )}</> : ''}</span>{row.frontend_url && <a href={row.frontend_url}>{sprintf(
        /* translators: %s: linked item type. */
        __( 'Open %s', 'pandatask' ),
        row.target_type === 'project' ? __( 'project', 'pandatask' ) : row.target_type === 'task' ? __( 'task', 'pandatask' ) : row.target_type === 'note' ? __( 'note', 'pandatask' ) : row.target_type
      )}</a>}</li>)}
    </ul></section>}
    {note.instructions && <section aria-label={__( 'Instructions for an agent', 'pandatask' )}><h3>{__( 'Instructions for an agent', 'pandatask' )}</h3><p className="pandat69-note-plain-text">{note.instructions}</p></section>}
  </div>;
};
export default NoteSnapshot;
