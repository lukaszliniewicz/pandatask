import React, { useEffect, useId, useMemo, useState } from "react";
import {
  useActivityTypes,
  useWorkAreas,
  useTaskWork,
  useWorkMutations,
} from "../../hooks/useWorkLog";
import Icon from "../Icon";
import { useConfig } from "../../context/ConfigContext";
import { workAreaChoices } from "../../workAreaModel.mjs";
import WorkAllocationRow from "./WorkAllocationRow";
import {
  buildAllocationPayload,
  summarizeAllocationDrafts,
  validateAllocationDrafts,
} from "../../workLogModel.mjs";
import { formatDuration, formatIsoDate } from "../../dateFormat.mjs";
import { useToast } from '../ui';
import Button from '../ui/Button';
import DateField from '../ui/DateField';
import Select from '../ui/Select';
import TextInput from '../ui/TextInput';
import Textarea from '../ui/Textarea';
import Field from '../ui/Field';
import { __, sprintf } from '@wordpress/i18n';

const today = () => formatIsoDate(new Date());
let allocationSequence = 0;
const newAllocation = (minutes = 30, values = {}) => ({
  key: `work-allocation-${++allocationSequence}`,
  targetType: values.targetType || (values.boardName ? "board" : "task"),
  taskId: values.taskId || "",
  boardName: values.boardName || "",
  minutes: Math.max(1, Number(minutes) || 1),
  residualHandling: values.residualHandling || "",
});

const initialAllocationDrafts = (allocations = []) =>
  allocations.map((allocation) =>
    newAllocation(
      // Keep the allocation's seconds: rounding to whole minutes on load
      // changed a 7m30s allocation into 8 minutes when an entry was
      // saved untouched (B-14).
      Number(allocation.seconds || 0) / 60,
      {
        targetType:
          allocation.task_id_snapshot || allocation.task_id ? "task" : "board",
        taskId: allocation.task_id_snapshot || allocation.task_id || "",
        boardName:
          allocation.task_id_snapshot || allocation.task_id
            ? ""
            : allocation.board_name_snapshot || allocation.board_name || "",
      },
    ),
  );

