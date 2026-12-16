import React, { useEffect, useState } from "react";
import { useQuery } from "@tanstack/react-query";
import Modal from "./Modal";
import { useConfig } from "../context/ConfigContext";
import { queryKeys } from "../query/queryKeys";
import { useTaskMutations } from "../hooks/useTaskMutations";
import { useTaskWork } from "../hooks/useWorkLog";
import Button from './ui/Button';
import { Checkbox, useToast } from './ui';
import TextInput from './ui/TextInput';
import Field from './ui/Field';
import { lazyWithRetry } from '../utils/lazyWithRetry';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

// A failure after the retry reaches the boundary around this dialog in
// CompletionContext, which shows the reload prompt in a closable dialog.
const CompletionWorkBreakdownFields = lazyWithRetry(() =>
  import("./work/CompletionWorkBreakdownFields"),
);

// The logged-time prompt with the unit word agreeing with its number:
// "1 min", "2 hours", "1 hour 30 min" (I-09).
const loggedTimeLabel = (seconds) => {
  const totalMinutes = Math.round(Number(seconds || 0) / 60);
  if (totalMinutes < 60) {
    return sprintf(
      /* translators: %d: number of minutes. */
      __( '%d min', 'pandatask' ),
      totalMinutes,
    );
  }
  const hours = Math.floor(totalMinutes / 60);
  const minutes = totalMinutes % 60;
  const hourLabel = sprintf(
    /* translators: %d: number of hours. */
    _n( '%d hour', '%d hours', hours, 'pandatask' ),
    hours,
  );
  return minutes
    ? sprintf(
        /* translators: 1: hours label, 2: number of minutes. */
        __( '%1$s %2$d min', 'pandatask' ),
        hourLabel,
        minutes,
      )
    : hourLabel;
};

