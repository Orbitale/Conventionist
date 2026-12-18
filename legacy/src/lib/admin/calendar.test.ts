import { describe, expect, it } from 'vitest';
import {
	isGeneratedId,
	parseStates,
	selectionOf,
	statesQuery,
	toCalendarEvents
} from './calendar.ts';

describe('calendar helpers', () => {
	it('parses the state filter like the legacy controller (BR-044, OQ-033)', () => {
		expect(parseStates(new URLSearchParams(''))).toEqual([
			'created',
			'pending_review',
			'rejected',
			'accepted'
		]);
		expect(parseStates(new URLSearchParams('filter_state= accepted ,created'))).toEqual([
			'created',
			'accepted'
		]);
		expect(parseStates(new URLSearchParams('filter_state[]=rejected&filter_state[]=nope'))).toEqual(
			['rejected']
		);
	});

	it('builds the filter query string', () => {
		expect(statesQuery(['created', 'pending_review', 'rejected', 'accepted'])).toBe('');
		expect(statesQuery(['accepted', 'created'])).toBe('?filter_state=created,accepted');
	});

	it('converts entries and classifies clicks', () => {
		const [event] = toCalendarEvents([
			{
				id: 's1',
				resourceId: 'b1',
				title: 'Concert',
				start: '2026-01-01T03:00:00',
				end: '2026-01-01T07:00:00',
				color: '#198754',
				extendedProps: { type: 'activity', time_slot_id: 't1', can_be_validated: true }
			}
		]);
		expect(event).toMatchObject({ id: 's1', resourceIds: ['b1'], color: '#198754' });
		const start = new Date(2026, 0, 1, 3);
		const end = new Date(2026, 0, 1, 7);
		const base = { start, end, resourceIds: ['b1'], title: 'Concert' };
		expect(
			selectionOf({
				...base,
				id: 's1',
				extendedProps: { type: 'activity', can_be_validated: true }
			})
		).toMatchObject({ kind: 'activity', canBeValidated: true, title: 'Concert' });
		expect(selectionOf({ ...base, id: 't1', extendedProps: { type: 'empty_slot' } })).toMatchObject(
			{ kind: 'empty_slot', id: 't1' }
		);
		expect(
			selectionOf({ ...base, id: '{generated-1}', extendedProps: { type: 'empty_slot' } })
		).toMatchObject({ kind: 'new_slot', boothId: 'b1' });
		expect(isGeneratedId('t1')).toBe(false);
	});
});

describe('calendar helpers (Q-26, Q-30)', () => {
	it('builds a multi-line tooltip from the non-empty parts', async () => {
		const { eventTooltip } = await import('./calendar.ts');
		expect(eventTooltip(['Concert', '', null, 'Accepté'])).toBe('Concert\nAccepté');
	});

	it('lists the booths of the resource tree with their path', async () => {
		const { boothOptions } = await import('./calendar.ts');
		expect(
			boothOptions([
				{
					id: 'f1',
					title: 'RDC',
					extendedProps: { slot_type: 'floor' },
					children: [
						{
							id: 'r1',
							title: 'Hall',
							extendedProps: { slot_type: 'room' },
							children: [{ id: 'b1', title: 'Table 1', extendedProps: { slot_type: 'booth' } }]
						}
					]
				}
			])
		).toEqual([{ value: 'b1', label: 'RDC - Hall - Table 1' }]);
	});

	it('starts the visible range one hour before the first time slot', async () => {
		const { scrollTimeOf } = await import('./calendar.ts');
		expect(scrollTimeOf(['11', '09'])).toBe('08:00:00');
		expect(scrollTimeOf(['00'])).toBe('00:00:00');
		expect(scrollTimeOf([])).toBe('08:00:00');
	});
});

describe('calendar helpers (QUIRKS-2 N-05, N-06)', () => {
	it('labels free time slots and styles them with a class instead of black', async () => {
		const { toCalendarEvents, FREE_SLOT_CLASS } = await import('./calendar.ts');
		const [free, activity] = toCalendarEvents(
			[
				{
					id: 't1',
					resourceId: 'b1',
					title: '',
					start: '2026-01-01T10:00:00',
					end: '2026-01-01T11:00:00',
					color: '#000',
					extendedProps: { type: 'empty_slot', time_slot_id: 't1' }
				},
				{
					id: 's1',
					resourceId: 'b1',
					title: 'Concert',
					start: '2026-01-01T12:00:00',
					end: '2026-01-01T13:00:00',
					color: '#198754',
					extendedProps: { type: 'activity', time_slot_id: 't2' }
				}
			],
			'Free slot'
		);
		expect(free).toMatchObject({ title: 'Free slot', classNames: [FREE_SLOT_CLASS] });
		expect(free).not.toHaveProperty('color');
		expect(activity).toMatchObject({ title: 'Concert', color: '#198754' });
		expect(activity).not.toHaveProperty('classNames');
	});

	it('reopens a re-created calendar on the day shown before, within the event', async () => {
		const { restoredDate } = await import('./calendar.ts');
		const [start, end] = ['2026-04-10T09:00:00', '2026-04-12T18:00:00'];
		expect(restoredDate({ date: '2026-04-11' }, start, end)).toBe('2026-04-11');
		expect(restoredDate({ date: '2026-04-13' }, start, end)).toBe('2026-04-10');
		expect(restoredDate({ date: 'nope' }, start, end)).toBe('2026-04-10');
		expect(restoredDate(null, start, end)).toBe('2026-04-10');
	});
});
