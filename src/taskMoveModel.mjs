import { __, sprintf } from '@wordpress/i18n';
import { cleanBoardLabel, memberErrorMessage } from './utils.js';

const OTHER_BOARDS_GROUP_VALUE = '__other_boards__';
const OTHER_BOARDS_LABEL = __( 'Other boards', 'pandatask' );

// The resolved display name only: a slug or a slug-like fallback label
// becomes a plain word, and no board at all stays empty.
export const getBoardLabel = ( board ) => {
	const label =
		cleanBoardLabel( board?.display_name ) ||
		cleanBoardLabel( board?.name );
	if ( label ) {
		return label;
	}
	return board?.id ? __( 'This board', 'pandatask' ) : '';
};

const toDestinationOption = ( board, group ) => ( {
	value: board.id,
	label: getBoardLabel( board ),
	board,
	group,
} );

// The server returns the member's boards in display order (personal board
// first, then groups by name). Other boards from the administrator
// scope=all search follow under a heading the member cannot pick.
export const buildDestinationOptions = (
	mineBoards = [],
	otherBoards = [],
	currentBoardId = ''
) => {
	const seen = new Set();
	const options = [];
	const addBoards = ( boards, group ) => {
		for ( const board of boards || [] ) {
			if (
				! board?.id ||
				board.id === currentBoardId ||
				seen.has( board.id )
			) {
				continue;
			}
			seen.add( board.id );
			options.push( toDestinationOption( board, group ) );
		}
	};

	addBoards( mineBoards, 'mine' );

	const otherOptions = [];
	for ( const board of otherBoards || [] ) {
		if (
			! board?.id ||
			board.id === currentBoardId ||
			seen.has( board.id )
		) {
			continue;
		}
		seen.add( board.id );
		otherOptions.push( toDestinationOption( board, 'other' ) );
	}
	if ( otherOptions.length > 0 ) {
		options.push( {
			value: OTHER_BOARDS_GROUP_VALUE,
			label: OTHER_BOARDS_LABEL,
			disabled: true,
			group: 'heading',
		} );
		options.push( ...otherOptions );
	}

	return options;
};

// Only the member-facing message and its severity may reach the screen:
// never the field key, the reason or the code.
export const getIncompatibilityList = ( plan ) => {
	if ( ! plan || typeof plan !== 'object' ) {
		return [];
	}
	return Object.values( plan.incompatibilities || {} )
		.map( ( detail ) => ( {
			severity: detail?.severity === 'note' ? 'note' : 'blocker',
			message: memberErrorMessage( detail, '' ),
		} ) )
		.filter( ( entry ) => entry.message );
};

// A blocked strict move answers HTTP 409 pandatask_move_incompatible with
// the plan in the error data (PandataskApiError.details).
export const getPlanFromError = ( error ) => {
	const plan =
		error?.details?.plan ||
		error?.details?.data?.plan ||
		error?.response?.data?.data?.plan ||
		null;
	return plan && typeof plan === 'object' ? plan : null;
};

export const getMoveDisabledReason = ( {
	destinationBoard = null,
	isMoving = false,
	plan = null,
	hasError = false,
} = {} ) => {
	if ( isMoving ) {
		return '';
	}
	if ( ! destinationBoard ) {
		return __( 'Choose a destination board.', 'pandatask' );
	}
	if ( plan?.can_move ) {
		return '';
	}
	if ( plan ) {
		return __( 'This task cannot move to that board yet.', 'pandatask' );
	}
	if ( hasError ) {
		return __(
			'Could not check this move. See the error above.',
			'pandatask'
		);
	}
	return __( 'Checking whether this task can move…', 'pandatask' );
};

// What a completed move changed besides the board, in plain words (I-01).
// A move resets values the destination does not have only in
// reset_incompatible mode (those arrive as incompatibilities with severity
// "note"), and any move can add the board owner or take the task out of the
// inbox (plan.changes). Undo is offered only when this list is empty: a move
// back cannot restore what was reset.
const RESET_CLAUSES = {
	status: __( 'its status was reset to Pending', 'pandatask' ),
	project_id: __( 'it was taken out of its project', 'pandatask' ),
	category_id: __( 'its category was removed', 'pandatask' ),
	parent_task_id: __( 'it no longer has a parent task', 'pandatask' ),
	assigned_persons: __(
		'people who cannot be assigned there were removed',
		'pandatask'
	),
	supervisor_persons: __(
		'supervisors who cannot supervise it there were removed',
		'pandatask'
	),
};

export const moveChangeSummary = ( plan ) => {
	if ( ! plan || typeof plan !== 'object' ) {
		return [];
	}
	const clauses = Object.entries( plan.incompatibilities || {} )
		.filter( ( [ , detail ] ) => detail?.severity === 'note' )
		.map( ( [ field ] ) => RESET_CLAUSES[ field ] )
		.filter( Boolean );
	if ( plan.changes?.owner_added ) {
		clauses.push(
			__(
				'the board’s owner was added to the people assigned',
				'pandatask'
			)
		);
	}
	if ( plan.changes?.inbox_cleared ) {
		clauses.push( __( 'it left the inbox', 'pandatask' ) );
	}
	return clauses;
};

// "A, B and C." with a capital first letter, for the toast after a move.
export const sentenceFromClauses = ( clauses ) => {
	if ( ! clauses.length ) {
		return '';
	}
	const last = clauses[ clauses.length - 1 ];
	const joined =
		clauses.length === 1
			? last
			: sprintf(
					/* translators: 1: comma-separated list of clauses, 2: final clause. */
					__( '%1$s and %2$s', 'pandatask' ),
					clauses.slice( 0, -1 ).join( ', ' ),
					last
				);
	return `${ joined.charAt( 0 ).toUpperCase() }${ joined.slice( 1 ) }.`;
};
