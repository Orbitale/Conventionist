import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import {
	ADMIN,
	contextFor,
	createDemoDatabase,
	DEMO,
	DRIVER_KINDS,
	LOCAL,
	OWNER,
	type TestDatabase
} from '#lib/server/db/testing.ts';
import type { Activity, DeleteManyResult, Venue } from '#lib/types.ts';
import type { CommandContext } from '../context.ts';
import { DELETE_MANY_MAX_IDS } from './batch.ts';
import { executeCommand } from './index.ts';

const UNKNOWN = '00000000-0000-4000-8000-00000000dead';

describe.each(DRIVER_KINDS)('delete_many (ADM-023, %s)', (kind) => {
	let db: TestDatabase;

	beforeEach(async () => {
		db = await createDemoDatabase(kind);
	});

	afterEach(() => db.close());

	const call = <T>(ctx: CommandContext, command: string, params: Record<string, unknown> = {}) =>
		executeCommand(command, params, ctx, db) as Promise<T>;
	const admin = contextFor(ADMIN);

	const newVenue = (name: string) =>
		call<Venue>(admin, 'create_venue', {
			payload: { name, address1: null, city: null, zip_code: null, country: null }
		});
	const count = async (table: string, id: string) =>
		Number(
			(await db.get<{ n: number }>(`SELECT COUNT(*) AS n FROM ${table} WHERE id = ?`, [id]))?.n
		);

	it('deletes each item on its own and reports refused ones (conflict, not_found)', async () => {
		const a = await newVenue('A');
		const b = await newVenue('B');
		const result = await call<DeleteManyResult>(admin, 'delete_many', {
			entity: 'venue',
			ids: [a.id, DEMO.venues.cpc, UNKNOWN, b.id, a.id]
		});
		expect(result).toEqual({
			deleted: [a.id, b.id],
			refused: [
				{
					id: DEMO.venues.cpc,
					code: 'conflict',
					message: 'errors.delete_has_dependents',
					// QUIRKS-1 Q-23: what blocks the deletion.
					blocking: [
						{ kind: 'floor', count: 4 },
						{ kind: 'event', count: 1 }
					]
				},
				{ id: UNKNOWN, code: 'not_found', message: 'errors.not_found', blocking: [] }
			]
		});
		expect(await count('venues', a.id)).toBe(0);
		expect(await count('venues', b.id)).toBe(0);
		expect(await count('venues', DEMO.venues.cpc)).toBe(1);
	});

	it('uses the single delete rules of every entity', async () => {
		const activity = await call<Activity>(admin, 'create_activity', {
			payload: { name: 'Lonely', description: null, max_number_of_participants: null }
		});
		const result = await call<DeleteManyResult>(admin, 'delete_many', {
			entity: 'activity',
			ids: [activity.id, DEMO.activities.jeu]
		});
		expect(result.deleted).toEqual([activity.id]);
		expect(result.refused).toEqual([
			{
				id: DEMO.activities.jeu,
				code: 'conflict',
				message: 'errors.delete_has_dependents',
				blocking: [{ kind: 'scheduled_activity', count: 2 }]
			}
		]);
		const events = await call<DeleteManyResult>(admin, 'delete_many', {
			entity: 'event',
			ids: [DEMO.events.tdc]
		});
		expect(events.refused[0]).toMatchObject({ code: 'conflict' });
		const slots = await call<DeleteManyResult>(admin, 'delete_many', {
			entity: 'time_slot',
			ids: [DEMO.slots.closed]
		});
		expect(slots).toEqual({
			deleted: [],
			refused: [
				{
					id: DEMO.slots.closed,
					code: 'conflict',
					message: 'errors.delete_has_dependents',
					blocking: [{ kind: 'scheduled_activity', count: 1 }]
				}
			]
		});
	});

	it('is admin-only like the single delete commands, and allowed to the local admin', async () => {
		await expect(
			call(contextFor(OWNER), 'delete_many', { entity: 'venue', ids: [DEMO.venues.custom] })
		).rejects.toMatchObject({ code: 'forbidden' });
		await expect(
			call(contextFor(null), 'delete_many', { entity: 'venue', ids: [DEMO.venues.custom] })
		).rejects.toMatchObject({ code: 'unauthenticated' });
		const venue = await call<Venue>(LOCAL, 'create_venue', {
			payload: { name: 'Local', address1: null, city: null, zip_code: null, country: null }
		});
		await expect(call(LOCAL, 'delete_many', { entity: 'venue', ids: [venue.id] })).resolves.toEqual(
			{ deleted: [venue.id], refused: [] }
		);
	});

	it('rejects unknown entities and empty or oversized id lists', async () => {
		for (const params of [
			{ entity: 'user', ids: [UNKNOWN] },
			{ entity: 'scheduled_activity', ids: [UNKNOWN] },
			{ entity: 'venue', ids: [] },
			{ entity: 'venue', ids: [1] },
			{ entity: 'venue' },
			{ entity: 'venue', ids: Array.from({ length: DELETE_MANY_MAX_IDS + 1 }, (_, i) => `id-${i}`) }
		]) {
			await expect(call(admin, 'delete_many', params)).rejects.toMatchObject({
				code: 'invalid_params'
			});
		}
	});
});
