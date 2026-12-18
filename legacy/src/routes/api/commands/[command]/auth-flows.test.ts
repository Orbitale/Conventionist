import type { RequestEvent } from '@sveltejs/kit';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createDemoDatabase, DEMO, type TestDatabase } from '#lib/server/db/testing.ts';
import { captureMails, stopCapturingMails, type MailMessage } from '#lib/server/mailer.ts';
import { RESET_COOKIE } from '#lib/server/auth/reset-session.ts';
import { SESSION_COOKIE, SESSION_LIFETIME_MS } from '#lib/server/auth/session.ts';
import { rateLimiter } from '#lib/server/rate-limit.ts';

/**
 * Auth flows through the real HTTP stack of the web target: `src/hooks.server.ts` `handle`
 * (session cookie → `locals.user`, security headers) + `POST /api/commands/[command]`, with a
 * browser-like cookie jar and the captured mailer. Ports of the legacy functional tests
 * `AuthControllerTest`, `RegistrationControllerTest`, `ResetPasswordControllerTest`,
 * `UserCheckerTest` (see docs/TEST-MAPPING.md).
 */
let db: TestDatabase;

vi.mock('#lib/server/db/index.ts', () => ({ getDatabase: () => Promise.resolve(db) }));

const { POST } = await import('./+server.ts');
const { handle } = await import('../../../../hooks.server.ts');

/** A browser: keeps the cookies set by the responses. */
function browser(ip = '203.0.113.1') {
	const jar = new Map<string, string>();
	const cookies = {
		get: (name: string) => jar.get(name),
		getAll: () => [...jar].map(([name, value]) => ({ name, value })),
		set: (name: string, value: string) => void jar.set(name, value),
		delete: (name: string) => void jar.delete(name),
		serialize: (name: string, value: string) => `${name}=${value}; Path=/; HttpOnly`
	};

	async function request(
		command: string,
		body: unknown = {},
		contentType = 'application/json'
	): Promise<Response> {
		const url = new URL(`http://localhost/api/commands/${command}`);
		const event = {
			params: { command },
			url,
			request: new Request(url, {
				method: 'POST',
				headers: { 'content-type': contentType },
				body: typeof body === 'string' ? body : JSON.stringify(body)
			}),
			cookies,
			locals: {},
			getClientAddress: () => ip
		} as unknown as RequestEvent<{ command: string }, '/api/commands/[command]'>;
		return handle({ event, resolve: (e) => POST(e as typeof event) as Promise<Response> });
	}

	async function call<T = unknown>(command: string, body: unknown = {}) {
		const response = await request(command, body);
		return { status: response.status, body: (await response.json()) as T, response };
	}

	/** Opens a page (GET) through the hook: `location` when it redirects, else the SPA shell. */
	async function open(href: string): Promise<{ status: number; location?: string }> {
		const url = new URL(href, 'http://localhost');
		const event = {
			url,
			request: new Request(url),
			cookies,
			locals: {},
			getClientAddress: () => ip
		} as unknown as RequestEvent;
		const response = await handle({ event, resolve: async () => new Response('spa') });
		const cookie = response.headers.get('set-cookie');
		if (cookie) {
			const [name, value] = cookie.split(';')[0].split('=');
			jar.set(name, value);
		}
		const location = response.headers.get('location');
		return location ? { status: response.status, location } : { status: response.status };
	}

	return { jar, request, call, open };
}

/** Satisfies the single password rule (QUIRKS-1 Q-08). */
const STRONG = 'Correct-Horse-Battery-9';

const tokenOf = (mail: MailMessage) => /token=([A-Za-z0-9_-]+)/.exec(mail.text)?.[1] as string;
/** Path of the reset link of an e-mail (`/password/reset/{token}`, AUTH-010). */
const resetLinkOf = (mail: MailMessage) =>
	new URL(
		/https?:\/\/\S+\/(?:password\/reset|mot-de-passe\/reinitialiser)\/[A-Za-z0-9_-]+/.exec(
			mail.text
		)?.[0] as string
	).pathname;

let mails: MailMessage[];

