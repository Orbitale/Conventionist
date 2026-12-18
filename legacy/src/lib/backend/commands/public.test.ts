import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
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
import type {
	Attendee,
	PublicEventSummary,
	PublicEventView,
	PublicScheduledActivityPage,
	PublicTimeSlotPage,
	ScheduledActivity
} from '#lib/types.ts';
import type { CommandContext } from '../context.ts';
import { executeCommand } from './index.ts';
import { eventDays } from './public.ts';

describe('eventDays (BR-020, OQ-015)', () => {
	it('lists every calendar date from the start date to the end date', () => {
		expect(eventDays('2026-04-25 08:00:00', '2026-04-26 20:00:00')).toEqual([
			'2026-04-25',
			'2026-04-26'
		]);
		// Legacy missed the last day of an event of less than 24 h spanning midnight.
		expect(eventDays('2026-04-25 20:00:00', '2026-04-26 08:00:00')).toEqual([
			'2026-04-25',
			'2026-04-26'
		]);
		expect(eventDays('2026-12-31 10:00:00', '2027-01-01 10:00:00')).toEqual([
			'2026-12-31',
			'2027-01-01'
		]);
	});
});

describe.each(DRIVER_KINDS)('public commands (%s)', (kind) => {
	let db: TestDatabase;

	beforeEach(async () => {
		db = await createDemoDatabase(kind);
	});

	afterEach(() => db.close());

	const call = <T>(ctx: CommandContext, command: string, params: Record<string, unknown> = {}) =>
		executeCommand(command, params, ctx, db) as Promise<T>;
	const anonymous = contextFor(null);
	const visitor = contextFor(OWNER);

	describe('events (PUB-002, PUB-004)', () => {
		it('lists upcoming published events (BR-022, OQ-010)', async () => {
			const events = await call<PublicEventSummary[]>(anonymous, 'list_public_events');
			expect(events.map((e) => e.slug)).toEqual(['tdc', 'custom-event']);
			expect(events[0]).toMatchObject({
				venue_name: 'CPC',
				venue_address: 'Le Puy',
				venue_city: 'Le Puy'
			});
			await db.run("UPDATE events SET is_published = 0 WHERE slug = 'custom-event'");
			expect((await call<PublicEventSummary[]>(anonymous, 'list_public_events')).length).toBe(1);
		});

		it('builds the public view of tdc: 8 cards (legacy EventControllerTest, OQ-032 times)', async () => {
			const view = await call<PublicEventView>(anonymous, 'get_public_event', { slug: 'tdc' });
			expect(view.days.map((d) => d.date)).toEqual(['2026-04-25', '2026-04-26']);
			expect(view.days[0].floors.map((f) => f.name)).toEqual(['RDC']);
			expect(view.days[0].floors[0].rooms.map((r) => r.name)).toEqual([
				'Hall principal',
				'Hall jeux'
			]);
			expect(view.days[1].floors.map((f) => f.name)).toEqual(['Entresol']);
			expect(view.days[1].floors[0].rooms.map((r) => r.name)).toEqual(['Scène', 'Salle entresol']);
			const cards = view.days.flatMap((d) =>
				d.floors.flatMap((f) => f.rooms.flatMap((r) => r.time_slots))
			);
			expect(cards).toHaveLength(8);
			const title = (i: number) =>
				`${cards[i].accepted_activity?.activity_name} ${cards[i].starts_at.slice(11, 16)} - ${cards[i].ends_at.slice(11, 16)}`;
			expect(title(3)).toBe('Visitor activity 12:00 - 13:00');
			expect(title(5)).toBe('Concert 11:00 - 15:00');
			expect(cards[0]).toMatchObject({ accepted_activity: null, can_submit_activity: true });
			expect(cards[3].accepted_activity).toMatchObject({
				can_be_registered_to: true,
				attendees_count: 1,
				user_registered: false
			});
		});

		it('marks the activities the user is registered to (BR-031, legacy ActivityExtensionTest)', async () => {
			const view = await call<PublicEventView>(visitor, 'get_public_event', { slug: 'tdc' });
			const accepted = view.days[0].floors[0].rooms[0].time_slots[3].accepted_activity;
			expect(accepted?.user_registered).toBe(true);
		});

		it('hides unknown and unpublished events (OQ-010)', async () => {
			await expect(call(anonymous, 'get_public_event', { slug: 'nope' })).rejects.toMatchObject({
				code: 'not_found'
			});
			await db.run("UPDATE events SET is_published = 0 WHERE slug = 'tdc'");
			await expect(call(LOCAL, 'get_public_event', { slug: 'tdc' })).rejects.toMatchObject({
				code: 'not_found'
			});
		});

		it('does not show open slots when the event refuses proposals (BR-018)', async () => {
			await db.run("UPDATE events SET allow_activity_registration = 0 WHERE slug = 'tdc'");
			const view = await call<PublicEventView>(anonymous, 'get_public_event', { slug: 'tdc' });
			const cards = view.days.flatMap((d) =>
				d.floors.flatMap((f) => f.rooms.flatMap((r) => r.time_slots))
			);
			expect(cards).toHaveLength(2);
		});
	});

	describe('submit_activity_to_slot (PUB-007)', () => {
		const submit = (
			ctx: CommandContext,
			payload: Record<string, unknown>,
			timeSlotId: string = DEMO.slots.s1400
		) =>
			call<ScheduledActivity>(ctx, 'submit_activity_to_slot', {
				timeSlotId,
				payload,
				locale: 'en'
			});

		it('returns the page data with my activities (BR-036)', async () => {
			const page = await call<PublicTimeSlotPage>(visitor, 'get_public_time_slot', {
				timeSlotId: DEMO.slots.s1400
			});
			expect(page.my_activities.map((a) => a.name)).toEqual([
				'Activité de jeu',
				'Visitor activity'
			]);
			expect(page.time_slot).toMatchObject({
				room_name: 'Hall jeux',
				floor_name: 'RDC',
				booth_name: 'Hall jeux 01'
			});
			expect(
				(
					await call<PublicTimeSlotPage>(anonymous, 'get_public_time_slot', {
						timeSlotId: DEMO.slots.s1400
					})
				).my_activities
			).toEqual([]);
			await expect(
				call(anonymous, 'get_public_time_slot', { timeSlotId: 'x' })
			).rejects.toMatchObject({ code: 'not_found' });
		});

		it('refuses closed slots (BR-017) and events refusing proposals (OQ-026)', async () => {
			for (const slot of [DEMO.slots.closed, DEMO.slots.s1200accepted]) {
				await expect(
					submit(visitor, { activity_id: DEMO.activities.visitor }, slot)
				).rejects.toMatchObject({
					code: 'conflict',
					message: 'event.error.cannot_submit_activity_to_slot'
				});
			}
			await db.run("UPDATE events SET allow_activity_registration = 0 WHERE slug = 'tdc'");
			await expect(submit(visitor, { activity_id: DEMO.activities.visitor })).rejects.toMatchObject(
				{ code: 'conflict' }
			);
		});

		it('lets a logged-in user propose one of their activities (BR-011 → pending_review)', async () => {
			const created = await submit(visitor, {
				activity_id: DEMO.activities.visitor,
				email: 'ignored@x.y'
			});
			expect(created).toMatchObject({
				state: 'pending_review',
				submitted_by_id: OWNER.id,
				activity_name: 'Visitor activity'
			});
		});

		it('refuses duplicates (BR-033), missing activity (BR-034) and foreign activities', async () => {
			await expect(
				submit(visitor, { activity_id: DEMO.activities.visitor }, DEMO.slots.s0900)
			).rejects.toMatchObject({
				violations: [{ field: '', message: 'event.error.already_submitted_activity' }]
			});
			await expect(submit(visitor, {})).rejects.toMatchObject({
				violations: [{ field: 'activity_id', message: 'validators.activity_required' }]
			});
			await expect(submit(visitor, { activity_id: DEMO.activities.concert })).rejects.toMatchObject(
				{
					violations: [{ field: 'activity_id', message: 'validators.not_found' }]
				}
			);
		});

		it('prefers a new activity, owned by the submitter (BR-034, BR-035)', async () => {
			const created = await submit(contextFor(OTHER), {
				activity_id: DEMO.activities.jeu,
				new_activity: { name: 'Initiation', description: 'Come', max_number_of_participants: 4 }
			});
			expect(created.activity_name).toBe('Initiation');
			expect(
				await db.get('SELECT user_id FROM activity_creators WHERE activity_id = ?', [
					created.activity_id
				])
			).toEqual({
				user_id: OTHER.id
			});
			await expect(submit(visitor, { new_activity: { name: '' } })).rejects.toMatchObject({
				violations: [{ field: 'new_activity.name', message: 'validators.name_blank' }]
			});
		});

		it('auto-creates the account of an unknown e-mail (BR-030, OQ-019, OQ-020)', async () => {
			await db.run("UPDATE users SET username = 'newcomer' WHERE username = 'ash'");
			const notify = vi.fn(async () => undefined);
			const ctx = { ...anonymous, services: { onUserAutoCreated: notify } };
			const created = await submit(ctx, {
				email: 'newcomer@example.com',
				new_activity: { name: 'Jeu' }
			});
			const user = await db.get(
				'SELECT id, username, email_confirmed_at, locale FROM users WHERE email = ?',
				['newcomer@example.com']
			);
			expect(user).toMatchObject({
				username: 'newcomer-1',
				email_confirmed_at: null,
				locale: 'en'
			});
			expect(created).toMatchObject({ state: 'created', submitted_by_id: user?.id });
			expect(notify).toHaveBeenCalledWith(
				db,
				expect.objectContaining({ email: 'newcomer@example.com', locale: 'en' })
			);
		});

		it('requires a valid e-mail and a login for existing accounts (BR-055, D-3 OQ-018)', async () => {
			await expect(submit(anonymous, { new_activity: { name: 'X' } })).rejects.toMatchObject({
				violations: [{ field: 'email', message: 'validators.email_blank' }]
			});
			await expect(
				submit(anonymous, { email: 'nope', new_activity: { name: 'X' } })
			).rejects.toMatchObject({
				violations: [{ field: 'email', message: 'validators.email_invalid' }]
			});
			await expect(
				submit(anonymous, { email: 'ADMIN@test.localhost', new_activity: { name: 'X' } })
			).rejects.toMatchObject({
				violations: [{ field: 'email', message: 'validators.email_requires_login' }]
			});
		});

		it('submits as the local administrator in local targets (D-4)', async () => {
			const created = await submit(LOCAL, { activity_id: DEMO.activities.concert });
			expect(created).toMatchObject({
				state: 'pending_review',
				submitted_by_username: 'local-admin'
			});
		});
	});

	describe('register_attendee (PUB-006)', () => {
		const register = (
			ctx: CommandContext,
			payload: Record<string, unknown>,
			id: string = DEMO.schedules.accepted
		) => call<Attendee>(ctx, 'register_attendee', { scheduledActivityId: id, payload });

		it('returns the page data', async () => {
			const page = await call<PublicScheduledActivityPage>(
				visitor,
				'get_public_scheduled_activity',
				{
					scheduledActivityId: DEMO.schedules.accepted
				}
			);
			expect(page).toMatchObject({
				already_registered: true,
				scheduled_activity: { activity_name: 'Visitor activity', can_be_registered_to: true },
				time_slot: { room_name: 'Hall principal' },
				event: { slug: 'tdc' }
			});
			await expect(
				call(anonymous, 'get_public_scheduled_activity', { scheduledActivityId: 'x' })
			).rejects.toMatchObject({ code: 'not_found' });
		});

		it('registers a logged-in user (legacy test: name + 5 attendees)', async () => {
			const attendee = await register(contextFor(ADMIN), {
				name: 'Admin team',
				number_of_attendees: 5
			});
			expect(attendee).toMatchObject({
				name: 'Admin team',
				number_of_attendees: 5,
				registered_by_id: ADMIN.id
			});
		});

		it('refuses non-registrable activities (BR-019) with the OQ-024 key', async () => {
			await expect(
				register(visitor, { name: 'X', number_of_attendees: 1 }, DEMO.schedules.visitorPending)
			).rejects.toMatchObject({
				code: 'conflict',
				message: 'event.error.cannot_register_to_activity'
			});
			await db.run('UPDATE booths SET allow_attendee_registration = 0 WHERE id = ?', [
				DEMO.booths.jdr1
			]);
			await expect(
				register(contextFor(ADMIN), { name: 'X', number_of_attendees: 1 })
			).rejects.toMatchObject({ code: 'conflict' });
		});

		it('validates name, number ≥ 1 (OQ-017) and duplicates (BR-031)', async () => {
			await expect(
				register(contextFor(ADMIN), { name: '', number_of_attendees: 0 })
			).rejects.toMatchObject({
				violations: [
					{ field: 'name', message: 'validators.name_blank' },
					{ field: 'number_of_attendees', message: 'validators.integer_min', params: { min: 1 } }
				]
			});
			// QUIRKS-1 Q-03: dedicated error code, before the form validation.
			await expect(register(visitor, { name: '', number_of_attendees: 0 })).rejects.toMatchObject({
				code: 'already_registered',
				message: 'event.error.already_registered_to_activity',
				violations: undefined
			});
		});

		it('auto-creates anonymous registrants and refuses existing e-mails (BR-030, OQ-018)', async () => {
			const attendee = await register(anonymous, {
				name: 'Jane',
				number_of_attendees: 2,
				email: 'jane@example.com'
			});
			expect(attendee).toMatchObject({ registered_by_username: 'jane', number_of_attendees: 2 });
			await expect(
				register(anonymous, { name: 'V', number_of_attendees: 1, email: 'visitor@test.localhost' })
			).rejects.toMatchObject({
				violations: [{ field: 'email', message: 'validators.email_requires_login' }]
			});
		});
	});
});
