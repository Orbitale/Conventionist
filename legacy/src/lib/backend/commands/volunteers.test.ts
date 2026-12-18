import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
	ADMIN,
	contextFor,
	createDemoDatabase,
	DRIVER_KINDS,
	OTHER,
	OWNER,
	type TestDatabase
} from '#lib/server/db/testing.ts';
import type {
	MyVolunteerApplication,
	Volunteer,
	VolunteerAssignment,
	VolunteeringOverview
} from '#lib/types.ts';
import { capacityOf, fillStatus, minutesBetween } from './volunteer-common.ts';
import { executeCommand } from './index.ts';

// docs/VOLUNTEERS.md, COMMANDS.md §12. The contract scenarios (tests/contract/scenarios/
// volunteers.json) cover the rules; these tests check what they cannot see: the rows left in the
// database, the services called and the pure helpers.
const TDC = '322c94a8-ab40-41c6-b272-d605d03e068f';
const V = (n: number) => `b0100000-0000-4000-8000-0000000000${String(n).padStart(2, '0')}`;
const S = (n: number) => `5f1f7000-0000-4000-8000-00000000000${n}`;
const A = (n: number) => `a5510000-0000-4000-8000-00000000000${n}`;

describe('volunteer helpers (BR-V-02, BR-V-14, BR-V-15)', () => {
	it('computes minutes on the wall clock, floored and never negative', () => {
		expect(minutesBetween('2026-04-25 08:00:00', '2026-04-25 11:00:59')).toBe(180);
		expect(minutesBetween('2026-04-25T23:30:00', '2026-04-26T00:15:00')).toBe(45);
		// Daylight saving time does not apply: 2026-03-29 02:00 does not exist in Europe/Paris.
		expect(minutesBetween('2026-03-29 01:00:00', '2026-03-29 04:00:00')).toBe(180);
		expect(minutesBetween('2026-04-25 11:00:00', '2026-04-25 08:00:00')).toBe(0);
		expect(minutesBetween(null, '2026-04-25 08:00:00')).toBe(0);
	});

	it('derives capacity and fill status', () => {
		expect(capacityOf(2, null)).toBe(2);
		expect(capacityOf(2, 5)).toBe(5);
		expect(fillStatus(2, 3, 1)).toBe('understaffed');
		expect(fillStatus(2, 3, 2)).toBe('ok');
		expect(fillStatus(2, 3, 3)).toBe('full');
		expect(fillStatus(0, 0, 0)).toBe('full');
	});
});

describe.each(DRIVER_KINDS)('volunteer commands (%s)', (kind) => {
	let db: TestDatabase;
	beforeEach(async () => {
		db = await createDemoDatabase(kind);
	});
	afterEach(() => db.close());

	const count = async (sql: string, params: string[]) =>
		Number((await db.get<{ n: number }>(sql, params))?.n);

	it('deletes a volunteer with its preferences, availabilities and assignments (BR-V-16)', async () => {
		const ctx = contextFor(OTHER);
		await executeCommand('delete_volunteer', { volunteerId: V(3) }, ctx, db).catch((e) => e);
		// Camille Martin is checked in on "Prêt de jeux": refused, nothing removed.
		expect(await count('SELECT COUNT(*) AS n FROM volunteers WHERE id = ?', [V(3)])).toBe(1);

		await executeCommand('delete_volunteer', { volunteerId: V(5) }, ctx, db);
		for (const table of [
			'volunteer_team_preferences',
			'volunteer_availabilities',
			'volunteer_assignments'
		]) {
			expect(await count(`SELECT COUNT(*) AS n FROM ${table} WHERE volunteer_id = ?`, [V(5)])).toBe(
				0
			);
		}
		// Her confirmed place on the full Buvette shift went to the waiting list (BR-V-11).
		const waiting = await db.get<{ status: string }>(
			'SELECT status FROM volunteer_assignments WHERE id = ?',
			[A(7)]
		);
		expect(waiting?.status).toBe('confirmed');
	});

	it('creates a passwordless account for an anonymous application and notifies it (BR-V-07)', async () => {
		const onUserAutoCreated = vi.fn(async () => {});
		const ctx = { ...contextFor(null), services: { onUserAutoCreated } };
		const application = (await executeCommand(
			'register_volunteer',
			{
				eventId: TDC,
				payload: { name: 'Nouvelle', email: 'Nouvelle@Example.com' },
				locale: 'en'
			},
			ctx,
			db
		)) as MyVolunteerApplication;

		const account = await db.get<{ id: string; locale: string; password_set: number }>(
			'SELECT id, locale, password_set FROM users WHERE email = ?',
			['Nouvelle@Example.com']
		);
		expect(account).toMatchObject({ locale: 'en', password_set: 0 });
		expect(onUserAutoCreated).toHaveBeenCalledOnce();
		const row = await db.get<{ user_id: string; status: string }>(
			'SELECT user_id, status FROM volunteers WHERE id = ?',
			[application.id]
		);
		expect(row).toEqual({ user_id: account?.id, status: 'pending' });
	});

	it('keeps the overview consistent with the lists (V-13)', async () => {
		const overview = (await executeCommand(
			'get_volunteering_overview',
			{ eventId: TDC },
			contextFor(ADMIN),
			db
		)) as VolunteeringOverview;
		const volunteers = (await executeCommand(
			'list_volunteers',
			{ eventId: TDC, perPage: 100 },
			contextFor(ADMIN),
			db
		)) as { items: Volunteer[] };
		expect(overview.volunteers).toEqual(volunteers.items);
		expect(overview.totals.confirmed).toBe(
			overview.shifts.reduce((sum, shift) => sum + shift.confirmed_count, 0)
		);
		expect(overview.totals.planned_minutes).toBe(
			volunteers.items.reduce((sum, v) => sum + v.planned_minutes, 0)
		);
	});

	it('lets a team lead check in, but not on another team (C.2)', async () => {
		const lead = contextFor(OWNER);
		const checked = (await executeCommand(
			'check_in_volunteer',
			{ assignmentId: A(2) },
			lead,
			db
		)) as VolunteerAssignment;
		expect(checked.checked_in_at).toBe('2026-01-15T10:30:00');
		await expect(
			executeCommand('check_in_volunteer', { assignmentId: A(5) }, lead, db)
		).rejects.toMatchObject({ code: 'forbidden' });
		// Their own shift (they volunteer on Billetterie): signing up elsewhere at the same time fails.
		await expect(
			executeCommand('sign_up_volunteer_shift', { shiftId: S(4) }, lead, db)
		).rejects.toMatchObject({ code: 'conflict', message: 'errors.volunteer_overlap' });
	});
});
