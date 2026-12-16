import React, { useRef, useState } from 'react';
import Icon from './Icon';
import { Menu, MenuDivider, MenuItem, useToast } from './ui';
import { useTaskMutations } from '../hooks/useTaskMutations';
import { restoreWhenRemoved, useFocusAfterRemoval } from '../utils/focusNeighbour';
import { focusElementWhenPresent } from '../utils';
import { STATUS_TRIGGER } from '../utils/statusTrigger';
import { __, sprintf } from '@wordpress/i18n';

// The one task-actions menu used by Compact rows, List cards, Kanban cards
// and the task detail header (I-05). The task title opens the task; every
// other action lives here, in this order, with these labels. An action a
// surface does not offer (no handler) or a member may not take is omitted.
const findStatusTrigger = (from) => {
	if (!from) {
		return null;
	}
	// The menu panel portals to the body, so the status control is found
	// from the kebab button's own row, card, dialog or detail article.
	const scopes = [];
	const addScope = (element) => {
		if (element && !scopes.includes(element)) {
			scopes.push(element);
		}
	};
	addScope(from.closest('[data-task-id]'));
	addScope(from.closest('dialog'));
	addScope(from.closest('article'));
	addScope(from.closest('li'));
	for (const scope of scopes) {
		const trigger = scope.querySelector(STATUS_TRIGGER);
		if (trigger) {
			return trigger;
		}
	}
	return null;
};

