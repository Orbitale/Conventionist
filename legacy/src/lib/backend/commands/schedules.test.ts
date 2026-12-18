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
import type {
	Activity,
	Attendee,
	CalendarData,
	DashboardData,
	Paginated,
	Ref,
	ScheduledActivity
} from '#lib/types.ts';
import type { CommandContext } from '../context.ts';
import { executeCommand } from './index.ts';

describe.each(DRIVER_KINDS)('activities, schedules, attendees, calendar (%s)', (kind) => {
	let db: TestDatabase;

	beforeEach(async () => {
		db = await createDemoDatabase(kind);
	});

	afterEach(() => db.close());

	const call = <T>(ctx: CommandContext, command: string, params: Record<string, unknown> = {}) =>
		executeCommand(command, params, ctx, db) as Promise<T>;
	const admin = contextFor(ADMIN);
	const visitor = contextFor(OWNER);
	const ash = contextFor(OTHER); // creator of TDC
	const stateOf = async (id: string) =>
		(await db.get<{ state: string }>('SELECT state FROM scheduled_activities WHERE id = ?', [id]))
			?.state;

	describe('activities (ADM-010)', () => {
		const payload = (overrides: Record<string, unknown> = {}) => ({
			payload: {
				name: 'New Activity',
				description: '',
				max_number_of_participants: null,
				needed_equipment: { dice: 6 },
				creator_ids: [],
				...overrides
			}
		});

		it('lists all activities to admins, own ones to others (legacy ActivityCrudControllerTest)', async () => {
			expect(
				(await call<Paginated<Activity>>(admin, 'list_activities')).items.map((a) => a.name)
			).toEqual(['Activité de jeu', 'Concert', 'Visitor activity']);
			expect((await call<Paginated<Activity>>(visitor, 'list_activities')).total).toBe(2);
			expect((await call<Paginated<Activity>>(ash, 'list_activities')).total).toBe(0);
		});

		it('creates an activity; a non-admin author becomes creator (BR-024)', async () => {
			const created = await call<Activity>(visitor, 'create_activity', payload());
			expect(created).toMatchObject({
				name: 'New Activity',
				needed_equipment: { dice: 6 },
				creator_ids: [OWNER.id]
			});
			expect((await call<Activity>(admin, 'create_activity', payload())).creator_ids).toEqual([]);
		});

		it('validates the payload (BR-002, BR-037)', async () => {
			await expect(
				call(visitor, 'create_activity', payload({ name: ' ', max_number_of_participants: -3 }))
			).rejects.toMatchObject({
				violations: [
					{ field: 'name', message: 'validators.name_blank' },
					{ field: 'max_number_of_participants', message: 'validators.integer_invalid' }
				]
			});
		});

		it('updates owned activities only (OQ-002) and keeps the author (OQ-007)', async () => {
			const updated = await call<Activity>(visitor, 'update_activity', {
				activityId: DEMO.activities.jeu,
				...payload({ name: 'Activité de jeu 2' })
			});
			expect(updated).toMatchObject({ name: 'Activité de jeu 2', creator_ids: [OWNER.id] });
			await expect(
				call(ash, 'update_activity', { activityId: DEMO.activities.jeu, ...payload() })
			).rejects.toMatchObject({ code: 'forbidden' });
			await expect(call(ash, 'get_activity', { activityId: 'x' })).rejects.toMatchObject({
				code: 'not_found'
			});
		});

		it('deletes (admin only, OQ-008) unless scheduled', async () => {
			const created = await call<Activity>(visitor, 'create_activity', payload());
			await expect(
				call(visitor, 'delete_activity', { activityId: created.id })
			).rejects.toMatchObject({
				code: 'forbidden'
			});
			await expect(
				call(admin, 'delete_activity', { activityId: DEMO.activities.jeu })
			).rejects.toMatchObject({
				code: 'conflict'
			});
			await expect(call(admin, 'delete_activity', { activityId: created.id })).resolves.toBeNull();
		});

		it('lists my activities (BR-036) and activity options', async () => {
			expect((await call<Ref[]>(visitor, 'list_my_activities')).map((a) => a.name)).toEqual([
				'Activité de jeu',
				'Visitor activity'
			]);
			expect(await call<Ref[]>(ash, 'list_activity_options')).toEqual([]);
			expect((await call<Ref[]>(admin, 'list_activity_options')).length).toBe(3);
		});
	});

	describe('scheduled activities (ADM-012..ADM-014)', () => {
		it('lists all schedules to admins; submitted or event-owned ones to others', async () => {
			expect(
				(await call<Paginated<ScheduledActivity>>(admin, 'list_scheduled_activities')).total
			).toBe(8);
			// Legacy ScheduledActivityCrudControllerTest: visitor submitted 4 of them.
			expect(
				(await call<Paginated<ScheduledActivity>>(visitor, 'list_scheduled_activities')).total
			).toBe(4);
			// ash owns TDC: every schedule of its slots.
			expect(
				(await call<Paginated<ScheduledActivity>>(ash, 'list_scheduled_activities')).total
			).toBe(8);
			const accepted = await call<Paginated<ScheduledActivity>>(
				admin,
				'list_scheduled_activities',
				{
					state: 'accepted'
				}
			);
			expect(accepted.items.map((s) => s.activity_name)).toEqual(['Visitor activity', 'Concert']);
			expect(accepted.items[0]).toMatchObject({ can_change_state: false, attendees_count: 1 });
		});

		it('gets a schedule (view rule) and forbids strangers', async () => {
			const schedule = await call<ScheduledActivity>(visitor, 'get_scheduled_activity', {
				scheduledActivityId: DEMO.schedules.visitorPending
			});
			expect(schedule).toMatchObject({ state: 'pending_review', submitted_by_username: 'visitor' });
			await expect(
				call(visitor, 'get_scheduled_activity', { scheduledActivityId: DEMO.schedules.jeuCreated })
			).rejects.toMatchObject({ code: 'forbidden' });
		});

		it('creates a schedule submitted by the current user, pending review if confirmed (BR-011)', async () => {
			const created = await call<ScheduledActivity>(visitor, 'create_scheduled_activity', {
				payload: { activity_id: DEMO.activities.visitor, time_slot_id: DEMO.slots.s1400 }
			});
			expect(created).toMatchObject({ state: 'pending_review', submitted_by_id: OWNER.id });
		});

		it('validates BR-009 (accepted schedule on the slot) and forbids others’ activities', async () => {
			await expect(
				call(admin, 'create_scheduled_activity', {
					payload: { activity_id: DEMO.activities.jeu, time_slot_id: DEMO.slots.s1200accepted }
				})
			).rejects.toMatchObject({
				violations: [
					{ field: 'activity_id', message: 'validators.schedule_overlap' },
					{ field: 'time_slot_id', message: '' }
				]
			});
			await expect(
				call(ash, 'create_scheduled_activity', {
					payload: { activity_id: DEMO.activities.jeu, time_slot_id: DEMO.slots.s1400 }
				})
			).rejects.toMatchObject({ code: 'forbidden' });
			await expect(
				call(admin, 'create_scheduled_activity', {
					payload: { activity_id: '', time_slot_id: 'x' }
				})
			).rejects.toMatchObject({
				violations: [
					{ field: 'activity_id', message: 'validators.required' },
					{ field: 'time_slot_id', message: 'validators.not_found' }
				]
			});
		});

		it('accepts a schedule and rejects the other proposals of the slot (BR-013)', async () => {
			const accepted = await call<ScheduledActivity>(ash, 'accept_scheduled_activity', {
				scheduledActivityId: DEMO.schedules.visitorPending
			});
			expect(accepted.state).toBe('accepted');
			expect(await stateOf(DEMO.schedules.jeuCreated)).toBe('rejected');
			expect(await stateOf(DEMO.schedules.jeuPending)).toBe('rejected');
		});

		it('rejects other proposals of the same activity too (OQ-014: compared by id)', async () => {
			await call(admin, 'accept_scheduled_activity', {
				scheduledActivityId: DEMO.schedules.jeuCreated
			});
			expect(await stateOf(DEMO.schedules.jeuPending)).toBe('rejected');
		});

		it('refuses to accept a final schedule (OQ-014) or when another is accepted (BR-013)', async () => {
			await expect(
				call(admin, 'accept_scheduled_activity', { scheduledActivityId: DEMO.schedules.rejected })
			).rejects.toMatchObject({ code: 'conflict', message: 'errors.schedule_state_final' });
			await db.run(
				"INSERT INTO scheduled_activities (id, state, activity_id, time_slot_id, created_at, updated_at) VALUES ('extra', 'pending_review', ?, ?, '2026-01-01 00:00:00', '2026-01-01 00:00:00')",
				[DEMO.activities.jeu, DEMO.slots.s1200accepted]
			);
			await expect(
				call(admin, 'accept_scheduled_activity', { scheduledActivityId: 'extra' })
			).rejects.toMatchObject({ code: 'conflict', message: 'errors.schedule_conflict' });
			expect(await stateOf(DEMO.schedules.accepted)).toBe('accepted');
		});

		it('rejects a schedule, refuses accepted ones (BR-014)', async () => {
			expect(
				(
					await call<ScheduledActivity>(ash, 'reject_scheduled_activity', {
						scheduledActivityId: DEMO.schedules.jeuCreated
					})
				).state
			).toBe('rejected');
			await expect(
				call(ash, 'reject_scheduled_activity', { scheduledActivityId: DEMO.schedules.accepted })
			).rejects.toMatchObject({ code: 'conflict', message: 'errors.schedule_already_accepted' });
		});

		it('requires authentication and event ownership to validate (OQ-001)', async () => {
			for (const command of ['accept_scheduled_activity', 'reject_scheduled_activity']) {
				await expect(
					call(visitor, command, { scheduledActivityId: DEMO.schedules.visitorPending })
				).rejects.toMatchObject({ code: 'forbidden' });
				await expect(
					call(contextFor(null), command, { scheduledActivityId: DEMO.schedules.visitorPending })
				).rejects.toMatchObject({ code: 'unauthenticated' });
				await expect(call(admin, command, { scheduledActivityId: 'x' })).rejects.toMatchObject({
					code: 'not_found'
				});
			}
		});
	});

	describe('attendees (ADM-021, D-3 OQ-009)', () => {
		it('lists attendees to admins and event owners only', async () => {
			const list = await call<Paginated<Attendee>>(ash, 'list_attendees', {
				scheduledActivityId: DEMO.schedules.accepted
			});
			expect(list.items).toEqual([
				{
					id: '7f10eb24-e82d-4f0d-890a-c9cda56b0905',
					name: 'Alex Doe',
					number_of_attendees: 1,
					scheduled_activity_id: DEMO.schedules.accepted,
					registered_by_id: OWNER.id,
					registered_by_username: 'visitor'
				}
			]);
			expect((await call<Paginated<Attendee>>(admin, 'list_attendees')).total).toBe(1);
			expect((await call<Paginated<Attendee>>(visitor, 'list_attendees')).total).toBe(0);
		});
	});

	describe('calendar (ADM-015..ADM-019)', () => {
		it('returns resources, entries, hours and validation flags (BR-045, BR-052)', async () => {
			const data = await call<CalendarData>(ash, 'get_calendar_data', { eventId: DEMO.events.tdc });
			expect(data.events.map((e) => e.name)).toEqual(['TDC']);
			expect(data.resources.map((r) => r.title)).toEqual([
				'RDC',
				'Entresol',
				'1e étage',
				'2e étage'
			]);
			expect(data.resources[0].children?.[0]).toMatchObject({
				title: 'Hall principal',
				extendedProps: { slot_type: 'room' },
				children: [
					{
						id: DEMO.booths.jdr1,
						title: 'Table face pôle JdR 1',
						extendedProps: { slot_type: 'booth' }
					},
					{
						id: DEMO.booths.jdr2,
						title: 'Table face pôle JdR 2',
						extendedProps: { slot_type: 'booth' }
					}
				]
			});
			const accepted = data.entries.find((e) => e.id === DEMO.schedules.accepted);
			expect(accepted).toMatchObject({
				title: 'Visitor activity',
				start: '2026-04-25T12:00:00',
				end: '2026-04-25T13:00:00',
				resourceId: DEMO.booths.jdr1,
				color: '#198754',
				extendedProps: {
					type: 'activity',
					state: 'accepted',
					time_slot_id: DEMO.slots.s1200accepted
				}
			});
			expect(accepted?.extendedProps.can_be_validated).toBeUndefined();
			expect(
				data.entries.find((e) => e.id === DEMO.schedules.jeuCreated)?.extendedProps.can_be_validated
			).toBe(true);
			expect(data.entries.find((e) => e.id === DEMO.slots.s1000)).toMatchObject({
				title: '',
				color: '#000',
				extendedProps: { type: 'empty_slot' }
			});
			expect(data.entries).toHaveLength(8 + 5); // 8 schedules + 5 slots without any schedule
			expect(data.hours).toEqual(['09', '10', '11', '12', '14', '15', '18', '19']);
			expect(data.filter_states).toEqual(['created', 'pending_review', 'rejected', 'accepted']);
			expect(data.can_create_time_slots).toBe(true);
		});

		it('filters by state (BR-044, BR-045): filtered slots disappear, empty slots stay', async () => {
			const data = await call<CalendarData>(admin, 'get_calendar_data', {
				eventId: DEMO.events.tdc,
				states: 'accepted, rejected'
			});
			expect(data.filter_states).toEqual(['rejected', 'accepted']);
			expect(data.entries.filter((e) => e.extendedProps.type === 'activity')).toHaveLength(3);
			expect(data.entries.filter((e) => e.extendedProps.type === 'empty_slot')).toHaveLength(5);
			await expect(
				call(admin, 'get_calendar_data', { eventId: DEMO.events.tdc, states: ['nope'] })
			).rejects.toMatchObject({ code: 'invalid_params' });
		});

		it('answers not_found for unknown or non-owned events (legacy "Event not found.")', async () => {
			await expect(
				call(visitor, 'get_calendar_data', { eventId: DEMO.events.tdc })
			).rejects.toMatchObject({
				code: 'not_found'
			});
			await expect(call(admin, 'get_calendar_data', { eventId: 'x' })).rejects.toMatchObject({
				code: 'not_found'
			});
			await expect(
				call(LOCAL, 'get_calendar_data', { eventId: DEMO.events.custom })
			).resolves.toMatchObject({
				entries: []
			});
		});
	});

	describe('dashboard (ADM-002, OQ-028)', () => {
		it('counts everything for admins and owned things for others', async () => {
			const all = await call<DashboardData>(admin, 'get_dashboard');
			expect(all).toMatchObject({
				events: 2,
				upcoming_events: 2,
				venues: 2,
				activities: 3,
				time_slots: 11,
				scheduled_activities: { created: 3, pending_review: 2, rejected: 1, accepted: 2 },
				users: 5 // 4 fixture users + the local administrator row
			});
			expect(await call<DashboardData>(visitor, 'get_dashboard')).toMatchObject({
				events: 1,
				venues: 1,
				activities: 2,
				time_slots: 0,
				scheduled_activities: { created: 0, pending_review: 1, rejected: 1, accepted: 2 },
				users: null
			});
		});
	});
});
