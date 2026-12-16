const userId = ( user ) => Number.parseInt( user?.id, 10 );

const findCurrentUser = ( users, id ) =>
	Array.isArray( users )
		? users.find( ( candidate ) => userId( candidate ) === id )
		: undefined;

export const mergeKnownUsers = ( knownUsers, users ) => {
	if ( ! Array.isArray( users ) || users.length === 0 ) {
		return knownUsers;
	}

	const next = new Map( knownUsers );
	let changed = false;

	users.forEach( ( user ) => {
		const id = userId( user );
		if ( ! Number.isInteger( id ) || id <= 0 ) {
			return;
		}
		if ( next.get( id ) !== user ) {
			next.set( id, user );
			changed = true;
		}
	} );

	return changed ? next : knownUsers;
};

export const selectedUsersFromKnown = (
	selectedUserIds = [],
	knownUsers = new Map(),
	currentUsers = []
) => {
	const seen = new Set();
	const selected = [];

	( selectedUserIds || [] ).forEach( ( rawId ) => {
		const id = Number.parseInt( rawId, 10 );
		if ( ! Number.isInteger( id ) || id <= 0 || seen.has( id ) ) {
			return;
		}
		seen.add( id );

		const user =
			knownUsers?.get?.( id ) || findCurrentUser( currentUsers, id );
		if ( user ) {
			selected.push( user );
		}
	} );

	return selected;
};
