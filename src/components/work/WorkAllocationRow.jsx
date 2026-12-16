import React from "react";
import { useTaskWork } from "../../hooks/useWorkLog";
import { useUserBoards } from "../../hooks/useUserBoards";
import TaskSelect from "../TaskSelect";
import Icon from "../Icon";
import { formatDuration } from "../../dateFormat.mjs";
import Button from '../ui/Button';
import Select from '../ui/Select';
import TextInput from '../ui/TextInput';
import Field from '../ui/Field';
import { __, sprintf } from '@wordpress/i18n';

const WorkAllocationRow = ({ allocation, onChange, onRemove }) => {
  const { data: userBoards = [] } = useUserBoards();
  const isTaskTarget = (allocation.targetType || "task") === "task";
  const { data: taskWork } = useTaskWork(
    isTaskTarget ? allocation.taskId || null : null,
  );
  const resolution = taskWork?.my_time?.resolution;
  const specificSeconds = Number(taskWork?.my_time?.specific_seconds || 0);
  const isResolved = resolution?.state === "resolved";
  const residualSeconds = isResolved
    ? Math.max(
        0,
        Number(resolution.declared_actual_seconds || 0) - specificSeconds,
      )
    : 0;

  return (
    <div className="pandat69-work-allocation-row">
      <label className="pandat69-work-allocation-type">
        <span className="pandat69-visually-hidden">{__( 'Allocation target type', 'pandatask' )}</span>
        <Select
          value={allocation.targetType || "task"}
          onChange={(event) =>
            onChange({
              ...allocation,
              targetType: event.target.value,
              taskId: "",
              boardName: "",
              residualHandling: "",
            })
          }
          aria-label={__( 'Allocation target type', 'pandatask' )}
        >
          <option value="task">{__( 'Task', 'pandatask' )}</option>
          <option value="board">{__( 'Board', 'pandatask' )}</option>
        </Select>
      </label>
      <div className="pandat69-work-allocation-task">
        {isTaskTarget ? (
          <TaskSelect
            selectedTaskIds={allocation.taskId}
            onChange={(taskId) =>
              onChange({
                ...allocation,
                taskId,
                residualHandling: "",
              })
            }
            mode="single"
            inputLabel={__( 'Search for a task to allocate work to', 'pandatask' )}
          />
        ) : (
          <Select
            value={allocation.boardName || ""}
            onChange={(event) =>
              onChange({
                ...allocation,
                boardName: event.target.value,
              })
            }
            aria-label={__( 'Board to allocate work to', 'pandatask' )}
          >
            <option value="">{__( 'Choose a board…', 'pandatask' )}</option>
            {userBoards.map((board) => (
              <option key={board.id} value={board.id}>
                {board.name}
              </option>
            ))}
          </Select>
        )}
      </div>
      <label className="pandat69-work-allocation-minutes">
        <span className="pandat69-visually-hidden">{__( 'Allocated minutes', 'pandatask' )}</span>
        <TextInput
          type="number"
          min="0"
          step="1"
          value={Math.floor(Number(allocation.minutes) || 0)}
          onChange={(event) =>
            onChange({
              ...allocation,
              minutes: Math.floor(Number(event.target.value) || 0),
            })
          }
          aria-label={__( 'Allocated minutes', 'pandatask' )}
        />
        <span>{__( 'min', 'pandatask' )}</span>
      </label>
      <Button iconOnly label={__( 'Remove allocation', 'pandatask' )}
         className="pandat69-icon-button"
        onClick={onRemove}
        aria-label={__( 'Remove allocation', 'pandatask' )}
        title={__( 'Remove allocation', 'pandatask' )}
      >
        <Icon name="trash" size={16} />
      </Button>
      {isTaskTarget && allocation.taskId && isResolved && (
        <div className="pandat69-work-allocation-residual">
          <Field
            label={
              residualSeconds > 0
                ? sprintf(
                    /* translators: %s: duration of other task time. */
                    __( 'This task has %s of other task time.', 'pandatask' ),
                    formatDuration(residualSeconds)
                  )
                : __( 'This task time was already resolved with no remaining other time.', 'pandatask' )
            }
          >
            <Select
              value={allocation.residualHandling}
              onChange={(event) =>
                onChange({
                  ...allocation,
                  residualHandling: event.target.value,
                })
              }
              required
            >
              <option value="">
                {__( 'Choose how this detail relates to the resolved total…', 'pandatask' )}
              </option>
              {residualSeconds > 0 && (
                <option value="refine_residual">
                  {__( 'Replace part of the other task time', 'pandatask' )}
                </option>
              )}
              <option value="additional">{__( 'Count as additional work', 'pandatask' )}</option>
            </Select>
          </Field>
        </div>
      )}
    </div>
  );
};

export default WorkAllocationRow;
