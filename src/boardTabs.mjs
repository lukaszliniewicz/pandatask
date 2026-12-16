import { __ } from '@wordpress/i18n';

const BOARD_TABS = Object.freeze( [
	{ id: 'tasks', label: __( 'All tasks', 'pandatask' ), icon: 'list-todo' },
	{ id: 'projects', label: __( 'Projects', 'pandatask' ), icon: 'folder' },
	{ id: 'notes', label: __( 'Notes', 'pandatask' ), icon: 'file' },
	{ id: 'overview', label: __( 'Overview', 'pandatask' ), icon: 'bar-chart' },
	{ id: 'archive', label: __( 'Archive', 'pandatask' ), icon: 'archive' },
	{
		id: 'inbox',
		label: __( 'Inbox', 'pandatask' ),
		icon: 'inbox',
		userBoardOnly: true,
	},
	{
		id: 'work',
		label: __( 'Work log', 'pandatask' ),
		icon: 'history',
		userBoardOnly: true,
	},
	{
		id: 'report',
		label: __( 'Task report', 'pandatask' ),
		icon: 'bar-chart',
	},
] );

export const getBoardTabs = ( isUserBoard = false, options = {} ) =>
	BOARD_TABS.filter(
		( tab ) =>
			( ! tab.userBoardOnly || isUserBoard ) &&
			( tab.id !== 'work' || options.workLogEnabled !== false )
	);

export const isBoardTabAvailable = (
	tabId,
	isUserBoard = false,
	options = {}
) => getBoardTabs( isUserBoard, options ).some( ( tab ) => tab.id === tabId );
