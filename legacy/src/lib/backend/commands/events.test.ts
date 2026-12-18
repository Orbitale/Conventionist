import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import {
	ADMIN,
	contextFor,
	createDemoDatabase,
	DEMO,
	DRIVER_KINDS,
	LOCAL,
	OTHER,
	OWNER,
	type TestDatabase
} from '#lib/server/db/testing.ts';
import type { Event, Paginated, Ref, TimeSlot, TimeSlotOption } from '#lib/types.ts';
import type { CommandContext } from '../context.ts';
import { executeCommand } from './index.ts';

// FIXED_NOW = 2026-01-15 10:30. TDC: 2026-04-25 08:00 → 2026-04-26 20:00 (owner: ash = OTHER).
const TDC_DAY1 = '2026-04-25';

function eventPayload(overrides: Record<string, unknown> = {}) {
	return {
		name: 'Salon du jeu',
		description: 'Hello',
		venue_id: DEMO.venues.custom,
		is_online_event: false,
		starts_at: '2026-06-01T09:00',
		ends_at: '2026-06-02T18:00:00',
		allow_activity_registration: true,
		allow_attendee_registration: true,
		is_published: true,
		locale: null,
		url: null,
		contact_name: null,
		contact_email: null,
		contact_phone: null,
		creator_ids: [],
		...overrides
	};
}

