import { __ } from '@wordpress/i18n';
import {
	isPriorityLevelName,
	priorityLevelName,
	priorityValueForLevel,
} from './priorityModel.mjs';

const toIntegerIds = ( values = [] ) =>
	values.map( ( id ) => Number.parseInt( id, 10 ) );

const hasTaskDate = ( task ) =>
	[ task.start_date, task.deadline ].some(
		( value ) => value && value !== '0000-00-00'
	);

export const getDatedPredecessorIds = ( {
	tasks = [],
	currentTaskId = null,
	projectId = null,
	scope = 'board',
} ) =>
	tasks
		.filter(
			( task ) =>
				Number( task.archived ) !== 1 &&
				task.status !== 'done' &&
				Number( task.id ) !== Number( currentTaskId ) &&
				hasTaskDate( task ) &&
				( scope !== 'project' ||
					( projectId &&
						Number( task.project_id ) === Number( projectId ) ) )
		)
		.map( ( task ) => Number.parseInt( task.id, 10 ) )
		.filter( Number.isFinite );

export const createTaskFormDefaults = ( {
	task = null,
	defaultTaskType = 'task',
	defaultValues = {},
	boardName = '',
	currentUser = null,
} ) => {
	const isUserBoard = boardName.startsWith( 'user_' );
	let assignedPeople = [];

	if ( task?.assigned_user_ids ) {
		assignedPeople = toIntegerIds( task.assigned_user_ids );
	} else if ( defaultValues.assigned_persons ) {
		assignedPeople = defaultValues.assigned_persons;
	} else if ( isUserBoard && ! task && currentUser?.id ) {
		assignedPeople = [ Number.parseInt( currentUser.id, 10 ) ];
	}

	return {
		name: task?.name || '',
		description: task?.description || defaultValues.description || '',
		status: task?.status || 'pending',
		priority: task?.priority || defaultValues.priority || 5,
		priority_level: isPriorityLevelName( defaultValues.priority_level )
			? defaultValues.priority_level
			: priorityLevelName( defaultValues.priority ?? task?.priority ),
		estimated_effort_hours:
			task?.estimated_effort_seconds !== null &&
			task?.estimated_effort_seconds !== undefined
				? Number( task.estimated_effort_seconds ) / 3600
				: '',
		schedule_mode: task?.deadline_days_after_start ? 'dynamic' : 'fixed',
		start_date: task?.start_date || '',
		deadline: task?.deadline || '',
		deadline_days_after_start: task?.deadline_days_after_start || '',
		project_id: task?.project_id || defaultValues.project_id || '',
		category_id: task?.category_id || '',
		assigned_persons: assignedPeople,
		supervisor_persons: toIntegerIds( task?.supervisor_user_ids ),
		predecessors: toIntegerIds( task?.predecessor_ids ),
		task_type: task?.task_type || defaultTaskType,
		bug_url: task?.bug_url || defaultValues.bug_url || '',
		notify_deadline: Number( task?.notify_deadline ) === 1,
		notify_days_before: task?.notify_days_before || 3,
		parent_task_id:
			task?.parent_task_id || defaultValues.parent_task_id || '',
		recurrence_scope: 'this',
		is_recurring: Number( task?.is_recurring ) === 1,
		recurrence_frequency: task?.recurrence_frequency || 'weekly',
		recurrence_interval: task?.recurrence_interval || 1,
		recurrence_days: task?.recurrence_days
			? task.recurrence_days.split( ',' )
			: [],
		recurrence_weekday:
			task?.recurrence_frequency === 'monthly_weekday'
				? task?.recurrence_days || '1'
				: '1',
		recurrence_month_week: task?.recurrence_month_week || 'first',
		recurrence_ends_on: task?.recurrence_ends_on || '',
		attachment: {
			type: task?.attachment_type || '',
			url: task?.attachment_url || '',
			id: task?.attachment_post_id || '',
			filename: task?.attachment_filename || '',
			publicSourceRetained: Boolean(
				task?.attachment_public_source_retained
			),
		},
		target_board:
			task?.board_name || defaultValues.target_board || boardName,
	};
};