beforeEach(async () => {
	db = await createDemoDatabase();
	mails = captureMails();
	rateLimiter.clear();
});

afterEach(() => {
	stopCapturingMails();
	rateLimiter.clear();
	vi.useRealTimers();
	db.close();
});

describe('auth flows over HTTP (web target)', () => {
	it('register → login refused until verified → verify → login → logout (AUTH-006..AUTH-008, BR-029)', async () => {
		const client = browser();
		const register = await client.call('register', {
			payload: {
				username: 'newbie',
				email: 'newbie@example.com',
				password: STRONG,
				locale: 'en'
			}
		});
		expect(register).toMatchObject({ status: 200, body: null });
		expect(mails).toHaveLength(1);
		expect(mails[0].to).toBe('newbie@example.com');
		expect(mails[0].text).toMatch(/localhost\/verify-email\?token=|\/verify-email\?token=/);

		// UserCheckerTest: the password is right but the e-mail is not confirmed.
		const refused = await client.call('login', { username: 'newbie', password: STRONG });
		expect(refused.status).toBe(403);
		expect(refused.body).toEqual({
			error: { code: 'forbidden', message: 'authentication.error.user_email_not_confirmed' }
		});
		expect(client.jar.has(SESSION_COOKIE)).toBe(false);

		// SPEC D-5 (legacy RegistrationControllerTest): the link shows a login form; the token alone
		// or wrong credentials do not confirm the address.
		const token = tokenOf(mails[0]);
		expect((await client.call('verify_email', { token })).status).toBe(400);
		const wrong = await client.call('verify_email', { token, username: 'newbie', password: 'x' });
		expect(wrong.status).toBe(422);
		expect(wrong.body).toMatchObject({
			error: { violations: [{ field: '', message: 'security.invalid_credentials' }] }
		});
		const verify = { token, username: 'newbie', password: STRONG };
		const verified = await client.call('verify_email', verify);
		expect(verified).toMatchObject({ status: 200, body: { username: 'newbie' } });
		// QUIRKS-1 Q-11: the verification logs the user in; the token is single-use.
		expect(client.jar.has(SESSION_COOKIE)).toBe(true);
		expect((await client.call('current_user')).body).toMatchObject({ username: 'newbie' });
		const reused = await client.call('verify_email', verify);
		expect(reused.status).toBe(422);
		expect(reused.body).toMatchObject({
			error: { violations: [{ field: 'token', message: 'validators.token_invalid' }] }
		});
		expect((await client.call('logout')).status).toBe(200);
		expect(client.jar.has(SESSION_COOKIE)).toBe(false);

		const login = await client.call('login', {
			username: 'NEWBIE@example.com',
			password: STRONG
		});
		expect(login).toMatchObject({ status: 200, body: { username: 'newbie', is_admin: false } });
		expect(client.jar.has(SESSION_COOKIE)).toBe(true);
		expect((await client.call('current_user')).body).toMatchObject({ username: 'newbie' });
		expect((await client.call('list_venues')).status).toBe(200);

		expect((await client.call('logout')).status).toBe(200);
		expect(client.jar.has(SESSION_COOKIE)).toBe(false);
		expect((await client.call('current_user')).body).toBeNull();
		expect((await client.call('list_venues')).status).toBe(401);
	});

	it('logs in as admin and reaches admin commands (legacy AuthControllerTest::testLogin)', async () => {
		const client = browser();
		expect((await client.call('list_users')).status).toBe(401);
		expect(
			(await client.call('login', { username: 'admin', password: 'admin' })).body
		).toMatchObject({
			username: 'admin',
			is_admin: true
		});
		expect((await client.call('list_users')).status).toBe(200);
	});

	it('a stolen cookie stops working after logout (AuthControllerTest::testLogout)', async () => {
		const client = browser();
		await client.call('login', { username: 'visitor', password: 'visitor' });
		const token = client.jar.get(SESSION_COOKIE) as string;
		await client.call('logout');
		const thief = browser();
		thief.jar.set(SESSION_COOKIE, token);
		expect((await thief.call('get_dashboard')).status).toBe(401);
		expect(thief.jar.has(SESSION_COOKIE)).toBe(false); // the hook clears unknown sessions
	});

	it('refuses bad credentials with one generic violation (AuthControllerTest::testFailedLogin, BR-028)', async () => {
		const client = browser();
		for (const credentials of [
			{ username: 'inexistent_data', password: 'inexistent_data' },
			{ username: 'admin', password: 'wrong' }
		]) {
			const response = await client.call('login', credentials);
			expect(response.status).toBe(422);
			expect(response.body).toEqual({
				error: {
					code: 'validation_failed',
					message: 'errors.validation_failed',
					violations: [{ field: '', message: 'security.invalid_credentials' }]
				}
			});
		}
	});

	it('the fixture user "unvalidated" cannot log in (BR-029)', async () => {
		const response = await browser().call('login', {
			username: 'unvalidated',
			password: 'unvalidated'
		});
		expect(response.status).toBe(403);
	});

	it('expires sessions after 7 days without activity (BR-053)', async () => {
		vi.useFakeTimers({ toFake: ['Date'] });
		vi.setSystemTime(new Date(2026, 0, 1, 12, 0, 0));
		const client = browser();
		await client.call('login', { username: 'ash', password: 'ash' });
		vi.setSystemTime(new Date(2026, 0, 6, 12, 0, 0));
		expect((await client.call('current_user')).body).toMatchObject({ username: 'ash' });
		// Sliding expiry: the visit on day 5 extended the session.
		vi.setSystemTime(
			new Date(new Date(2026, 0, 6, 12, 0, 0).getTime() + SESSION_LIFETIME_MS - 60_000)
		);
		expect((await client.call('current_user')).body).toMatchObject({ username: 'ash' });
		vi.setSystemTime(new Date(Date.now() + SESSION_LIFETIME_MS + 60_000));
		expect((await client.call('current_user')).body).toBeNull();
		expect(client.jar.has(SESSION_COOKIE)).toBe(false);
		expect((await client.call('get_dashboard')).status).toBe(401);
	});

	it('resets a password: generic answer, e-mail, strong password, old sessions dropped (AUTH-009..AUTH-011, BR-041, BR-042)', async () => {
		const victim = browser();
		await victim.call('login', { username: 'admin', password: 'admin' });
		const client = browser('198.51.100.7');

		expect(
			await client.call('request_password_reset', { email: 'nobody@example.com' })
		).toMatchObject({
			status: 200,
			body: null
		});
		expect(mails).toHaveLength(0);
		expect(
			(await client.call('request_password_reset', { email: 'ADMIN@test.localhost', locale: 'fr' }))
				.body
		).toBeNull();
		expect(mails).toHaveLength(1);
		expect(mails[0].to).toBe('admin@test.localhost');
		expect(resetLinkOf(mails[0])).toMatch(/^\/mot-de-passe\/reinitialiser\/[A-Za-z0-9_-]{60}$/);
		// BR-042: one request per hour, still answered the same way.
		expect(
			(await client.call('request_password_reset', { email: 'admin@test.localhost' })).body
		).toBeNull();
		expect(mails).toHaveLength(1);

		// SPEC D-5 (legacy ResetPasswordControllerTest): the token-less page needs a reset session.
		expect((await client.call('check_password_reset')).status).toBe(404);
		// Opening the link stores the token server-side and redirects to the URL without it.
		const link = resetLinkOf(mails[0]);
		expect(await client.open(link)).toEqual({
			status: 303,
			location: '/mot-de-passe/reinitialiser'
		});
		expect(client.jar.has(RESET_COOKIE)).toBe(true);
		expect(client.jar.get(RESET_COOKIE)).not.toContain(link.split('/').pop() as string);
		expect((await client.call('check_password_reset')).body).toBeNull();
		// Another browser has no reset session.
		const other = browser('198.51.100.8');
		expect(
			(await other.call('reset_password', { password: 'Correct-Horse-Battery-42!' })).status
		).toBe(404);

		const weak = await client.call('reset_password', { password: 'short' });
		expect(weak.status).toBe(422);
		const strong = 'Correct-Horse-Battery-42!';
		expect((await client.call('reset_password', { password: strong })).status).toBe(200);
		expect(client.jar.has(RESET_COOKIE)).toBe(false);
		expect((await client.call('reset_password', { password: strong })).status).toBe(404);
		// The link is single-use.
		await client.open(link);
		expect((await client.call('check_password_reset')).status).toBe(422);

		// All the sessions of the user are deleted and the old password is gone.
		expect((await victim.call('current_user')).body).toBeNull();
		expect((await client.call('login', { username: 'admin', password: 'admin' })).status).toBe(422);
		expect((await client.call('login', { username: 'admin', password: strong })).status).toBe(200);
	});

	it('redirects the reset links of every format without keeping the token (AUTH-011, F-17)', async () => {
		const client = browser();
		expect(await client.open('/password/reset/abc')).toEqual({
			status: 303,
			location: '/password/reset'
		});
		expect(await client.open('/en/reset-password?token=abc')).toEqual({
			status: 303,
			location: '/password/reset'
		});
		expect(await client.open('/fr/reset-password')).toEqual({
			status: 303,
			location: '/mot-de-passe/reinitialiser'
		});
		// An invalid token gives an invalid reset session (legacy: checked when used).
		expect((await client.call('check_password_reset')).status).toBe(422);
		// The token-less page itself is the SPA.
		expect(await client.open('/password/reset')).toEqual({ status: 200 });
	});

	it('confirms the e-mail of an unconfirmed user who resets the password (OQ-019)', async () => {
		const client = browser();
		await client.call('request_password_reset', { email: 'unvalidated@test.localhost' });
		const strong = 'Correct-Horse-Battery-42!';
		await client.open(resetLinkOf(mails[0]));
		await client.call('reset_password', { password: strong });
		expect((await client.call('login', { username: 'unvalidated', password: strong })).status).toBe(
			200
		);
	});

	it('throttles the password prompt of the verification link like the login (AUTH-008, F-05)', async () => {
		const client = browser();
		for (let i = 0; i < 5; i++) {
			const attempt = await client.call('verify_email', {
				token: 'x'.repeat(60),
				username: 'admin',
				password: 'nope'
			});
			expect(attempt.status).toBe(422);
		}
		const blocked = await client.call('verify_email', {
			token: 'x'.repeat(60),
			username: 'admin',
			password: 'admin'
		});
		expect(blocked.status).toBe(429);
	});

	it('throttles anonymous login attempts per account and IP with 429 (F-05)', async () => {
		const client = browser();
		for (let i = 0; i < 5; i++) {
			expect((await client.call('login', { username: 'admin', password: 'nope' })).status).toBe(
				422
			);
		}
		const blocked = await client.call('login', { username: 'admin', password: 'admin' });
		expect(blocked.status).toBe(429);
		expect(blocked.body).toMatchObject({ error: { code: 'too_many_requests' } });
		expect(Number(blocked.response.headers.get('Retry-After'))).toBeGreaterThan(0);
		// Another IP is not affected.
		expect(
			(await browser('192.0.2.50').call('login', { username: 'admin', password: 'admin' })).status
		).toBe(200);
	});

	it('throttles a logged-in client brute-forcing another account (N-01)', async () => {
		const client = browser();
		expect((await client.call('login', { username: 'visitor', password: 'visitor' })).status).toBe(
			200
		);
		expect(client.jar.has(SESSION_COOKIE)).toBe(true);
		for (let i = 0; i < 5; i++) {
			expect((await client.call('login', { username: 'admin', password: 'nope' })).status).toBe(
				422
			);
		}
		const blocked = await client.call('login', { username: 'admin', password: 'admin' });
		expect(blocked.status).toBe(429);
		expect(blocked.body).toMatchObject({ error: { code: 'too_many_requests' } });
		expect(Number(blocked.response.headers.get('Retry-After'))).toBeGreaterThan(0);
	});

	it('throttles account creation by a logged-in client: register flood (N-01)', async () => {
		const client = browser();
		await client.call('login', { username: 'visitor', password: 'visitor' });
		expect(client.jar.has(SESSION_COOKIE)).toBe(true);
		const register = (i: number, password = 'x') =>
			client.call('register', {
				payload: { username: `flood${i}`, email: `flood${i}@example.com`, password }
			});
		// The login above, one real registration (an e-mail is sent), then invalid ones (no scrypt
		// cost in the test): 25 throttled calls per IP and window, whatever the e-mail.
		expect((await register(0, STRONG)).status).toBe(200);
		for (let i = 1; i < 24; i++) {
			expect((await register(i)).status).toBe(422);
		}
		const blocked = await register(24, STRONG);
		expect(blocked.status).toBe(429);
		expect(blocked.body).toMatchObject({ error: { code: 'too_many_requests' } });
		expect(mails).toHaveLength(1);
		// The session itself still works for the other commands.
		expect((await client.call('current_user')).body).toMatchObject({ username: 'visitor' });
	});
});

