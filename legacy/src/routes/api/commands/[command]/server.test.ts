import type { RequestEvent } from '@sveltejs/kit';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
	ADMIN,
	createTestDatabase,
	insertUsers,
	OTHER,
	OWNER,
	type TestDatabase
} from '#lib/server/db/testing.ts';
import type { CurrentUser } from '#lib/types.ts';
import { DEMO_FIXTURES, loadFixtures } from '#lib/backend/fixtures.ts';
import { resolveSession, SESSION_COOKIE } from '#lib/server/auth/session.ts';

let db: TestDatabase;

vi.mock('#lib/server/db/index.ts', () => ({ getDatabase: () => Promise.resolve(db) }));

const { POST } = await import('./+server.ts');

/** Minimal `Cookies` fake recording what the endpoint sets. */
function fakeCookies(initial: Record<string, string> = {}) {
	const jar = new Map(Object.entries(initial));
	const writes: { name: string; value: string | null; options: Record<string, unknown> }[] = [];
	return {
		jar,
		writes,
		get: (name: string) => jar.get(name),
		set: (name: string, value: string, options: Record<string, unknown>) => {
			jar.set(name, value);
			writes.push({ name, value, options });
		},
		delete: (name: string, options: Record<string, unknown>) => {
			jar.delete(name);
			writes.push({ name, value: null, options });
		}
	};
}

function call(
	command: string,
	body: unknown,
	{
		user = null,
		contentType = 'application/json',
		cookies = fakeCookies()
	}: {
		user?: CurrentUser | null;
		contentType?: string;
		cookies?: ReturnType<typeof fakeCookies>;
	} = {}
) {
	const url = new URL(`http://localhost/api/commands/${command}`);
	const request = new Request(url, {
		method: 'POST',
		headers: { 'content-type': contentType },
		body: typeof body === 'string' ? body : JSON.stringify(body)
	});
	return POST({
		params: { command },
		request,
		url,
		cookies,
		locals: { user }
	} as unknown as RequestEvent<{ command: string }, '/api/commands/[command]'>);
}

describe('POST /api/commands/[command]', () => {
	beforeEach(async () => {
		db = await createTestDatabase();
		await insertUsers(db);
	});

	afterEach(() => db.close());

	it('runs the command as the session user and returns its JSON result', async () => {
		const created = await call('create_venue', { payload: { name: 'CPC' } }, { user: OWNER });
		expect(created.status).toBe(200);
		const venue = await created.json();
		expect(venue).toMatchObject({ name: 'CPC', creator_ids: [OWNER.id] });

		const list = await call('list_venues', {}, { user: OWNER });
		expect(await list.json()).toMatchObject({ total: 1, items: [{ id: venue.id }] });
	});

	it('returns current_user, null for anonymous visitors', async () => {
		expect(await (await call('current_user', {})).json()).toBeNull();
		expect(await (await call('current_user', {}, { user: ADMIN })).json()).toEqual(ADMIN);
	});

	it.each([
		['unauthenticated', 'list_venues', {}, null, 401],
		['unknown_command', 'drop_everything', {}, ADMIN, 404],
		['invalid_params', 'get_venue', {}, ADMIN, 400],
		['not_found', 'get_venue', { venueId: 'missing' }, ADMIN, 404],
		['forbidden', 'delete_venue', { venueId: 'missing' }, OTHER, 403],
		['validation_failed', 'create_venue', { payload: { name: '' } }, ADMIN, 422]
	] as const)('maps %s errors to HTTP %s', async (code, command, body, user, status) => {
		const response = await call(command, body, { user });
		expect(response.status).toBe(status);
		expect((await response.json()).error).toMatchObject({ code });
	});

	it('returns the violations of validation errors', async () => {
		const response = await call('create_venue', { payload: { name: ' ' } }, { user: ADMIN });
		expect(await response.json()).toEqual({
			error: {
				code: 'validation_failed',
				message: 'errors.validation_failed',
				violations: [{ field: 'name', message: 'validators.name_blank' }]
			}
		});
	});

	it('maps a deletion blocked by children to 409', async () => {
		const venue = await (
			await call('create_venue', { payload: { name: 'CPC' } }, { user: ADMIN })
		).json();
		await db.run("INSERT INTO floors (id, name, venue_id) VALUES ('f', 'RDC', ?)", [venue.id]);
		const response = await call('delete_venue', { venueId: venue.id }, { user: ADMIN });
		expect(response.status).toBe(409);
	});

	it('requires a JSON content type (CSRF protection)', async () => {
		const response = await call('current_user', 'a=b', {
			contentType: 'application/x-www-form-urlencoded'
		});
		expect(response.status).toBe(415);
	});

	it('rejects malformed JSON and non-object bodies', async () => {
		expect((await call('current_user', '{nope')).status).toBe(400);
		expect((await call('current_user', '[1]')).status).toBe(400);
		expect((await call('current_user', '')).status).toBe(200);
	});

	it('logs in and out through the session cookie (AUTH-001, AUTH-003)', async () => {
		// Replace the test users by the fixture users (passwords = usernames).
		await db.run("DELETE FROM users WHERE username IN ('admin', 'ash', 'visitor')");
		await loadFixtures(db, DEMO_FIXTURES, new Date());
		const cookies = fakeCookies();
		const login = await call('login', { username: 'admin', password: 'admin' }, { cookies });
		expect(login.status).toBe(200);
		expect(await login.json()).toMatchObject({ username: 'admin', is_admin: true });
		expect(cookies.writes[0]).toMatchObject({
			name: SESSION_COOKIE,
			options: { httpOnly: true, sameSite: 'lax', path: '/', secure: false }
		});
		const token = cookies.jar.get(SESSION_COOKIE) as string;
		expect(await resolveSession(db, token, new Date())).toMatchObject({ username: 'admin' });

		const failed = await call('login', { username: 'admin', password: 'x' });
		expect(failed.status).toBe(422);

		const logout = await call('logout', {}, { cookies });
		expect(logout.status).toBe(200);
		expect(cookies.jar.has(SESSION_COOKIE)).toBe(false);
		expect(await resolveSession(db, token, new Date())).toBeNull();
	});

	it('serves the web-only admin commands (users)', async () => {
		const response = await call('list_users', {}, { user: ADMIN });
		expect(response.status).toBe(200);
		expect((await call('list_users', {}, { user: OWNER })).status).toBe(403);
	});

	it('hides internal errors', async () => {
		const spy = vi.spyOn(console, 'error').mockImplementation(() => undefined);
		db.close();
		const response = await call('list_venues', {}, { user: ADMIN });
		expect(response.status).toBe(500);
		expect(await response.json()).toEqual({
			error: { code: 'internal', message: 'errors.internal' }
		});
		expect(spy).toHaveBeenCalled();
		db = await createTestDatabase();
	});
});