const escapeAttributeValue = (value) =>
  String(value).replace(/\\/g, "\\\\").replace(/"/g, '\\"');

// After the dialog closes and the task detail is open (it may still be
// loading), scroll the checklist row into view and focus its first
// control: the member clicked its link, so focus follows deliberately.
const scrollToChecklistItem = (taskId, itemId) => {
  const selector =
    `[data-checklist-task-id="${escapeAttributeValue(taskId)}"]` +
    `[data-checklist-item-id="${escapeAttributeValue(itemId)}"]`;
  let attempts = 0;
  const step = () => {
    const element =
      document.querySelector(`dialog[open] ${selector}`) ||
      document.querySelector(selector);
    if (element) {
      // Instant, like the task detail's own section jumps: a smooth
      // animation would still be moving when the member carries on.
      element.scrollIntoView({ block: "start", behavior: "auto" });
      const focusTarget =
        element.querySelector('input[type="checkbox"], button') || element;
      focusTarget.focus?.({ preventScroll: true });
      element.scrollIntoView({ block: "start", behavior: "auto" });
      return;
    }
    attempts += 1;
    if (attempts < 60) window.setTimeout(step, 50);
  };
  window.setTimeout(step, 0);
};

const TaskCompletionDialog = ({ task, changeComment = "", onClose, onReopenRequest, onCompleted, onOpenTask, canOpenTask }) => {
  const { completeTask } = useTaskMutations();
  const toast = useToast();
  const { apiClient } = useConfig();
  const { data } = useTaskWork(task?.id);
  // Open subtasks and unchecked checklist items (I-09). A light read of
  // its own; a failure (or an older server) simply shows nothing extra
  // and completing stays allowed. Always refetched on open, so ticks
  // made just before completing are not stale.
  const { data: openWork } = useQuery({
    queryKey: queryKeys.taskCompletionOpenWork(task?.id),
    queryFn: async ({ signal }) => {
      const response = await apiClient.get(
        `tasks/${task.id}/completion-open-work`,
        { signal },
      );
      return Array.isArray(response?.open_subtasks) ||
        Array.isArray(response?.unchecked_checklist_items)
        ? response
        : null;
    },
    enabled: Boolean(task?.id),
    staleTime: 0,
    // Nothing cached between openings: a list (and the "Complete
    // anyway" label it drives) from a previous opening must never
    // flash before the fresh read lands.
    gcTime: 0,
  });
  const specificSeconds = Number(data?.my_time?.specific_seconds || 0);
  const resolution = data?.my_time?.resolution;
  const declaredSeconds =
    resolution?.state === "resolved"
      ? Number(resolution.declared_actual_seconds || 0)
      : 0;
  const suggestedSeconds = Math.max(specificSeconds, declaredSeconds);
  const [hours, setHours] = useState(Math.floor(suggestedSeconds / 3600));
  const [minutes, setMinutes] = useState(
    Math.floor((suggestedSeconds % 3600) / 60),
  );
  // The suggested time's seconds are submitted exactly while the member
  // has not touched hours or minutes; any edit zeroes them (whole minutes).
  const [seconds, setSeconds] = useState(suggestedSeconds % 60);
  const [notTracked, setNotTracked] = useState(false);
  const [noPersonalWork, setNoPersonalWork] = useState(false);
  const [timeEdited, setTimeEdited] = useState(false);
  const [workItems, setWorkItems] = useState([]);
  const [residual, setResidual] = useState({
    activity_type: "",
    capacity: "",
  });
  const [error, setError] = useState("");

  useEffect(() => {
    setTimeEdited(false);
    setNotTracked(false);
    setNoPersonalWork(false);
    setWorkItems([]);
    setResidual({ activity_type: "", capacity: "" });
    setError("");
  }, [task?.id]);

  useEffect(() => {
    if (timeEdited) return;
    setHours(Math.floor(suggestedSeconds / 3600));
    setMinutes(Math.floor((suggestedSeconds % 3600) / 60));
    setSeconds(suggestedSeconds % 60);
    setNotTracked(resolution?.state === "not_tracked");
  }, [resolution?.state, suggestedSeconds, timeEdited]);

  if (!task) return null;

  const actualSeconds = Math.max(
    0,
    Number(hours || 0) * 3600 +
      Number(minutes || 0) * 60 +
      Number(seconds || 0),
  );

  const openSubtasks = (Array.isArray(openWork?.open_subtasks)
    ? openWork.open_subtasks
    : []
  ).filter((subtask) => subtask?.id && subtask?.name);
  const uncheckedItems = (
    Array.isArray(openWork?.unchecked_checklist_items)
      ? openWork.unchecked_checklist_items
      : []
  ).filter((item) => item?.id && item?.text);
  const hasOpenWork =
    openSubtasks.length > 0 || uncheckedItems.length > 0;
  const openWorkParts = [];
  if (openSubtasks.length > 0) {
    openWorkParts.push(
      sprintf(
        /* translators: %d: number of open subtasks. */
        _n( '%d subtask', '%d subtasks', openSubtasks.length, 'pandatask' ),
        openSubtasks.length,
      ),
    );
  }
  if (uncheckedItems.length > 0) {
    openWorkParts.push(
      sprintf(
        /* translators: %d: number of unchecked checklist items. */
        _n(
          '%d checklist item',
          '%d checklist items',
          uncheckedItems.length,
          'pandatask',
        ),
        uncheckedItems.length,
      ),
    );
  }
  const openWorkCount = openSubtasks.length + uncheckedItems.length;

  // With no opener registered (standalone widgets under the outer
  // provider), items render as plain text: never a link that only
  // closes the dialog. A standalone dialog that is handed an opener
  // without the flag still gets links.
  const linksEnabled = canOpenTask ?? Boolean(onOpenTask);

  const openSubtask = (subtaskId) => {
    onClose();
    onOpenTask?.(subtaskId);
  };
  // The task detail behind this dialog (its checklist is showing, or
  // the URL already names this task): only scroll and focus, never
  // push a second open_task history entry for Back to step over.
  const taskDetailAlreadyShowing = () => {
    if (
      new URLSearchParams(window.location.search).get("open_task") ===
      String(task.id)
    ) {
      return true;
    }
    const selector = `[data-checklist-task-id="${escapeAttributeValue(task.id)}"]`;
    if (document.querySelector(`dialog[open] ${selector}`)) return true;
    const checklist = document.querySelector(selector);
    return Boolean(
      checklist &&
        (typeof checklist.checkVisibility !== "function" ||
          checklist.checkVisibility()),
    );
  };
  const goToChecklistItem = (item) => {
    const alreadyShowing = taskDetailAlreadyShowing();
    onClose();
    if (!alreadyShowing) onOpenTask?.(task.id);
    scrollToChecklistItem(task.id, item.id);
  };

  const submit = async (event) => {
    event.preventDefault();
    setError("");
    // A blank or zero actual time is a missing answer, not a zero:
    // the member must enter a time or choose Not tracked (B-11).
    if (
      !noPersonalWork &&
      !notTracked &&
      (actualSeconds <= 0 ||
        Number(minutes || 0) > 59 ||
        Number(seconds || 0) > 59)
    ) {
      setError(
        __( 'Enter your actual time, or choose Not tracked.', 'pandatask' ),
      );
      return;
    }
    try {
      const { serializeCompletionWorkItems, serializeResidualClassification } =
        await import("./work/completionWorkModel.mjs");
      await completeTask.mutateAsync({
        id: task.id,
        actualSeconds: noPersonalWork || notTracked ? null : actualSeconds,
        notTracked: noPersonalWork ? false : notTracked,
        noPersonalWork,
        changeComment,
        workItems:
          noPersonalWork || notTracked
            ? []
            : serializeCompletionWorkItems(
                workItems,
                actualSeconds - specificSeconds,
              ),
        residual:
          noPersonalWork || notTracked
            ? {}
            : serializeResidualClassification(residual),
      });
      // Reopening needs a reason, so the toast offers Reopen (opening
      // the reopen dialog) instead of a one-click Undo.
      toast(
        sprintf(
          /* translators: %s: task name. */
          __( 'Completed “%s”.', 'pandatask' ),
          task.name,
        ),
        onReopenRequest
          ? {
              undoLabel: __( 'Reopen', 'pandatask' ),
              onUndo: () =>
                onReopenRequest(
                  { ...task, status: "done" },
                  task.status && task.status !== "done"
                    ? task.status
                    : "in-progress",
                ),
            }
          : {},
      );
      onCompleted?.(task);
      onClose();
    } catch (err) {
      setError(
        err?.response?.data?.message ||
          err?.message ||
          __( 'Failed to complete task.', 'pandatask' ),
      );
    }
  };

  return (
    <Modal
      isOpen
      onClose={onClose}
      title={__( 'Complete task', 'pandatask' )}
      headerMeta={
        <p className="pandat69-completion-task-name">{task.name}</p>
      }
    >
      <form
        className="pandat69-form pandat69-completion-form"
        onSubmit={submit}
      >
        {hasOpenWork && (
          <div className="pandat69-completion-open-work">
            <p>
              {sprintf(
                /* translators: %s: list of open work items. */
                _n(
                  '%s is still open.',
                  '%s are still open.',
                  openWorkCount,
                  'pandatask',
                ),
                openWorkParts.join(
                  _x(
                    ' and ',
                    'between two counts of open work items',
                    'pandatask',
                  ),
                ),
              )}
            </p>
            {openSubtasks.length > 0 && (
              <>
                <h3>{__( 'Open subtasks', 'pandatask' )}</h3>
                <ul className="pandat69-completion-open-work-list">
                  {openSubtasks.map((subtask) => (
                    <li key={subtask.id}>
                      {linksEnabled ? (
                        <Button
                          variant="quiet"
                          size="sm"
                          onClick={() => openSubtask(subtask.id)}
                        >
                          {subtask.name}
                        </Button>
                      ) : (
                        subtask.name
                      )}
                    </li>
                  ))}
                </ul>
              </>
            )}
            {uncheckedItems.length > 0 && (
              <>
                <h3>{__( 'Unchecked checklist items', 'pandatask' )}</h3>
                <ul className="pandat69-completion-open-work-list">
                  {uncheckedItems.map((item) => (
                    <li key={item.id}>
                      {linksEnabled ? (
                        <Button
                          variant="quiet"
                          size="sm"
                          onClick={() => goToChecklistItem(item)}
                        >
                          {item.text}
                        </Button>
                      ) : (
                        item.text
                      )}
                    </li>
                  ))}
                </ul>
              </>
            )}
          </div>
        )}
        <p>
          {specificSeconds > 0
            ? sprintf(
                /* translators: %s: duration of detailed work already logged. */
                __(
                  'You have %s of detailed work logged. Confirm your cumulative actual time.',
                  'pandatask',
                ),
                loggedTimeLabel(specificSeconds),
              )
            : __( 'Record your actual time, or explicitly mark it as not tracked.', 'pandatask' )}
        </p>
        {(data?.can_complete_without_personal_time || !noPersonalWork) && (
          <fieldset className="pandat69-fieldset pandat69-completion-options">
            <legend>{__( 'Time recording', 'pandatask' )}</legend>
            {data?.can_complete_without_personal_time && (
              <Checkbox
                label={__( 'Complete as supervisor without recording personal work', 'pandatask' )}
                checked={noPersonalWork}
                onChange={(event) => {
                  setNoPersonalWork(event.target.checked);
                  setTimeEdited(true);
                  if (event.target.checked) setNotTracked(false);
                }}
              />
            )}
            {!noPersonalWork && (
              <Checkbox
                label={__( 'Not tracked', 'pandatask' )}
                checked={notTracked}
                onChange={(event) => {
                  setTimeEdited(true);
                  setNotTracked(event.target.checked);
                }}
              />
            )}
          </fieldset>
        )}
        {!noPersonalWork && !notTracked && (
          <div className="pandat69-form-row">
            <Field className="pandat69-form-field pandat69-form-field-half" label={__( 'Hours', 'pandatask' )}>
              <TextInput
                id="pandat69-completion-hours"
                type="number"
                min="0"
                value={hours}
                onChange={(event) => {
                  setTimeEdited(true);
                  setSeconds(0);
                  setHours(event.target.value);
                }}
              />
            </Field>
            <Field className="pandat69-form-field pandat69-form-field-half" label={__( 'Minutes', 'pandatask' )}>
              <TextInput
                id="pandat69-completion-minutes"
                type="number"
                min="0"
                max="59"
                value={minutes}
                onChange={(event) => {
                  setTimeEdited(true);
                  setSeconds(0);
                  setMinutes(event.target.value);
                }}
              />
            </Field>
          </div>
        )}
        {!noPersonalWork && !notTracked && (
          <React.Suspense fallback={null}>
            <CompletionWorkBreakdownFields
              actualSeconds={actualSeconds}
              specificSeconds={specificSeconds}
              workItems={workItems}
              onWorkItemsChange={setWorkItems}
              residual={residual}
              onResidualChange={setResidual}
              disabled={completeTask.isPending}
            />
          </React.Suspense>
        )}
        {error && (
          <div className="pandat69-form-message pandat69-error" role="alert">
            {error}
          </div>
        )}
        <div className="pandat69-form-actions">
          <Button onClick={onClose}>
            {__( 'Cancel', 'pandatask' )}
          </Button>
          <Button variant="primary"
            type="submit"
            pending={completeTask.isPending}
          >
            {completeTask.isPending
              ? __( 'Completing…', 'pandatask' )
              : hasOpenWork
                ? __( 'Complete anyway', 'pandatask' )
                : __( 'Complete task', 'pandatask' )}
          </Button>
        </div>
      </form>
    </Modal>
  );
};

export default TaskCompletionDialog;