describe('HTTP API hardening', () => {
	it('rejects non-JSON bodies with 415 (CSRF: no simple cross-site request)', async () => {
		const client = browser();
		for (const type of ['text/plain', 'application/x-www-form-urlencoded', 'multipart/form-data']) {
			const response = await client.request('logout', 'a=b', type);
			expect(response.status).toBe(415);
			expect((await response.json()).error.code).toBe('invalid_params');
		}
	});

	it('answers malformed JSON with 400 and unknown commands with 404', async () => {
		const client = browser();
		expect((await client.request('login', '{"username":')).status).toBe(400);
		expect((await client.request('login', '"just a string"')).status).toBe(400);
		const unknown = await client.call('drop_database');
		expect(unknown.status).toBe(404);
		expect(unknown.body).toMatchObject({ error: { code: 'unknown_command' } });
		// Local-only commands are unknown on the web target (REVIEW-1).
		await client.call('login', { username: 'admin', password: 'admin' });
		expect((await client.call('reset_demo_data')).status).toBe(404);
	});

	it('adds the security headers to every response (F-17)', async () => {
		const response = await browser().request('current_user');
		expect(response.headers.get('X-Content-Type-Options')).toBe('nosniff');
		expect(response.headers.get('X-Frame-Options')).toBe('DENY');
		expect(response.headers.get('Referrer-Policy')).toBe('no-referrer');
	});

	it('public form account: set-password link logs in, resend is throttled (QUIRKS-1 Q-07)', async () => {
		const client = browser('203.0.113.7');
		const submitted = await client.call('submit_activity_to_slot', {
			timeSlotId: DEMO.slots.s1000,
			locale: 'en',
			payload: { email: 'newbie@example.com', new_activity: { name: 'My board game' } }
		});
		expect(submitted.status).toBe(200);
		expect(mails).toHaveLength(1);
		expect(mails[0].subject).toBe('Hi! Please confirm your e-mail and choose your password');
		const token = tokenOf(mails[0]);
		expect((await client.call('check_email_verification', { token })).body).toEqual({
			needs_password: true,
			username: 'newbie'
		});
		const again = await client.call('register_attendee', {
			scheduledActivityId: DEMO.schedules.accepted,
			payload: { email: 'newbie@example.com', name: 'Newbie', number_of_attendees: 1 }
		});
		expect(again.body).toMatchObject({
			error: {
				violations: [
					{
						field: 'email',
						message: 'validators.email_requires_login',
						params: { password_not_set: 1 }
					}
				]
			}
		});
		expect(
			(await client.call('resend_set_password_email', { email: 'newbie@example.com' })).body
		).toBeNull();
		expect(mails).toHaveLength(1);

		const weak = await client.call('verify_email', { token, newPassword: 'secret123' });
		expect(weak.status).toBe(422);
		const verified = await client.call('verify_email', { token, newPassword: STRONG });
		expect(verified).toMatchObject({ status: 200, body: { username: 'newbie' } });
		expect(client.jar.has(SESSION_COOKIE)).toBe(true);
		expect((await client.call('current_user')).body).toMatchObject({ username: 'newbie' });
		// Now a regular account: the attendee form works while logged in.
		const registered = await client.call('register_attendee', {
			scheduledActivityId: DEMO.schedules.accepted,
			payload: { name: 'Newbie', number_of_attendees: 1 }
		});
		expect(registered.status).toBe(200);
		const twice = await client.call('register_attendee', {
			scheduledActivityId: DEMO.schedules.accepted,
			payload: { name: 'Newbie', number_of_attendees: 1 }
		});
		// QUIRKS-1 Q-03: dedicated code, HTTP 409.
		expect(twice).toMatchObject({
			status: 409,
			body: {
				error: {
					code: 'already_registered',
					message: 'event.error.already_registered_to_activity'
				}
			}
		});
	});

	it('throttles resend_set_password_email per e-mail (QUIRKS-1 Q-07)', async () => {
		const client = browser('203.0.113.8');
		for (let i = 0; i < 5; i++) {
			expect(
				(await client.call('resend_set_password_email', { email: 'someone@example.com' })).status
			).toBe(200);
		}
		const blocked = await client.call('resend_set_password_email', {
			email: 'SOMEONE@example.com'
		});
		expect(blocked.status).toBe(429);
	});

	it('throttles resend_verification_email per e-mail (QUIRKS-2 N-08)', async () => {
		const client = browser('203.0.113.10');
		for (let i = 0; i < 5; i++) {
			expect(
				(await client.call('resend_verification_email', { email: 'someone@example.com' })).status
			).toBe(200);
		}
		const blocked = await client.call('resend_verification_email', {
			email: 'SOMEONE@example.com'
		});
		expect(blocked.status).toBe(429);
	});

	it('pages of unknown entities answer 404 on the server (QUIRKS-1 Q-04)', async () => {
		const page = async (href: string, client = browser()) => {
			const url = new URL(href, 'http://localhost');
			const event = {
				url,
				request: new Request(url),
				cookies: { get: (name: string) => client.jar.get(name) },
				locals: {},
				getClientAddress: () => '203.0.113.9'
			} as unknown as RequestEvent;
			const response = await handle({
				event,
				resolve: async () =>
					new Response('<html>spa</html>', { headers: { 'content-type': 'text/html' } })
			});
			return { status: response.status, body: await response.text(), headers: response.headers };
		};
		expect((await page('/event/tdc')).status).toBe(200);
		const missing = await page('/event/nope');
		expect(missing.status).toBe(404);
		// The SPA still renders its "not found" state, with the security headers.
		expect(missing.body).toBe('<html>spa</html>');
		expect(missing.headers.get('x-frame-options')).toBe('DENY');
		expect((await page('/inscription/creneau/nope')).status).toBe(404);
		expect((await page('/register/activity/nope')).status).toBe(404);
		const unknownEvent = '/fr/admin/events/view/00000000-0000-4000-8000-0000000000ff';
		// Anonymous: the server sends them to the login page (QUIRKS-2 Q-35), no database lookup.
		const anonymous = await page(`${unknownEvent}?page=2`);
		expect(anonymous.status).toBe(303);
		expect(anonymous.headers.get('location')).toBe(
			`/connexion?target=${encodeURIComponent(`${unknownEvent}?page=2`)}`
		);
		expect(anonymous.headers.get('x-frame-options')).toBe('DENY');
		expect((await page('/en/admin')).headers.get('location')).toBe('/login?target=%2Fen%2Fadmin');
		// Not the back office: no redirect.
		expect((await page('/fr/administration')).status).toBe(200);
		const admin = browser();
		await admin.call('login', { username: 'admin', password: 'admin' });
		expect((await page(unknownEvent, admin)).status).toBe(404);
		expect(
			(await page('/fr/admin/events/edit/00000000-0000-4000-8000-0000000000ff', admin)).status
		).toBe(404);
		expect(
			(await page('/fr/admin/calendar/00000000-0000-4000-8000-0000000000ff', admin)).status
		).toBe(404);
		expect((await page(`/fr/admin/events/view/${DEMO.events.tdc}`, admin)).status).toBe(200);
		expect((await page('/fr/admin/events/new', admin)).status).toBe(200);
		expect((await page('/fr/admin/events/list', admin)).status).toBe(200);
	});
});
