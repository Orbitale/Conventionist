import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { executeCommand } from '#lib/backend/commands/index.ts';
import type { BackendError } from '#lib/backend/errors.ts';
import type { CommandContext, ResetSessionControl, SessionControl } from '#lib/backend/context.ts';
import { formatDbDateTime } from '#lib/backend/sql.ts';
import {
	ADMIN,
	contextFor,
	createDemoDatabase,
	DEMO,
	DRIVER_KINDS,
	FIXED_NOW,
	LOCAL,
	OWNER,
	type TestDatabase
} from '#lib/server/db/testing.ts';
import type { CurrentUser, Paginated, User } from '#lib/types.ts';
import { createResetSession } from '../auth/reset-session.ts';
import { resolveSession } from '../auth/session.ts';
import { captureMails, stopCapturingMails, type MailMessage } from '../mailer.ts';
import { sendVerificationEmail } from './auth.ts';
import { serverCommands } from './index.ts';

/** Satisfies the single password rule (QUIRKS-1 Q-08). */
const STRONG = 'Correct-Horse-Battery-9';

function fakeSession(token: string | null = null) {
	const state = { token, cookie: undefined as string | null | undefined };
	const control: SessionControl = {
		get token() {
			return state.token;
		},
		set: (value) => {
			state.cookie = value;
		},
		clear: () => {
			state.cookie = null;
		}
	};
	return { state, control };
}

