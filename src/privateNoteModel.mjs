// The server shows a working note to its task's creator, and to the
// assignees or supervisors it is shared with; anyone else always gets 403
// (TaskPrivateNoteAccessPolicy). The client skips the request only when the
// task says the member is none of those, so a note that could be read is
// never hidden: missing fields mean "ask the server".
export function mayReadPrivateNote( task, userId ) {
	if (
		! userId ||
		task?.creator_id === null ||
		task?.creator_id === undefined ||
		! Array.isArray( task.assigned_user_ids ) ||
		! Array.isArray( task.supervisor_user_ids )
	) {
		return true;
	}
	const id = Number( userId );
	return (
		Number( task.creator_id ) === id ||
		task.assigned_user_ids.some( ( value ) => Number( value ) === id ) ||
		task.supervisor_user_ids.some( ( value ) => Number( value ) === id )
	);
}
