import type {
	CurrentUser,
	Event,
	PublicEventSummary,
	PublicScheduledActivity,
	PublicTimeSlot
} from '#lib/types.ts';

/** Shared data of the component tests. */
export const ADMIN: CurrentUser = {
	id: 'u-admin',
	username: 'admin',
	email: 'admin@test.localhost',
	roles: ['ROLE_USER', 'ROLE_ADMIN'],
	locale: 'fr',
	timezone: 'Europe/Paris',
	is_admin: true
};

export const EVENT: Event = {
	id: 'e1',
	name: 'TDC 2025',
	slug: 'tdc-2025',
	description: 'Une convention',
	is_online_event: false,
	allow_activity_registration: true,
	allow_attendee_registration: true,
	locale: null,
	url: null,
	contact_name: null,
	contact_email: null,
	contact_phone: null,
	starts_at: '2026-04-10T08:00:00',
	ends_at: '2026-04-11T20:00:00',
	is_published: true,
	allow_volunteer_registration: false,
	venue_id: 'v1',
	venue_name: 'CPC',
	creator_ids: [],
	creators: [],
	created_at: '2026-01-01T00:00:00',
	updated_at: '2026-01-01T00:00:00'
};

export const PUBLIC_EVENT: PublicEventSummary = {
	id: 'e1',
	name: 'TDC 2025',
	slug: 'tdc-2025',
	description: '<p>Une convention</p>',
	starts_at: '2026-04-10T08:00:00',
	ends_at: '2026-04-11T20:00:00',
	venue_name: 'CPC',
	venue_city: 'Le Puy',
	venue_address: '1 rue Haute, 43000, Le Puy',
	is_online_event: false,
	allow_activity_registration: true,
	allow_attendee_registration: true
};

export function publicActivity(
	overrides: Partial<PublicScheduledActivity> = {}
): PublicScheduledActivity {
	return {
		id: 'sa1',
		activity_id: 'a1',
		activity_name: 'Visitor activity',
		activity_description: 'Lorem ipsum',
		max_number_of_participants: 5,
		state: 'accepted',
		attendees_count: 0,
		can_be_registered_to: true,
		user_registered: false,
		...overrides
	};
}

export function publicSlot(overrides: Partial<PublicTimeSlot> = {}): PublicTimeSlot {
	return {
		id: 'ts1',
		starts_at: '2026-04-10T09:00:00',
		ends_at: '2026-04-10T10:00:00',
		booth_id: 'b1',
		booth_name: 'Table 1',
		room_id: 'r1',
		room_name: 'Hall principal',
		floor_id: 'f1',
		floor_name: 'RDC',
		closed_for_planning: false,
		accepted_activity: null,
		can_submit_activity: true,
		...overrides
	};
}
