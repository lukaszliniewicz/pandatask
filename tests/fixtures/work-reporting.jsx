import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import WorkLogView from '../../src/components/WorkLogView';
import GroupWorkLogsView from '../../src/components/GroupWorkLogsView';
import ReportView from '../../src/components/ReportView';
import { toLocalIsoDate } from '../../src/workLogUiModel.mjs';
import '../../assets/scss/main.scss';

const boards = [
	{ id: 'group_42', name: 'Example Group' },
	{ id: 'group_30', name: 'BEYOND.' },
];
const types = [
	{ key: 'development', label: 'Development', is_active: true },
	{ key: 'administration', label: 'Administration', is_active: true },
	{ key: 'correspondence', label: 'Email / messages', is_active: true },
];
const date = (daysAgo) => {
	const day = new Date();
	day.setDate(day.getDate() - daysAgo);
	return toLocalIsoDate(day);
};
const taskNames = { 42: 'Task 42', 43: 'Task 43', 44: 'Task 44' };
const allocation = (board, category, seconds, task = 42) => ({
	board_name_snapshot: board,
	category_id_snapshot: category,
	category_name_snapshot: category === 101 ? 'Website' : 'Correspondence',
	task_id_snapshot: task,
	task_name_snapshot: taskNames[task] || `Task ${task}`,
	project_id_snapshot: board === 'group_42' ? 500 : 501,
	project_name_snapshot: 'Autumn programme',
	seconds,
});
let entries = [
	{
		id: 1,
		title: 'Split operations',
		activity_type: 'development',
		capacity: 'paid',
		work_date: date(0),
		duration_seconds: 5400,
		kind: 'manual',
		notes: 'One entry split between two groups.',
		allocations: [
			allocation('group_42', 101, 1800),
			allocation('group_30', 202, 3600, 43),
		],
	},
	{
		id: 2,
		title: 'Unallocated correspondence',
		activity_type: 'correspondence',
		capacity: null,
		work_date: date(1),
		duration_seconds: 600,
		kind: 'manual',
		notes: '=Spreadsheet-safe note',
		allocations: [],
	},
	{
		id: 3,
		title: 'Partial allocation',
		activity_type: 'administration',
		capacity: 'volunteer',
		work_date: date(2),
		duration_seconds: 3600,
		kind: 'manual',
		notes: 'A useful unallocated remainder.',
		allocations: [allocation('group_30', 202, 900, 44)],
	},
	{
		id: 4,
		title: 'Other task time',
		activity_type: null,
		capacity: null,
		work_date: date(1),
		duration_seconds: 1200,
		kind: 'residual',
		allocations: [allocation('group_42', 101, 1200)],
	},
	...Array.from({ length: 44 }, (_, i) => ({
		id: i + 5,
		title: `Recorded work ${String(i + 1).padStart(2, '0')}`,
		activity_type: i % 2 ? 'development' : 'administration',
		capacity: 'paid',
		work_date: date(i % 10),
		duration_seconds: (i + 1) * 60,
		kind: 'manual',
		notes: 'Synthetic work entry',
		allocations: [allocation('group_42', 101, (i + 1) * 60)],
	})),
];
const queryClient = new QueryClient({
	defaultOptions: {
		queries: { retry: false, staleTime: 0 },
		mutations: { retry: false },
	},
});
let revoked = false;
let failed = false;
let sharedIds = [42];
const fixtureMode = new URLSearchParams(window.location.search).get('mode') || 'personal';
const workSuggestions = [
	{
		provider_key: 'calendar',
		external_key: 'evt-example-group',
		title: 'Example Group meeting',
		provider_label: 'Calendar',
		work_date: date(0),
		duration_seconds: 3600,
		reason: 'Calendar event without logged work',
		notes: 'Monthly example call',
		allocations: [],
	},
	{
		provider_key: 'calendar',
		external_key: 'evt-website',
		title: 'Website planning call',
		provider_label: 'Calendar',
		work_date: date(1),
		duration_seconds: 1800,
		reason: 'Calendar event without logged work',
		notes: 'Planning the autumn programme pages',
		allocations: [],
	},
];
const inRange = (row, p) =>
	(!p.start_date || row.work_date >= p.start_date) &&
	(!p.end_date || row.work_date <= p.end_date);
