import { describe, expect, it } from 'vitest';
import { volunteer } from '#lib/components/testing/volunteering.ts';
import {
	availabilitiesText,
	volunteerPayload,
	volunteerPostPayload,
	volunteerShiftPayload,
	volunteerTeamPayload
} from './volunteer-cruds.ts';

describe('volunteer cruds payloads (docs/VOLUNTEERS.md C.4, COMMANDS.md §12)', () => {
	it('builds team and post payloads', () => {
		expect(
			volunteerTeamPayload({
				event_id: 'e1',
				name: 'Accueil',
				description: 'Billetterie',
				color: ' ',
				lead_ids: ['u1', '']
			})
		).toEqual({
			event_id: 'e1',
			name: 'Accueil',
			description: 'Billetterie',
			color: null,
			lead_ids: ['u1']
		});
		expect(
			volunteerPostPayload({ team_id: 't1', name: 'Vestiaire', required_skills: ['Anglais'] })
		).toEqual({
			team_id: 't1',
			name: 'Vestiaire',
			instructions: '',
			required_skills: ['Anglais'],
			booth_id: null
		});
	});

	it('builds shift payloads with the BR-V-02 defaults', () => {
		expect(
			volunteerShiftPayload({
				post_id: 'p1',
				starts_at: '2026-04-25T08:00',
				ends_at: '2026-04-25T11:00',
				min_volunteers: '',
				max_volunteers: 3,
				is_open: true,
				time_slot_id: ''
			})
		).toEqual({
			post_id: 'p1',
			starts_at: '2026-04-25T08:00:00',
			ends_at: '2026-04-25T11:00:00',
			min_volunteers: 1,
			max_volunteers: 3,
			is_open: true,
			time_slot_id: null
		});
	});

	it('keeps the availabilities of the volunteer and sends a known status only', () => {
		const current = volunteer({
			availabilities: [{ starts_at: '2026-04-25T08:00:00', ends_at: '2026-04-25T18:00:00' }]
		});
		const payload = volunteerPayload(
			{
				event_id: 'e1',
				name: 'Camille',
				email: ' ',
				phone: '06',
				status: 'rejected',
				team_ids: ['t1'],
				skills: ['Anglais']
			},
			current
		);
		expect(payload).toEqual({
			event_id: 'e1',
			name: 'Camille',
			email: null,
			phone: '06',
			skills: ['Anglais'],
			team_ids: ['t1'],
			message: '',
			notes: '',
			status: 'rejected',
			availabilities: current.availabilities
		});
		expect(
			volunteerPayload({ event_id: 'e1', name: 'X', status: 'nope' }, null)
		).not.toHaveProperty('status');
		expect(volunteerPayload({ event_id: 'e1', name: 'X' }, null).availabilities).toEqual([]);
		expect(availabilitiesText(current, 'en')).toContain('2026');
	});
});
