import { __ } from '@wordpress/i18n';
// Priority is stored as a number from 1 to 10 (MCP clients keep using the
// numbers), but members choose and read four named levels (decision D4):
// Low 1 to 3, Normal 4 to 6, High 7 to 8 and Urgent 9 to 10. Choosing a
// level writes its representative value (2, 5, 8 or 10); a stored value
// inside a level is left untouched until the member picks another level.
export const PRIORITY_LEVELS = [
	{ name: 'Low', label: __( 'Low', 'pandatask' ), value: 2, min: 1, max: 3 },
	{
		name: 'Normal',
		label: __( 'Normal', 'pandatask' ),
		value: 5,
		min: 4,
		max: 6,
	},
	{
		name: 'High',
		label: __( 'High', 'pandatask' ),
		value: 8,
		min: 7,
		max: 8,
	},
	{
		name: 'Urgent',
		label: __( 'Urgent', 'pandatask' ),
		value: 10,
		min: 9,
		max: 10,
	},
];

export const priorityLevelLabel = ( name ) => {
	if ( name === 'Low' ) {
		return __( 'Low', 'pandatask' );
	}
	if ( name === 'High' ) {
		return __( 'High', 'pandatask' );
	}
	if ( name === 'Urgent' ) {
		return __( 'Urgent', 'pandatask' );
	}
	return __( 'Normal', 'pandatask' );
};

export const priorityLevelName = ( value ) => {
	if ( value === null || value === undefined || value === '' ) {
		return 'Normal';
	}
	const numeric = Number( value );
	if ( ! Number.isFinite( numeric ) ) {
		return 'Normal';
	}
	if ( numeric <= 3 ) {
		return 'Low';
	}
	if ( numeric <= 6 ) {
		return 'Normal';
	}
	if ( numeric <= 8 ) {
		return 'High';
	}
	return 'Urgent';
};

export const priorityValueForLevel = ( name ) =>
	PRIORITY_LEVELS.find( ( level ) => level.name === name )?.value ?? 5;

export const isPriorityLevelName = ( name ) =>
	PRIORITY_LEVELS.some( ( level ) => level.name === name );