const aggregate = (p) => {
	const windowRows = entries.filter((row) => inRange(row, p));
	const slice = p.board_name || p.project_id || p.category_id;
	const allocMatches = (a) =>
		(!p.board_name || a.board_name_snapshot === p.board_name) &&
		(!p.project_id || a.project_id_snapshot === Number(p.project_id)) &&
		(!p.category_id || a.category_id_snapshot === Number(p.category_id));
	const selected = windowRows
		.filter(
			(row) =>
				(!p.search ||
					`${row.title} ${row.notes || ''}`
						.toLowerCase()
						.includes(p.search.toLowerCase())) &&
				(!p.activity_type || row.activity_type === p.activity_type) &&
				(!p.capacity ||
					(p.capacity === 'unspecified'
						? !row.capacity
						: row.capacity === p.capacity)) &&
				(!p.kind ||
					(p.kind === 'entry'
						? row.kind !== 'residual'
						: row.kind === 'residual')) &&
				(!slice || row.allocations.some(allocMatches)),
		)
		.map((row) => ({
			...row,
			reported_seconds: slice
				? row.allocations
						.filter(allocMatches)
						.reduce((n, a) => n + a.seconds, 0)
				: row.duration_seconds,
		}));
	const groups = {
		activity: new Map(),
		capacity: new Map(),
		board: new Map(),
		category: new Map(),
		project: new Map(),
		task: new Map(),
		daily: new Map(),
	};
	const add = (dimension, id, name, seconds, extra = {}) => {
		const key = `${id}:${extra.kind || ''}`;
		const current = groups[dimension].get(key) || {
			id,
			name,
			duration_seconds: 0,
			...extra,
		};
		current.duration_seconds += seconds;
		groups[dimension].set(key, current);
	};
	let allocated = 0,
		taskLinked = 0;
	for (const row of selected) {
		add(
			'activity',
			row.activity_type,
			row.activity_type,
			row.reported_seconds,
			{ activity_type: row.activity_type, kind: row.kind },
		);
		add('capacity', row.capacity, row.capacity, row.reported_seconds, {
			kind: row.kind,
		});
		const day = groups.daily.get(row.work_date) || {
			work_date: row.work_date,
			duration_seconds: 0,
			entry_count: 0,
		};
		day.duration_seconds += row.reported_seconds;
		day.entry_count++;
		groups.daily.set(row.work_date, day);
		for (const a of row.allocations.filter(allocMatches)) {
			allocated += a.seconds;
			if (a.task_id_snapshot) taskLinked += a.seconds;
			add('board', a.board_name_snapshot, a.board_name_snapshot, a.seconds);
			add(
				'category',
				a.category_id_snapshot,
				a.category_name_snapshot,
				a.seconds,
			);
			add('project', a.project_id_snapshot, a.project_name_snapshot, a.seconds);
			add('task', a.task_id_snapshot, a.task_name_snapshot, a.seconds);
		}
	}
	const total = selected.reduce((n, e) => n + e.reported_seconds, 0);
	const report = {
		scope: 'personal',
		start_date: p.start_date || date(29),
		end_date: p.end_date || date(0),
		total_seconds: total,
		entry_count: selected.length,
		active_days: groups.daily.size,
		allocated_seconds: allocated,
		task_linked_seconds: taskLinked,
		board_only_seconds: allocated - taskLinked,
		unallocated_seconds: Math.max(0, total - allocated),
		residual_seconds: selected
			.filter((e) => e.kind === 'residual')
			.reduce((n, e) => n + e.reported_seconds, 0),
		duration_basis: slice ? 'allocation' : 'entry',
		daily_breakdown: Array.from(groups.daily.values()),
		filter_options: {
			boards: boards
				.filter((b) =>
					windowRows.some((e) =>
						e.allocations.some((a) => a.board_name_snapshot === b.id),
					),
				)
				.map((b) => ({ id: b.id, name: b.id })),
			categories: [
				{ id: 101, name: 'Website', board_names: ['group_42'] },
				{ id: 202, name: 'Correspondence', board_names: ['group_30'] },
			],
			projects: [
				{ id: 500, name: 'Autumn programme', board_names: ['group_42'] },
				{ id: 501, name: 'Autumn programme', board_names: ['group_30'] },
			].filter((project) =>
				windowRows.some((row) =>
					row.allocations.some((a) => a.project_id_snapshot === project.id),
				),
			),
		},
	};
	for (const dimension of [
		'activity',
		'capacity',
		'board',
		'category',
		'project',
		'task',
	])
		report[`${dimension}_breakdown`] = Array.from(groups[dimension].values());
	const field = p.sort_by || 'work_date',
		direction = p.order === 'asc' ? 1 : -1;
	selected.sort((a, b) => {
		const value =
			field === 'duration_seconds'
				? a.reported_seconds - b.reported_seconds
				: String(a[field] || '').localeCompare(String(b[field] || ''));
		return (value || a.id - b.id) * direction;
	});
	return { selected, report };
};
const apiClient = {
	get: async (route, { params = {} } = {}) => {
		if (failed) {
			failed = false;
			throw new Error('Synthetic request failed');
		}
		if (route.startsWith('groups/') && revoked)
			throw new Error('This work log is no longer shared with the group.');
		if (route === 'work/activity-types') return { activity_types: types };
		if (route === 'users/me/boards') return { boards };
		if (route === 'users/me/work-log-sharing')
			return {
				shared_group_ids: sharedIds,
				groups: [
					{ id: 42, name: 'Example Group', enabled: true },
					{ id: 30, name: 'BEYOND.', enabled: false },
				],
			};
		if (route === 'users/me/work-suggestions') {
			const query = String(params.search || '').toLowerCase();
			return {
				suggestions: workSuggestions.filter(
					(s) =>
						!query ||
						`${s.title} ${s.notes || ''} ${s.reason || ''}`
							.toLowerCase()
							.includes(query),
				),
			};
		}
		if (route === 'groups/42/work-logs') {
			const groupOff = fixtureMode === 'group-off-admin' || fixtureMode === 'group-off-member';
			const viewerCanManage = fixtureMode === 'group-off-admin';
			const memberMessage = 'This group has not turned them on.';
			const adminMessage =
				"Turn them on in this group's work log settings.";
			return {
				group: { id: 42, name: 'Example Group' },
				presenters: groupOff
					? []
					: [
							{
								id: 8,
								name: 'Alex Taylor',
								total_seconds: aggregate(params).report.total_seconds,
							},
							{
								id: 9,
								name: 'Morgan Reed',
								total_seconds: aggregate(params).report.total_seconds,
							},
						],
				work_logs: groupOff
					? {
							enabled: false,
							site_enabled: true,
							group_enabled: false,
							reason: 'group_disabled',
							viewer_can_manage: viewerCanManage,
							admin_url: viewerCanManage
								? 'https://example.test/groups/example-group/admin/work-log-settings'
								: null,
							message: viewerCanManage ? adminMessage : memberMessage,
							member_message: memberMessage,
							admin_message: adminMessage,
						}
					: {
							enabled: true,
							site_enabled: true,
							group_enabled: true,
							reason: null,
							viewer_can_manage: true,
							admin_url: 'https://example.test/groups/example-group/admin/work-log-settings',
							message: null,
							member_message: null,
							admin_message: null,
						},
			};
		}
		if (route === 'users/me/work-report') return aggregate(params).report;
		if (/^groups\/42\/work-logs\/\d+\/report$/.test(route))
			return {
				owner: { id: 8, name: 'Alex Taylor' },
				group: { id: 42, name: 'Example Group' },
				activity_types: types,
				report: aggregate(params).report,
			};
		if (
			route === 'users/me/work-entries' ||
			/^groups\/42\/work-logs\/\d+$/.test(route)
		) {
			const { selected } = aggregate(params);
			const offset = Number(params.offset || 0),
				limit = Number(params.limit || 200),
				page = selected.slice(offset, offset + limit);
			const more = offset + limit < selected.length;
			return {
				entries: page,
				pagination: {
					has_more: more,
					next_offset: more ? offset + limit : null,
				},
			};
		}
		if (route === 'boards/user_8/report') {
			const period =
				params instanceof URLSearchParams
					? params.get('period')
					: params.period;
			if (period === 'last_month')
				return {
					tasks_added: [
						{
							id: 11,
							name: 'Draft the autumn newsletter',
							created_at: '2026-11-03',
						},
					],
					tasks_completed: [
						{
							id: 12,
							name: 'Book the village hall',
							completed_at: '2026-11-20',
						},
					],
					missed_deadlines: [],
					tasks_per_person: [
						{ id: 8, display_name: 'Alex Taylor', task_count: 3 },
					],
				};
			return {
				tasks_added: [],
				tasks_completed: [],
				missed_deadlines: [],
				tasks_per_person: [],
			};
		}
		throw new Error(`Unexpected fixture route: ${route}`);
	},
	put: async (route, data) => {
		if (route !== 'users/me/work-log-sharing')
			throw new Error('Unexpected write');
		sharedIds = data.group_ids;
		return { shared_group_ids: sharedIds };
	},
	delete: async (route) => {
		entries = entries.filter((e) => route !== `work-entries/${e.id}`);
		return { deleted: true };
	},
};
const Fixture = () => {
	const mode = fixtureMode;
	const [status, setStatus] = useState(
		'Synthetic UI acceptance. No live data.',
	);
	const config = {
		currentUser: { id: mode.startsWith('group') ? 9 : 8 },
		boardName: 'user_8',
		apiClient,
	};
	return (
		<QueryClientProvider client={queryClient}>
			<ConfigProvider config={config}>
				<main
					className="pandat69-root"
					style={{
						maxWidth: 1180,
						margin: 'auto',
						padding: 20,
						background: 'var(--pandatask-color-canvas)',
						color: 'var(--pandatask-color-text)',
					}}
				>
					<p role="status">{status}</p>
					<button
						type="button"
						onClick={() => {
							revoked = !revoked;
							queryClient.invalidateQueries();
							setStatus(revoked ? 'Sharing withdrawn' : 'Sharing restored');
						}}
					>
						Toggle sharing access
					</button>
					<button
						type="button"
						onClick={() => {
							failed = true;
							queryClient.invalidateQueries();
						}}
					>
						Fail next request
					</button>
					{mode.startsWith('group') ? (
						<GroupWorkLogsView groupId={42} />
					) : mode === 'reports' ? (
						<ReportView
							onLogWork={() => setStatus('Log work action')}
							onManageWorkTypes={() => setStatus('Manage work types action')}
						/>
					) : (
						<WorkLogView
							onLogWork={({ entry } = {}) =>
								setStatus(entry ? `Edit entry ${entry.id}` : 'Log work action')
							}
							onManageWorkTypes={() => setStatus('Manage work types action')}
						/>
					)}
				</main>
			</ConfigProvider>
		</QueryClientProvider>
	);
};
createRoot(document.getElementById('root')).render(<Fixture />);
