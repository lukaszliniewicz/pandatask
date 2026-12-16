import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClientProvider } from '@tanstack/react-query';
import { AppearanceProvider } from '../../src/appearance/AppearanceContext';
import { CompletionProvider } from '../../src/context/CompletionContext';
import { ToastProvider } from '../../src/components/ui';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { createPandataskQueryClient } from '../../src/query/createQueryClient';
import TaskDetailHeader from '../../src/components/task-detail/TaskDetailHeader';
import TaskMoveDialog from '../../src/components/TaskMoveDialog';
import '../../assets/scss/main.scss';

// Fixture API shapes mirror API_REFERENCE.md: writable boards carry
// { id, name, display_name, kind } sorted personal first, then groups by
// display name, then others; move plans carry can_move, incompatibilities
// keyed by field with code, message and severity, and a plain-words
// reason when the destination refuses the member.
const viewer = new URLSearchParams(window.location.search).get('viewer') || 'member';
const isAdministrator = viewer === 'admin';
const copy = (value) => JSON.parse(JSON.stringify(value));

const mineBoards = [
	{ id: 'user_1', name: 'My Tasks', display_name: 'My Tasks', kind: 'personal' },
	{ id: 'group_10', name: 'Developers', display_name: 'Developers', kind: 'group' },
	{ id: 'group_18', name: 'Events', display_name: 'Events', kind: 'group' },
	{ id: 'group_12', name: 'Example Group', display_name: 'Example Group', kind: 'group' },
];
// ?boards=many gives a member thirty group boards, as on production.
if (new URLSearchParams(window.location.search).get('boards') === 'many') {
	for (let number = 1; number <= 30; number += 1) {
		const label = `Working group ${String(number).padStart(2, '0')}`;
		mineBoards.push({ id: `group_${200 + number}`, name: label, display_name: label, kind: 'group' });
	}
}
const allBoards = [
	mineBoards[0],
	mineBoards[1],
	mineBoards[2],
	{ id: 'group_99', name: 'Gamma Group', display_name: 'Gamma Group', kind: 'group' },
	mineBoards[3],
	{ id: 'user_8', name: "Eight User's tasks", display_name: "Eight User's tasks", kind: 'personal' },
	{ id: 'project_x', name: 'Project X', display_name: 'Project X', kind: 'other' },
];

const task = {
	id: 42,
	name: 'Prepare the community newsletter',
	board_name: 'group_10',
	status: 'in-progress',
	project_name: 'Communications',
};

const preserved = [
	'task_id',
	'history',
	'comments',
	'attachments',
	'work',
	'capture_provenance',
	'follow_up_lineage',
];

const subtaskEntry = (severity) => ({
	reason: 'has_descendants',
	code: 'has_descendants',
	message:
		'This task has subtasks. Move or detach the subtasks first, then move this task.',
	severity,
	task_ids: [101],
	action: 'move_or_detach_subtasks_first',
});

const projectEntry = (severity) => ({
	reason: 'not_on_destination',
	code: 'not_on_destination',
	message:
		severity === 'note'
			? 'The project this task belongs to is not on the destination board, so it will be removed when the task moves.'
			: 'The project this task belongs to is not on the destination board. Clear values that do not exist on the destination, or choose a different destination board.',
	severity,
	value: 3,
});

const planFor = (destinationBoard, mode) => {
	if (destinationBoard === 'group_99') {
		return {
			can_move: false,
			noop: false,
			source_board: 'group_10',
			destination_board: destinationBoard,
			mode,
			reason:
				'You are not a member of this group, so you cannot move tasks to its board.',
			incompatibilities: {},
			preserved: [...preserved],
			update: {},
		};
	}
	const incompatibilities = {};
	if (destinationBoard === 'group_12') {
		incompatibilities.subtasks = subtaskEntry('blocker');
	}
	if (destinationBoard === 'group_10' || destinationBoard === 'group_12') {
		incompatibilities.project_id =
			mode === 'reset_incompatible' ? projectEntry('note') : projectEntry('blocker');
	}
	const canMove = !Object.values(incompatibilities).some(
		(entry) => entry.severity === 'blocker'
	);
	return {
		can_move: canMove,
		noop: false,
		source_board: 'group_10',
		destination_board: destinationBoard,
		mode,
		incompatibilities,
		preserved: [...preserved],
		update: { board_name: destinationBoard },
	};
};

