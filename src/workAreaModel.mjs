import { __ } from '@wordpress/i18n';
/**
 * Optional site-wide reporting purposes. These IDs are independent of task
 * boards/projects and work activity types.
 * @param {number|string|null} id    Work area ID.
 * @param {Array<object>}      areas Available work areas.
 */
export const workAreaDisplayName = ( id, areas = [] ) => {
	const area = areas.find( ( item ) => Number( item.id ) === Number( id ) );
	if ( ! area ) {
		return id
			? __( 'Unrecognised work area', 'pandatask' )
			: __( 'Unclassified', 'pandatask' );
	}
	const parent = area.parent_id
		? areas.find(
				( item ) => Number( item.id ) === Number( area.parent_id )
			)
		: null;
	return parent ? `${ parent.name } / ${ area.name }` : area.name;
};

export const workAreaChoices = ( areas = [], selectedId = null ) => {
	const roots = areas
		.filter( ( area ) => ! area.parent_id )
		.sort( ( a, b ) => a.name.localeCompare( b.name ) );
	const output = [];
	for ( const root of roots ) {
		if ( root.is_active || Number( root.id ) === Number( selectedId ) ) {
			output.push( {
				id: Number( root.id ),
				name: root.name,
				active: Boolean( root.is_active ),
			} );
		}
		const children = areas
			.filter(
				( area ) => Number( area.parent_id ) === Number( root.id )
			)
			.sort( ( a, b ) => a.name.localeCompare( b.name ) );
		for ( const child of children ) {
			if (
				( root.is_active && child.is_active ) ||
				Number( child.id ) === Number( selectedId )
			) {
				output.push( {
					id: Number( child.id ),
					name: `${ root.name } / ${ child.name }`,
					active: Boolean( root.is_active && child.is_active ),
				} );
			}
		}
	}
	return output;
};
