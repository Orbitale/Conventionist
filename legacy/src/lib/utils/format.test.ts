import { describe, expect, it } from 'vitest';
import { formatDate, formatDateTime } from './format.ts';

describe('format', () => {
	it('formats local wall-clock datetimes', () => {
		expect(formatDateTime('2026-01-15T10:30:00', 'en')).toBe('Jan 15, 2026, 10:30 AM');
		expect(formatDateTime('2026-01-15T10:30:00', 'fr')).toBe('15 janv. 2026, 10:30');
		expect(formatDate('2026-01-15', 'fr')).toBe('15 janvier 2026');
	});

	it('returns empty strings for empty values and the value itself when invalid', () => {
		expect(formatDateTime(null, 'fr')).toBe('');
		expect(formatDateTime('nope', 'fr')).toBe('nope');
	});
});

describe('more formats', () => {
	it('formats medium dates and short times', async () => {
		const { formatDateMedium, formatTime } = await import('./format.ts');
		expect(formatDateMedium('2026-01-15T10:30:00', 'fr')).toBe('15 janv. 2026');
		expect(formatDateMedium('2026-01-15', 'en')).toBe('Jan 15, 2026');
		expect(formatTime('2026-01-15T04:00:00', 'fr')).toBe('04:00');
		expect(formatTime('2026-01-15T16:00:00', 'en')).toBe('4:00 PM');
		expect(formatTime(null, 'fr')).toBe('');
	});

	it('converts datetime-local values', async () => {
		const { fromDateTimeInput, toDateTimeInput, toLocalDateTime } = await import('./format.ts');
		expect(toDateTimeInput('2026-01-15T10:30:00')).toBe('2026-01-15T10:30');
		expect(toDateTimeInput('2026-01-15 10:30:00')).toBe('2026-01-15T10:30');
		expect(toDateTimeInput(null)).toBe('');
		expect(fromDateTimeInput('2026-01-15T10:30')).toBe('2026-01-15T10:30:00');
		expect(fromDateTimeInput('')).toBe('');
		expect(toLocalDateTime(new Date(2026, 0, 5, 7, 3, 9))).toBe('2026-01-05T07:03:09');
	});

	it('builds excerpts like the legacy home page', async () => {
		const { excerpt } = await import('./format.ts');
		expect(excerpt('<p>Hello</p>\n<b>world</b>')).toBe('Hello world');
		expect(excerpt('a'.repeat(160))).toBe(`${'a'.repeat(150)}(…)`);
		expect(excerpt(null)).toBe('');
	});
});

describe('formatDateTimeRange (Q-36)', () => {
	it('writes the date once for a same-day period, in the shared format', async () => {
		const { formatDateTimeRange } = await import('./format.ts');
		expect(formatDateTimeRange('2026-01-15T09:00:00', '2026-01-15T11:00:00', 'en')).toBe(
			'Jan 15, 2026, 9:00 – 11:00 AM'
		);
		expect(formatDateTimeRange('2026-01-15T09:00:00', '2026-01-16T11:00:00', 'fr')).toMatch(
			/^15 janv\. 2026, 09:00 – 16 janv\. 2026, 11:00$/
		);
		expect(formatDateTimeRange('2026-01-15 09:00:00', null, 'en')).toBe('Jan 15, 2026, 9:00 AM');
	});
});

describe('formatTimeRange / formatDateRange (QUIRKS-2 Q-36)', () => {
	it('uses the same en dash as the back office', async () => {
		const { formatDateRange, formatTimeRange } = await import('./format.ts');
		expect(formatTimeRange('2026-01-15T09:00:00', '2026-01-15T10:00:00', 'en')).toBe(
			'9:00 – 10:00 AM'
		);
		expect(formatTimeRange('2026-01-15T09:00:00', '2026-01-15T14:00:00', 'en')).toBe(
			'9:00 AM – 2:00 PM'
		);
		expect(formatTimeRange('2026-01-15T09:00:00', '2026-01-15T10:00:00', 'fr')).toBe(
			'09:00 – 10:00'
		);
		expect(formatDateRange('2026-01-15T09:00:00', '2026-01-17T18:00:00', 'en')).toBe(
			'Jan 15, 2026 – Jan 17, 2026'
		);
		expect(formatTimeRange('2026-01-15T09:00:00', null, 'en')).toBe('9:00 AM');
	});
});
