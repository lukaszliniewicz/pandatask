import React, { useEffect, useId, useRef, useState } from "react";
import { useConfig } from "../../context/ConfigContext";
import { useProjects } from "../../hooks/useProjects";
import { useUserBoards } from "../../hooks/useUserBoards";
import { useVisibleTaskSearch } from "../../hooks/useVisibleTaskSearch";
import { useNotes } from "../../hooks/useNotes";
import { useDebouncedValue } from "../../hooks/useDebouncedValue";
import Select from '../ui/Select';
import TextInput from '../ui/TextInput';
import Field from '../ui/Field';
import { __, sprintf } from '@wordpress/i18n';
import { noteName } from "../../notes/noteName.mjs";

const NoteReferencePicker = ({
  onChoose,
  disabled = false,
  initialType = "project",
  initialSearch = "",
  focusOnMount = false,
}) => {
  const id = useId();
  const { boardName } = useConfig();
  const [type, setType] = useState(initialType);
  const [board, setBoard] = useState(boardName);
  const [search, setSearch] = useState(initialSearch);
  const searchField = useRef(null);
  const resultList = useRef(null);
  useEffect(() => {
    if (focusOnMount) searchField.current?.focus();
  }, [focusOnMount]);
  const query = useDebouncedValue(search);
  const boards = useUserBoards();
  const projects = useProjects(board);
  const tasks = useVisibleTaskSearch(type === "task" ? query : "");
  const notes = useNotes(
    { search: query, per_page: 20 },
    type === "note" && query.length >= 2,
  );
  const activeQuery =
    type === "project" ? projects : type === "task" ? tasks : notes;
  const rows = activeQuery.isError
    ? []
    : type === "project"
      ? (projects.data || []).filter((project) =>
          project.name.toLocaleLowerCase().includes(query.toLocaleLowerCase()),
        )
      : type === "task"
        ? tasks.data || []
        : notes.data?.notes || [];
  const availableBoards = [
    { id: boardName, name: boardName },
    ...(boards.isError ? [] : boards.data || []),
  ].filter(
    (item, index, all) =>
      all.findIndex((other) => other.id === item.id) === index,
  );
  return (
    <div className="pandat69-note-reference-picker">
      <div className="pandat69-note-fields">
        <Field label={__( 'Link to', 'pandatask' )}>
          <Select
            id={`${id}-type`}
            value={type}
            onChange={(event) => {
              setType(event.target.value);
              setSearch("");
            }}
            disabled={disabled}
          >
            <option value="project">{__( 'Project', 'pandatask' )}</option>
            <option value="task">{__( 'Task', 'pandatask' )}</option>
            <option value="note">{__( 'Note', 'pandatask' )}</option>
          </Select>
        </Field>
        {type === "project" && (
          <Field label={__( 'Project board', 'pandatask' )}>
            <Select
              id={`${id}-board`}
              value={board}
              onChange={(event) => setBoard(event.target.value)}
              disabled={disabled}
            >
              {availableBoards.map((item) => (
                <option key={item.id} value={item.id}>
                  {item.name}
                </option>
              ))}
            </Select>
          </Field>
        )}
      </div>
      <Field label={sprintf(
        /* translators: %s: type of item to search for. */
        __( 'Search %s', 'pandatask' ),
        type === 'project' ? __( 'project', 'pandatask' ) : type === 'task' ? __( 'task', 'pandatask' ) : __( 'note', 'pandatask' )
      )}>
        <TextInput
          id={`${id}-search`}
          ref={searchField}
          value={search}
          onChange={(event) => setSearch(event.target.value)}
          onKeyDown={(event) => {
            if (
              event.isComposing ||
              event.ctrlKey ||
              event.metaKey ||
              event.altKey
            )
              return;
            if (event.key === "Enter" || event.key === "ArrowDown") {
              event.preventDefault();
              resultList.current
                ?.querySelector("button:not(:disabled)")
                ?.focus();
            }
          }}
          disabled={disabled}
          placeholder={
            type === "project"
              ? __( 'Search projects', 'pandatask' )
              : __( 'Type at least two characters', 'pandatask' )
          }
        />
      </Field>
      {activeQuery.isError && (
        <p role="alert">{__( 'References could not be loaded.', 'pandatask' )}</p>
      )}
      <ul
        ref={resultList}
        className="pandat69-note-reference-results"
        aria-label={__( 'Matching references', 'pandatask' )}
      >
        {rows.slice(0, 20).map((row) => (
          <li key={row.id}>
            <button
              type="button"
              className="pandat69-note-reference-button"
              disabled={disabled}
              onClick={() =>
                onChoose({
                  target_type: type,
                  target_id: Number(row.id),
                  title: row.name || noteName(row),
                })
              }
            >
              {row.name || noteName(row)}
            </button>
          </li>
        ))}
      </ul>
      <p className="pandat69-ui-field-hint">
        {__( 'Linking a note only you can see keeps it that way.', 'pandatask' )}
      </p>
    </div>
  );
};

export default NoteReferencePicker;
