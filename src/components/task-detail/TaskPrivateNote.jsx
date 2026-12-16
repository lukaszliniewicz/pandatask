import React, { useCallback, useEffect, useId, useRef, useState } from 'react';
import { useConfig } from '../../context/ConfigContext';
import RichTaskDescription from '../rich-text/RichTaskDescription';
import Button from '../ui/Button';
import { Checkbox, useConfirm } from '../ui';
import { Disclosure } from '../ui';
import { mayReadPrivateNote } from '../../privateNoteModel.mjs';
import { __, sprintf } from '@wordpress/i18n';

const Editor = React.lazy(() => import('../rich-text/RichTaskDescriptionEditor'));
const denied = error => [401, 403, 404].includes(error?.status || error?.response?.status);

const TaskPrivateNote = ({ task, onEditTask }) => {
    const { apiClient, currentUser } = useConfig();
    const askConfirm = useConfirm();
    const reachable = mayReadPrivateNote(task, currentUser?.id);
    const [data, setData] = useState(null);
    const [draft, setDraft] = useState(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const [conflict, setConflict] = useState(false);
    const [saved, setSaved] = useState(false);
    const [permissionNotice, setPermissionNotice] = useState(false);
    const [accessLost, setAccessLost] = useState(false);
    const draftRef = useRef(null);
    const request = useRef(null);
    const editButtonRef = useRef(null);
    const wasEditingRef = useRef(false);
    const fieldId = useId();
    const endpoint = `tasks/${task.id}/private-note`;

    // Private bodies deliberately live only in this mounted component, never
    // the shared task query cache. Recheck access on focus and disclosure.
    const load = useCallback(async () => {
        request.current?.abort();
        const controller = new AbortController();
        request.current = controller;
        try {
            const response = await apiClient.get(endpoint, { signal: controller.signal });
            if (controller.signal.aborted) return null;
            setData(response);
            setAccessLost(false);
            if (!response.can_edit) {
                // A focus reload that finds editing permission gone must
                // say so and keep the draft readable; silently emptying
                // the editor lost the member's writing (B-09).
                if (draftRef.current) setPermissionNotice(true);
                else setDraft(null);
            } else {
                setPermissionNotice(false);
            }
            return response;
        } catch (err) {
            if (controller.signal.aborted) return null;
            setData(null);
            if (denied(err)) {
                // Keep any draft visible read-only with the notice
                // below; clearing it here would silently discard the
                // member's writing (B-09).
                if (draftRef.current) setAccessLost(true);
                setError('');
            }
            else setError( __( 'Working note could not be loaded. Try again.', 'pandatask' ) );
            return null;
        }
    }, [apiClient, endpoint]);

    // load() runs from window focus with a stable identity, so it reads
    // the current draft through this ref rather than closing over state.
    useEffect(() => { draftRef.current = draft; }, [draft]);

    useEffect(() => {
        if (!reachable) return undefined;
        load();
        window.addEventListener('focus', load);
        return () => { request.current?.abort(); window.removeEventListener('focus', load); };
    }, [load, reachable]);

    // Opening the editor replaces its button, and the lazy editor mounts
    // a few frames later: move focus into it once it exists. Closing the
    // editor (save, cancel or Escape) returns focus to the edit button
    // that replaces it, instead of dropping to <body>.
    useEffect(() => {
        if (draft) {
            wasEditingRef.current = true;
            let attempts = 0;
            let frame = null;
            const tryFocus = () => {
                const editor = document.getElementById(fieldId);
                if (editor) {
                    editor.focus();
                    return;
                }
                attempts += 1;
                if (attempts < 300) frame = window.requestAnimationFrame(tryFocus);
            };
            frame = window.requestAnimationFrame(tryFocus);
            return () => window.cancelAnimationFrame(frame);
        }
        if (wasEditingRef.current) {
            wasEditingRef.current = false;
            editButtonRef.current?.focus();
        }
        return undefined;
    }, [draft, fieldId]);

    const startEdit = () => {
        setDraft({ ...data.private_note });
        setError(''); setConflict(false); setSaved(false); setPermissionNotice(false);
    };
    const save = async event => {
        event.preventDefault();
        if (saving) return;
        request.current?.abort();
        setSaving(true); setError('');
        try {
            const response = await apiClient.post(endpoint, {
                content: draft.content,
                share_with_assignees: draft.share_with_assignees,
                share_with_supervisors: draft.share_with_supervisors,
                expected_version: draft.version,
            });
            setData(response); setDraft(null); setConflict(false); setSaved(true); setPermissionNotice(false);
        } catch (err) {
            if (denied(err)) { setData(null); if (draft) setAccessLost(true); }
            else {
                const stale = (err?.status || err?.response?.status) === 409;
                setConflict(stale);
                setError(stale ? __( 'The note changed elsewhere. Your draft is kept below. Copy anything you need before loading the latest saved note.', 'pandatask' ) : err.message || __( 'The note could not be saved. Your draft is kept.', 'pandatask' ));
            }
        } finally { setSaving(false); }
    };

    if (!data && accessLost) return draft ? (
        <Disclosure className="pandat69-private-note" title={__( 'Working note', 'pandatask' )}>
            <p role="alert" className="pandat69-private-note-access-lost">{__( 'Your access to this working note changed while you were editing. Your draft is kept below for reading only and was not saved. Ask the task creator if you need access again.', 'pandatask' )}</p>
            <RichTaskDescription headingLevel={4} html={draft.content} className="pandat69-description-content" />
        </Disclosure>
    ) : <p role="alert" className="pandat69-private-note-access-lost">{__( 'Your access to this working note changed while you were editing, so the note was closed and your unsaved draft was discarded. Ask the task creator if you need access again.', 'pandatask' )}</p>;
    if (!data) return error ? <p role="alert">{error} <Button variant="quiet" size="sm" onClick={load}>{__( 'Retry working note', 'pandatask' )}</Button></p> : null;
    const note = data.private_note;
    const audienceHint = note.share_with_assignees && note.share_with_supervisors
        ? __( 'Visible to assignees and supervisors', 'pandatask' )
        : note.share_with_assignees
            ? __( 'Visible to assignees', 'pandatask' )
            : note.share_with_supervisors
                ? __( 'Visible to supervisors', 'pandatask' )
                : __( 'Only me', 'pandatask' );
    return (
        <Disclosure
            className="pandat69-private-note"
            title={__( 'Working note', 'pandatask' )}
            hint={audienceHint}
            onOpenChange={isOpen => { if (isOpen && !draft) load(); }}
        >
                {error && <p role="alert">{error}</p>}
                {saved && <p role="status">{__( 'Working note saved.', 'pandatask' )}</p>}
                {draft ? <form onSubmit={save} onKeyDown={event => {
                    if (event.key === 'Escape') {
                        event.preventDefault();
                        event.stopPropagation();
                        setDraft(null); setError(''); setConflict(false); setPermissionNotice(false);
                    }
                }}>
                    {permissionNotice && <p role="alert">{__( 'Your permission to edit this working note has changed. Your draft is kept below so you can copy anything you need; saving is disabled.', 'pandatask' )}</p>}
                    <p className="pandat69-ui-field-hint">{__( 'Only you can edit this note. People you share it with can read it while they have the selected task role.', 'pandatask' )}</p>
                    <label htmlFor={fieldId}>{__( 'Working note', 'pandatask' )}</label>
                    <React.Suspense fallback={<p role="status">{__( 'Loading editor…', 'pandatask' )}</p>}>
                        <Editor id={fieldId} ariaLabel={__( 'Working note', 'pandatask' )} maxLength={100000} value={draft.content} onChange={content => setDraft(current => ({...current, content}))} />
                    </React.Suspense>
                    <fieldset disabled={saving}>
                        <legend>{__( 'Who can read this note?', 'pandatask' )}</legend>
                        <p>{__( 'Only me, plus anyone selected below:', 'pandatask' )}</p>
                        <Checkbox label={__( 'Assignees', 'pandatask' )} checked={Boolean(draft.share_with_assignees)} onChange={event => setDraft({...draft, share_with_assignees: event.target.checked})} />
                        <Checkbox label={__( 'Supervisors', 'pandatask' )} checked={Boolean(draft.share_with_supervisors)} onChange={event => setDraft({...draft, share_with_supervisors: event.target.checked})} />
                    </fieldset>
                    {task.description && <Button variant="quiet" size="sm" disabled={saving} onClick={() => setDraft({...draft, content: `${draft.content || ''}${task.description}`})}>{__( 'Copy shared description into note', 'pandatask' )}</Button>}
                    <p className="pandat69-ui-field-hint">{__( 'After saving a copy here, edit the shared description to keep its brief concise. Copying does not remove the shared text.', 'pandatask' )}</p>
                    <div className="pandat69-private-note-actions">
                        <Button variant="primary"  type="submit" pending={saving} disabled={conflict || permissionNotice || [...draft.content].length > 100000}>{saving ? __( 'Saving…', 'pandatask' ) : __( 'Save working note', 'pandatask' )}</Button>
                        <Button pending={saving} onClick={() => { setDraft(null); setError(''); setConflict(false); setPermissionNotice(false); }}>{__( 'Cancel', 'pandatask' )}</Button>
                        {conflict && <Button onClick={async () => {
                            // Replacing the draft loses everything in it,
                            // so ask first instead of discarding it (B-09).
                            const confirmed = await askConfirm({
                                title: __( 'Replace your draft with the saved note?', 'pandatask' ),
                                description: __( 'The latest saved working note will replace your unsaved draft. Your draft will be lost.', 'pandatask' ),
                                confirmLabel: __( 'Load latest saved note', 'pandatask' ),
                            });
                            if (!confirmed) return;
                            const latest = await load();
                            if (latest?.can_edit) { setDraft({...latest.private_note}); setConflict(false); setError(''); setPermissionNotice(false); }
                        }}>{__( 'Load latest saved note', 'pandatask' )}</Button>}
                    </div>
                </form> : <>
                    {note.content ? <RichTaskDescription headingLevel={4} html={note.content_rendered || note.content} className="pandat69-description-content" /> : <p className="pandat69-ui-field-hint">{__( 'Keep working context here, separate from the shared description.', 'pandatask' )}</p>}
                    {data.can_edit ? <div className="pandat69-private-note-actions">
                        <Button ref={editButtonRef} onClick={startEdit}>{note.content ? __( 'Edit working note', 'pandatask' ) : __( 'Add working note', 'pandatask' )}</Button>
                        {saved && onEditTask && <Button variant="quiet" size="sm" onClick={() => onEditTask(task)}>{__( 'Edit shared description', 'pandatask' )}</Button>}
                    </div> : <p className="pandat69-ui-field-hint">{__( 'Shared with you for reading. Only the task creator can edit this note.', 'pandatask' )}</p>}
                    {data.history?.length > 0 && <Disclosure variant="inline" headingLevel={4} title={__( 'Note history', 'pandatask' )}><ul>{data.history.map(entry => <li key={entry.id || entry.version}>{sprintf(
                        /* translators: 1: note version number, 2: version date or time. */
                        __( 'Version %1$s · %2$s', 'pandatask' ),
                        entry.version,
                        entry.created_at || entry.changed_at
                    )}</li>)}</ul></Disclosure>}
                </>}
        </Disclosure>
    );
};

export default TaskPrivateNote;