export const buildTaskPayload = (
	data,
	{
		boardName,
		isUserBoard,
		isEdit,
		task = null,
		changeComment = '',
		expectedUpdatedAt = null,
	}
) => {
	const payload = { ...data };
	payload.estimated_effort_seconds =
		data.estimated_effort_hours === '' ||
		data.estimated_effort_hours === null ||
		data.estimated_effort_hours === undefined
			? null
			: Math.round(
					Math.max( 0, Number( data.estimated_effort_hours ) || 0 ) *
						3600
				);
	delete payload.estimated_effort_hours;
	// Priority is chosen by named level (D4). Picking the level the task
	// already has leaves its stored number untouched; any other level (and
	// every new task) writes that level's representative value.
	if ( isPriorityLevelName( data.priority_level ) ) {
		payload.priority =
			task && data.priority_level === priorityLevelName( task.priority )
				? Number( task.priority ) ||
					priorityValueForLevel( data.priority_level )
				: priorityValueForLevel( data.priority_level );
	}
	delete payload.priority_level;
	payload.board_name =
		isUserBoard && data.target_board
			? data.target_board
			: task?.board_name || boardName;
	delete payload.target_board;

	if ( data.attachment ) {
		payload.attachment_type = data.attachment.type;
		payload.attachment_url = data.attachment.url;
		payload.attachment_post_id = data.attachment.id;
		payload.attachment_filename = data.attachment.filename;
		delete payload.attachment;
	}

	if ( data.schedule_mode === 'dynamic' ) {
		payload.deadline = '';
		if ( payload.predecessors?.length > 0 ) {
			payload.start_date = '';
			if ( payload.status === 'in-progress' && ! isEdit ) {
				payload.status = 'pending';
			}
		}
	} else {
		payload.deadline_days_after_start = '';
	}
	delete payload.schedule_mode;
	// Provisional dates are read-only server values and are never stored.
	delete payload.provisional_start_date;
	delete payload.provisional_deadline;

	payload.is_recurring = data.is_recurring ? 1 : 0;
	payload.notify_deadline = data.notify_deadline ? 1 : 0;
	if ( data.recurrence_frequency === 'monthly_weekday' ) {
		payload.recurrence_days = String( data.recurrence_weekday || '1' );
	} else if ( Array.isArray( data.recurrence_days ) ) {
		payload.recurrence_days = data.recurrence_days.join( ',' );
	}
	if ( data.recurrence_frequency !== 'monthly_weekday' ) {
		delete payload.recurrence_month_week;
	}
	delete payload.recurrence_weekday;
	if ( data.parent_task_id ) {
		payload.parent_task_id = Number.parseInt( data.parent_task_id, 10 );
	}
	for ( const field of [
		'deadline_days_after_start',
		'category_id',
		'parent_task_id',
		'attachment_post_id',
	] ) {
		if ( payload[ field ] === '' ) {
			payload[ field ] = null;
		}
	}
	if ( payload.project_id === '' ) {
		payload.project_id = 0;
	}
	if ( changeComment ) {
		payload.change_comment = changeComment;
	}

	if ( isEdit && expectedUpdatedAt ) {
		payload.expected_updated_at = expectedUpdatedAt;
	}

	if ( task?.recurrence_series_id ) {
		payload.recurrence_scope = data.recurrence_scope || 'this';
		if ( payload.recurrence_scope === 'this' ) {
			for ( const field of [
				'is_recurring',
				'recurrence_frequency',
				'recurrence_interval',
				'recurrence_days',
				'recurrence_ends_on',
				'recurrence_month_week',
				'recurrence_anchor_day',
			] ) {
				delete payload[ field ];
			}
		}
	} else {
		delete payload.recurrence_scope;
	}

	return payload;
};

