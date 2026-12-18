import type { RequestEvent } from '@sveltejs/kit';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createDemoDatabase, type TestDatabase } from '#lib/server/db/testing.ts';
import { captureMails, stopCapturingMails, type MailMessage } from '#lib/server/mailer.ts';
import { SESSION_COOKIE } from '#lib/server/auth/session.ts';
import { rateLimiter } from '#lib/server/rate-limit.ts';

/**
 * Tauri app on a remote instance (docs/INSTANCES.md §3, §4): `src/hooks.server.ts` `handle` +
 * `POST /api/commands/[command]`, called like the Rust `remote_call` does: no cookie jar, the
 * session travels in `Authorization: Bearer <token>` and comes back in `X-Conventionist-Session`
 * when the request carries `X-Conventionist-Client: app`.
 */
let db: TestDatabase;

vi.mock('#lib/server/db/index.ts', () => ({ getDatabase: () => Promise.resolve(db) }));

const { POST } = await import('./+server.ts');
const { handle } = await import('../../../../hooks.server.ts');

interface CallOptions {
	token?: string | null;
	app?: boolean;
	/** Cookies of the request (browser); the ones set by the response are recorded in `setCookies`. */
	cookies?: Map<string, string>;
}

async function call(command: string, body: unknown = {}, options: CallOptions = {}) {
	const jar = options.cookies ?? new Map<string, string>();
	const setCookies: string[] = [];
	const cookies = {
		get: (name: string) => jar.get(name),
		getAll: () => [...jar].map(([name, value]) => ({ name, value })),
		set: (name: string, value: string) => {
			jar.set(name, value);
			setCookies.push(name);
		},
		delete: (name: string) => {
			jar.delete(name);
			setCookies.push(name);
		},
		serialize: (name: string, value: string) => `${name}=${value}; Path=/; HttpOnly`
	};
	const headers: Record<string, string> = {
		'content-type': 'application/json',
		accept: 'application/json'
	};
	if (options.app ?? true) {
		headers['x-conventionist-client'] = 'app';
	}
	if (options.token) {
		headers.authorization = `Bearer ${options.token}`;
	}
	const url = new URL(`http://localhost/api/commands/${command}`);
	const event = {
		params: { command },
		url,
		request: new Request(url, { method: 'POST', headers, body: JSON.stringify(body) }),
		cookies,
		locals: {},
		getClientAddress: () => '203.0.113.9'
	} as unknown as RequestEvent<{ command: string }, '/api/commands/[command]'>;
	const response = await handle({
		event,
		resolve: (e) => POST(e as typeof event) as Promise<Response>
	});
	return {
		status: response.status,
		body: (await response.json()) as unknown,
		session: response.headers.get('x-conventionist-session'),
		setCookies
	};
}

let mails: MailMessage[];

beforeEach(async () => {
	db = await createDemoDatabase();
	mails = captureMails();
	rateLimiter.clear();
});

afterEach(() => {
	stopCapturingMails();
	rateLimiter.clear();
	db.close();
});