/** Extracts the token of the first link of an e-mail (`?token=` or `/password/reset/{token}`). */
const tokenOf = (mail: MailMessage) =>
	decodeURIComponent(
		/(?:token=|\/password\/reset\/|\/mot-de-passe\/reinitialiser\/)([^"&\s)]+)/.exec(
			mail.text
		)?.[1] ?? ''
	);

/** The reset session cookie of the request (AUTH-011, SPEC D-5). */
function fakeResetSession(token: string | null) {
	const state = { cleared: false };
	const control: ResetSessionControl = {
		token,
		clear: () => {
			state.cleared = true;
		}
	};
	return { state, control };
}

describe.each(DRIVER_KINDS)('auth and user commands, web target (%s)', (kind) => {
	let db: TestDatabase;
	let mails: MailMessage[];

	beforeEach(async () => {
		db = await createDemoDatabase(kind);
		mails = captureMails();
	});

	afterEach(() => {
		stopCapturingMails();
		db.close();
	});

	const ctxWith = (
		user: CurrentUser | null,
		session = fakeSession().control,
		now = FIXED_NOW,
		resetSession: ResetSessionControl = fakeResetSession(null).control
	): CommandContext => ({
		...contextFor(user),
		now: () => now,
		services: {
			origin: 'https://conventionist.test',
			session,
			resetSession,
			// As `webServices()`: accounts created by public forms get the set-password e-mail (Q-07).
			onUserAutoCreated: (tx, created) =>
				sendVerificationEmail(ctxWith(null, session, now), tx, created, true)
		}
	});
	/** Opens the reset link of an e-mail: its token goes to a server-side reset session. */
	const openResetLink = async (mail: MailMessage, now = FIXED_NOW) =>
		fakeResetSession(await createResetSession(db, tokenOf(mail), now));
	const withReset = (reset: ReturnType<typeof fakeResetSession>, now = FIXED_NOW) =>
		ctxWith(null, undefined, now, reset.control);
	const call = <T>(ctx: CommandContext, command: string, params: Record<string, unknown> = {}) =>
		executeCommand(command, params, ctx, db, serverCommands) as Promise<T>;

	describe('login / logout (AUTH-001, AUTH-003, BR-028, BR-029)', () => {
		it('logs in with the username or the e-mail and sets the session cookie', async () => {
			for (const username of ['admin', 'admin@test.localhost']) {
				const session = fakeSession();
				const user = await call<CurrentUser>(ctxWith(null, session.control), 'login', {
					username,
					password: 'admin'
				});
				expect(user).toMatchObject({
					id: ADMIN.id,
					is_admin: true,
					roles: ['ROLE_USER', 'ROLE_ADMIN']
				});
				expect(typeof session.state.cookie).toBe('string');
				expect(await resolveSession(db, session.state.cookie as string, FIXED_NOW)).toMatchObject({
					id: ADMIN.id
				});
			}
		});

		it('rejects bad credentials with one generic violation', async () => {
			for (const [username, password] of [
				['admin', 'nope'],
				['ghost', 'admin']
			]) {
				await expect(call(ctxWith(null), 'login', { username, password })).rejects.toMatchObject({
					code: 'validation_failed',
					violations: [{ field: '', message: 'security.invalid_credentials' }]
				});
			}
		});

		it('refuses unconfirmed e-mails (legacy UserCheckerTest)', async () => {
			await expect(
				call(ctxWith(null), 'login', { username: 'unvalidated', password: 'unvalidated' })
			).rejects.toMatchObject({
				code: 'forbidden',
				message: 'authentication.error.user_email_not_confirmed'
			});
		});

		it('logs out: deletes the session and clears the cookie (OQ-036: POST command)', async () => {
			const login = fakeSession();
			await call(ctxWith(null, login.control), 'login', {
				username: 'visitor',
				password: 'visitor'
			});
			const logout = fakeSession(login.state.cookie as string);
			await expect(call(ctxWith(OWNER, logout.control), 'logout')).resolves.toBeNull();
			expect(logout.state.cookie).toBeNull();
			expect(await resolveSession(db, login.state.cookie as string, FIXED_NOW)).toBeNull();
		});

		it('does not exist in local targets', async () => {
			await expect(
				call(LOCAL, 'login', { username: 'admin', password: 'admin' })
			).rejects.toMatchObject({
				code: 'unknown_command'
			});
		});
	});

	describe('register / verify_email (AUTH-006..AUTH-008, BR-012)', () => {
		it('registers an unconfirmed user and sends the verification e-mail in their locale', async () => {
			await expect(
				call(ctxWith(null), 'register', {
					payload: { username: 'jane', email: 'jane@example.com', password: STRONG, locale: 'en' }
				})
			).resolves.toBeNull();
			const user = await db.get('SELECT email_confirmed_at, locale FROM users WHERE username = ?', [
				'jane'
			]);
			expect(user).toEqual({ email_confirmed_at: null, locale: 'en' });
			expect(mails).toHaveLength(1);
			expect(mails[0]).toMatchObject({
				to: 'jane@example.com',
				subject: 'Hi! Please confirm your e-mail'
			});
			expect(mails[0].text).toContain('https://conventionist.test/verify-email?token=');

			// SPEC D-5: the link alone is not enough, the account's password is required.
			const token = tokenOf(mails[0]);
			for (const [username, password] of [
				['jane', 'wrong'],
				['ghost', STRONG]
			]) {
				await expect(
					call(ctxWith(null), 'verify_email', { token, username, password })
				).rejects.toMatchObject({
					violations: [{ field: '', message: 'security.invalid_credentials' }]
				});
			}
			// Another account's credentials do not validate Jane's token.
			await expect(
				call(ctxWith(null), 'verify_email', { token, username: 'visitor', password: 'visitor' })
			).rejects.toMatchObject({
				violations: [{ field: 'token', message: 'validators.token_invalid' }]
			});
			expect(
				(await db.get('SELECT email_confirmed_at FROM users WHERE username = ?', ['jane']))
					?.email_confirmed_at
			).toBeNull();

			// QUIRKS-1 Q-11: the verified user is logged in at once.
			const session = fakeSession();
			await expect(
				call(ctxWith(null, session.control), 'verify_email', {
					token,
					username: 'jane@example.com',
					password: STRONG
				})
			).resolves.toMatchObject({ username: 'jane', is_admin: false });
			expect(await resolveSession(db, session.state.cookie as string, FIXED_NOW)).toMatchObject({
				username: 'jane'
			});
			expect(
				(await db.get('SELECT email_confirmed_at FROM users WHERE username = ?', ['jane']))
					?.email_confirmed_at
			).toBe(formatDbDateTime(FIXED_NOW));
			// Single use.
			await expect(
				call(ctxWith(null), 'verify_email', { token, username: 'jane', password: STRONG })
			).rejects.toMatchObject({
				violations: [{ field: 'token', message: 'validators.token_invalid' }]
			});
		});

		it('verifies a logged-in user without asking the password again (IS_AUTHENTICATED_FULLY)', async () => {
			await sendVerificationEmail(ctxWith(null), db, {
				id: OWNER.id,
				email: OWNER.email,
				locale: 'fr'
			});
			const session = fakeSession('current');
			await expect(
				call(ctxWith(OWNER, session.control), 'verify_email', { token: tokenOf(mails[0]) })
			).resolves.toMatchObject({ id: OWNER.id });
			// The current session is kept.
			expect(session.state.cookie).toBeUndefined();
			// Anonymous: credentials required.
			await expect(
				call(ctxWith(null), 'verify_email', { token: tokenOf(mails[0]) })
			).rejects.toMatchObject({ code: 'invalid_params' });
		});

		it('validates registration (BR-026, BR-041, OQ-021)', async () => {
			await expect(
				call(ctxWith(null), 'register', {
					payload: { username: 'admin', email: 'ASH@test.localhost', password: '123', locale: 'fr' }
				})
			).rejects.toMatchObject({
				violations: [
					{ field: 'username', message: 'validators.username_taken' },
					{ field: 'email', message: 'validators.email_taken' },
					// Q-08: the single rule, every violation at once.
					{ field: 'password', message: 'validators.password_min_length', params: { limit: 12 } },
					{ field: 'password', message: 'validators.password_too_weak' }
				]
			});
			await expect(
				call(ctxWith(null), 'register', {
					payload: { username: 'weak', email: 'weak@example.com', password: 'secret123' }
				})
			).rejects.toMatchObject({
				violations: [
					{ field: 'password', message: 'validators.password_min_length', params: { limit: 12 } },
					{ field: 'password', message: 'validators.password_too_weak' }
				]
			});
			await expect(
				call(ctxWith(null), 'register', { payload: { username: '', email: 'bad', password: '' } })
			).rejects.toMatchObject({
				violations: [
					{ field: 'username', message: 'validators.username_blank' },
					{ field: 'email', message: 'validators.email_invalid' },
					{ field: 'password', message: 'validators.password_blank' }
				]
			});
		});

		it('moves the created schedules to pending review on confirmation (legacy RegistrationEmailVerifierTest)', async () => {
			const session = fakeSession();
			await sendVerificationEmail(ctxWith(null, session.control), db, {
				id: DEMO.users.unvalidated,
				email: 'unvalidated@test.localhost',
				locale: 'fr'
			});
			await call(ctxWith(null), 'verify_email', {
				token: tokenOf(mails[0]),
				username: 'unvalidated',
				password: 'unvalidated'
			});
			const states = await db.query('SELECT state FROM scheduled_activities WHERE id IN (?, ?)', [
				DEMO.schedules.unvalidated1,
				DEMO.schedules.unvalidated2
			]);
			expect(states).toEqual([{ state: 'pending_review' }, { state: 'pending_review' }]);
		});

		it('refuses expired tokens (1 hour, BR-042)', async () => {
			await call(ctxWith(null), 'register', {
				payload: { username: 'late', email: 'late@example.com', password: STRONG }
			});
			const later = new Date(FIXED_NOW.getTime() + 3601 * 1000);
			await expect(
				call(ctxWith(null, undefined, later), 'verify_email', {
					token: tokenOf(mails[0]),
					username: 'late',
					password: STRONG
				})
			).rejects.toMatchObject({
				violations: [{ field: 'token', message: 'validators.token_invalid' }]
			});
		});
	});

	describe('password reset (AUTH-009..AUTH-011)', () => {
		it('always answers null, sends at most one e-mail per hour (BR-042)', async () => {
			await expect(
				call(ctxWith(null), 'request_password_reset', { email: 'ghost@x.y', locale: 'en' })
			).resolves.toBeNull();
			expect(mails).toHaveLength(0);
			await call(ctxWith(null), 'request_password_reset', {
				email: 'admin@test.localhost',
				locale: 'en'
			});
			await call(ctxWith(null), 'request_password_reset', {
				email: 'admin@test.localhost',
				locale: 'en'
			});
			expect(mails).toHaveLength(1);
			expect(mails[0].text).toContain('https://conventionist.test/password/reset/');
			const later = new Date(FIXED_NOW.getTime() + 3601 * 1000);
			await call(ctxWith(null, undefined, later), 'request_password_reset', {
				email: 'admin@test.localhost'
			});
			expect(mails).toHaveLength(2);
		});

		it('resets the password with a strong one, once (legacy ResetPasswordControllerTest)', async () => {
			await call(ctxWith(null), 'request_password_reset', {
				email: 'unvalidated@test.localhost',
				locale: 'fr'
			});
			expect(mails[0].text).toContain('https://conventionist.test/mot-de-passe/reinitialiser/');
			const reset = await openResetLink(mails[0]);
			await expect(call(withReset(reset), 'check_password_reset')).resolves.toBeNull();
			await expect(
				call(withReset(reset), 'reset_password', { password: 'weak' })
			).rejects.toMatchObject({
				violations: [
					{ field: 'password', message: 'validators.password_min_length', params: { limit: 12 } },
					{ field: 'password', message: 'validators.password_too_weak' }
				]
			});
			// A token sent by the browser is ignored: only the reset session counts (SPEC D-5).
			await expect(
				call(ctxWith(null), 'reset_password', {
					token: tokenOf(mails[0]),
					password: 'Correct-Horse-Battery-9'
				})
			).rejects.toMatchObject({ code: 'not_found', message: 'password_reset.no_session' });
			await call(withReset(reset), 'reset_password', { password: 'Correct-Horse-Battery-9' });
			expect(reset.state.cleared).toBe(true);
			expect(
				(await db.get<{ n: number }>('SELECT COUNT(*) AS n FROM password_reset_sessions'))?.n
			).toBe(0);
			// OQ-019: the reset proves the address.
			const session = fakeSession();
			await expect(
				call(ctxWith(null, session.control), 'login', {
					username: 'unvalidated',
					password: 'Correct-Horse-Battery-9'
				})
			).resolves.toMatchObject({ username: 'unvalidated' });
			// Single use: opening the link again gives an invalid reset session.
			const again = await openResetLink(mails[0]);
			await expect(call(withReset(again), 'check_password_reset')).rejects.toMatchObject({
				violations: [{ field: 'token', message: 'validators.token_invalid' }]
			});
			await expect(
				call(withReset(again), 'reset_password', { password: 'Correct-Horse-Battery-9' })
			).rejects.toMatchObject({
				violations: [{ field: 'token', message: 'validators.token_invalid' }]
			});
		});

		it('stores the link token hashed, for 15 minutes (AUTH-011, SPEC D-5)', async () => {
			await call(ctxWith(null), 'request_password_reset', { email: 'admin@test.localhost' });
			const token = tokenOf(mails[0]);
			const reset = await openResetLink(mails[0]);
			const row = await db.get<Record<string, string>>('SELECT * FROM password_reset_sessions');
			expect(JSON.stringify(row)).not.toContain(token.slice(20));
			expect(row?.id).not.toBe(reset.control.token);
			const later = new Date(FIXED_NOW.getTime() + 15 * 60 * 1000 + 1000);
			await expect(call(withReset(reset, later), 'check_password_reset')).rejects.toMatchObject({
				code: 'not_found'
			});
			await expect(call(ctxWith(null), 'check_password_reset')).rejects.toMatchObject({
				code: 'not_found'
			});
			const unknown = fakeResetSession('nope');
			await expect(call(withReset(unknown), 'check_password_reset')).rejects.toMatchObject({
				code: 'not_found'
			});
			const garbage = fakeResetSession(await createResetSession(db, 'short', FIXED_NOW));
			await expect(call(withReset(garbage), 'check_password_reset')).rejects.toMatchObject({
				violations: [{ field: 'token', message: 'validators.token_invalid' }]
			});
		});
	});

	describe('users (ADM-020, admin only)', () => {
		it('lists, gets and searches users', async () => {
			const list = await call<Paginated<User>>(ctxWith(ADMIN), 'list_users', {
				search: 'test.localhost'
			});
			expect(list.items.map((u) => u.username)).toEqual(['admin', 'ash', 'unvalidated', 'visitor']);
			expect(list.items[2]).toMatchObject({ email_confirmed: false, roles: ['ROLE_USER'] });
			await expect(call(ctxWith(OWNER), 'list_users')).rejects.toMatchObject({ code: 'forbidden' });
			await expect(call(ctxWith(ADMIN), 'get_user', { userId: 'x' })).rejects.toMatchObject({
				code: 'not_found'
			});
		});

		it('creates a confirmed user; reset e-mail only without password (BR-043, OQ-022)', async () => {
			const created = await call<User>(ctxWith(ADMIN), 'create_user', {
				payload: {
					username: 'orga',
					email: 'orga@example.com',
					password: '',
					roles: ['ROLE_ADMIN'],
					locale: 'en'
				}
			});
			expect(created).toMatchObject({
				email_confirmed: true,
				// Q-07: no password stored, explicitly.
				password_set: false,
				roles: ['ROLE_USER', 'ROLE_ADMIN'],
				locale: 'en'
			});
			expect(await db.get('SELECT password FROM users WHERE id = ?', [created.id])).toEqual({
				password: ''
			});
			expect(mails.map((m) => m.to)).toEqual(['orga@example.com']);
			await expect(
				call(ctxWith(null), 'login', { username: 'orga', password: '' })
			).rejects.toMatchObject({
				violations: [{ field: '', message: 'security.invalid_credentials' }]
			});
			// Q-08: a given password follows the single rule.
			await expect(
				call<User>(ctxWith(ADMIN), 'create_user', {
					payload: { username: 'orga2', email: 'orga2@example.com', password: 'secret', roles: [] }
				})
			).rejects.toMatchObject({
				violations: [
					{ field: 'password', message: 'validators.password_min_length', params: { limit: 12 } },
					{ field: 'password', message: 'validators.password_too_weak' }
				]
			});
			const withPassword = await call<User>(ctxWith(ADMIN), 'create_user', {
				payload: { username: 'orga2', email: 'orga2@example.com', password: STRONG, roles: [] }
			});
			expect(withPassword.password_set).toBe(true);
			expect(mails).toHaveLength(1);
			const session = fakeSession();
			await expect(
				call(ctxWith(null, session.control), 'login', { username: 'orga2', password: STRONG })
			).resolves.toMatchObject({ username: 'orga2' });
		});

		it('validates user creation (OQ-021)', async () => {
			await expect(
				call(ctxWith(ADMIN), 'create_user', {
					payload: { username: 'ash', email: 'admin@test.localhost', roles: [] }
				})
			).rejects.toMatchObject({
				violations: [
					{ field: 'username', message: 'validators.username_taken' },
					{ field: 'email', message: 'validators.email_taken' }
				]
			});
		});

		it('updates the confirmation and only adds roles (BR-025)', async () => {
			const updated = await call<User>(ctxWith(ADMIN), 'update_user', {
				userId: DEMO.users.unvalidated,
				payload: { email_confirmed: true, roles: ['ROLE_ADMIN'] }
			});
			expect(updated).toMatchObject({ email_confirmed: true, roles: ['ROLE_USER', 'ROLE_ADMIN'] });
			const again = await call<User>(ctxWith(ADMIN), 'update_user', {
				userId: DEMO.users.unvalidated,
				payload: { email_confirmed: false, roles: [] }
			});
			expect(again).toMatchObject({ email_confirmed: false, roles: ['ROLE_USER', 'ROLE_ADMIN'] });
		});
	});

	describe('accounts without password (QUIRKS-1 Q-07)', () => {
		const submit = (ctx: CommandContext, email: string) =>
			call(ctx, 'submit_activity_to_slot', {
				timeSlotId: DEMO.slots.s1000,
				locale: 'en',
				payload: { email, new_activity: { name: 'My board game' } }
			});
		const userRow = (email: string) =>
			db.get<Record<string, string | number | null>>(
				'SELECT id, password, password_set, email_confirmed_at FROM users WHERE email = ?',
				[email]
			);

		it('a public form creates an account without password; its link confirms and sets it', async () => {
			await submit(ctxWith(null), 'newbie@example.com');
			expect(await userRow('newbie@example.com')).toMatchObject({
				password: '',
				password_set: 0,
				email_confirmed_at: null
			});
			expect(mails).toHaveLength(1);
			expect(mails[0]).toMatchObject({
				to: 'newbie@example.com',
				subject: 'Hi! Please confirm your e-mail and choose your password'
			});
			expect(mails[0].text).toContain('https://conventionist.test/verify-email?token=');
			const token = tokenOf(mails[0]);

			// The page asks for a new password.
			await expect(call(ctxWith(null), 'check_email_verification', { token })).resolves.toEqual({
				needs_password: true,
				username: 'newbie'
			});
			// Nobody can log in, nor use the login mode of the link.
			for (const password of ['', '!', 'anything']) {
				await expect(
					call(ctxWith(null), 'login', { username: 'newbie', password })
				).rejects.toMatchObject({
					violations: [{ field: '', message: 'security.invalid_credentials' }]
				});
			}
			await expect(
				call(ctxWith(null), 'verify_email', { token, username: 'newbie', password: '' })
			).rejects.toMatchObject({
				violations: [{ field: '', message: 'security.invalid_credentials' }]
			});
			// Q-08 rule, every violation at once, on `newPassword`.
			await expect(
				call(ctxWith(null), 'verify_email', { token, newPassword: 'short' })
			).rejects.toMatchObject({
				violations: [
					{
						field: 'newPassword',
						message: 'validators.password_min_length',
						params: { limit: 12 }
					},
					{ field: 'newPassword', message: 'validators.password_too_weak' }
				]
			});
			await expect(
				call(ctxWith(null), 'verify_email', { token: 'x'.repeat(60), newPassword: STRONG })
			).rejects.toMatchObject({
				violations: [{ field: 'token', message: 'validators.token_invalid' }]
			});

			const session = fakeSession();
			await expect(
				call(ctxWith(null, session.control), 'verify_email', { token, newPassword: STRONG })
			).resolves.toMatchObject({ username: 'newbie', email: 'newbie@example.com' });
			expect(await resolveSession(db, session.state.cookie as string, FIXED_NOW)).toMatchObject({
				username: 'newbie'
			});
			expect(await userRow('newbie@example.com')).toMatchObject({
				password_set: 1,
				email_confirmed_at: formatDbDateTime(FIXED_NOW)
			});
			// BR-012: the proposal goes to review.
			expect(
				await db.get(
					`SELECT sa.state FROM scheduled_activities sa JOIN users u ON u.id = sa.submitted_by_id
					WHERE u.username = 'newbie'`
				)
			).toEqual({ state: 'pending_review' });
			await expect(
				call(ctxWith(null), 'login', { username: 'newbie', password: STRONG })
			).resolves.toMatchObject({ username: 'newbie' });
			// Single use.
			await expect(
				call(ctxWith(null), 'verify_email', { token, newPassword: STRONG })
			).rejects.toMatchObject({
				violations: [{ field: 'token', message: 'validators.token_invalid' }]
			});
		});

		it('accounts with a password keep the login mode of the link', async () => {
			await call(ctxWith(null), 'register', {
				payload: { username: 'jane', email: 'jane@example.com', password: STRONG }
			});
			const token = tokenOf(mails[0]);
			await expect(call(ctxWith(null), 'check_email_verification', { token })).resolves.toEqual({
				needs_password: false,
				username: 'jane'
			});
			// The link cannot replace an existing password.
			await expect(
				call(ctxWith(null), 'verify_email', { token, newPassword: 'Another-Strong-Pass-42' })
			).rejects.toMatchObject({
				violations: [{ field: 'token', message: 'validators.token_invalid' }]
			});
			await expect(
				call(ctxWith(null), 'check_email_verification', { token: 'nope' })
			).rejects.toMatchObject({
				violations: [{ field: 'token', message: 'validators.token_invalid' }]
			});
		});

		it('resends a verification link for an expired or used one (QUIRKS-2 N-08, throttled)', async () => {
			await call(ctxWith(null), 'register', {
				payload: { username: 'jane', email: 'jane@example.com', password: STRONG, locale: 'en' }
			});
			expect(mails).toHaveLength(1);
			// Throttled: the first link is less than 10 minutes old.
			await expect(
				call(ctxWith(null), 'resend_verification_email', { email: 'jane@example.com' })
			).resolves.toBeNull();
			expect(mails).toHaveLength(1);
			const later = new Date(FIXED_NOW.getTime() + 11 * 60 * 1000);
			await call(ctxWith(null, undefined, later), 'resend_verification_email', {
				email: ' JANE@example.com '
			});
			expect(mails).toHaveLength(2);
			expect(mails[1]).toMatchObject({
				to: 'jane@example.com',
				subject: 'Hi! Please confirm your e-mail'
			});
			await expect(
				call(ctxWith(null, undefined, later), 'check_email_verification', {
					token: tokenOf(mails[1])
				})
			).resolves.toEqual({ needs_password: false, username: 'jane' });

			// A logged-in caller gets their own link, whatever `email` says.
			const jane = (await userRow('jane@example.com')) as { id: string };
			const evenLater = new Date(FIXED_NOW.getTime() + 22 * 60 * 1000);
			await call(
				ctxWith({ ...ADMIN, id: jane.id, username: 'jane', is_admin: false }, undefined, evenLater),
				'resend_verification_email',
				{ email: 'ghost@example.com' }
			);
			expect(mails).toHaveLength(3);
			expect(mails[2].to).toBe('jane@example.com');

			// Confirmed accounts and unknown e-mails: nothing sent, same answer.
			for (const email of ['ghost@example.com', 'visitor@test.localhost']) {
				await expect(
					call(ctxWith(null, undefined, evenLater), 'resend_verification_email', { email })
				).resolves.toBeNull();
			}
			expect(mails).toHaveLength(3);
			await expect(call(ctxWith(null), 'resend_verification_email', {})).rejects.toMatchObject({
				violations: [{ field: 'email', message: 'validators.email_blank' }]
			});
			await expect(
				call(LOCAL, 'resend_verification_email', { email: 'jane@example.com' })
			).rejects.toMatchObject({ code: 'unknown_command' });
		});

		it('flags existing accounts without password on public forms and resends the e-mail (throttled)', async () => {
			await submit(ctxWith(null), 'newbie@example.com');
			expect(mails).toHaveLength(1);
			await expect(submit(ctxWith(null), 'NEWBIE@example.com')).rejects.toMatchObject({
				violations: [
					{
						field: 'email',
						message: 'validators.email_requires_login',
						params: { password_not_set: 1 }
					}
				]
			});
			// An account with a password: no flag.
			const error = (await submit(ctxWith(null), 'visitor@test.localhost').catch(
				(e: unknown) => e
			)) as BackendError;
			expect(error.violations).toEqual([
				{ field: 'email', message: 'validators.email_requires_login' }
			]);

			// Throttled: the first e-mail is less than 10 minutes old.
			await expect(
				call(ctxWith(null), 'resend_set_password_email', { email: 'newbie@example.com' })
			).resolves.toBeNull();
			expect(mails).toHaveLength(1);
			const later = new Date(FIXED_NOW.getTime() + 11 * 60 * 1000);
			await call(ctxWith(null, undefined, later), 'resend_set_password_email', {
				email: ' Newbie@Example.com ',
				locale: 'fr'
			});
			expect(mails).toHaveLength(2);
			expect(mails[1]).toMatchObject({
				to: 'newbie@example.com',
				subject: 'Bonjour, veuillez confirmer votre adresse e-mail et choisir votre mot de passe'
			});
			await expect(
				call(ctxWith(null, undefined, later), 'check_email_verification', {
					token: tokenOf(mails[1])
				})
			).resolves.toMatchObject({ needs_password: true });
			// Unknown e-mails and accounts with a password: nothing sent, same answer.
			for (const email of ['ghost@example.com', 'visitor@test.localhost']) {
				await expect(
					call(ctxWith(null, undefined, later), 'resend_set_password_email', { email })
				).resolves.toBeNull();
			}
			expect(mails).toHaveLength(2);
			await expect(
				call(ctxWith(null), 'resend_set_password_email', { email: ' ' })
			).rejects.toMatchObject({
				violations: [{ field: 'email', message: 'validators.email_blank' }]
			});
			await expect(
				call(LOCAL, 'resend_set_password_email', { email: 'newbie@example.com' })
			).rejects.toMatchObject({ code: 'unknown_command' });
		});

		it('a password reset also sets the password of such an account', async () => {
			await submit(ctxWith(null), 'newbie@example.com');
			await call(ctxWith(null), 'request_password_reset', { email: 'newbie@example.com' });
			const reset = await openResetLink(mails[1]);
			await call(withReset(reset), 'reset_password', { password: STRONG });
			expect(await userRow('newbie@example.com')).toMatchObject({
				password_set: 1,
				email_confirmed_at: formatDbDateTime(FIXED_NOW)
			});
		});
	});
});
