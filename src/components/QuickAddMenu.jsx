import React from 'react';
import Icon from './Icon';
import { Menu, MenuItem } from './ui';
import { __ } from '@wordpress/i18n';

const QuickAddMenu = ({ workLogEnabled, onAddTask, onAddNote, onAddProject, onLogWork }) => {
	const items = [
		{ label: __( 'Create task', 'pandatask' ), hint: __( 'Create something to do', 'pandatask' ), icon: 'list-plus', action: onAddTask },
		{ label: __( 'Create note', 'pandatask' ), hint: __( 'Keep an idea or source', 'pandatask' ), icon: 'file', action: onAddNote },
		{ label: __( 'Create project', 'pandatask' ), hint: __( 'Give related work a home', 'pandatask' ), icon: 'folder', action: onAddProject },
		...(workLogEnabled ? [{ label: __( 'Log work', 'pandatask' ), hint: __( 'Record something you did', 'pandatask' ), icon: 'clock', action: onLogWork }] : []),
	];

	return (
		<div className="pandat69-quick-add">
			<Menu
				label={__( 'New', 'pandatask' )}
				trigger={(
					<button
						type="button"
						className="pandat69-header-new pandat69-add-task-btn pandat69-quick-add-trigger"
					>
						<Icon name="plus" />
						<span>{__( 'New', 'pandatask' )}</span>
					</button>
				)}
			>
				{items.map((item) => (
					<MenuItem key={item.label} icon={item.icon} hint={item.hint} onClick={item.action}>
						{item.label}
					</MenuItem>
				))}
			</Menu>
		</div>
	);
};

export default QuickAddMenu;
