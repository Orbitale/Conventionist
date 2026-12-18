import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import {
	createTestDatabase,
	DRIVER_KINDS,
	FIXED_NOW,
	type TestDatabase
} from '#lib/server/db/testing.ts';
import { verifyPassword } from '#lib/server/auth/password.ts';
import { LOCAL_USER } from './context.ts';
import { DEMO_FIXTURES, loadFixtures, resetToFixtures, resolveFixtureValue } from './fixtures.ts';

describe('resolveFixtureValue', () => {
	it('converts JSON values to SQLite values', () => {
		expect(resolveFixtureValue(true, FIXED_NOW)).toBe(1);
		expect(resolveFixtureValue(false, FIXED_NOW)).toBe(0);
		expect(resolveFixtureValue(['ROLE_ADMIN'], FIXED_NOW)).toBe('["ROLE_ADMIN"]');
		expect(resolveFixtureValue({ table: 2 }, FIXED_NOW)).toBe('{"table":2}');
		expect(resolveFixtureValue(null, FIXED_NOW)).toBeNull();
		expect(resolveFixtureValue(5, FIXED_NOW)).toBe(5);
		expect(resolveFixtureValue('text', FIXED_NOW)).toBe('text');
	});

	it('resolves date placeholders with the local clock', () => {
		expect(resolveFixtureValue('$now', FIXED_NOW)).toBe('2026-01-15 10:30:00');
		expect(resolveFixtureValue('$today+100d 08:00:00', FIXED_NOW)).toBe('2026-04-25 08:00:00');
		expect(resolveFixtureValue('$today-15d 23:59:59', FIXED_NOW)).toBe('2025-12-31 23:59:59');
	});
});

describe.each(DRIVER_KINDS)('demo fixtures (%s)', (kind) => {
	let db: TestDatabase;

	beforeEach(async () => {
		db = await createTestDatabase(kind);
	});

	afterEach(() => db.close());

	const count = async (table: string) =>
		Number((await db.get<{ n: number }>(`SELECT COUNT(*) AS n FROM ${table}`))?.n);

	it('load on a fresh database with valid foreign keys', async () => {
		await loadFixtures(db, DEMO_FIXTURES, FIXED_NOW);
		expect(await db.query('PRAGMA foreign_key_check')).toEqual([]);
		for (const { table, rows } of DEMO_FIXTURES.tables) {
			const expected = rows.length + (table === 'users' ? 1 : 0); // + local admin
			expect(await count(table), table).toBe(expected);
		}
		expect(await db.get("SELECT starts_at FROM events WHERE slug = 'tdc'")).toEqual({
			starts_at: '2026-04-25 08:00:00'
		});
	});

	it('have time slots inside their event and without overlap per booth (OQ-032, BR-007, BR-008)', async () => {
		await loadFixtures(db, DEMO_FIXTURES, FIXED_NOW);
		expect(
			await db.query(
				`SELECT ts.id FROM time_slots ts JOIN events e ON e.id = ts.event_id
				WHERE ts.starts_at < e.starts_at OR ts.ends_at > e.ends_at OR ts.starts_at >= ts.ends_at`
			)
		).toEqual([]);
		expect(
			await db.query(
				`SELECT a.id FROM time_slots a JOIN time_slots b ON a.event_id = b.event_id
				AND a.booth_id = b.booth_id AND a.id <> b.id AND a.starts_at < b.ends_at AND a.ends_at > b.starts_at`
			)
		).toEqual([]);
	});

	it('can be reset, keeping users that are not part of the fixtures', async () => {
		await loadFixtures(db, DEMO_FIXTURES, FIXED_NOW);
		await db.run('DELETE FROM attendees');
		await db.run("UPDATE venues SET name = 'changed'");
		await resetToFixtures(db, DEMO_FIXTURES, FIXED_NOW);
		expect(await count('attendees')).toBe(1);
		expect(await db.query("SELECT id FROM venues WHERE name = 'changed'")).toEqual([]);
		expect(await db.get('SELECT id FROM users WHERE id = ?', [LOCAL_USER.id])).toBeDefined();
	});
});

describe('fixture users', () => {
	it('have scrypt hashes of their username as password', async () => {
		const users = DEMO_FIXTURES.tables.find((t) => t.table === 'users')!.rows;
		for (const user of users.filter((u) => ['admin', 'visitor'].includes(String(u.username)))) {
			expect(await verifyPassword(String(user.username), String(user.password))).toBe(true);
			expect(await verifyPassword('wrong', String(user.password))).toBe(false);
		}
	});
});
