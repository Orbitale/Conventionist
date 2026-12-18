import { describe, expect, it } from 'vitest';
import { apiToDbDateTime } from './sql.ts';

describe('apiToDbDateTime (TS-1)', () => {
	it.each([
		['2026-02-28T08:00:00', '2026-02-28 08:00:00'],
		['2028-02-29T08:00', '2028-02-29 08:00:00'],
		['2026-12-31 23:59:59', '2026-12-31 23:59:59']
	])('accepts %s', (value, stored) => {
		expect(apiToDbDateTime(value)).toBe(stored);
	});

	it.each([
		'2026-02-30T08:00:00',
		'2027-02-29T08:00:00',
		'2026-04-31T08:00',
		'2026-13-01T08:00',
		'2026-00-10T08:00',
		'2026-01-00T08:00',
		'2026-01-10T24:00',
		'2026-01-10T10:60',
		'2026-01-10T10:00:60',
		'2026-01-10'
	])('refuses %s', (value) => {
		expect(apiToDbDateTime(value)).toBeNull();
	});
});
