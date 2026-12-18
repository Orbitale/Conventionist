import type { RequestEvent } from '@sveltejs/kit';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { DEMO_FIXTURES, loadFixtures } from '#lib/backend/fixtures.ts';
import { createTestDatabase, OWNER, type TestDatabase } from '#lib/server/db/testing.ts';
import { rateLimiter } from '#lib/server/rate-limit.ts';
import type { CurrentUser } from '#lib/types.ts';

let db: TestDatabase;

vi.mock('#lib/server/db/index.ts', () => ({ getDatabase: () => Promise.resolve(db) }));

const { POST } = await import('./+server.ts');

function call(command: string, body: unknown, ip = '10.0.0.1', user: CurrentUser | null = null) {
	const url = new URL(`http://localhost/api/commands/${command}`);
	const jar = new Map<string, string>();
	return POST({
		params: { command },
		request: new Request(url, {
			method: 'POST',
			headers: { 'content-type': 'application/json' },
			body: JSON.stringify(body)
		}),
		url,
		cookies: {
			get: (name: string) => jar.get(name),
			set: (name: string, value: string) => jar.set(name, value),
			delete: (name: string) => jar.delete(name)
		},
		locals: { user },
		getClientAddress: () => ip
	} as unknown as RequestEvent<{ command: string }, '/api/commands/[command]'>);
}

describe('rate limiting of the HTTP API (F-05)', () => {
	beforeEach(async () => {
		db = await createTestDatabase();
		await loadFixtures(db, DEMO_FIXTURES);
		rateLimiter.clear();
	});

	afterEach(() => {
		rateLimiter.clear();
		db.close();
	});

	it('answers 429 too_many_requests on the 6th failed login, with Retry-After', async () => {
		for (let i = 0; i < 5; i++) {
			expect((await call('login', { username: 'admin', password: 'wrong' })).status).toBe(422);
		}
		const response = await call('login', { username: 'admin', password: 'admin' });
		expect(response.status).toBe(429);
		expect(Number(response.headers.get('retry-after'))).toBeGreaterThan(0);
		expect(await response.json()).toEqual({
			error: { code: 'too_many_requests', message: 'errors.too_many_requests' }
		});
		// Another client IP can still log in.
		expect((await call('login', { username: 'admin', password: 'admin' }, '10.0.0.2')).status).toBe(
			200
		);
	});

	it('resets the account counter after a successful login', async () => {
		for (let i = 0; i < 4; i++) {
			await call('login', { username: 'admin', password: 'wrong' });
		}
		expect((await call('login', { username: 'admin', password: 'admin' })).status).toBe(200);
		for (let i = 0; i < 5; i++) {
			expect((await call('login', { username: 'admin', password: 'wrong' })).status).toBe(422);
		}
	});

	it('throttles account-creating public forms, anonymous or logged in (N-01)', async () => {
		const body = {
			scheduledActivityId: 'missing',
			payload: { email: 'new@x.y', name: 'x', number_of_attendees: 1 }
		};
		for (let i = 0; i < 5; i++) {
			expect((await call('register_attendee', body)).status).toBe(404);
		}
		expect((await call('register_attendee', body)).status).toBe(429);
		expect((await call('register_attendee', body, '10.0.0.1', OWNER)).status).toBe(429);
	});

	it('throttles a logged-in user logging in as another account (N-01)', async () => {
		for (let i = 0; i < 5; i++) {
			expect(
				(await call('login', { username: 'admin', password: 'wrong' }, '10.0.0.3', OWNER)).status
			).toBe(422);
		}
		const response = await call(
			'login',
			{ username: 'admin', password: 'admin' },
			'10.0.0.3',
			OWNER
		);
		expect(response.status).toBe(429);
		expect(response.headers.get('retry-after')).not.toBeNull();
	});

	it('throttles request_password_reset and register for logged-in users too (N-01)', async () => {
		for (let i = 0; i < 25; i++) {
			const status = (
				await call(
					i % 2 ? 'request_password_reset' : 'register',
					i % 2 ? { email: `u${i}@x.y` } : { payload: { email: `u${i}@x.y` } },
					'10.0.0.4',
					OWNER
				)
			).status;
			expect(status).not.toBe(429);
		}
		expect(
			(await call('request_password_reset', { email: 'z@x.y' }, '10.0.0.4', OWNER)).status
		).toBe(429);
	});

	it('shares one budget per IPv6 /64 (N-02)', async () => {
		for (let i = 0; i < 5; i++) {
			expect(
				(await call('login', { username: 'admin', password: 'wrong' }, `2001:db8:1:2::${i + 1}`))
					.status
			).toBe(422);
		}
		expect(
			(await call('login', { username: 'admin', password: 'wrong' }, '2001:db8:1:2:ffff::9')).status
		).toBe(429);
		expect(
			(await call('login', { username: 'admin', password: 'wrong' }, '2001:db8:1:3::1')).status
		).toBe(422);
	});
});

describe('body size limit (F-06)', () => {
	it('answers 413 when adapter-node aborts an oversized body', async () => {
		const tooLarge = Object.assign(new Error('request body size exceeded BODY_SIZE_LIMIT'), {
			status: 413
		});
		const response = await POST({
			params: { command: 'create_venue' },
			request: {
				headers: new Headers({ 'content-type': 'application/json' }),
				text: () => Promise.reject(tooLarge)
			},
			locals: { user: null },
			cookies: { get: () => undefined },
			getClientAddress: () => '10.0.0.9'
		} as unknown as RequestEvent<{ command: string }, '/api/commands/[command]'>);
		expect(response.status).toBe(413);
		expect((await response.json()).error).toMatchObject({ message: 'errors.payload_too_large' });
	});
});