export const requiresTaskChangeReason = ( task, data ) =>
	Boolean(
		task &&
		( task.status !== data.status ||
			( data.schedule_mode === 'fixed' &&
				( task.deadline || '' ) !== ( data.deadline || '' ) ) )
	);

export const taskConflictCurrentUpdatedAt = ( error ) => {
	const details =
		error?.details || error?.response?.data?.data || error?.data;
	const current = details?.current_updated_at;
	if ( typeof current !== 'string' || current === '' ) {
		return null;
	}
	const status = error?.status || error?.response?.status;
	if ( error?.code === 'pandatask_task_conflict' || status === 409 ) {
		return current;
	}
	return null;
};

// Would making proposedPredecessorId a task this task waits on close a
// waiting-on cycle? Follows each candidate's own waiting-on tasks
// (predecessor_ids, or the predecessor objects) until it either reaches
// the task or runs out, mirroring TaskGraph::wouldCreateCycle on the
// server with edges task -> its predecessors. The parent picker uses
// wouldCreateTaskCycle from utils.js instead, which walks parent links.
export const wouldCreatePredecessorCycle = (
	tasks,
	taskId,
	proposedPredecessorId
) => {
	const targetId = Number( taskId );
	const startId = Number( proposedPredecessorId );
	if ( ! targetId || ! startId ) {
		return false;
	}
	const predecessorsOf = new Map();
	for ( const task of tasks || [] ) {
		const ids = Array.isArray( task.predecessor_ids )
			? task.predecessor_ids
			: ( task.predecessors || [] ).map( ( predecessor ) =>
					typeof predecessor === 'object'
						? predecessor?.id
						: predecessor
				);
		predecessorsOf.set(
			Number( task.id ),
			ids
				.map( Number )
				.filter( ( id ) => Number.isFinite( id ) && id > 0 )
		);
	}
	const queue = [ startId ];
	const visited = new Set();
	while ( queue.length ) {
		const currentId = queue.pop();
		if ( currentId === targetId ) {
			return true;
		}
		if ( visited.has( currentId ) ) {
			continue;
		}
		visited.add( currentId );
		for ( const nextId of predecessorsOf.get( currentId ) || [] ) {
			queue.push( nextId );
		}
	}
	return false;
};

// Fixed-date order, as quick edit already checks it in the task detail:
// a deadline earlier than the start date is a field error, not a late
// server error. Returns true when valid so it drops into a react-hook-form
// validate rule, whose second argument is the whole form.
export const validateFixedDateOrder = ( startDate, deadline ) =>
	! startDate || ! deadline || deadline >= startDate
		? true
		: __(
				'The deadline cannot be earlier than the start date.',
				'pandatask'
			);

// "Repeat every" must be a whole number of at least 1. A cleared field
// arrives as NaN from valueAsNumber, and zero must not silently become
// every 1 unit on the server.
export const validateRecurrenceInterval = ( value ) =>
	Number.isInteger( value ) && value >= 1
		? true
		: __( 'Repeat every must be at least 1.', 'pandatask' );

// "Selected weekdays" needs at least one weekday ticked.
export const validateRecurrenceDays = ( value ) =>
	Array.isArray( value ) && value.length > 0
		? true
		: __( 'Select at least one weekday.', 'pandatask' );

export const validateRecurrenceEndsOn = ( startDate, endsOn ) =>
	! startDate || ! endsOn || endsOn >= startDate
		? true
		: __( 'Stop repeating cannot be before the start date.', 'pandatask' );

export const validationErrorTab = ( errors ) => {
	if ( errors.name || errors.task_type || errors.description ) {
		return 'general';
	}
	if (
		errors.deadline_days_after_start ||
		errors.start_date ||
		errors.deadline ||
		errors.recurrence_interval ||
		errors.recurrence_days ||
		errors.recurrence_ends_on
	) {
		return 'schedule';
	}
	return null;
};
