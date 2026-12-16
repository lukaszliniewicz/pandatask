import test from 'node:test';
import assert from 'node:assert/strict';
import {
	nextRecurrenceDate,
	nextRecurrenceDates,
	recurrenceSummary,
} from '../src/recurrenceModel.mjs';

// Cases mirror tests/backend-domain.php and
// tests/task-recurrence-service.php, which exercise the server
// RecurrenceCalculator; the client preview must agree with them.

test('weekly recurrence advances by seven times the interval', () => {
	assert.equal(
		nextRecurrenceDate('2026-07-31', { frequency: 'weekly', interval: 4 }),
		'2026-08-28'
	);
	assert.equal(
		nextRecurrenceDate('2027-01-04', { frequency: 'weekly', interval: 1 }),
		'2027-01-11'
	);
});

test('monthly recurrence keeps the anchor day clamped to month end', () => {
	const options = { frequency: 'monthly', interval: 1, anchorDay: 31 };
	assert.equal(nextRecurrenceDate('2024-01-31', options), '2024-02-29');
	assert.equal(nextRecurrenceDate('2024-02-29', options), '2024-03-31');
	// Without an explicit anchor the start day is the anchor.
	assert.deepEqual(
		nextRecurrenceDates('2024-01-31', { frequency: 'monthly', interval: 1 }),
		['2024-02-29', '2024-03-31', '2024-04-30']
	);
});

test('selected weekdays advance within the week, then jump by the interval', () => {
	assert.equal(
		nextRecurrenceDate('2026-07-31', {
			frequency: 'custom_weekly',
			interval: 1,
			days: '1,3,5',
		}),
		'2026-08-03'
	);
	assert.equal(
		nextRecurrenceDate('2026-07-27', {
			frequency: 'custom_weekly',
			interval: 4,
			days: '1,3,5',
		}),
		'2026-07-29'
	);
	assert.equal(
		nextRecurrenceDate('2026-07-31', {
			frequency: 'custom_weekly',
			interval: 4,
			days: '1,3,5',
		}),
		'2026-08-24'
	);
	// Array form, as the form holds it, behaves the same.
	assert.equal(
		nextRecurrenceDate('2026-07-27', {
			frequency: 'custom_weekly',
			interval: 1,
			days: ['1', '3', '5'],
		}),
		'2026-07-29'
	);
});

test('invalid custom weekday and monthly weekday inputs are rejected', () => {
	assert.equal(
		nextRecurrenceDate('2026-07-31', { frequency: 'custom_weekly', interval: 1, days: '' }),
		null
	);
	assert.equal(
		nextRecurrenceDate('2026-07-31', { frequency: 'custom_weekly', interval: 1, days: [] }),
		null
	);
	assert.equal(
		nextRecurrenceDate('2024-01-15', {
			frequency: 'monthly_weekday',
			interval: 1,
			days: '0',
			monthWeek: 'first',
		}),
		null
	);
	assert.equal(
		nextRecurrenceDate('2024-01-15', {
			frequency: 'monthly_weekday',
			interval: 1,
			days: '1,7',
			monthWeek: 'first',
		}),
		null
	);
	assert.equal(
		nextRecurrenceDate('2024-01-15', {
			frequency: 'monthly_weekday',
			interval: 1,
			days: '7',
			monthWeek: 'fifth',
		}),
		null
	);
	assert.equal(
		nextRecurrenceDate('2024-01-15', {
			frequency: 'monthly_weekday',
			interval: 0,
			days: '7',
			monthWeek: 'first',
		}),
		null
	);
});

test('monthly weekday recurrence uses the ordinal weekday', () => {
	const base = { frequency: 'monthly_weekday', interval: 1, days: '7' };
	assert.equal(
		nextRecurrenceDate('2024-01-15', { ...base, monthWeek: 'first' }),
		'2024-02-04'
	);
	assert.equal(
		nextRecurrenceDate('2024-01-15', { ...base, monthWeek: 'third' }),
		'2024-02-18'
	);
	assert.equal(
		nextRecurrenceDate('2024-01-15', { ...base, monthWeek: 'last' }),
		'2024-02-25'
	);
});

test('next three dates stop at the end date and on invalid input', () => {
	assert.deepEqual(
		nextRecurrenceDates('2027-01-04', {
			frequency: 'custom_weekly',
			interval: 2,
			days: ['1', '4'],
			endsOn: '2027-01-21',
		}),
		['2027-01-07', '2027-01-18', '2027-01-21']
	);
	assert.deepEqual(
		nextRecurrenceDates('2027-01-04', {
			frequency: 'custom_weekly',
			interval: 2,
			days: ['1', '4'],
			endsOn: '2027-01-20',
		}),
		['2027-01-07', '2027-01-18']
	);
	assert.deepEqual(
		nextRecurrenceDates('', { frequency: 'weekly', interval: 1 }),
		[]
	);
	assert.deepEqual(
		nextRecurrenceDates('2027-01-04', { frequency: 'weekly', interval: 0 }),
		// The server falls back to 1 for weekly when the interval is invalid.
		['2027-01-11', '2027-01-18', '2027-01-25']
	);
});

test('recurrence summary reads plainly', () => {
	assert.equal(
		recurrenceSummary({ frequency: 'weekly', interval: 1 }),
		'Every week'
	);
	assert.equal(
		recurrenceSummary({ frequency: 'weekly', interval: 2 }),
		'Every 2 weeks'
	);
	assert.equal(
		recurrenceSummary({
			frequency: 'custom_weekly',
			interval: 2,
			days: ['1', '4'],
			endsOn: '2027-06-30',
		}),
		'Every 2 weeks on Monday and Thursday, until 30 June 2027'
	);
	assert.equal(
		recurrenceSummary({ frequency: 'custom_weekly', interval: 1, days: '5' }),
		'Every week on Friday'
	);
	assert.equal(
		recurrenceSummary({ frequency: 'monthly', interval: 1 }),
		'Every month'
	);
	assert.equal(
		recurrenceSummary({ frequency: 'monthly', interval: 3 }),
		'Every 3 months'
	);
	assert.equal(
		recurrenceSummary({
			frequency: 'monthly_weekday',
			interval: 1,
			days: '7',
			monthWeek: 'last',
		}),
		'Every month on the last Sunday'
	);
	assert.equal(
		recurrenceSummary({
			frequency: 'monthly_weekday',
			interval: 2,
			days: '1',
			monthWeek: 'first',
		}),
		'Every 2 months on the first Monday'
	);
});

test('recurrence summary is empty for invalid rules', () => {
	assert.equal(recurrenceSummary({ frequency: 'custom_weekly', interval: 1, days: [] }), '');
	assert.equal(recurrenceSummary({ frequency: 'weekly', interval: 0 }), '');
	assert.equal(recurrenceSummary({ frequency: 'weekly', interval: null }), '');
	assert.equal(recurrenceSummary({ frequency: 'daily', interval: 1 }), '');
});
