import React, { useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from "react";
import { useFocusAfterRemoval } from "../../utils/focusNeighbour";
import { useDebouncedValue } from "../../hooks/useDebouncedValue";
import { useVisibleTaskSearch } from "../../hooks/useVisibleTaskSearch";
import Icon from "../Icon";
import Modal from "../Modal";
import Button from '../ui/Button';
import SearchInput from '../ui/SearchInput';
import Select from '../ui/Select';
import Field from '../ui/Field';
import { taskStatusDefinition } from "../../hooks/useTaskStatuses";
import { cleanBoardLabel, memberErrorMessage } from "../../utils";
import { __, sprintf } from '@wordpress/i18n';

const RELATION_HELP = {
  included: __(
    'Show this task in the project list. The task itself stays where it is.',
    'pandatask'
  ),
  dependency: __(
    'Make a task in this project wait on a task from another project or board.',
    'pandatask'
  ),
  related: __(
    'Link the task for background. It will not appear in the flow map or timeline.',
    'pandatask'
  ),
};

const ProjectReferenceDialog = ({
  isOpen,
  onClose,
  onSubmit,
  project,
  tasks,
  references,
  isSaving,
}) => {
  const [relationType, setRelationType] = useState("included");
  const [search, setSearch] = useState("");
  const [selectedTask, setSelectedTask] = useState(null);
  const [successorTaskId, setSuccessorTaskId] = useState("");
  const [error, setError] = useState("");
  const relationId = useId();
  const successorId = useId();
  // Picking a result swaps the search field for the selected-task card,
  // and clearing swaps back: either way the focused control unmounts, so
  // focus follows the swap instead of dropping to <body> (I-22). The
  // pick lands on the card's clear button, clearing lands back on the
  // search field.
  const formRef = useRef(null);
  const focusAfterRemoval = useFocusAfterRemoval(formRef);
  const pendingFocusRef = useRef(null);
  const selectedTaskLabelId = useId();
  const debouncedSearch = useDebouncedValue(search, 250);
  const searchQuery = useVisibleTaskSearch(debouncedSearch);
  const nativeTasks = useMemo(
    () =>
      (tasks || []).filter(
        (task) =>
          task.origin === "native" &&
          !task.restricted &&
          task.status !== "done",
      ),
    [tasks],
  );
  const associatedTaskIds = useMemo(
    () =>
      new Set(
        (references || [])
          .filter((reference) =>
            ["included", "related"].includes(reference.relation_type),
          )
          .map((reference) => Number(reference.task_id))
          .filter(Number.isInteger),
      ),
    [references],
  );
  const results = useMemo(
    () =>
      (searchQuery.data || []).filter((task) => {
        if (Number(task.project_id) === Number(project.id)) {
          return false;
        }
        if (
          relationType !== "dependency" &&
          associatedTaskIds.has(Number(task.id))
        ) {
          return false;
        }
        if (relationType === "dependency" && successorTaskId) {
          const successor = nativeTasks.find(
            (taskNode) => Number(taskNode.task_id) === Number(successorTaskId),
          );
          return !(successor?.predecessor_keys || []).includes(
            `task-${task.id}`,
          );
        }
        return true;
      }),
    [
      associatedTaskIds,
      nativeTasks,
      project.id,
      relationType,
      searchQuery.data,
      successorTaskId,
    ],
  );

  useEffect(() => {
    if (!isOpen) {
      return;
    }
    pendingFocusRef.current = null;
    setRelationType("included");
    setSearch("");
    setSelectedTask(null);
    setSuccessorTaskId(nativeTasks[0]?.task_id || "");
    setError("");
  }, [isOpen, nativeTasks]);

  useLayoutEffect(() => {
    if (pendingFocusRef.current === "picked" && selectedTask) {
      pendingFocusRef.current = null;
      focusAfterRemoval.restore('[data-focus-return="project-reference-clear"]');
    } else if (pendingFocusRef.current === "cleared" && !selectedTask) {
      pendingFocusRef.current = null;
      focusAfterRemoval.restore('[data-focus-return="project-reference-search"]');
    }
  }, [selectedTask, focusAfterRemoval]);

  const pickTask = (event, task) => {
    focusAfterRemoval.remember(event.currentTarget);
    pendingFocusRef.current = "picked";
    setSelectedTask(task);
  };

  const clearSelectedTask = (event) => {
    focusAfterRemoval.remember(event.currentTarget);
    pendingFocusRef.current = "cleared";
    setSelectedTask(null);
  };

  const handleSubmit = async (event) => {
    event.preventDefault();
    if (!selectedTask) {
      setError( __( 'Choose a task to link.', 'pandatask' ) );
      return;
    }
    if (relationType === "dependency" && !successorTaskId) {
      setError(
        __( 'Choose the project task that should wait on the linked task.', 'pandatask' ),
      );
      return;
    }

    const payload =
      relationType === "dependency"
        ? {
            relation_type: relationType,
            predecessor_task_id: Number(selectedTask.id),
            successor_task_id: Number(successorTaskId),
          }
        : {
            relation_type: relationType,
            task_id: Number(selectedTask.id),
          };

    try {
      setError("");
      await onSubmit(payload);
      onClose();
    } catch (mutationError) {
      setError(memberErrorMessage(mutationError, __( 'The task could not be linked.', 'pandatask' )));
    }
  };

  return (
    <Modal isOpen={isOpen} onClose={onClose} title={__( 'Add a linked task', 'pandatask' )}>
      <form ref={formRef} className="pandat69-project-reference-form" onSubmit={handleSubmit}>
        <Field className="pandat69-form-group" label={__( 'Relationship', 'pandatask' )} hint={RELATION_HELP[relationType]}>
          <Select
            id={relationId}
            value={relationType}
            onChange={(event) => {
              setRelationType(event.target.value);
              setSelectedTask(null);
              setError("");
            }}
          >
            <option value="included">{__( 'Included in this project', 'pandatask' )}</option>
            <option value="dependency">{__( 'A task this project waits on', 'pandatask' )}</option>
            <option value="related">{__( 'Related task', 'pandatask' )}</option>
          </Select>
        </Field>

        {relationType === "dependency" && (
          <Field className="pandat69-form-group" label={__( 'Project task that waits', 'pandatask' )}>
            <Select
              id={successorId}
              value={successorTaskId}
              onChange={(event) => setSuccessorTaskId(event.target.value)}
              required
            >
              <option value="">{__( 'Choose a project task', 'pandatask' )}</option>
              {nativeTasks.map((task) => (
                <option key={task.workspace_key} value={task.task_id}>
                  {task.name}
                </option>
              ))}
            </Select>
          </Field>
        )}

        {/* While a task is chosen, its card replaces the search field, so
            the search label goes with the field and the card has its own. */}
        {selectedTask ? (
          <div className="pandat69-ui-field pandat69-form-group" role="group" aria-labelledby={selectedTaskLabelId}>
            <span id={selectedTaskLabelId} className="pandat69-ui-field-label">{__( 'Selected task', 'pandatask' )}</span>
            <div className="pandat69-project-reference-selection">
              <div>
                <strong>{selectedTask.name}</strong>
                <span>
                  {selectedTask.project_name ||
                    cleanBoardLabel(selectedTask.board_display_name) ||
                    __( 'This board', 'pandatask' )}
                </span>
              </div>
              <button
                type="button"
                data-focus-return="project-reference-clear"
                onClick={clearSelectedTask}
                aria-label={sprintf(
                  /* translators: %s: selected task name. */
                  __( 'Choose a different task instead of %s', 'pandatask' ),
                  selectedTask.name
                )}
              >
                <Icon name="x" size={16} />
              </button>
            </div>
          </div>
        ) : (
          <Field className="pandat69-form-group" label={__( 'Search for a task across your boards', 'pandatask' )}>
            {({ id: controlId }) => (
              <>
                <SearchInput
                  id={controlId}
                  data-focus-return="project-reference-search"
                  value={search}
                  onChange={(event) => setSearch(event.target.value)}
                  placeholder={__( 'Type at least two characters…', 'pandatask' )}
                  autoComplete="off"
                />
                {debouncedSearch.trim().length >= 2 && (
                  <ul
                    className="pandat69-project-reference-results"
                    aria-label={__( 'Matching tasks', 'pandatask' )}
                  >
                    {searchQuery.isLoading && (
                      <li className="is-message">{__( 'Searching…', 'pandatask' )}</li>
                    )}
                    {searchQuery.isError && (
                      <li className="is-message" role="alert">
                        {__( 'Task search is temporarily unavailable.', 'pandatask' )}
                      </li>
                    )}
                    {!searchQuery.isLoading &&
                      !searchQuery.isError &&
                      !results.length && (
                        <li className="is-message">{__( 'No eligible tasks found.', 'pandatask' )}</li>
                      )}
                    {results.map((task) => (
                      <li key={task.id}>
                        <button
                          type="button"
                          onClick={(event) => pickTask(event, task)}
                        >
                          <strong>{task.name}</strong>
                          <span>
                            {task.project_name ||
                              cleanBoardLabel(task.board_display_name) ||
                              __( 'This board', 'pandatask' )}
                            · {taskStatusDefinition(task).label}
                          </span>
                        </button>
                      </li>
                    ))}
                  </ul>
                )}
              </>
            )}
          </Field>
        )}

        {error && (
          <div className="pandat69-error" role="alert">
            {error}
          </div>
        )}
        <div className="pandat69-form-actions">
          <Button
            onClick={onClose}
          >
            {__( 'Cancel', 'pandatask' )}
          </Button>
          <Button type="submit"  disabled={isSaving}>
            {isSaving ? __( 'Adding…', 'pandatask' ) : __( 'Add task', 'pandatask' )}
          </Button>
        </div>
      </form>
    </Modal>
  );
};

export default ProjectReferenceDialog;
