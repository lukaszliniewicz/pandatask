import { isDependencyBlocked, waitingOnLabel } from '../../taskDependencyModel.mjs';
import React, { memo, useLayoutEffect, useRef, useState } from "react";
import { Handle, Position, useUpdateNodeInternals } from "@xyflow/react";
import {
  FLOW_ACCENTS,
  FLOW_CHILD_HEIGHT,
  FLOW_HEADER_HEIGHT,
} from "../../projectFlowCanvasModel.mjs";
import Icon from "../Icon";

import { taskStatusDefinition, statusTextColor } from "../../hooks/useTaskStatuses";
import { __, sprintf } from '@wordpress/i18n';

const ProjectFlowGroup = ({ id, data }) => {
  const {
    group,
    expanded,
    arranging,
    busy,
    accent,
    onExpand,
    onFocus,
    onOpen,
    onAccent,
    onNudge,
    focusedKeys,
  } = data;
  const root = group.members[0];
  const task = root.task;
  const children = group.members.slice(1);
  const definition = taskStatusDefinition(task);
  const status = task.restricted ? "restricted" : task.status;
  const [paletteOpen, setPaletteOpen] = useState(false);
  const colorButton = useRef(null);
  const updateNodeInternals = useUpdateNodeInternals();
  const signature = group.members.map((member) => member.key).join(",");

  useLayoutEffect(() => {
    updateNodeInternals(id);
  }, [expanded, id, signature, updateNodeInternals]);

  const handleMoveKey = (event) => {
    const movement = {
      ArrowLeft: [-16, 0],
      ArrowRight: [16, 0],
      ArrowUp: [0, -16],
      ArrowDown: [0, 16],
    }[event.key];
    if (movement && !busy) {
      event.preventDefault();
      event.stopPropagation();
      onNudge(id, ...movement);
    }
  };
  const renderFocus = (member) => (
    <button
      type="button"
      className="pandat69-flow-icon nodrag"
      onClick={() => onFocus(member.key)}
      aria-label={sprintf(
        /* translators: %s: task name. */
        __( 'Focus relations for %s', 'pandatask' ),
        member.task.name
      )}
      title={__( 'Highlight this task and its relations', 'pandatask' )}
    >
      <Icon name="eye" size={15} />
    </button>
  );

  return (
    <article
      className={`pandat69-flow-card status-${status} accent-${accent} ${
        expanded ? "is-expanded" : "is-compact"
      } ${task.origin === "external" ? "is-external" : ""}`}
      aria-label={task.name}
    >
      {group.members.map((member, index) => {
        const top =
          expanded && index > 0
            ? FLOW_HEADER_HEIGHT + (index - 0.5) * FLOW_CHILD_HEIGHT
            : 65;
        return (
          <React.Fragment key={member.key}>
            <Handle
              type="target"
              id={`in:${member.key}`}
              position={Position.Left}
              style={{ top }}
              isConnectable={false}
            />
            <Handle
              type="source"
              id={`out:${member.key}`}
              position={Position.Right}
              style={{ top }}
              isConnectable={false}
            />
            <Handle
              type="target"
              id={`within:${member.key}`}
              position={Position.Right}
              style={{ top: top + 12 }}
              isConnectable={false}
            />
          </React.Fragment>
        );
      })}
      <div className="pandat69-flow-card-header">
        <div className="pandat69-flow-card-topline">
          {arranging && (
            <button
              type="button"
              className="pandat69-project-flow-drag-handle nopan"
              disabled={busy}
              onKeyDown={handleMoveKey}
              aria-label={sprintf(
                /* translators: %s: task name. */
                __( 'Move %s; use arrow keys', 'pandatask' ),
                task.name
              )}
              title={__( 'Drag to move. Use arrow keys when focused.', 'pandatask' )}
            >
              <Icon name="grip" size={16} />
            </button>
          )}
          <span style={task.restricted ? undefined : {backgroundColor: definition.color, color: statusTextColor(definition.color)}} className={`pandat69-project-status status-${status}`}>
            {task.restricted ? __( 'Restricted', 'pandatask' ) : taskStatusDefinition(task).label}
          </span>
          {task.origin === "external" && (
            <span className="pandat69-flow-external-label">{__( 'Linked task', 'pandatask' )}</span>
          )}
          {arranging && (
            <button
              type="button"
              ref={colorButton}
              className="pandat69-flow-icon pandat69-flow-color-toggle nodrag"
              disabled={busy}
              onClick={() => setPaletteOpen((open) => !open)}
              aria-expanded={paletteOpen}
              aria-label={sprintf(
                /* translators: %s: task name. */
                __( 'Header colour for %s', 'pandatask' ),
                task.name
              )}
            >
              <Icon name="palette" size={16} />
            </button>
          )}
        </div>
        {children.length ? (
          <button
            type="button"
            className="pandat69-flow-card-title nodrag"
            onClick={() => onExpand(id, !expanded)}
            aria-expanded={expanded}
            aria-label={sprintf(
              /* translators: 1: Collapse or Expand, 2: task name. */
              __( '%1$s task group: %2$s', 'pandatask' ),
              expanded ? __( 'Collapse', 'pandatask' ) : __( 'Expand', 'pandatask' ),
              task.name
            )}
          >
            <strong>{task.name}</strong>
            <Icon
              name="chevron-down"
              className={expanded ? "is-rotated" : ""}
              size={16}
            />
          </button>
        ) : task.restricted ? (
          <div className="pandat69-flow-card-title">
            <strong>{task.name}</strong>
          </div>
        ) : (
          <button
            type="button"
            className="pandat69-flow-card-title nodrag"
            onClick={() => onOpen(task)}
          >
            <strong>{task.name}</strong>
          </button>
        )}
        <div className="pandat69-flow-card-summary">
          <div>
            {children.length > 0 && (
              <span>
                {sprintf(
                  /* translators: 1: number of completed subtasks, 2: total number of subtasks. */
                  __( '%1$s/%2$s subtasks done', 'pandatask' ),
                  children.filter((member) => member.task.status === "done").length,
                  children.length
                )}
              </span>
            )}
            {isDependencyBlocked(task) && (
              <span className="pandat69-flow-blocked">{waitingOnLabel(task)}</span>
            )}
            {task.restricted && (
              <span>{__( 'Details hidden by source permissions', 'pandatask' )}</span>
            )}
          </div>
          {renderFocus(root)}
          {!task.restricted && (
            <button
              type="button"
              className="pandat69-flow-icon nodrag"
              onClick={() => onOpen(task)}
              aria-label={sprintf(
                /* translators: %s: task name. */
                __( 'Open task: %s', 'pandatask' ),
                task.name
              )}
              title={__( 'Open task details', 'pandatask' )}
            >
              <Icon name="arrow-up-right" size={15} />
            </button>
          )}
        </div>
        {arranging && paletteOpen && (
          <div
            className="pandat69-flow-palette nodrag nopan"
            role="group"
            aria-label={sprintf(
              /* translators: %s: task name. */
              __( 'Choose header colour for %s', 'pandatask' ),
              task.name
            )}
            onKeyDown={(event) => {
              if (event.key === "Escape") {
                event.stopPropagation();
                setPaletteOpen(false);
                colorButton.current?.focus();
              }
            }}
          >
            {FLOW_ACCENTS.map((color) => (
              <button
                type="button"
                key={color.value}
                disabled={busy}
                className={`accent-${color.value}`}
                aria-pressed={accent === color.value}
                onClick={() => {
                  onAccent(id, color.value);
                  setPaletteOpen(false);
                  colorButton.current?.focus();
                }}
              >
                <span className="pandat69-flow-swatch" aria-hidden="true" />
                {color.label}
              </button>
            ))}
          </div>
        )}
      </div>
      {expanded && children.length > 0 && (
        <ul className="pandat69-project-flow-children">
          {children.map((member) => (
            <li
              key={member.key}
              className={
                focusedKeys.size && !focusedKeys.has(member.key)
                  ? "is-dimmed"
                  : ""
              }
              style={{
                "--pandatask-flow-indent": `${Math.min(member.depth, 5) * 9}px`,
              }}
            >
              <span
                style={{backgroundColor: member.task.restricted ? undefined : taskStatusDefinition(member.task).color}}
                className={`pandat69-flow-task-dot status-${
                  member.task.restricted ? "restricted" : member.task.status
                }`}
                aria-hidden="true"
              />
              <span className="pandat69-visually-hidden">
                {
                  member.task.restricted ? __( 'Restricted', 'pandatask' ) : taskStatusDefinition(member.task).label
                }
                :{" "}
              </span>
              {member.task.restricted ? (
                <strong>{member.task.name}</strong>
              ) : (
                <button
                  type="button"
                  className="pandat69-flow-child-open nodrag"
                  onClick={() => onOpen(member.task)}
                >
                  {member.task.name}
                </button>
              )}
              {isDependencyBlocked(member.task) && (
                <span className="pandat69-flow-child-blocked" title={waitingOnLabel(member.task)}>
                  <Icon name="circle-alert" size={13} />
                  <span className="pandat69-visually-hidden">{waitingOnLabel(member.task)}</span>
                </span>
              )}
              {renderFocus(member)}
            </li>
          ))}
        </ul>
      )}
    </article>
  );
};

export default memo(ProjectFlowGroup);
