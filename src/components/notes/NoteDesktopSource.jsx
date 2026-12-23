import React from 'react';
import { formatDateTimeWithZone } from '../../dateFormat.mjs';
import { __, sprintf } from '@wordpress/i18n';

const methodNames = {
  accessibility: __( 'Explicit selection from an application', 'pandatask' ),
  primary: __( 'Linux primary selection (source context unverified)', 'pandatask' ),
  paste: __( 'Text pasted into Capture', 'pandatask' ),
  legacy_import: __( 'Imported desktop capture', 'pandatask' ),
};

/** Device context is descriptive evidence, never a fetchable document identity. */
const NoteDesktopSource = ({ source }) => {
  const observation = source.locator?.observation;
  if (observation && observation.version !== 1) return null;
  const computer = typeof source.locator?.client_name === 'string' && source.locator.client_name.length > 0
    ? source.locator.client_name : null;
  if (!observation && !computer) return null;
  const observed = observation ? Number(observation.observed_at_ms) : NaN;
  const time = Number.isSafeInteger(observed) && observed >= 0 && observed <= 253402300799999
    ? formatDateTimeWithZone(new Date(observed)) : null;
  const fields = [
    [__( 'Computer', 'pandatask' ), source.locator?.client_name],
    ...(observation ? [
      [__( 'Application', 'pandatask' ), observation.application],
      [__( 'Window', 'pandatask' ), observation.window],
      [__( 'Document', 'pandatask' ), observation.document_title],
      [__( 'Document address', 'pandatask' ), observation.document_uri],
      [__( 'Local location', 'pandatask' ), observation.file_locator],
    ] : []),
  ].filter(([, value]) => typeof value === 'string' && value.length > 0);
  return <details className="pandat69-note-desktop-source">
    <summary>{__( 'Capture context', 'pandatask' )}</summary>
    {observation && <p>{time ? sprintf(
      /* translators: 1: capture method, 2: capture date and time. */
      __( '%1$s · %2$s', 'pandatask' ),
      methodNames[observation.method] || __( 'Desktop capture', 'pandatask' ),
      time
    ) : (methodNames[observation.method] || __( 'Desktop capture', 'pandatask' ))}</p>}
    {fields.length > 0 && <dl>{fields.map(([label, value]) => <React.Fragment key={label}><dt>{label}</dt><dd>{value}</dd></React.Fragment>)}</dl>}
    {observation && source.locator.excerpt_truncated && <p>{__( 'The full captured text is in the note; this source excerpt is shortened.', 'pandatask' )}</p>}
  </details>;
};
export default NoteDesktopSource;