const TaskActionsMenu = ({
	task,
	onEdit,
	onComplete,
	onReopen,
	onChangeStatus,
	onAddSubtask,
	onFollowUp,
	onAddToCalendar,
	onMove,
	onArchiveToggle,
	onDelete,
	allowArchive = false,
	allowChangeStatus = false,
	stopPointerDown = false,
}) => {
	const [open, setOpen] = useState(false);
	const triggerRef = useRef(null);
	const archivingRef = useRef(false);
	const { updateTask } = useTaskMutations();
	const toast = useToast();
	const { remember, restore } = useFocusAfterRemoval();

	const isArchived = task.archived == 1;
	const isDone = task.status === 'done';
	// can_edit is explicit where the server sends it; elsewhere the member
	// is treated as able, as the views did before this menu existed.
	// can_delete is narrower (an assignee may edit but not delete) and
	// follows the same missing-means-ask rule.
	const canEdit = task.can_edit !== false;
	const canDelete = task.can_delete !== false;

	const handleChangeStatus = () => {
		if (onChangeStatus) {
			onChangeStatus(task);
			return;
		}
		findStatusTrigger(triggerRef.current)?.click();
	};

	// Archive and restore with Undo (the wave 3 Compact behaviour, shared):
	// remember the menu button before the mutation takes this row or card
	// out of its list, and land focus on the neighbour if it goes away.
	const handleArchiveToggle = async () => {
		if (onArchiveToggle) {
			await onArchiveToggle(task);
			return;
		}
		// A ref, set synchronously: a quick double click can land before the
		// re-render that shows the pending state.
		if (archivingRef.current || updateTask.isPending) return;
		archivingRef.current = true;
		const trigger = triggerRef.current;
		remember(trigger, '[data-task-id]');
		const wasArchived = isArchived;
		const stopWatching = restoreWhenRemoved(trigger, () => restore({ focusSelector: '.pandat69-kebab-btn' }));
		try {
			await updateTask.mutateAsync({ id: task.id, data: { archived: wasArchived ? 0 : 1 } });
			setOpen(false);
			if (trigger?.isConnected) {
				trigger.focus({ preventScroll: true });
			}
			toast(wasArchived ? sprintf(
				/* translators: %s: task name. */
				__( 'Unarchived “%s”.', 'pandatask' ),
				task.name
			) : sprintf(
				/* translators: %s: task name. */
				__( 'Archived “%s”.', 'pandatask' ),
				task.name
			), {
				onUndo: async () => {
					const armedFocus = document.activeElement;
					try {
						await updateTask.mutateAsync({ id: task.id, data: { archived: wasArchived ? 1 : 0 } });
						toast( sprintf(
							/* translators: %s: task name. */
							__( 'Restored “%s”.', 'pandatask' ),
							task.name
						) );
						focusElementWhenPresent(`[data-task-id="${task.id}"] .pandat69-compact-title, [data-task-id="${task.id}"] .pandat69-view-task-link, [data-task-id="${task.id}"] .pandat69-kanban-card-title-button`, { armedFocus });
					} catch { toast( sprintf(
						/* translators: %s: task name. */
						__( 'Couldn\'t undo “%s”: the task has changed since. Open it to change it back.', 'pandatask' ),
						task.name
					) ); }
				},
			});
		} catch {
			stopWatching();
			toast( __( 'Failed to save the task. Try again.', 'pandatask' ) );
			window.requestAnimationFrame(() => restore());
		} finally {
			archivingRef.current = false;
		}
	};

	const showEdit = canEdit && Boolean(onEdit);
	const showComplete = canEdit && !isDone && Boolean(onComplete);
	const showReopen = canEdit && isDone && Boolean(onReopen);
	// Change status and Archive have menu-owned fallbacks, so they need
	// an explicit opt-in from a surface that offers them; a handler
	// also counts. Without either, the item is omitted like any other
	// action the surface does not offer.
	const showChangeStatus = canEdit && (Boolean(onChangeStatus) || allowChangeStatus);
	const showAddSubtask = canEdit && !isArchived && Boolean(onAddSubtask);
	const showFollowUp = canEdit && isDone && Boolean(onFollowUp);
	const showAddToCalendar = Boolean(task.deadline) && Boolean(onAddToCalendar);
	const showMove = canEdit && Boolean(onMove);
	const showArchiveToggle = canEdit && (Boolean(onArchiveToggle) || allowArchive);
	const showDelete = canEdit && canDelete && Boolean(onDelete);

	const hasAnyItem = showEdit || showComplete || showReopen || showChangeStatus || showAddSubtask
		|| showFollowUp || showAddToCalendar || showMove || showArchiveToggle || showDelete;
	if (!hasAnyItem) {
		return null;
	}

	return (
		<Menu
			label={__( 'Task actions', 'pandatask' )}
			align="end"
			open={open}
			onOpenChange={setOpen}
			trigger={(
				<button
					type="button"
					ref={triggerRef}
					className="pandat69-kebab-btn"
					aria-label={sprintf(
						/* translators: %s: task name. */
						__( 'Task actions for %s', 'pandatask' ),
						task.name
					)}
					title={__( 'Task actions', 'pandatask' )}
					onClick={(event) => { event.stopPropagation(); }}
					onPointerDown={stopPointerDown ? (event) => { event.stopPropagation(); } : undefined}
				>
					<Icon name="more" />
				</button>
			)}
		>
			{showEdit && <MenuItem icon="pencil" onClick={() => onEdit(task)}>{__( 'Edit', 'pandatask' )}</MenuItem>}
			{showComplete && <MenuItem icon="check" onClick={() => onComplete(task)}>{__( 'Complete', 'pandatask' )}</MenuItem>}
			{showReopen && <MenuItem icon="undo" onClick={() => onReopen(task)}>{__( 'Reopen', 'pandatask' )}</MenuItem>}
			{showChangeStatus && <MenuItem icon="circle-dot" onClick={handleChangeStatus}>{__( 'Change status…', 'pandatask' )}</MenuItem>}
			{showAddSubtask && <MenuItem icon="list-plus" onClick={() => onAddSubtask(task)}>{__( 'Add subtask', 'pandatask' )}</MenuItem>}
			{showFollowUp && <MenuItem icon="redo" onClick={() => onFollowUp(task)}>{__( 'Follow up', 'pandatask' )}</MenuItem>}
			{showAddToCalendar && <MenuItem icon="calendar-plus" onClick={() => onAddToCalendar(task)}>{__( 'Add to calendar', 'pandatask' )}</MenuItem>}
			{showMove && <MenuItem icon="arrow-right" onClick={() => onMove(task)}>{__( 'Move to another board', 'pandatask' )}</MenuItem>}
			{showArchiveToggle && (
				<MenuItem
					icon={isArchived ? 'undo' : 'archive'}
					closeOnSelect={false}
					onClick={() => { void handleArchiveToggle(); }}
					aria-disabled={updateTask.isPending || undefined}
				>
					{isArchived ? __( 'Restore', 'pandatask' ) : __( 'Archive', 'pandatask' )}
				</MenuItem>
			)}
			{showDelete && <MenuDivider />}
			{showDelete && <MenuItem icon="trash" danger onClick={() => onDelete(task)}>{__( 'Delete', 'pandatask' )}</MenuItem>}
		</Menu>
	);
};

export default TaskActionsMenu;
