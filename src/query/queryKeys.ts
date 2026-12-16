import type { TaskFilters } from '../types/pandatask';

const root = [ 'pandatask' ] as const;

export const queryKeys = {
	root,
	tasks: {
		all: () => [ ...root, 'tasks' ] as const,
		board: ( boardName: string ) =>
			[ ...root, 'tasks', boardName ] as const,
		list: ( boardName: string, filters: TaskFilters ) =>
			[ ...root, 'tasks', boardName, filters ] as const,
	},
	task: ( taskId: number | string ) =>
		[ ...root, 'task', Number( taskId ) ] as const,
	taskHistory: ( taskId: number | string ) =>
		[ ...root, 'task-history', Number( taskId ) ] as const,
	taskWork: ( taskId: number | string ) =>
		[ ...root, 'task-work', Number( taskId ) ] as const,
	taskCompletionOpenWork: ( taskId: number | string ) =>
		[ ...root, 'task', Number( taskId ), 'completion-open-work' ] as const,
	taskFollowUps: ( taskId: number | string ) =>
		[ ...root, 'task-follow-ups', Number( taskId ) ] as const,
	inbox: {
		all: () => [ ...root, 'inbox' ] as const,
		list: (
			ownerUserId: number | string | null,
			filters: Record< string, unknown > = {}
		) =>
			[
				...root,
				'inbox',
				'list',
				ownerUserId ? Number( ownerUserId ) : 'me',
				filters,
			] as const,
		delegates: () => [ ...root, 'inbox', 'delegates' ] as const,
		shared: () => [ ...root, 'inbox', 'shared-with-me' ] as const,
	},
	work: {
		all: () => [ ...root, 'work' ] as const,
		entries: ( filters: Record< string, unknown > = {} ) =>
			[ ...root, 'work', 'entries', filters ] as const,
		suggestions: ( filters: Record< string, unknown > = {} ) =>
			[ ...root, 'work', 'suggestions', filters ] as const,
		report: ( filters: Record< string, unknown > = {} ) =>
			[ ...root, 'work', 'report', filters ] as const,
		boardReport: (
			boardName: string,
			filters: Record< string, unknown > = {}
		) => [ ...root, 'work', 'board-report', boardName, filters ] as const,
		activityTypes: () => [ ...root, 'work', 'activity-types' ] as const,
		areas: () => [ ...root, 'work', 'areas' ] as const,
		sharing: () => [ ...root, 'work', 'sharing' ] as const,
		groupPresenters: (
			groupId: number | string,
			filters: Record< string, unknown > = {}
		) =>
			[
				...root,
				'work',
				'group-presenters',
				Number( groupId ),
				filters,
			] as const,
		groupLog: (
			groupId: number | string,
			userId: number | string,
			filters: Record< string, unknown > = {}
		) =>
			[
				...root,
				'work',
				'group-log',
				Number( groupId ),
				Number( userId ),
				filters,
			] as const,
		groupReport: (
			groupId: number | string,
			userId: number | string,
			filters: Record< string, unknown > = {}
		) =>
			[
				...root,
				'work',
				'group-report',
				Number( groupId ),
				Number( userId ),
				filters,
			] as const,
	},
	categories: ( boardName: string ) =>
		[ ...root, 'categories', boardName ] as const,
	statuses: ( boardName: string ) =>
		[ ...root, 'statuses', boardName ] as const,
	projects: {
		all: () => [ ...root, 'projects' ] as const,
		board: ( boardName: string ) =>
			[ ...root, 'projects', boardName ] as const,
		list: ( boardName: string, privateOnly: boolean ) =>
			[ ...root, 'projects', boardName, { privateOnly } ] as const,
		workspace: ( projectId: number | string ) =>
			[ ...root, 'projects', 'workspace', Number( projectId ) ] as const,
		flowLayout: ( projectId: number | string ) =>
			[
				...root,
				'projects',
				'flow-layout',
				Number( projectId ),
			] as const,
		flowDraft: ( projectId: number | string, actorId: number | string ) =>
			[
				...root,
				'flow-draft',
				Number( actorId ),
				Number( projectId ),
			] as const,
		references: ( projectId: number | string ) =>
			[ ...root, 'projects', 'references', Number( projectId ) ] as const,
	},
	visibleTasks: ( search: string ) =>
		[ ...root, 'visible-tasks', search ] as const,
	users: (
		boardName: string,
		search: string,
		includeUserIds: readonly number[]
	) =>
		[
			...root,
			'users',
			boardName,
			search,
			Array.from( includeUserIds ).sort(
				( left, right ) => left - right
			),
		] as const,
	reports: {
		board: ( boardName: string ) =>
			[ ...root, 'reports', boardName ] as const,
		detail: ( boardName: string, filters: Record< string, unknown > ) =>
			[ ...root, 'reports', boardName, filters ] as const,
	},
	userBoards: (
		userId: number | string,
		params: {
			search?: string;
			scope?: string;
			limit?: number | null;
		} = {}
	) =>
		[
			...root,
			'user-boards',
			Number( userId ),
			{
				search: params.search ?? '',
				scope: params.scope ?? 'mine',
				limit: params.limit ?? null,
			},
		] as const,
};