describe('Tauri app client (docs/INSTANCES.md §4)', () => {
	it('login returns the token in X-Conventionist-Session; the bearer token authenticates', async () => {
		const login = await call('login', { username: 'admin', password: 'admin' });
		expect(login.status).toBe(200);
		expect(login.session).toMatch(/^[A-Za-z0-9_-]{20,}$/);
		// The cookie is still set, as for a browser.
		expect(login.setCookies).toContain(SESSION_COOKIE);

		const token = login.session as string;
		const me = await call('current_user', {}, { token });
		expect(me.body).toMatchObject({ username: 'admin', is_admin: true });
		// Nothing changed: no header.
		expect(me.session).toBeNull();
		expect((await call('list_users', {}, { token })).status).toBe(200);
		expect((await call('list_users')).status).toBe(401);
	});

	it('logout clears the session of the bearer token and sends an empty header', async () => {
		const token = (await call('login', { username: 'visitor', password: 'visitor' }))
			.session as string;
		const logout = await call('logout', {}, { token });
		expect(logout.status).toBe(200);
		expect(logout.session).toBe('');
		const after = await call('current_user', {}, { token });
		expect(after.body).toBeNull();
		// The token is unknown now: the app is told to forget it.
		expect(after.session).toBe('');
	});

	it('an unknown bearer token is anonymous and reported cleared', async () => {
		const anonymous = await call('current_user', {}, { token: 'not-a-session' });
		expect(anonymous).toMatchObject({ status: 200, body: null, session: '' });
		const refused = await call('list_venues', {}, { token: 'not-a-session' });
		expect(refused).toMatchObject({ status: 401, session: '' });
		// A login with a stale token replaces it: the new token wins over the clearing.
		const login = await call(
			'login',
			{ username: 'admin', password: 'admin' },
			{ token: 'not-a-session' }
		);
		expect(login.session).toMatch(/^[A-Za-z0-9_-]{20,}$/);
	});

	it('a login replacing a bearer session deletes the previous one', async () => {
		const first = (await call('login', { username: 'visitor', password: 'visitor' }))
			.session as string;
		const second = await call('login', { username: 'admin', password: 'admin' }, { token: first });
		expect(second.session).not.toBe(first);
		expect((await call('current_user', {}, { token: first })).body).toBeNull();
		expect((await call('current_user', {}, { token: second.session })).body).toMatchObject({
			username: 'admin'
		});
	});

	it('verify_email, which logs in, sends the token too (Q-11)', async () => {
		await call('register', {
			payload: {
				username: 'newbie',
				email: 'newbie@example.com',
				password: 'Correct-Horse-Battery-9',
				locale: 'en'
			}
		});
		const token = /token=([A-Za-z0-9_-]+)/.exec(mails[0].text)?.[1] as string;
		const verified = await call('verify_email', {
			token,
			username: 'newbie',
			password: 'Correct-Horse-Battery-9'
		});
		expect(verified.status).toBe(200);
		expect(verified.session).toMatch(/^[A-Za-z0-9_-]{20,}$/);
		expect((await call('current_user', {}, { token: verified.session })).body).toMatchObject({
			username: 'newbie'
		});
	});

	it('a valid cookie wins over the bearer token', async () => {
		const visitor = (await call('login', { username: 'visitor', password: 'visitor' }))
			.session as string;
		const admin = (await call('login', { username: 'admin', password: 'admin' })).session as string;
		const cookies = new Map([[SESSION_COOKIE, admin]]);
		const me = await call('current_user', {}, { token: visitor, cookies });
		expect(me.body).toMatchObject({ username: 'admin' });
		// An invalid cookie falls back to the bearer token, which stays valid (no clearing header).
		const stale = new Map([[SESSION_COOKIE, 'stale']]);
		const fallback = await call('current_user', {}, { token: visitor, cookies: stale });
		expect(fallback.body).toMatchObject({ username: 'visitor' });
		expect(fallback.session).toBeNull();
		expect(stale.has(SESSION_COOKIE)).toBe(false);
	});

	it('browsers (no X-Conventionist-Client) never get the session header', async () => {
		const login = await call('login', { username: 'admin', password: 'admin' }, { app: false });
		expect(login.status).toBe(200);
		expect(login.session).toBeNull();
		const cookies = new Map([[SESSION_COOKIE, 'stale']]);
		const stale = await call('current_user', {}, { app: false, cookies });
		expect(stale.session).toBeNull();
		expect(cookies.has(SESSION_COOKIE)).toBe(false);
		// The bearer token is accepted without the app header too (same sessions).
		const token = (await call('login', { username: 'admin', password: 'admin' })).session as string;
		const me = await call('current_user', {}, { app: false, token });
		expect(me).toMatchObject({ body: { username: 'admin' }, session: null });
		const logout = await call('logout', {}, { app: false, token });
		expect(logout.session).toBeNull();
		expect((await call('current_user', {}, { token })).body).toBeNull();
	});
});
