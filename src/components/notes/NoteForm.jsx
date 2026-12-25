import React, { useCallback, useEffect, useId, useRef, useState } from "react";
import { createPendingCaptureStore } from "../../../shared/notes/pending-captures.js";
import {
  capturePendingNote,
  prepareCaptureRepair,
  noteImagePreview,
  readNoteImage,
  safeNoteSourceUrl,
} from "../../notes/captureNote.mjs";
import { createRandomId } from "../../utils/randomId";
import { useConfig } from "../../context/ConfigContext";
import { useCategories } from "../../hooks/useCategories";
import { useUserBoards } from "../../hooks/useUserBoards";
import { useRefreshNotes } from "../../hooks/useNotes";
import RichTaskDescriptionEditor from "../rich-text/RichTaskDescriptionEditor";
import NoteSnapshot from "./NoteSnapshot";
import {useNoteDraft} from "../../hooks/useNoteDraft";
import {notesApi} from "../../api/notes";
import NoteCaptureRecovery from "./NoteCaptureRecovery";
import NoteReferencePicker from "./NoteReferencePicker";
import NoteQuickCommands from "./NoteQuickCommands";
import Button from '../ui/Button';
import { Menu, MenuItem } from '../ui';
import Icon from '../Icon';
import NoteHeading from './NoteHeading';
import Select from '../ui/Select';
import TextInput from '../ui/TextInput';
import Textarea from '../ui/Textarea';
import Field from '../ui/Field';
import FileInput from '../ui/FileInput';
import { __, sprintf } from '@wordpress/i18n';

const pendingStore = createPendingCaptureStore();

