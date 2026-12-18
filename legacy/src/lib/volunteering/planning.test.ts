import { describe, expect, it } from 'vitest';
import { overview, shift, volunteer } from '#lib/components/testing/volunteering.ts';
import { csvField, planningCsv, shiftsCsv, toCsv, volunteersCsv } from './csv.ts';
import {
	assignmentCandidates,
	fillRate,
	formatMinutes,
	planningEvents,
	planningRange,
	planningResources,
	shiftFillText
} from './planning.ts';

const t = (key: string) => key;

describe('volunteering planning helpers (docs/VOLUNTEERS.md V-13, V-14, BR-V-14, BR-V-15)', () => {
	it('formats minutes as hours', () => {
		expect(formatMinutes(0)).toBe('0 h 00');
		expect(formatMinutes(125)).toBe('2 h 05');
		expect(formatMinutes(-3)).toBe('0 h 00');
		expect(formatMinutes(Number.NaN)).toBe('0 h 00');
	});

	it('computes fill rates over the needed places, capped at 100', () => {
		expect(fillRate({ needed: 4, confirmed: 1 })).toBe(25);
		expect(fillRate({ needed: 2, confirmed: 5 })).toBe(100);
		expect(fillRate({ needed: 0, confirmed: 0 })).toBe(100);
	});

	it('labels the fill of a shift with its waiting list', () => {
		expect(shiftFillText({ confirmed_count: 1, capacity: 3, waitlisted_count: 0 })).toBe('1/3');
		expect(shiftFillText({ confirmed_count: 1, capacity: 1, waitlisted_count: 2 })).toBe(
			'1/1 (+2)'
		);
	});

	it('builds one calendar row per post under its team, and one box per shift', () => {
		const data = overview();
		expect(planningResources(data)).toEqual([
			{
				id: 'team:t1',
				title: 'Accueil',
				extendedProps: { kind: 'team' },
				children: [{ id: 'p1', title: 'Billetterie', extendedProps: { kind: 'post' } }]
			},
			{
				id: 'team:t2',
				title: 'Buvette',
				extendedProps: { kind: 'team' },
				children: [{ id: 'p2', title: 'Buvette', extendedProps: { kind: 'post' } }]
			}
		]);
		expect(planningEvents(data)).toEqual([
			expect.objectContaining({
				id: 's1',
				resourceIds: ['p1'],
				title: 'Billetterie · 0/3',
				color: '#dc3545'
			}),
			expect.objectContaining({ id: 's2', title: 'Buvette · 1/1 (+1)', color: '#0d6efd' })
		]);
	});

	it('extends the calendar range to the shifts outside the event (set-up)', () => {
		const data = overview();
		expect(planningRange(data)).toEqual({ first: '2026-04-25', last: '2026-04-26' });
		data.shifts.push(
			shift({ id: 's9', starts_at: '2026-04-24T14:00:00', ends_at: '2026-04-24T18:00:00' })
		);
		expect(planningRange(data).first).toBe('2026-04-24');
	});

	it('offers the accepted volunteers not on the shift, with what the backend would object to', () => {
		const data = overview();
		const buvette = data.shifts[1];
		const candidates = assignmentCandidates(data, buvette);
		// v2 and v3 are on the shift, v4 is pending.
		expect(candidates.map((c) => c.volunteer.id)).toEqual(['v1']);
		expect(candidates[0]).toMatchObject({ overlap: false, unavailable: false, preferred: false });

		const billetterie = data.shifts[0];
		const forBilletterie = assignmentCandidates(data, billetterie);
		// Camille Martin prefers Accueil but is only available on the 26th.
		expect(forBilletterie.map((c) => [c.volunteer.id, c.preferred, c.unavailable])).toEqual([
			['v1', true, true],
			['v2', false, false],
			['v3', false, false]
		]);
	});

	it('flags the volunteers confirmed elsewhere at the same time', () => {
		const data = overview();
		data.shifts.push(
			shift({
				id: 's3',
				post_id: 'p1',
				starts_at: '2026-04-26T12:00:00',
				ends_at: '2026-04-26T13:00:00'
			})
		);
		const candidates = assignmentCandidates(data, data.shifts[2]);
		expect(candidates.find((c) => c.volunteer.id === 'v2')?.overlap).toBe(true);
		// Waitlisted elsewhere does not count (BR-V-09 rule 4: confirmed only).
		expect(candidates.find((c) => c.volunteer.id === 'v3')?.overlap).toBe(false);
	});
});

describe('volunteering CSV exports (V-16)', () => {
	it('quotes the fields that need it', () => {
		expect(csvField('plain')).toBe('plain');
		expect(csvField('a,b')).toBe('"a,b"');
		expect(csvField('say "hi"')).toBe('"say ""hi"""');
		expect(csvField('two\nlines')).toBe('"two\nlines"');
		expect(csvField(null)).toBe('');
		expect(csvField(3)).toBe('3');
		expect(
			toCsv([
				['a', 'b'],
				['c', null]
			])
		).toBe('﻿a,b\r\nc,\r\n');
	});

	it('exports the planning with one row per assignment', () => {
		const lines = planningCsv(overview(), 'fr', t).replace('﻿', '').trim().split('\r\n');
		expect(lines).toHaveLength(4);
		expect(lines[0]).toContain('volunteering.volunteer');
		// The empty shift keeps a row.
		expect(lines[1]).toContain('Billetterie');
		expect(lines[2]).toContain('Lucas Bernard');
		expect(lines[3]).toContain('Nina Durand');
		expect(lines[3]).toContain('volunteering.assignment_status.waitlisted');
	});

	it('exports the volunteers with their hours and the shifts with their fill', () => {
		const volunteers = volunteersCsv(
			overview({ volunteers: [volunteer({ planned_minutes: 90 })] }),
			t
		);
		expect(volunteers).toContain('Camille Martin,camille@example.com,06 00 00 00 01');
		expect(volunteers).toContain('1 h 30');
		const shifts = shiftsCsv(overview(), 'fr', t);
		expect(shifts).toContain('volunteering.fill.understaffed');
		expect(shifts.trim().split('\r\n')).toHaveLength(3);
	});
});