let requests = [];
let moveConflictReturned = false;

const apiClient = {
	get: async (path, config = {}) => {
		const params = config.params || {};
		requests.push({ method: 'GET', path, params: copy(params) });
		if (path === 'meta') {
			return copy({
				plugin_version: 'fixture',
				today: '2026-12-12',
				now: '2026-12-12T12:00:00+00:00',
				timezone: 'Europe/London',
				is_administrator: isAdministrator,
				capabilities: {},
				limits: {},
			});
		}
		if (path === 'users/me/boards') {
			let boards = params.scope === 'all' ? [...allBoards] : [...mineBoards];
			if (params.search) {
				const needle = String(params.search).toLowerCase();
				boards = boards.filter((board) =>
					board.display_name.toLowerCase().includes(needle)
				);
			}
			if (params.limit) {
				boards = boards.slice(0, Number(params.limit));
			}
			return { boards: copy(boards) };
		}
		throw new Error(`Unexpected GET ${path}`);
	},
	post: async (path, body) => {
		requests.push({ method: 'POST', path, body: copy(body) });
		if (path === 'tasks/42/move-preview') {
			return { plan: planFor(body.destination_board, body.mode || 'strict') };
		}
		if (path === 'tasks/42/move') {
			if (body.destination_board === 'user_1' && !moveConflictReturned) {
				// Simulate the board changing between preview and move: the
				// server answers 409 pandatask_move_incompatible with its plan
				// in the error data, as API_REFERENCE.md describes.
				moveConflictReturned = true;
				const plan = planFor(body.destination_board, body.mode || 'strict');
				plan.can_move = false;
				plan.incompatibilities = { subtasks: subtaskEntry('blocker') };
				throw Object.assign(
					new Error(
						'The task has board-scoped values that are incompatible with the destination. Review the move preview or use reset_incompatible.'
					),
					{
						status: 409,
						code: 'pandatask_move_incompatible',
						details: { status: 409, plan },
					}
				);
			}
			return {
				plan: planFor(body.destination_board, body.mode || 'strict'),
				task: { ...task, board_name: body.destination_board },
			};
		}
		throw new Error(`Unexpected POST ${path}`);
	},
};

window.moveFixture = {
	requests: () => copy(requests),
};

const queryClient = createPandataskQueryClient();
const config = {
	apiClient,
	currentUser: { id: 1, name: 'Luke' },
	boardName: 'group_10',
	text: {},
	features: {},
};

const boardLabel = (boardId) =>
	[...mineBoards, ...allBoards].find((board) => board.id === boardId)?.display_name ||
	boardId;

const Fixture = () => {
	const [owner, setOwner] = useState(null);
	const [isMoveOpen, setIsMoveOpen] = useState(false);
	const [movedMessage, setMovedMessage] = useState('');

	return (
		<div ref={setOwner}>
			<AppearanceProvider owner={owner}>
				<QueryClientProvider client={queryClient}>
					<ConfigProvider config={config}>
						<ToastProvider><CompletionProvider>
							<main className="pandat69-container" style={{ padding: 24 }}>
								<h1>Task move dialog fixture</h1>
								<TaskDetailHeader
									task={task}
									contextInModalHeader
									onMove={() => setIsMoveOpen(true)}
								/>
								{movedMessage && <p role="status">{movedMessage}</p>}
								<TaskMoveDialog
									task={task}
									isOpen={isMoveOpen}
									onClose={() => setIsMoveOpen(false)}
									onMoved={(movedTask) =>
										setMovedMessage(`Task moved to ${boardLabel(movedTask.board_name)}.`)
									}
								/>
							</main>
						</CompletionProvider></ToastProvider>
					</ConfigProvider>
				</QueryClientProvider>
			</AppearanceProvider>
		</div>
	);
};

createRoot(document.getElementById('root')).render(<Fixture />);
