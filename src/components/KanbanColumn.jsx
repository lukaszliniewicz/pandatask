import React from 'react';
import { useDroppable } from '@dnd-kit/core';
import KanbanCard from './KanbanCard';
import { Select } from './ui';
import { useAdjustedStatusColor } from './ui/StatusDot';
import { __ } from '@wordpress/i18n';

const KanbanColumn = ({ status, title, color, archived, tasks, onTaskAction, showBoardLabel = false, columns = [], onGoToColumn }) => {
    // An archived-state column stays droppable so a drop on it can be
    // refused with an explanation instead of doing nothing silently.
    const { setNodeRef, isOver } = useDroppable({
        id: status,
    });

    const style = {
        // No drop highlight on an archived column: it explains, it does not accept.
        backgroundColor: isOver && !archived ? 'rgba(0, 0, 0, 0.05)' : undefined,
    };

    const adjustedColor = useAdjustedStatusColor(color);
    const others = columns.filter(column => column.key !== status);

    return (
        <div className="pandat69-kanban-column" data-status={status}>
            <div className="pandat69-kanban-column-head">
                <h3 className="pandat69-kanban-column-title" tabIndex={-1}><span className="pandat69-state-swatch" style={{ backgroundColor: adjustedColor }} />{title}<span className="pandat69-column-count">{tasks.length}</span>{archived && <small>{__( 'Archived', 'pandatask' )}</small>}</h3>
                {onGoToColumn && others.length > 0 && (
                    <label className="pandat69-kanban-go-to-column">
                        <span className="pandat69-visually-hidden">{__( 'Go to column', 'pandatask' )}</span>
                        <Select
                            aria-label={__( 'Go to column', 'pandatask' )}
                            value=""
                            onChange={event => {
                                if (event.target.value) {
                                    onGoToColumn(event.target.value);
                                }
                            }}
                        >
                            <option value="">{__( 'Jump to column', 'pandatask' )}</option>
                            {others.map(column => (
                                <option key={column.key} value={column.key}>{column.label}</option>
                            ))}
                        </Select>
                    </label>
                )}
            </div>
            <div
                className="pandat69-kanban-column-content"
                ref={setNodeRef}
                style={style}
            >
                {tasks.map(task => (
                    <KanbanCard key={task.id} task={task} statusColor={color} onAction={onTaskAction} showBoardLabel={showBoardLabel} />
                ))}
            </div>
        </div>
    );
};

export default KanbanColumn;