const WorkEntryForm = ({
  task = null,
  onSaved = null,
  compact = false,
  initialValues = null,
  onSubmitOverride = null,
  isSubmitting = false,
  submitLabel = null,
  allocationHint = "",
}) => {
  const {
    data: activityTypes = [],
    isLoading: areActivityTypesLoading,
    isError: areActivityTypesUnavailable,
  } = useActivityTypes();
  const { features } = useConfig();
  const workAreasEnabled = features?.workAreas === true;
  const { data: workAreasResponse } = useWorkAreas();
  const [workAreaId, setWorkAreaId] = useState(
    initialValues?.work_area_id ? String(initialValues.work_area_id) : "",
  );
  const areaChoices = workAreaChoices(
    workAreasResponse?.areas || [],
    workAreaId,
  );
  const { createEntry } = useWorkMutations();
  const toast = useToast();
  const formId = useId().replaceAll(":", "");
  const [activityType, setActivityType] = useState(
    initialValues?.activity_type || "research",
  );
  // Duration is held in seconds so loading an entry keeps its exact
  // length. The minutes field shows whole minutes; the exact seconds
  // are submitted untouched until the member edits the duration (a
  // typed value or a preset), from which point it is whole minutes.
  const [durationSeconds, setDurationSeconds] = useState(() =>
    initialValues?.duration_seconds
      ? Math.max(0, Number(initialValues.duration_seconds) || 0)
      : 30 * 60,
  );
  const minutes = Math.floor(durationSeconds / 60);
  const setMinutes = (value) =>
    setDurationSeconds(Math.max(0, Math.floor(Number(value || 0)) * 60));
  const [workDate, setWorkDate] = useState(initialValues?.work_date || today());
  const [title, setTitle] = useState(initialValues?.title || task?.name || "");
  const [notes, setNotes] = useState(initialValues?.notes || "");
  const [capacity, setCapacity] = useState(initialValues?.capacity || "");
  const [allocations, setAllocations] = useState(() =>
    initialAllocationDrafts(initialValues?.allocations || []),
  );
  const [residualHandling, setResidualHandling] = useState("");
  const [error, setError] = useState("");
  const retainedActivityType = initialValues?.activity_type || "";
  const selectableActivityTypes = useMemo(
    () =>
      activityTypes.filter(
        (type) =>
          (type.is_active !== false && type.is_active !== 0) ||
          type.key === retainedActivityType,
      ),
    [activityTypes, retainedActivityType],
  );
  const { data: targetWork } = useTaskWork(task?.id || null);
  const resolution = targetWork?.my_time?.resolution;
  const specificSeconds = Number(targetWork?.my_time?.specific_seconds || 0);
  const isResolved = resolution?.state === "resolved";
  const residualSeconds = isResolved
    ? Math.max(
        0,
        Number(resolution.declared_actual_seconds || 0) - specificSeconds,
      )
    : 0;

  useEffect(() => {
    if (
      areActivityTypesLoading ||
      selectableActivityTypes.length === 0 ||
      selectableActivityTypes.some((type) => type.key === activityType)
    ) {
      return;
    }
    setActivityType(selectableActivityTypes[0].key);
  }, [activityType, areActivityTypesLoading, selectableActivityTypes]);

  const allocationSummary = useMemo(
    () => summarizeAllocationDrafts(durationSeconds / 60, allocations),
    [durationSeconds, allocations],
  );
  const { allocatedMinutes, remainingMinutes, overallocatedMinutes } =
    allocationSummary;

  const updateAllocation = (nextAllocation) => {
    setAllocations((current) =>
      current.map((allocation) =>
        allocation.key === nextAllocation.key ? nextAllocation : allocation,
      ),
    );
  };

  const addAllocation = () => {
    setAllocations((current) => [
      ...current,
      newAllocation(
        remainingMinutes > 0
          ? remainingMinutes
          : Math.min(30, Number(minutes || 30)),
      ),
    ]);
  };

  const submit = async (event) => {
    event.preventDefault();
    setError("");
    if (durationSeconds <= 0) {
      setError( __( 'Enter a positive duration.', 'pandatask' ) );
      return;
    }

    let payloadAllocations;
    if (task) {
      if (task.status !== "done" && isResolved && !residualHandling) {
        setError(
          residualSeconds > 0
            ? __( 'Choose whether this detail replaces existing other task time or is additional work.', 'pandatask' )
            : __( 'Confirm that this detail is additional work because the task time was already resolved.', 'pandatask' ),
        );
        return;
      }
      payloadAllocations = [
        {
          task_id: Number(task.id),
          seconds: durationSeconds,
          ...(task.status === "done"
            ? { context: "post_completion" }
            : residualHandling
              ? { residual_handling: residualHandling }
              : {}),
        },
      ];
    } else {
      const allocationError = validateAllocationDrafts(
        durationSeconds,
        allocations,
      );
      if (allocationError) {
        setError(allocationError);
        return;
      }
      payloadAllocations = buildAllocationPayload(allocations);
    }

    try {
      const payload = {
        title:
          title.trim() ||
          activityTypes.find((item) => item.key === activityType)?.label ||
          __( 'Work', 'pandatask' ),
        notes,
        activity_type: activityType,
        capacity: capacity || null,
        work_date: workDate,
        duration_seconds: durationSeconds,
        allocations: payloadAllocations,
        ...(workAreasEnabled &&
        (!initialValues ||
          String(initialValues.work_area_id || "") !== String(workAreaId))
          ? { work_area_id: workAreaId ? Number(workAreaId) : null }
          : {}),
      };
      const entry = onSubmitOverride
        ? await onSubmitOverride(payload)
        : await createEntry.mutateAsync(payload);
      if (!onSubmitOverride) {
        setNotes("");
        if (!task) {
          setTitle("");
          setAllocations([]);
        }
      }
      toast( sprintf(
        /* translators: %s: work entry title. */
        __( 'Saved work entry “%s”.', 'pandatask' ),
        payload.title
      ) );
      onSaved?.(entry);
    } catch (err) {
      setError(
        err?.response?.data?.message || err?.message || __( 'Failed to log work.', 'pandatask' ),
      );
    }
  };

  return (
    <form
      className={`pandat69-work-form ${
        compact ? "pandat69-work-form-compact" : ""
      }`}
      onSubmit={submit}
    >
      <fieldset className="pandat69-fieldset">
        <legend>{__( 'Log work', 'pandatask' )}</legend>
      <div className="pandat69-form-row">
        <Field className="pandat69-form-field pandat69-form-field-half" label={__( 'Work type', 'pandatask' )} marker="required">
          <Select
            id={`${formId}-activity`}
            value={activityType}
            onChange={(event) => setActivityType(event.target.value)}
            required
            disabled={
              areActivityTypesLoading ||
              areActivityTypesUnavailable ||
              selectableActivityTypes.length === 0
            }
          >
            {areActivityTypesLoading && (
              <option value="">{__( 'Loading work types…', 'pandatask' )}</option>
            )}
            {areActivityTypesUnavailable && (
              <option value="">{__( 'Work types unavailable', 'pandatask' )}</option>
            )}
            {!areActivityTypesLoading &&
              !areActivityTypesUnavailable &&
              selectableActivityTypes.length === 0 && (
                <option value="">{__( 'No active work types', 'pandatask' )}</option>
              )}
            {selectableActivityTypes.map((type) => (
              <option key={type.key} value={type.key}>
                {type.label}
              </option>
            ))}
          </Select>
        </Field>
        <Field className="pandat69-form-field pandat69-form-field-half" label={__( 'Work date', 'pandatask' )} marker="required">
          <DateField
            id={`${formId}-date`}
            value={workDate}
            onChange={(event) => setWorkDate(event.target.value)}
            required
          />
        </Field>
      </div>

      {workAreasEnabled && (
        <Field
          className="pandat69-form-field"
          label={features?.workAreaLabel || __( 'Work area', 'pandatask' )}
          hint={__( 'What the work contributed to. Work type records how it was done.', 'pandatask' )}
        >
          <Select
            id={`${formId}-work-area`}
            value={workAreaId}
            onChange={(event) => setWorkAreaId(event.target.value)}
          >
            <option value="">{__( 'Unclassified', 'pandatask' )}</option>
            {areaChoices.map((area) => (
              <option key={area.id} value={area.id} disabled={!area.active}>
                {area.active
                  ? area.name
                  : sprintf(
                      /* translators: %s: work area name. */
                      __( '%s (archived)', 'pandatask' ),
                      area.name
                    )}
              </option>
            ))}
          </Select>
        </Field>
      )}

      <Field className="pandat69-form-field" label={__( 'Duration', 'pandatask' )} marker="required">
        {({ id: durationId }) => (
        <div className="pandat69-work-duration-row">
          {[15, 30, 60].map((value) => (
            <Button
              key={value}
               className={`pandat69-work-duration-shortcut ${
                Number(minutes) === value ? "active" : ""
              }`}
              aria-pressed={Number(minutes) === value}
              onClick={() => setMinutes(value)}
            >
              {formatDuration(value * 60)}
            </Button>
          ))}
          <TextInput
            id={durationId}
            type="number"
            min="0"
            step="1"
            className="pandat69-work-minutes"
            value={minutes}
            onChange={(event) => setMinutes(event.target.value)}
            aria-label={__( 'Custom duration in minutes', 'pandatask' )}
          />
          <span>{__( 'minutes', 'pandatask' )}</span>
        </div>
        )}
      </Field>

      <Field className="pandat69-form-field" label={__( 'Title', 'pandatask' )}>
        <TextInput
          id={`${formId}-title`}
          value={title}
          onChange={(event) => setTitle(event.target.value)}
          maxLength={255}
          placeholder={__( 'What did you work on?', 'pandatask' )}
        />
      </Field>

      {!task && (
        <fieldset className="pandat69-form-field pandat69-fieldset pandat69-work-allocations">
          <legend>{__( 'Allocate time (optional)', 'pandatask' )}</legend>
          <p className="pandat69-ui-field-hint">
            {allocationHint ||
              __( 'One real event stays one work entry. Split its time between tasks here; any remainder stays explicitly unallocated.', 'pandatask' )}
          </p>
          {allocations.map((allocation) => (
            <WorkAllocationRow
              key={allocation.key}
              allocation={allocation}
              onChange={updateAllocation}
              onRemove={() =>
                setAllocations((current) =>
                  current.filter((item) => item.key !== allocation.key),
                )
              }
            />
          ))}
          <div className="pandat69-work-allocation-summary">
            <span>{sprintf(
              /* translators: %d: allocated minutes. */
              __( 'Allocated: %d min', 'pandatask' ),
              Math.floor(allocatedMinutes)
            )}</span>
            {overallocatedMinutes > 0 ? (
              <span className="pandat69-ui-field-error">
                {sprintf(
                  /* translators: %d: overallocated minutes. */
                  __( 'Overallocated: %d min', 'pandatask' ),
                  Math.ceil(overallocatedMinutes)
                )}
              </span>
            ) : (
              <span>{sprintf(
                /* translators: %d: unallocated minutes. */
                __( 'Unallocated: %d min', 'pandatask' ),
                Math.floor(remainingMinutes)
              )}</span>
            )}
          </div>
          <Button
            onClick={addAllocation}
          >
            <Icon name="plus" size={16} />{' '}{__( 'Add allocation', 'pandatask' )}
          </Button>
        </fieldset>
      )}

      {task && task.status !== "done" && isResolved && (
        <Field
          className="pandat69-form-field"
          label={__( 'Resolved task time', 'pandatask' )}
          marker="required"
          hint={
            residualSeconds > 0
              ? sprintf(
                  /* translators: %s: duration of other task time. */
                  __( 'This task currently has %s of other task time.', 'pandatask' ),
                  formatDuration(residualSeconds)
                )
              : __( 'The previously declared time was fully detailed, so new detail must be explicitly additional.', 'pandatask' )
          }
        >
          <Select
            id={`${formId}-residual-handling`}
            value={residualHandling}
            onChange={(event) => setResidualHandling(event.target.value)}
            required
          >
            <option value="">{__( 'Choose…', 'pandatask' )}</option>
            {residualSeconds > 0 && (
              <option value="refine_residual">
                {__( 'This detail replaces part of the other task time', 'pandatask' )}
              </option>
            )}
            <option value="additional">{__( 'This is additional work', 'pandatask' )}</option>
          </Select>
        </Field>
      )}

      <div className="pandat69-form-row">
        <Field className="pandat69-form-field pandat69-form-field-half" label={__( 'Capacity', 'pandatask' )}>
          <Select
            id={`${formId}-capacity`}
            value={capacity}
            onChange={(event) => setCapacity(event.target.value)}
          >
            <option value="">{__( 'Unspecified', 'pandatask' )}</option>
            <option value="paid">{__( 'Paid', 'pandatask' )}</option>
            <option value="volunteer">{__( 'Volunteer', 'pandatask' )}</option>
            <option value="other">{__( 'Other', 'pandatask' )}</option>
          </Select>
        </Field>
      </div>

      <Field className="pandat69-form-field" label={__( 'Notes (private by default)', 'pandatask' )}>
        <Textarea
          id={`${formId}-notes`}
          rows={compact ? 2 : 3}
          value={notes}
          onChange={(event) => setNotes(event.target.value)}
        />
      </Field>

      </fieldset>

      {error && (
        <div className="pandat69-form-message pandat69-error" role="alert">
          {error}
        </div>
      )}
      <div className="pandat69-form-actions">
        <Button variant="primary"
          type="submit"
          disabled={
            createEntry.isPending ||
            isSubmitting ||
            areActivityTypesLoading ||
            areActivityTypesUnavailable ||
            selectableActivityTypes.length === 0
          }
        >
          {createEntry.isPending || isSubmitting
            ? onSubmitOverride
              ? __( 'Confirming…', 'pandatask' )
              : __( 'Logging…', 'pandatask' )
            : submitLabel || (onSubmitOverride ? __( 'Confirm work', 'pandatask' ) : __( 'Log work', 'pandatask' ))}
        </Button>
      </div>
    </form>
  );
};

export default WorkEntryForm;
