import React from "react";
import Icon from "../Icon";
import StatusBadge from "../StatusBadge";
import TaskActionsMenu from "../TaskActionsMenu";
import Button from "../ui/Button";
import { __ } from '@wordpress/i18n';

const TaskDetailHeader = ({
  task,
  onEdit,
  onMove,
  onAddSubtask,
  onComplete,
  onReopen,
  onFollowUp,
  onAddToCalendar,
  onDelete,
  contextInModalHeader = false,
}) => {
  const canEdit = task.can_edit !== false;
  const isDone = task.status === 'done';
  const showHeaderActions = isDone && canEdit && Boolean(onFollowUp || onReopen);
  return (
  <>
    {!contextInModalHeader && (
      <div className="pandat69-detail-header-row">
        <span className="pandat69-breadcrumbs">{task.project_name && <><Icon name="folder" size={15} /> {task.project_name}</>}</span>
        <span className="pandat69-detail-id">#{task.id}</span>
      </div>
    )}

    <div className="pandat69-detail-title-row">
      <div className="pandat69-title-wrapper pandat69-detail-title-stack">
        <div className="pandat69-detail-title-line">
          <h2>{task.name}</h2>
          <TaskActionsMenu
            task={task}
            onEdit={onEdit}
            onComplete={onComplete}
            onReopen={onReopen}
            onAddSubtask={onAddSubtask}
            onFollowUp={onFollowUp}
            onAddToCalendar={onAddToCalendar}
            onMove={onMove}
            onDelete={onDelete}
            allowArchive
            allowChangeStatus
          />
        </div>
        {(!contextInModalHeader || showHeaderActions) && (
          <div className="pandat69-detail-status-row">
            {!contextInModalHeader && (
              <div className="pandat69-status-wrapper">
                <StatusBadge task={task} mode="pill" />
              </div>
            )}
            {showHeaderActions && (
              <span className="pandat69-detail-header-actions">
                {onFollowUp && <Button size="sm" onClick={() => onFollowUp(task)}><Icon name="redo" size={15} />{' '}{__( 'Follow up', 'pandatask' )}</Button>}
                {onReopen && <Button size="sm" onClick={() => onReopen(task)}><Icon name="undo" size={15} />{' '}{__( 'Reopen', 'pandatask' )}</Button>}
              </span>
            )}
          </div>
        )}
      </div>
    </div>
  </>
  );
};

export default TaskDetailHeader;
