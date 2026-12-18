import type {
	Volunteer,
	VolunteerAssignment,
	VolunteerShiftDetail,
	VolunteeringOverview
} from '#lib/types.ts';

/**
 * A small volunteering overview for the component tests (docs/VOLUNTEERS.md): one event, two
 * teams, two posts, two shifts (one understaffed and empty, one full with a waiting list) and
 * four volunteers.
 */

const STAMP = '2026-01-15T10:30:00';

export function volunteer(overrides: Partial<Volunteer> = {}): Volunteer {
	return {
		id: 'v1',
		event_id: 'e1',
		event_name: 'TDC',
		user_id: null,
		username: null,
		name: 'Camille Martin',
		email: 'camille@example.com',
		phone: '06 00 00 00 01',
		skills: ['Anglais'],
		message: '',
		notes: '',
		status: 'accepted',
		team_ids: ['t1'],
		teams: [{ id: 't1', name: 'Accueil' }],
		availabilities: [],
		confirmed_count: 0,
		waitlisted_count: 0,
		planned_minutes: 0,
		worked_minutes: 0,
		created_at: STAMP,
		updated_at: STAMP,
		...overrides
	};
}

export function assignment(overrides: Partial<VolunteerAssignment> = {}): VolunteerAssignment {
	return {
		id: 'a1',
		shift_id: 's2',
		volunteer_id: 'v2',
		volunteer_name: 'Lucas Bernard',
		status: 'confirmed',
		checked_in_at: null,
		checked_out_at: null,
		no_show: false,
		planned_minutes: 180,
		worked_minutes: 0,
		created_at: STAMP,
		updated_at: STAMP,
		...overrides
	};
}

export function shift(overrides: Partial<VolunteerShiftDetail> = {}): VolunteerShiftDetail {
	return {
		id: 's1',
		post_id: 'p1',
		post_name: 'Billetterie',
		team_id: 't1',
		team_name: 'Accueil',
		team_color: '#0d6efd',
		event_id: 'e1',
		event_name: 'TDC',
		booth_label: null,
		time_slot_id: null,
		time_slot: null,
		starts_at: '2026-04-25T08:00:00',
		ends_at: '2026-04-25T11:00:00',
		min_volunteers: 2,
		max_volunteers: 3,
		capacity: 3,
		is_open: true,
		confirmed_count: 0,
		waitlisted_count: 0,
		fill_status: 'understaffed',
		created_at: STAMP,
		updated_at: STAMP,
		assignments: [],
		...overrides
	};
}

export function overview(overrides: Partial<VolunteeringOverview> = {}): VolunteeringOverview {
	return {
		event: {
			id: 'e1',
			name: 'TDC',
			slug: 'tdc',
			starts_at: '2026-04-25T08:00:00',
			ends_at: '2026-04-26T20:00:00',
			is_published: true,
			allow_volunteer_registration: true
		},
		can_manage: true,
		managed_team_ids: ['t1', 't2'],
		teams: [
			{
				id: 't1',
				name: 'Accueil',
				description: '',
				color: '#0d6efd',
				lead_ids: [],
				needed: 2,
				capacity: 3,
				confirmed: 0,
				waitlisted: 0,
				shifts_count: 1,
				understaffed_count: 1
			},
			{
				id: 't2',
				name: 'Buvette',
				description: '',
				color: null,
				lead_ids: [],
				needed: 1,
				capacity: 1,
				confirmed: 1,
				waitlisted: 1,
				shifts_count: 1,
				understaffed_count: 0
			}
		],
		posts: [
			{
				id: 'p1',
				team_id: 't1',
				name: 'Billetterie',
				instructions: '',
				required_skills: [],
				booth_id: null,
				booth_label: null,
				needed: 2,
				capacity: 3,
				confirmed: 0,
				waitlisted: 0,
				shifts_count: 1,
				understaffed_count: 1
			},
			{
				id: 'p2',
				team_id: 't2',
				name: 'Buvette',
				instructions: '',
				required_skills: [],
				booth_id: null,
				booth_label: null,
				needed: 1,
				capacity: 1,
				confirmed: 1,
				waitlisted: 1,
				shifts_count: 1,
				understaffed_count: 0
			}
		],
		shifts: [
			shift(),
			shift({
				id: 's2',
				post_id: 'p2',
				post_name: 'Buvette',
				team_id: 't2',
				team_name: 'Buvette',
				team_color: null,
				starts_at: '2026-04-26T11:00:00',
				ends_at: '2026-04-26T14:00:00',
				min_volunteers: 1,
				max_volunteers: 1,
				capacity: 1,
				confirmed_count: 1,
				waitlisted_count: 1,
				fill_status: 'full',
				assignments: [
					assignment(),
					assignment({
						id: 'a2',
						volunteer_id: 'v3',
						volunteer_name: 'Nina Durand',
						status: 'waitlisted',
						planned_minutes: 0
					})
				]
			})
		],
		volunteers: [
			volunteer({
				availabilities: [{ starts_at: '2026-04-26T10:00:00', ends_at: '2026-04-26T20:00:00' }]
			}),
			volunteer({
				id: 'v2',
				name: 'Lucas Bernard',
				email: null,
				team_ids: ['t2'],
				teams: [{ id: 't2', name: 'Buvette' }],
				confirmed_count: 1,
				planned_minutes: 180
			}),
			volunteer({
				id: 'v3',
				name: 'Nina Durand',
				team_ids: ['t2'],
				teams: [{ id: 't2', name: 'Buvette' }],
				waitlisted_count: 1
			}),
			volunteer({ id: 'v4', name: 'Tom Moreau', status: 'pending', team_ids: [], teams: [] })
		],
		status_counts: { pending: 1, accepted: 3, rejected: 0, withdrawn: 0 },
		unassigned_volunteer_ids: ['v1', 'v3'],
		totals: {
			needed: 3,
			capacity: 4,
			confirmed: 1,
			waitlisted: 1,
			shifts_count: 2,
			understaffed_count: 1,
			planned_minutes: 180,
			worked_minutes: 0
		},
		...overrides
	};
}
