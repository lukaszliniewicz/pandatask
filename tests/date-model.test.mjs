import test from 'node:test';
import assert from 'node:assert/strict';
import {
	addMonths,
	isOverdue,
	startOfDay,
	startOfWeek,
} from '../src/dateModel.mjs';
import { getMonday, parseDate } from '../src/utils.js';

const parts = (date) => ( {
	year: date.getFullYear(),
	month: date.getMonth(),
	day: date.getDate(),
	hours: date.getHours(),
	minutes: date.getMinutes(),
	seconds: date.getSeconds(),
	milliseconds: date.getMilliseconds(),
} );

test('startOfDay strips the time of day without mutating its input', () => {
	const input = new Date( 2026, 11, 9, 15, 30, 45, 123 );
	assert.deepEqual( parts( startOfDay( input ) ), {
		year: 2026,
		month: 11,
		day: 9,
		hours: 0,
		minutes: 0,
		seconds: 0,
		milliseconds: 0,
	} );
	assert.equal( input.getHours(), 15 );
} );

test('a Monday due date is not before a week start computed at 15:00', () => {
	// Wednesday 9 December 2026 at 15:00; its week starts Monday 7 December.
	const wednesdayAfternoon = new Date( 2026, 11, 9, 15, 0 );
	const mondayDue = parseDate( '2026-12-07' );
	for ( const weekStart of [
		startOfWeek( wednesdayAfternoon ),
		getMonday( wednesdayAfternoon ),
	] ) {
		assert.deepEqual( parts( weekStart ), {
			year: 2026,
			month: 11,
			day: 7,
			hours: 0,
			minutes: 0,
			seconds: 0,
			milliseconds: 0,
		} );
		assert.equal( mondayDue < weekStart, false );
	}
} );

test('startOfWeek keeps Monday and moves Sunday back to Monday', () => {
	assert.deepEqual( parts( startOfWeek( new Date( 2026, 11, 7, 15 ) ) ), {
		year: 2026,
		month: 11,
		day: 7,
		hours: 0,
		minutes: 0,
		seconds: 0,
		milliseconds: 0,
	} );
	assert.equal( startOfWeek( new Date( 2026, 11, 13, 15 ) ).getDate(), 7 );
} );

test('31 January plus one month lands in February, not March', () => {
	assert.deepEqual( parts( addMonths( new Date( 2026, 0, 31 ), 1 ) ), {
		year: 2026,
		month: 1,
		day: 1,
		hours: 0,
		minutes: 0,
		seconds: 0,
		milliseconds: 0,
	} );
	assert.equal( addMonths( new Date( 2026, 2, 31 ), -1 ).getMonth(), 1 );
} );

test('29 February moves safely in a leap year', () => {
	assert.deepEqual( parts( addMonths( new Date( 2024, 1, 29 ), 1 ) ), {
		year: 2024,
		month: 2,
		day: 1,
		hours: 0,
		minutes: 0,
		seconds: 0,
		milliseconds: 0,
	} );
	assert.deepEqual( parts( addMonths( new Date( 2024, 1, 29 ), 12 ) ), {
		year: 2025,
		month: 1,
		day: 1,
		hours: 0,
		minutes: 0,
		seconds: 0,
		milliseconds: 0,
	} );
} );

test('a task due today is not overdue at 00:01 or 23:59', () => {
	assert.equal(
		isOverdue( '2026-12-12', new Date( 2026, 11, 12, 0, 1 ) ),
		false
	);
	assert.equal(
		isOverdue( '2026-12-12', new Date( 2026, 11, 12, 23, 59 ) ),
		false
	);
} );

test('a task due yesterday is overdue, a future task is not', () => {
	const now = new Date( 2026, 11, 12, 0, 1 );
	assert.equal( isOverdue( '2026-12-11', now ), true );
	assert.equal( isOverdue( '2026-12-13', now ), false );
	assert.equal( isOverdue( null, now ), false );
	assert.equal( isOverdue( '', now ), false );
} );

test('done tasks are never overdue', () => {
	const now = new Date( 2026, 11, 12, 12, 0 );
	assert.equal( isOverdue( '2026-12-11', now, 'done' ), false );
	assert.equal(
		isOverdue( { deadline: '2026-12-11', status: 'done' }, now ),
		false
	);
	assert.equal(
		isOverdue( { deadline: '2026-12-11', status: 'pending' }, now ),
		true
	);
} );
