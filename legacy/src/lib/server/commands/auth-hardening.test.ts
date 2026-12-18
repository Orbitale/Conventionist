/** REVIEW-1 hardening of the auth commands: F-14 (rehash on login), F-16 (no waiting for mails). */
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { executeCommand } from '#lib/backend/commands/index.ts';
import type { CommandContext } from '#lib/backend/context.ts';
import { contextFor, createDemoDatabase, type TestDatabase } from '#lib/server/db/testing.ts';
import { needsRehash, verifyPassword } from '../auth/password.ts';
import { captureMails, stopCapturingMails } from '../mailer.ts';
import { serverCommands } from './index.ts';

describe('auth hardening (web target)', () => {
	let db: TestDatabase;

	beforeEach(async () => {
		db = await createDemoDatabase();
	});

	afterEach(() => {
		stopCapturingMails();
		db.close();
	});

	const ctx: CommandContext = {
		...contextFor(null),
		services: {
			origin: 'https://conventionist.test',
			session: { token: null, set: () => {}, clear: () => {} }
		}
	};
	const call = (command: string, params: Record<string, unknown>) =>
		executeCommand(command, params, ctx, db, serverCommands);
	const storedHash = async () =>
		String((await db.get('SELECT password FROM users WHERE username = ?', ['admin']))?.password);

	it('rehashes a password stored with older scrypt parameters after a login (F-14)', async () => {
		expect(needsRehash(await storedHash())).toBe(true);
		await call('login', { username: 'admin', password: 'admin' });
		const hash = await storedHash();
		expect(needsRehash(hash)).toBe(false);
		expect(await verifyPassword('admin', hash)).toBe(true);
	});

	it('does not wait for the mail transport in request_password_reset (F-16)', async () => {
		let release!: () => void;
		// A transport that never finishes until released: the command must answer anyway.
		const sink = captureMails(
			() =>
				new Promise<void>((resolve) => {
					release = resolve;
				})
		);
		await expect(call('request_password_reset', { email: 'admin@test.localhost' })).resolves.toBe(
			null
		);
		expect(sink).toHaveLength(1);
		release();
	});
});
