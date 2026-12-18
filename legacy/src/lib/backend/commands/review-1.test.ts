/**
 * REVIEW-1 fixes on the TS commands: F-02 (reset_demo_data local only), F-04 (slot rules of
 * create_scheduled_activity), F-18 (public proposals hidden), F-30 (checks inside the write
 * transaction). Run on both drivers.
 */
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
import { serverCommands } from '#lib/server/commands/index.ts';
import type { ScheduledActivity, TimeSlot } from '#lib/types.ts';
import type { CommandContext } from '../context.ts';
import { commands, executeCommand, hasCommand } from './index.ts';

describe.each(DRIVER_KINDS)('REVIEW-1 command fixes (%s)', (kind) => {
	let db: TestDatabase;

	beforeEach(async () => {
		db = await createDemoDatabase(kind);
	});

	afterEach(() => db.close());

	const call = <T>(ctx: CommandContext, command: string, params: Record<string, unknown> = {}) =>
		executeCommand(command, params, ctx, db) as Promise<T>;
	const admin = contextFor(ADMIN);
	const visitor = contextFor(OWNER); // creator of "Visitor activity", not of TDC
	const ash = contextFor(OTHER); // creator of TDC
	const tdc = DEMO.events.tdc;
	const propose = (ctx: CommandContext, timeSlotId: string) =>
		call<ScheduledActivity>(ctx, 'create_scheduled_activity', {
			payload: { activity_id: DEMO.activities.visitor, time_slot_id: timeSlotId }
		});
	const setEvent = (column: string, value: number) =>
		db.run(`UPDATE events SET ${column} = ? WHERE id = ?`, [value, tdc]);

	describe('F-02: reset_demo_data', () => {
		it('is not registered on the web target', async () => {
			expect(hasCommand('reset_demo_data', 'web', commands)).toBe(false);
			expect(hasCommand('reset_demo_data', 'web', serverCommands)).toBe(false);
			await expect(
				executeCommand('reset_demo_data', {}, admin, db, serverCommands)
			).rejects.toMatchObject({ code: 'unknown_command' });
		});

		it('stays available to the local targets', async () => {
			expect(hasCommand('reset_demo_data', 'tauri')).toBe(true);
			expect(hasCommand('reset_demo_data', 'demo')).toBe(true);
			await expect(call(LOCAL, 'reset_demo_data')).resolves.toBeNull();
		});
	});

	describe('F-04: create_scheduled_activity slot rules', () => {
		it('lets a non-owner use an open slot of a published event allowing proposals', async () => {
			await expect(propose(visitor, DEMO.slots.s1400)).resolves.toMatchObject({
				state: 'pending_review'
			});
		});

		it('reports a slot of an unpublished event as unknown, without leaking it', async () => {
			await setEvent('is_published', 0);
			const error = await propose(visitor, DEMO.slots.closed).catch((e: unknown) => e);
			expect(error).toMatchObject({
				code: 'validation_failed',
				violations: [{ field: 'time_slot_id', message: 'validators.not_found' }]
			});
			expect(JSON.stringify(error)).not.toContain('TDC');
		});

		it('refuses a closed slot (BR-017)', async () => {
			await expect(propose(visitor, DEMO.slots.closed)).rejects.toMatchObject({
				violations: [
					{ field: 'time_slot_id', message: 'event.error.cannot_submit_activity_to_slot' }
				]
			});
		});

		it('refuses a slot of an event that does not allow proposals (OQ-026)', async () => {
			await setEvent('allow_activity_registration', 0);
			await expect(propose(visitor, DEMO.slots.s1400)).rejects.toMatchObject({
				violations: [
					{ field: 'time_slot_id', message: 'event.error.cannot_submit_activity_to_slot' }
				]
			});
		});

		it('reports BR-009 before the closed-slot rule', async () => {
			await expect(propose(visitor, DEMO.slots.s1200accepted)).rejects.toMatchObject({
				violations: [
					{ field: 'activity_id', message: 'validators.schedule_overlap' },
					{ field: 'time_slot_id', message: '' }
				]
			});
		});

		it('lets admins and the event creators use any slot of their event', async () => {
			await setEvent('is_published', 0);
			await setEvent('allow_activity_registration', 0);
			await expect(
				call(admin, 'create_scheduled_activity', {
					payload: { activity_id: DEMO.activities.jeu, time_slot_id: DEMO.slots.closed }
				})
			).resolves.toMatchObject({ time_slot_id: DEMO.slots.closed });
			// ash owns TDC but no activity: make him a creator of one.
			await db.run('INSERT INTO activity_creators (activity_id, user_id) VALUES (?, ?)', [
				DEMO.activities.concert,
				OTHER.id
			]);
			await expect(
				call(ash, 'create_scheduled_activity', {
					payload: { activity_id: DEMO.activities.concert, time_slot_id: DEMO.slots.s1400 }
				})
			).resolves.toMatchObject({ submitted_by_id: OTHER.id });
		});

		it('leaves the local admin unrestricted', async () => {
			await setEvent('is_published', 0);
			await expect(
				call(LOCAL, 'create_scheduled_activity', {
					payload: { activity_id: DEMO.activities.jeu, time_slot_id: DEMO.slots.closed }
				})
			).resolves.toMatchObject({ state: 'pending_review' });
		});

		it('only offers the slots it accepts (same rule as list_time_slot_options)', async () => {
			const offered = (await call<{ id: string }[]>(visitor, 'list_time_slot_options')).map(
				(option) => option.id
			);
			expect(offered).not.toContain(DEMO.slots.closed);
			expect(offered).not.toContain(DEMO.slots.s1200accepted);
			expect(offered).toContain(DEMO.slots.s1400);
		});
	});

	describe('F-18: get_public_scheduled_activity', () => {
		it.each([
			['pending_review', DEMO.schedules.visitorPending],
			['created', DEMO.schedules.jeuCreated],
			['rejected', DEMO.schedules.rejected]
		])('hides a %s proposal', async (_state, id) => {
			await expect(
				call(contextFor(null), 'get_public_scheduled_activity', { scheduledActivityId: id })
			).rejects.toMatchObject({ code: 'not_found' });
		});

		it('still shows accepted schedules', async () => {
			await expect(
				call(contextFor(null), 'get_public_scheduled_activity', {
					scheduledActivityId: DEMO.schedules.accepted
				})
			).resolves.toMatchObject({ scheduled_activity: { state: 'accepted' } });
		});
	});

	describe('F-30: overlap checks run in the write transaction', () => {
		it('lets only one of two concurrent overlapping slots through', async () => {
			const slot = await call<TimeSlot>(admin, 'get_time_slot', {
				timeSlotId: DEMO.slots.s1400
			});
			const day = slot.starts_at.slice(0, 10);
			const payload = {
				event_id: tdc,
				booth_id: slot.booth_id,
				starts_at: `${day}T22:00:00`,
				ends_at: `${day}T23:00:00`
			};
			const results = await Promise.allSettled([
				call(admin, 'create_time_slot', { payload }),
				call(admin, 'create_time_slot', { payload })
			]);
			expect(results.map((r) => r.status).sort()).toEqual(['fulfilled', 'rejected']);
		});

		it('never leaves an open proposal next to an accepted one (BR-009)', async () => {
			const results = await Promise.allSettled([
				call(ash, 'accept_scheduled_activity', {
					scheduledActivityId: DEMO.schedules.visitorPending
				}),
				call(admin, 'create_scheduled_activity', {
					payload: { activity_id: DEMO.activities.concert, time_slot_id: DEMO.slots.s0900 }
				})
			]);
			expect(results[0].status).toBe('fulfilled');
			const open = await db.get<{ n: number }>(
				`SELECT COUNT(*) AS n FROM scheduled_activities
				WHERE time_slot_id = ? AND state IN ('created', 'pending_review')`,
				[DEMO.slots.s0900]
			);
			expect(Number(open?.n)).toBe(0);
		});
	});
});

describe('F-20a: get_calendar_data error mapping', () => {
	it('does not turn unexpected errors into not_found', async () => {
		const db = await createDemoDatabase();
		const failing = {
			...db,
			get: () => Promise.reject(new Error('disk I/O error'))
		} as unknown as TestDatabase;
		await expect(
			executeCommand('get_calendar_data', { eventId: DEMO.events.tdc }, contextFor(ADMIN), failing)
		).rejects.toMatchObject({ code: 'internal' });
		db.close();
	});
});