describe.each(DRIVER_KINDS)('event and time slot commands (%s)', (kind) => {
	let db: TestDatabase;

	beforeEach(async () => {
		db = await createDemoDatabase(kind);
	});

	afterEach(() => db.close());

	const call = <T>(ctx: CommandContext, command: string, params: Record<string, unknown> = {}) =>
		executeCommand(command, params, ctx, db) as Promise<T>;
	const admin = contextFor(ADMIN);
	const owner = contextFor(OWNER);
	const ash = contextFor(OTHER);

	describe('events (ADM-003)', () => {
		it('lists all events to admins, owned events to others (legacy EventCrudControllerTest)', async () => {
			const all = await call<Paginated<Event>>(admin, 'list_events');
			expect(all.items.map((e) => e.name)).toEqual(['Custom event', 'TDC']);
			const own = await call<Paginated<Event>>(owner, 'list_events');
			expect(own.items.map((e) => e.name)).toEqual(['Custom event']);
			expect(own.items[0]).toMatchObject({ venue_name: 'Custom', is_published: true });
		});

		it('creates an event with a unique slug and the non-admin author as creator (BR-005, BR-024)', async () => {
			const first = await call<Event>(owner, 'create_event', { payload: eventPayload() });
			expect(first).toMatchObject({
				slug: 'salon-du-jeu',
				starts_at: '2026-06-01T09:00:00',
				creator_ids: [OWNER.id],
				creators: [{ id: OWNER.id, name: 'visitor (visitor@test.localhost)' }]
			});
			const second = await call<Event>(owner, 'create_event', { payload: eventPayload() });
			expect(second.slug).toBe('salon-du-jeu-1');
			const byAdmin = await call<Event>(admin, 'create_event', {
				payload: eventPayload({ name: 'TDC', venue_id: DEMO.venues.cpc })
			});
			expect(byAdmin).toMatchObject({ slug: 'tdc-1', creator_ids: [] });
		});

		it('applies BR-051 defaults for omitted flags', async () => {
			const payload: Record<string, unknown> = eventPayload();
			for (const key of [
				'is_online_event',
				'allow_activity_registration',
				'allow_attendee_registration',
				'is_published'
			]) {
				delete payload[key];
			}
			expect(await call<Event>(admin, 'create_event', { payload })).toMatchObject({
				is_online_event: false,
				allow_activity_registration: true,
				allow_attendee_registration: true,
				is_published: false
			});
		});

		it('validates name, dates (BR-006), venue, locale and e-mail', async () => {
			await expect(
				call(admin, 'create_event', {
					payload: eventPayload({
						name: '',
						starts_at: '2026-06-02T09:00',
						ends_at: '2026-06-01T09:00',
						venue_id: 'nowhere',
						locale: 'de',
						contact_email: 'bad'
					})
				})
			).rejects.toMatchObject({
				code: 'validation_failed',
				violations: [
					{ field: 'name', message: 'validators.name_blank' },
					{ field: 'starts_at', message: 'validators.starts_before_ends' },
					{ field: 'ends_at', message: 'validators.ends_after_starts' },
					{ field: 'contact_email', message: 'validators.email_invalid' },
					{ field: 'locale', message: 'validators.locale_invalid' },
					{ field: 'venue_id', message: 'validators.not_found' }
				]
			});
			await expect(
				call(admin, 'create_event', { payload: eventPayload({ starts_at: 'tomorrow' }) })
			).rejects.toMatchObject({
				violations: [{ field: 'starts_at', message: 'validators.datetime_invalid' }]
			});
		});

		it('forbids hosting an event in a venue the user cannot see (OQ-004)', async () => {
			await expect(
				call(owner, 'create_event', { payload: eventPayload({ venue_id: DEMO.venues.cpc }) })
			).rejects.toMatchObject({ code: 'forbidden' });
		});

		it('updates an owned event, regenerates the slug on rename, re-adds the author (BR-005, OQ-007)', async () => {
			const updated = await call<Event>(ash, 'update_event', {
				eventId: DEMO.events.tdc,
				payload: eventPayload({
					name: 'TDC 2026',
					venue_id: DEMO.venues.cpc,
					starts_at: '2026-04-25T08:00',
					ends_at: '2026-04-26T20:00',
					creator_ids: []
				})
			});
			expect(updated).toMatchObject({
				name: 'TDC 2026',
				slug: 'tdc-2026',
				creator_ids: [OTHER.id]
			});
		});

		it('keeps the slug when the name is unchanged and keeps it unique on rename (BR-005)', async () => {
			const payload = (name: string) =>
				eventPayload({
					name,
					venue_id: DEMO.venues.cpc,
					starts_at: '2026-04-25T08:00',
					ends_at: '2026-04-26T20:00',
					creator_ids: []
				});
			const same = await call<Event>(admin, 'update_event', {
				eventId: DEMO.events.tdc,
				payload: payload('TDC')
			});
			expect(same.slug).toBe('tdc');
			const clash = await call<Event>(admin, 'update_event', {
				eventId: DEMO.events.tdc,
				payload: payload('Custom event')
			});
			expect(clash.slug).toBe('custom-event-1');
			// Its own slug is not "taken": renaming back to a name giving the current slug keeps it.
			const again = await call<Event>(admin, 'update_event', {
				eventId: DEMO.events.tdc,
				payload: payload('Custom  Event')
			});
			expect(again.slug).toBe('custom-event-1');
		});

		it('refuses to move an event with time slots to another venue', async () => {
			await expect(
				call(admin, 'update_event', { eventId: DEMO.events.tdc, payload: eventPayload() })
			).rejects.toMatchObject({
				violations: [{ field: 'venue_id', message: 'validators.cannot_change' }]
			});
		});

		it('forbids non-owners (OQ-002) and reports unknown events', async () => {
			await expect(call(owner, 'get_event', { eventId: DEMO.events.tdc })).rejects.toMatchObject({
				code: 'forbidden'
			});
			await expect(call(admin, 'get_event', { eventId: 'x' })).rejects.toMatchObject({
				code: 'not_found'
			});
		});

		it('deletes (admin only, EventVoter) unless time slots exist (OQ-016)', async () => {
			await expect(
				call(owner, 'delete_event', { eventId: DEMO.events.custom })
			).rejects.toMatchObject({
				code: 'forbidden'
			});
			await expect(call(admin, 'delete_event', { eventId: DEMO.events.tdc })).rejects.toMatchObject(
				{
					code: 'conflict'
				}
			);
			await expect(
				call(admin, 'delete_event', { eventId: DEMO.events.custom })
			).resolves.toBeNull();
		});

		it('lists upcoming events by start date (BR-022, legacy CalendarControllerTest)', async () => {
			expect((await call<Ref[]>(admin, 'list_upcoming_events')).map((e) => e.name)).toEqual([
				'TDC',
				'Custom event'
			]);
			expect((await call<Ref[]>(ash, 'list_upcoming_events')).map((e) => e.name)).toEqual(['TDC']);
			expect((await call<Ref[]>(owner, 'list_upcoming_events')).map((e) => e.name)).toEqual([
				'Custom event'
			]);
		});
	});

	describe('time slots (ADM-011)', () => {
		const slot = (overrides: Record<string, unknown> = {}) => ({
			payload: {
				event_id: DEMO.events.tdc,
				booth_id: DEMO.booths.jdr2,
				starts_at: `${TDC_DAY1}T09:00`,
				ends_at: `${TDC_DAY1}T10:00`,
				is_open: true,
				available_equipment: {},
				...overrides
			}
		});

		it('lists the slots of owned events only (OQ-005)', async () => {
			expect((await call<Paginated<TimeSlot>>(admin, 'list_time_slots')).total).toBe(11);
			expect((await call<Paginated<TimeSlot>>(ash, 'list_time_slots')).total).toBe(11);
			expect((await call<Paginated<TimeSlot>>(owner, 'list_time_slots')).total).toBe(0);
		});

		it('returns a slot with its labels and planning state (BR-017)', async () => {
			const accepted = await call<TimeSlot>(ash, 'get_time_slot', {
				timeSlotId: DEMO.slots.s1200accepted
			});
			expect(accepted).toMatchObject({
				starts_at: `${TDC_DAY1}T12:00:00`,
				booth_label: 'CPC - RDC - Hall principal - Table face pôle JdR 1',
				closed_for_planning: true,
				scheduled_activities_count: 1
			});
			const closed = await call<TimeSlot>(ash, 'get_time_slot', { timeSlotId: DEMO.slots.closed });
			expect(closed).toMatchObject({ is_open: false, closed_for_planning: true });
			await expect(
				call(owner, 'get_time_slot', { timeSlotId: DEMO.slots.closed })
			).rejects.toMatchObject({
				code: 'forbidden'
			});
		});

		it('creates a slot on another booth at the same time (BR-008 per booth, OQ-012)', async () => {
			const created = await call<TimeSlot>(ash, 'create_time_slot', slot({ is_open: false }));
			expect(created).toMatchObject({ booth_name: 'Table face pôle JdR 2', is_open: false });
		});

		it('rejects overlapping slots on the same booth (BR-008)', async () => {
			await expect(
				call(
					ash,
					'create_time_slot',
					slot({ booth_id: DEMO.booths.jdr1, starts_at: `${TDC_DAY1}T09:30` })
				)
			).rejects.toMatchObject({
				violations: [
					{ field: 'starts_at', message: 'validators.time_slot_overlap' },
					{ field: 'ends_at', message: '' }
				]
			});
			// Adjacent slots do not overlap.
			await expect(
				call(
					ash,
					'create_time_slot',
					slot({
						booth_id: DEMO.booths.jdr1,
						starts_at: `${TDC_DAY1}T08:00`,
						ends_at: `${TDC_DAY1}T09:00`
					})
				)
			).resolves.toMatchObject({ starts_at: `${TDC_DAY1}T08:00:00` });
		});

		it('rejects slots outside the event (BR-007), reversed dates (BR-006) and foreign booths', async () => {
			await expect(
				call(ash, 'create_time_slot', slot({ starts_at: `${TDC_DAY1}T07:00` }))
			).rejects.toMatchObject({
				violations: [{ field: 'starts_at', message: 'validators.time_slot_outside_event' }]
			});
			await expect(
				call(ash, 'create_time_slot', slot({ starts_at: `${TDC_DAY1}T11:00` }))
			).rejects.toMatchObject({
				violations: [
					{ field: 'starts_at', message: 'validators.starts_before_ends' },
					{ field: 'ends_at', message: 'validators.ends_after_starts' }
				]
			});
			await expect(
				call(ash, 'create_time_slot', slot({ booth_id: DEMO.booths.customTable }))
			).rejects.toMatchObject({
				violations: [{ field: 'booth_id', message: 'validators.booth_not_in_venue' }]
			});
		});

		it('forbids slots on events the user does not own', async () => {
			await expect(call(owner, 'create_time_slot', slot())).rejects.toMatchObject({
				code: 'forbidden'
			});
		});

		it('updates a slot (open flag, OQ-013) without overlapping itself', async () => {
			const updated = await call<TimeSlot>(ash, 'update_time_slot', {
				timeSlotId: DEMO.slots.s0900,
				...slot({ booth_id: DEMO.booths.jdr1, is_open: false, available_equipment: { table: 1 } })
			});
			expect(updated).toMatchObject({ is_open: false, available_equipment: { table: 1 } });
		});

		it('deletes empty slots (admin only), refuses slots with schedules (OQ-016)', async () => {
			const created = await call<TimeSlot>(ash, 'create_time_slot', slot());
			await expect(call(ash, 'delete_time_slot', { timeSlotId: created.id })).rejects.toMatchObject(
				{
					code: 'forbidden'
				}
			);
			await expect(
				call(admin, 'delete_time_slot', { timeSlotId: DEMO.slots.s0900 })
			).rejects.toMatchObject({
				code: 'conflict'
			});
			await expect(call(admin, 'delete_time_slot', { timeSlotId: created.id })).resolves.toBeNull();
		});

		it('creates a slot from the calendar with the same validation (BR-046, OQ-001, OQ-006)', async () => {
			const params = {
				eventId: DEMO.events.tdc,
				boothId: DEMO.booths.jdr2,
				startsAt: `${TDC_DAY1}T13:00:00`,
				endsAt: `${TDC_DAY1}T14:00:00`
			};
			await expect(call(ash, 'create_time_slot_from_calendar', params)).resolves.toMatchObject({
				is_open: true,
				booth_id: DEMO.booths.jdr2
			});
			await expect(call(ash, 'create_time_slot_from_calendar', params)).rejects.toMatchObject({
				code: 'validation_failed'
			});
			await expect(call(owner, 'create_time_slot_from_calendar', params)).rejects.toMatchObject({
				code: 'forbidden'
			});
			await expect(
				call(admin, 'create_time_slot_from_calendar', { ...params, eventId: 'x' })
			).rejects.toMatchObject({ code: 'not_found' });
			await expect(
				call(contextFor(null), 'create_time_slot_from_calendar', params)
			).rejects.toMatchObject({ code: 'unauthenticated' });
			await expect(
				call(LOCAL, 'create_time_slot_from_calendar', { ...params, startsAt: 'x' })
			).rejects.toMatchObject({
				violations: [{ field: 'starts_at', message: 'validators.datetime_invalid' }]
			});
		});

		it('offers time slot options: own events + slots open to proposals', async () => {
			const options = await call<TimeSlotOption[]>(owner, 'list_time_slot_options');
			// Not owner of TDC: only its open, plannable slots (published event allowing proposals).
			expect(options.every((o) => !o.closed_for_planning)).toBe(true);
			expect(options.map((o) => o.id)).toContain(DEMO.slots.s1400);
			expect(options.map((o) => o.id)).not.toContain(DEMO.slots.closed);
			expect((await call<TimeSlotOption[]>(ash, 'list_time_slot_options')).length).toBe(11);
			expect((await call<Ref[]>(owner, 'list_event_options')).map((e) => e.name)).toEqual([
				'Custom event'
			]);
		});
	});
});