const NoteForm = ({
  note = null,
  initialCapture = null,
  defaults = {},
  keepWith = null,
  onSaved,
  registerClose,
}) => {
  const { apiClient, boardName, currentUser, captureAccount } = useConfig();
  const id = useId();
  const refresh = useRefreshNotes();
  const initial = initialCapture?.payload?.noteRequest || note || defaults;
  const [captureId, setCaptureId] = useState(
    () => initialCapture?.captureId || createRandomId(),
  );
  const [content, setContent] = useState(initial.content || "");
  const [title, setTitle] = useState(initial.title || "");
  const [instructions, setInstructions] = useState(initial.instructions || "");
  // Capturing from a group board preselects that board; the footer
  // Saving to control names it before anything is saved (I-15). A
  // resumed capture or an explicit default keeps its own destination.
  const [scope, setScope] = useState(
    initial.scope ||
      (!note && !initialCapture && boardName && !boardName.startsWith("user_")
        ? "board"
        : "private"),
  );
  const [board, setBoard] = useState(initial.board_name || boardName);
  const [category, setCategory] = useState(initial.category_id || "");
  const [sources, setSources] = useState(initial.sources || []);
  // A source filled in for the user is not yet something they wrote.
  const [givenSources] = useState(initialCapture ? null : sources);
  const [sourceUrl, setSourceUrl] = useState(
    initialCapture?.payload?.sourceUrl || "",
  );
  const [references, setReferences] = useState(initial.references || []);
  const [assets, setAssets] = useState(initialCapture?.payload?.assets || []);
  const [pending, setPending] = useState(
    initialCapture?.payload?.phase === "pending" ? initialCapture : null,
  );
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [draftStatus, setDraftStatus] = useState("");
  const [expectedVersion, setExpectedVersion] = useState(note?.version);
  const [conflictNote, setConflictNote] = useState(null);
  const [commandOpen, setCommandOpen] = useState(false);
  const [referenceCommand, setReferenceCommand] = useState(null);
  const organize = useRef(null);
  const categoryField = useRef(null);
  const audienceField = useRef(null);
  const instructionsField = useRef(null);
  const commandRestore = useRef(null);
  const form = useRef(null);
  const submitButtonRef = useRef(null);

  // Saving disables the focused submit button, which drops focus to
  // <body>. When a save fails the form stays open, so restore focus to
  // the button once the error is showing.
  useEffect(() => {
    if (error && document.activeElement === document.body) {
      submitButtonRef.current?.focus();
    }
  }, [error]);

  // A successful save unmounts this form and switches the dialog to the
  // saved note. Land focus on the saved note view: its Edit note action
  // if present, else the dialog heading. The note view loads async, so
  // retry for a short while.
  const focusAfterSave = useCallback(() => {
    let attempts = 0;
    const tryFocus = () => {
      const dialog = document.querySelector('dialog.pandat69-react-modal[open]');
      if (!dialog) return;
      const editButton = [...dialog.querySelectorAll('button')].find(
        (button) => button.textContent.trim() === __( 'Edit note', 'pandatask' )
      );
      if (editButton) {
        editButton.focus();
        return;
      }
      attempts += 1;
      if (attempts < 60) {
        window.requestAnimationFrame(tryFocus);
        return;
      }
      const heading = dialog.querySelector('.pandat69-modal-heading h1');
      if (heading) {
        if (!heading.hasAttribute('tabindex')) heading.setAttribute('tabindex', '-1');
        heading.focus();
      }
    };
    window.requestAnimationFrame(tryFocus);
  }, []);
  const boards = useUserBoards();
  const categoryBoard = scope === "private" ? `user_${currentUser?.id}` : board;
  const categories = useCategories(categoryBoard);
  const options = (boards.isError ? [] : boards.data || []).filter(
    (item) => !item.id.startsWith("user_"),
  );
  const boardDisplayName = options.find((item) => item.id === board)?.name;
  const selectDestination = (nextScope, nextBoard) => {
    setScope(nextScope);
    if (nextBoard) setBoard(nextBoard);
    setCategory("");
  };
  const savingToLabel =
    scope === "private"
      ? sprintf(
          /* translators: %s: note destination. */
          __( 'Saving to: %s', 'pandatask' ),
          __( 'Only me', 'pandatask' )
        )
      : boardDisplayName
        ? sprintf(
            /* translators: %s: board name. */
            __( 'Saving to: %s', 'pandatask' ),
            boardDisplayName
          )
        : __( 'Saving to: a board', 'pandatask' );
  const frozen = busy || Boolean(pending);
  const hasDraft = Boolean(
    content ||
    title ||
    instructions ||
    (sources.length && sources !== givenSources) ||
    assets.length ||
    sourceUrl,
  );

  useEffect(() => {
    if (!note) return undefined;
    const frame = window.requestAnimationFrame(() => {
      form.current
        ?.querySelector('[contenteditable="true"]')
        ?.focus();
    });
    return () => window.cancelAnimationFrame(frame);
  }, [note]);

  const makeRecord = useCallback(
    () => ({
      account: captureAccount,
      captureId,
      payload: {
        phase: "draft",
        sourceUrl,
        // A draft taken up again still belongs with the notes it was started from.
        keepWith,
        noteRequest: {
          capture_id: captureId,
          scope,
          ...(scope === "board" ? { board_name: board } : {}),
          title,
          content,
          content_format: "html",
          instructions,
          category_id: category ? Number(category) : null,
          sources,
          references: references.map((row) => ({
            target_type: row.target_type,
            target_id: row.target_id,
          })),
        },
        assets,
      },
    }),
    [
      assets,
      board,
      captureAccount,
      captureId,
      category,
      content,
      instructions,
      keepWith,
      references,
      scope,
      sources,
      sourceUrl,
      title,
    ],
  );

  const dirty=Boolean(note && (content!==note.content || title!==note.title || instructions!==note.instructions || String(category || '')!==String(note.category_id || '') || JSON.stringify(sources)!==JSON.stringify(note.sources) || sourceUrl));
  const {queueWrite,frozenRef,durableRef}=useNoteDraft({note,pending,busy,hasDraft,dirty,makeRecord,captureAccount,captureId,registerClose,setDraftStatus});

  const addImages = async (files) => {
    if (frozen) return;
    setError("");
    setBusy(true);
    try {
      if (assets.length + files.length > 20)
        throw new Error( __( 'A note can contain up to 20 images.', 'pandatask' ) );
      const rows = await Promise.all(
        Array.from(files, (file) => readNoteImage(file)),
      );
      setAssets((previous) => [...previous, ...rows]);
    } catch (err) {
      setError(err.message);
    } finally {
      setBusy(false);
    }
  };
  const addSource = () => {
    const url = safeNoteSourceUrl(sourceUrl);
    if (!url) {
      setError( __( 'Enter an HTTP or HTTPS link without login details.', 'pandatask' ) );
      return;
    }
    if (sources.length >= 20) {
      setError( __( 'A note can contain up to 20 sources.', 'pandatask' ) );
      return;
    }
    setSources((previous) => [
      ...previous,
      { kind: "web", namespace: "web", url },
    ]);
    setSourceUrl("");
    setError("");
  };
  const openAccepted = async (discard = false) => {
    setBusy(true);
    try {
      const saved = (await apiClient.get(`notes/${pending.payload.savedNoteId}`)).note;
      if (discard) await queueWrite(() => pendingStore.remove(captureAccount, pending.captureId));
      await refresh();
      await onSaved(saved);
      focusAfterSave();
    } catch (err) { setError(err.message || __( 'The saved note could not be opened.', 'pandatask' )); }
    finally { setBusy(false); }
  };
  const repair = async () => {
    setBusy(true);
    try {
      const replacement = prepareCaptureRepair(pending, {captureId:createRandomId()});
      const saved = replacement.payload.savedNoteId ? (await apiClient.get(`notes/${replacement.payload.savedNoteId}`)).note : null;
      await queueWrite(() => pendingStore.replace(captureAccount, pending.captureId, replacement));
      if (saved) {
        await refresh();
        await onSaved(saved, {capture:replacement});
        focusAfterSave();
      } else {
        setCaptureId(replacement.captureId);
        setAssets(replacement.payload.assets || []);
        setPending(null); frozenRef.current=false; durableRef.current=false;
        setError(""); setDraftStatus( __( 'Rejected capture reopened. Review your edits before saving.', 'pandatask' ) );
      }
    } catch(err) { setError(err.message || __( 'The rejected capture could not be reopened.', 'pandatask' )); }
    finally { setBusy(false); }
  };
  const save = async (event) => {
    event.preventDefault();
    if (busy || conflictNote || pending?.payload.failure?.definitive) return;
    setError("");
    let completeSources = sources;
    if (sourceUrl) {
      const url = safeNoteSourceUrl(sourceUrl);
      if (!url || sources.length >= 20) {
        setError( __( 'Enter a valid source link, with no more than 20 sources.', 'pandatask' ) );
        return;
      }
      completeSources = [...sources, { kind: "web", namespace: "web", url }];
    }
    frozenRef.current = true;
    setBusy(true);
    try {
      let saved;
      if (note) {
        const response = await notesApi(apiClient).update(note.id, {
          expected_version: expectedVersion,
          title,
          content,
          content_format: "html",
          instructions,
          category_id: category ? Number(category) : null,
          sources: completeSources,
        });
        saved = response.note;
      } else {
        const record = pending || makeRecord();
        if (!pending) record.payload.noteRequest.sources = completeSources;
        saved = await capturePendingNote({
          apiClient,
          store: {
            put: (row) => queueWrite(() => pendingStore.put(row)),
            remove: (...args) => queueWrite(() => pendingStore.remove(...args)),
          },
          record,
          onDurable: (row) => {
            durableRef.current = true;
            setPending(row);
          },
        });
      }
      registerClose?.(null);
      await refresh();
      await onSaved(saved);
      focusAfterSave();
    } catch (err) {
      const status = err.status || err.response?.status;
      setError(
        status === 409
          ? __( 'The note changed. Your edits are still here. Compare the saved version below before trying again.', 'pandatask' )
          : err.message ||
              __( 'The save was not confirmed. Your capture is kept for retry.', 'pandatask' ),
      );
      if (note && status === 409) {
        try {
          setConflictNote((await apiClient.get(`notes/${note.id}`)).note);
        } catch {
          setConflictNote(null);
        }
      }
    } finally {
      setBusy(false);
      frozenRef.current = !note && durableRef.current;
    }
  };

  return (
    <form
      ref={form}
      className="pandat69-note-form"
      onSubmit={save}
      onKeyDownCapture={(event) => {
        if (event.key !== "Enter" || !(event.ctrlKey || event.metaKey) || event.nativeEvent.isComposing || event.repeat) return;
        event.preventDefault();
        event.stopPropagation();
        if (!busy) event.currentTarget.requestSubmit();
      }}
    >
      <fieldset
        disabled={frozen}
        onPaste={(event) => {
          if (!note && event.clipboardData?.files?.length)
            void addImages(event.clipboardData.files);
        }}
      >
        <legend className="pandat69-visually-hidden">{__( 'Note', 'pandatask' )}</legend>
        <Field
          label={__( 'Note content', 'pandatask' )}
          marker="required"
          hint={__( 'Type / after a space for category, links or agent instructions.', 'pandatask' )}
        >
          {({ id: contentId, describedBy }) => (
            <RichTaskDescriptionEditor
              value={content}
              onChange={setContent}
              id={contentId}
              ariaLabel={__( 'Note content', 'pandatask' )}
              aria-describedby={describedBy}
              maxLength={200000}
              disabled={frozen}
              onSlashCommand={(restore) => {
                commandRestore.current = restore;
                setCommandOpen(true);
              }}
            />
          )}
        </Field>
        {commandOpen && (
          <NoteQuickCommands
            existingNote={Boolean(note)}
            onCancel={(literal) => {
              setCommandOpen(false);
              commandRestore.current?.(literal);
              commandRestore.current = null;
            }}
            onChoose={(target, argument) => {
              setCommandOpen(false);
              if (organize.current) organize.current.open = true;
              if (["project", "task", "note"].includes(target))
                setReferenceCommand({
                  type: target,
                  query: argument,
                  key: createRandomId(),
                });
              else {
                if (target === "instructions" && argument)
                  setInstructions(argument);
                (target === "category"
                  ? categoryField
                  : target === "audience"
                    ? audienceField
                    : instructionsField
                ).current?.focus();
                commandRestore.current = null;
              }
            }}
          />
        )}
        {!note && (
          <div className="pandat69-note-image-input">
            <Field label={__( 'Images or screenshots', 'pandatask' )} hint={__( 'Paste an image, or choose files up to 5 MiB each.', 'pandatask' )}>
              <FileInput
                id={`${id}-images`}
                accept="image/png,image/jpeg,image/webp"
                multiple
                onChange={(event) => {
                  void addImages(event.target.files);
                  event.target.value = "";
                }}
              />
            </Field>
          </div>
        )}
        {assets.length > 0 && (
          <ul className="pandat69-note-upload-list">
            {assets.map((asset) => (
              <li key={asset.asset_capture_id}>
                <div className="pandat69-note-draft-image">
                  {noteImagePreview(asset) && <img src={noteImagePreview(asset)} alt={asset.alt || ""} />}
                  <span>{asset.filename}</span>
                  <Field label={__( 'Alternative text', 'pandatask' )}>
                    <TextInput id={`${id}-alt-${asset.asset_capture_id}`} value={asset.alt || ""} maxLength={1000} onChange={(event) => setAssets((previous) => previous.map((row) => row === asset ? {...row,alt:event.target.value} : row))}/>
                  </Field>
                </div>
                <Button
                  variant="quiet"
                  onClick={() =>
                    setAssets((previous) =>
                      previous.filter((row) => row !== asset),
                    )
                  }
                >
                  {__( 'Remove', 'pandatask' )}
                </Button>
              </li>
            ))}
          </ul>
        )}
        <details className="pandat69-note-organize" ref={organize}>
          <summary>{__( 'Organise and sources', 'pandatask' )}</summary>
          <fieldset>
            <legend className="pandat69-visually-hidden">{__( 'Organise, sources and instructions', 'pandatask' )}</legend>
          <Field label={__( 'Title', 'pandatask' )} hint={__( 'Optional. Without a title, the note is listed by its text.', 'pandatask' )}>
            <TextInput
              id={`${id}-title`}
              value={title}
              maxLength={255}
              onChange={(event) => setTitle(event.target.value)}
            />
          </Field>
          <Field label={__( 'Category', 'pandatask' )}>
            <Select
              id={`${id}-category`}
              ref={categoryField}
              value={category}
              onChange={(event) => setCategory(event.target.value)}
            >
              <option value="">{__( 'No category', 'pandatask' )}</option>
              {(categories.isError ? [] : categories.data || []).map((item) => (
                <option key={item.id} value={item.id}>
                  {item.name}
                </option>
              ))}
            </Select>
          </Field>
          <Field label={__( 'Source link', 'pandatask' )}>
            {({ id: sourceId }) => (
              <div className="pandat69-note-source-input">
                <TextInput
                  id={sourceId}
                  type="url"
                  value={sourceUrl}
                  onChange={(event) => setSourceUrl(event.target.value)}
                  placeholder={__( 'https://…', 'pandatask' )}
                />
                <Button
                  
                  onClick={addSource}
                >
                  {__( 'Add link', 'pandatask' )}
                </Button>
              </div>
            )}
          </Field>
          <ul className="pandat69-note-upload-list">
            {sources.map((source, index) => (
              <li key={source.id || `${index}-${source.url}`}>
                <span>{source.title || source.url || source.external_id}</span>
                <Button
                  variant="quiet"
                  onClick={() =>
                    setSources((previous) =>
                      previous.filter((row, position) => position !== index),
                    )
                  }
                >
                  {__( 'Remove', 'pandatask' )}
                </Button>
              </li>
            ))}
          </ul>
          {!note && (
            <>
              <NoteReferencePicker
                key={referenceCommand?.key || "references"}
                initialType={referenceCommand?.type}
                initialSearch={referenceCommand?.query}
                focusOnMount={Boolean(referenceCommand)}
                onChoose={(reference) => {
                  setReferences((previous) =>
                    previous.some(
                      (row) =>
                        row.target_type === reference.target_type &&
                        row.target_id === reference.target_id,
                    )
                      ? previous
                      : [...previous, reference],
                  );
                  commandRestore.current?.("");
                  commandRestore.current = null;
                }}
              />
              <ul className="pandat69-note-upload-list">
                {references.map((row) => (
                  <li key={`${row.target_type}-${row.target_id}`}>
                    <span>
                      {row.title || `${row.target_type} #${row.target_id}`}
                    </span>
                    <Button
                      variant="quiet"
                      onClick={() =>
                        setReferences((previous) =>
                          previous.filter((item) => item !== row),
                        )
                      }
                    >
                      {__( 'Unlink', 'pandatask' )}
                    </Button>
                  </li>
                ))}
              </ul>
            </>
          )}
          <Field
            label={__( 'Instructions for an agent', 'pandatask' )}
            hint={__( 'Instructions are kept separately. Saving does not run an agent.', 'pandatask' )}
          >
            <Textarea
              id={`${id}-instructions`}
              ref={instructionsField}
              value={instructions}
              maxLength={10000}
              onChange={(event) => setInstructions(event.target.value)}
              placeholder={__( 'For example: connect this with my article project and suggest related notes.', 'pandatask' )}
            />
          </Field>
          </fieldset>
        </details>
      </fieldset>
      {error && (
        <p className="pandat69-form-message pandat69-error" role="alert">
          {error}
        </p>
      )}
      {conflictNote && (
        <details className="pandat69-note-organize" open>
          <summary>{sprintf(
            /* translators: %s: note version number. */
            __( 'Current saved version · %s', 'pandatask' ),
            conflictNote.version
          )}</summary>
          <NoteHeading note={conflictNote} as="h4" />
          <NoteSnapshot note={conflictNote} />
          <p>{__( 'Your next save replaces title, content, category, sources and instructions. Compare all of them before keeping your edits.', 'pandatask' )}</p>
          <Button
            onClick={() => {
              setExpectedVersion(conflictNote.version);
              setConflictNote(null);
              setError("");
            }}
          >
            {__( 'Keep my edits and use this version for the next save', 'pandatask' )}
          </Button>
        </details>
      )}
      <NoteCaptureRecovery record={pending} busy={busy} onRepair={repair} onSkip={() => openAccepted(true)} onOpen={pending?.payload.savedNoteId ? () => openAccepted() : null}/>
      <p className="pandat69-ui-field-hint" role="status">
        {draftStatus}
      </p>
      <div className="pandat69-form-actions">
        {!note && (
          <Menu
            label={__( 'Saving to', 'pandatask' )}
            trigger={(
              <Button ref={audienceField} disabled={frozen} aria-label={savingToLabel}>
                {savingToLabel} <Icon name="chevron-down" size={16} />
              </Button>
            )}
          >
            <MenuItem checked={scope === "private"} onClick={() => selectDestination("private")}>
              {__( 'Only me', 'pandatask' )}
            </MenuItem>
            {options.map((item) => (
              <MenuItem key={item.id} checked={scope === "board" && board === item.id} onClick={() => selectDestination("board", item.id)}>
                {item.name}
              </MenuItem>
            ))}
          </Menu>
        )}
        {note && <span>{scope === "private" ? __( 'Only me', 'pandatask' ) : boardDisplayName ? sprintf(
          /* translators: %s: board name. */
          __( 'Shared with %s', 'pandatask' ),
          boardDisplayName
        ) : __( 'Shared with a board', 'pandatask' )}</span>}
        <Button
          ref={submitButtonRef}
          variant="primary"
          type="submit"
          disabled={busy || Boolean(conflictNote) || Boolean(pending?.payload.failure?.definitive) || (scope === "board" && !board)}
        >
          {busy
            ? __( 'Saving…', 'pandatask' )
            : pending
              ? __( 'Retry capture', 'pandatask' )
              : note
                ? __( 'Save changes', 'pandatask' )
                : __( 'Create note', 'pandatask' )}
        </Button>
      </div>
    </form>
  );
};

export default NoteForm;
