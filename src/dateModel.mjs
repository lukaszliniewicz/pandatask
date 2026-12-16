const toDate = ( value ) => {
	if ( value instanceof Date ) {
		return new Date( value.getTime() );
	}
	if ( typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test( value ) ) {
		const [ year, month, day ] = value.split( '-' ).map( Number );
		return new Date( year, month - 1, day );
	}
	return new Date( value );
};

export const startOfDay = ( value ) => {
	const date = toDate( value );
	date.setHours( 0, 0, 0, 0 );
	return date;
};

export const startOfWeek = ( value, weekStartDay = 1 ) => {
	const requested = Number( weekStartDay );
	const startDay =
		Number.isInteger( requested ) && requested >= 0 && requested <= 6
			? requested
			: 1;
	const date = startOfDay( value );
	const diff = ( date.getDay() - startDay + 7 ) % 7;
	date.setDate( date.getDate() - diff );
	return date;
};

// Moves via the first of the month so days 29 to 31 cannot skip a month.
export const addMonths = ( value, months ) => {
	const date = toDate( value );
	date.setDate( 1 );
	date.setMonth( date.getMonth() + Number( months || 0 ) );
	return date;
};

// Overdue only from the day after the deadline; done tasks are never overdue.
// The first argument is a deadline or a task with deadline and status fields.
export const isOverdue = ( deadline, now = new Date(), status ) => {
	let dueValue = deadline;
	let taskStatus = status;
	if (
		deadline &&
		typeof deadline === 'object' &&
		! ( deadline instanceof Date )
	) {
		dueValue = deadline.deadline;
		taskStatus = deadline.status;
	}
	if ( ! dueValue || taskStatus === 'done' ) {
		return false;
	}
	const due = startOfDay( dueValue );
	const today = startOfDay( now );
	if ( Number.isNaN( due.getTime() ) || Number.isNaN( today.getTime() ) ) {
		return false;
	}
	return due < today;
};
