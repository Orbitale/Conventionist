import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import {
	ADMIN,
	createTestDatabase,
	FIXED_NOW,
	insertUsers,
	OWNER,
	type TestDatabase
} from '#lib/server/db/testing.ts';
import {
	bearerToken,
	createSession,
	isAppClient,
	deleteSession,
	hashToken,
	resolveSession,
	SESSION_LIFETIME_MS
} from './session.ts';

describe('sessions', () => {
	let db: TestDatabase;

	beforeEach(async () => {
		db = await createTestDatabase();
		await insertUsers(db);
	});

	afterEach(() => db.close());

	const later = (ms: number) => new Date(FIXED_NOW.getTime() + ms);

	it('resolves the user of a valid token, and stores only its hash', async () => {
		const token = await createSession(db, ADMIN.id, FIXED_NOW);
		expect(await resolveSession(db, token, FIXED_NOW)).toEqual(ADMIN);
		expect(await db.get('SELECT id FROM sessions')).toEqual({ id: hashToken(token) });
		expect(await resolveSession(db, 'unknown', FIXED_NOW)).toBeNull();
	});

	it('expires, and slides the expiry on use', async () => {
		const token = await createSession(db, OWNER.id, FIXED_NOW);
		expect(await resolveSession(db, token, later(SESSION_LIFETIME_MS - 1000))).toEqual(OWNER);
		// The previous use pushed the expiry.
		expect(await resolveSession(db, token, later(SESSION_LIFETIME_MS + 1000))).toEqual(OWNER);
		expect(await resolveSession(db, token, later(3 * SESSION_LIFETIME_MS))).toBeNull();
		expect(await db.query('SELECT id FROM sessions')).toEqual([]);
	});

	it('ignores users whose e-mail is not confirmed (UserChecker)', async () => {
		const token = await createSession(db, OWNER.id, FIXED_NOW);
		await db.run('UPDATE users SET email_confirmed_at = NULL WHERE id = ?', [OWNER.id]);
		expect(await resolveSession(db, token, FIXED_NOW)).toBeNull();
	});

	it('deletes sessions', async () => {
		const token = await createSession(db, OWNER.id, FIXED_NOW);
		await deleteSession(db, token);
		expect(await resolveSession(db, token, FIXED_NOW)).toBeNull();
	});
});

describe('app client headers (docs/INSTANCES.md §4)', () => {
	it('reads the bearer token', () => {
		expect(bearerToken(new Headers({ authorization: 'Bearer abc-DEF_1' }))).toBe('abc-DEF_1');
		expect(bearerToken(new Headers({ authorization: 'bearer   abc ' }))).toBe('abc');
		expect(bearerToken(new Headers({ authorization: 'Basic abc' }))).toBeNull();
		expect(bearerToken(new Headers({ authorization: 'Bearer a b' }))).toBeNull();
		expect(bearerToken(new Headers())).toBeNull();
	});

	it('recognises the Tauri app', () => {
		expect(isAppClient(new Headers({ 'x-conventionist-client': 'app' }))).toBe(true);
		expect(isAppClient(new Headers({ 'x-conventionist-client': 'App ' }))).toBe(true);
		expect(isAppClient(new Headers({ 'x-conventionist-client': 'browser' }))).toBe(false);
		expect(isAppClient(new Headers())).toBe(false);
	});
});
