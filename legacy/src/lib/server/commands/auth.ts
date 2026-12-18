/**
 * Authentication commands (AUTH-001..AUTH-011), web target only. Legacy: `AuthController`,
 * `AppFormAuthenticator`, `UserChecker`, `RegistrationController`, `RegistrationEmailVerifier`,
 * `ResetPasswordController`, `PasswordResetMailer`. Reset links: server-side reset session
 * (`../auth/reset-session.ts`, SPEC D-5).
 *
 * Cookies: the HTTP endpoint gives `ctx.services.session` (`SessionControl`); `login` calls
 * `session.set(token)` and `logout` calls `session.clear()`, the endpoint turning them into
 * `Set-Cookie` headers on the JSON response (see `src/lib/server/services.ts`).
 */
import { randomBytes } from 'node:crypto';
import type { Args } from '#lib/backend/args.ts';
import type { CommandDefinition } from '#lib/backend/commands/index.ts';
import type { CommandContext } from '#lib/backend/context.ts';
import type { Row, SqlDriver } from '#lib/backend/driver.ts';
import { BackendError, forbidden, notFound, validationFailed } from '#lib/backend/errors.ts';
import { formatDbDateTime, newId } from '#lib/backend/sql.ts';
import { collectViolations } from '#lib/backend/validation.ts';
import type { CurrentUser, EmailVerificationInfo, Violation } from '#lib/types.ts';
import { hashPassword, needsRehash, verifyPassword } from '../auth/password.ts';
import { validatePassword } from '#lib/backend/password-rules.ts';
import { deleteResetSession, readResetSession } from '../auth/reset-session.ts';
import { createSession, deleteSession, toCurrentUser } from '../auth/session.ts';
import { createToken, deleteTokens, findTokenUser, hasRecentToken } from '../auth/tokens.ts';
import {
	passwordResetEmail,
	resetPasswordUrl,
	setPasswordEmail,
	TOKEN_LIFETIME_MS,
	verificationEmail,
	verifyEmailUrl
} from '../emails.ts';
import { publicOrigin } from '../config.ts';
import { sendMail } from '../mailer.ts';
import { validateIdentity } from './users.ts';

const WEB = ['web'] as const;

/**
 * Hash verified when the user is unknown, so that both answers cost one scrypt (F-15): a hash of
 * random bytes generated at startup with the current parameters (nobody knows its password).
 */
let dummyHash: Promise<string> | undefined;
const getDummyHash = () => (dummyHash ??= hashPassword(randomBytes(32).toString('base64url')));

function readLocale(args: Args): string {
	const locale = args.string('locale', 'fr');
	return ['fr', 'en'].includes(locale) ? locale : 'fr';
}

/** Base URL of the e-mail links: the configured public origin only (F-01, never the request). */
function origin(ctx: CommandContext): string {
	return ctx.services?.origin ?? publicOrigin();
}

function session(ctx: CommandContext) {
	if (!ctx.services?.session) {
		throw new BackendError('internal', 'errors.internal');
	}
	return ctx.services.session;
}

/**
 * AUTH-007: verification e-mail with a 1-hour single-use link. `setPassword` (Q-07: account
 * without password) uses the "confirm your e-mail and choose your password" wording; the link is
 * the same, `verify_email` switches to its set-password mode by itself.
 */
export async function sendVerificationEmail(
	ctx: CommandContext,
	db: SqlDriver,
	user: { id: string; email: string; locale: string },
	setPassword = false
): Promise<void> {
	const token = await createToken(
		db,
		'email_verification_requests',
		user.id,
		ctx.now(),
		TOKEN_LIFETIME_MS
	);
	const url = verifyEmailUrl(origin(ctx), user.locale, token);
	await sendMail(
		setPassword
			? setPasswordEmail(user.email, user.locale, url)
			: verificationEmail(user.email, user.locale, url)
	);
}

/** Q-07: least delay between two `resend_set_password_email` e-mails to the same account. */
export const RESEND_THROTTLE_MS = 10 * 60 * 1000;

/**
 * AUTH-010: reset e-mail, unless a request was made less than one hour ago (BR-042 throttling,
 * silent). `force` skips the throttling (admin user creation). `background` does not wait for
 * the mail transport (F-16: the answer of `request_password_reset` must not take longer when the
 * account exists).
 */
export async function sendPasswordResetEmail(
	ctx: CommandContext,
	db: SqlDriver,
	user: { id: string; email: string; locale: string },
	force = false,
	background = false
): Promise<void> {
	const now = ctx.now();
	if (
		!force &&
		(await hasRecentToken(db, 'reset_password_requests', user.id, now, TOKEN_LIFETIME_MS))
	) {
		return;
	}
	// Expired requests are garbage.
	await db.run('DELETE FROM reset_password_requests WHERE user_id = ? AND expires_at <= ?', [
		user.id,
		formatDbDateTime(now)
	]);
	const token = await createToken(db, 'reset_password_requests', user.id, now, TOKEN_LIFETIME_MS);
	const sending = sendMail(
		passwordResetEmail(user.email, user.locale, resetPasswordUrl(origin(ctx), user.locale, token))
	);
	if (background) {
		sending.catch((error: unknown) => console.error('[mailer] sending failed', error));
		return;
	}
	await sending;
}

/**
 * The user row matching a username or e-mail (BR-028) and its password, else a form-level
 * `security.invalid_credentials` violation (one scrypt either way, F-15). Hashes made with older
 * cost parameters are upgraded (F-14).
 */
async function checkCredentials(db: SqlDriver, args: Args): Promise<Row> {
	const identifier = args.string('username').trim();
	const password = args.string('password');
	const row =
		(await db.get('SELECT * FROM users WHERE username = ?', [identifier])) ??
		(await db.get('SELECT * FROM users WHERE email = ? COLLATE NOCASE', [identifier]));
	// Q-07: an account without password (`password_set = 0`) never matches, at the same scrypt
	// cost as an unknown user (F-15).
	const hasPassword = !!row && Number(row.password_set) === 1;
	const valid = await verifyPassword(
		password,
		hasPassword ? String(row.password) : await getDummyHash()
	);
	if (!row || !hasPassword || !valid) {
		throw validationFailed([{ field: '', message: 'security.invalid_credentials' }]);
	}
	if (needsRehash(String(row.password))) {
		await db.run('UPDATE users SET password = ? WHERE id = ?', [
			await hashPassword(password),
			String(row.id)
		]);
	}
	return row;
}

/** Opens a session for the user row (replacing the request's session) and returns the user. */
async function openSession(ctx: CommandContext, db: SqlDriver, row: Row): Promise<CurrentUser> {
	const control = session(ctx);
	if (control.token) {
		await deleteSession(db, control.token);
	}
	control.set(await createSession(db, String(row.id), ctx.now()));
	return toCurrentUser({
		id: String(row.id),
		username: String(row.username),
		email: String(row.email),
		roles: String(row.roles),
		locale: String(row.locale),
		timezone: String(row.timezone)
	});
}

/** AUTH-001, BR-028 (username or e-mail), BR-029 (confirmed e-mail). */
async function login(ctx: CommandContext, db: SqlDriver, args: Args): Promise<CurrentUser> {
	const row = await checkCredentials(db, args);
	if (row.email_confirmed_at === null) {
		throw forbidden('authentication.error.user_email_not_confirmed');
	}
	return openSession(ctx, db, row);
}

/** AUTH-003 as a POST command (OQ-036). */
async function logout(ctx: CommandContext, db: SqlDriver): Promise<null> {
	const control = session(ctx);
	if (control.token) {
		await deleteSession(db, control.token);
	}
	control.clear();
	return null;
}

/** AUTH-006. */
async function register(ctx: CommandContext, db: SqlDriver, args: Args): Promise<null> {
	const payload = args.object('payload');
	const violations: Violation[] = [];
	const username = payload.string('username', '').trim();
	const email = payload.string('email', '').trim();
	const password = payload.string('password', '');
	await validateIdentity(db, username, email, violations);
	validatePassword(password, violations);
	const locale = readLocale(payload);
	collectViolations(violations);

	const id = newId();
	const now = formatDbDateTime(ctx.now());
	await db.run(
		`INSERT INTO users (id, username, email, roles, password, email_confirmed_at, locale, created_at, updated_at)
		VALUES (?, ?, ?, '[]', ?, NULL, ?, ?, ?)`,
		[id, username, email, await hashPassword(password), locale, now, now]
	);
	await sendVerificationEmail(ctx, db, { id, email, locale });
	return null;
}

/** The user row of a valid verification token, or a `token` violation. */
async function verificationTokenUser(
	ctx: CommandContext,
	db: SqlDriver,
	token: string
): Promise<Row> {
	const userId = await findTokenUser(db, 'email_verification_requests', token, ctx.now());
	const row = userId ? await db.get('SELECT * FROM users WHERE id = ?', [userId]) : undefined;
	if (!row) {
		throw validationFailed([{ field: 'token', message: 'validators.token_invalid' }]);
	}
	return row;
}

/**
 * Q-07: what the page of a verification link must ask for. `needs_password` = the account has no
 * password yet (auto-created by a public form, or by an admin without password): the page asks
 * for a new password; otherwise the AUTH-008 login form. Invalid/expired/used token →
 * `validation_failed` `{ field: 'token', message: 'validators.token_invalid' }`. Read-only.
 */
async function checkEmailVerification(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<EmailVerificationInfo> {
	const row = await verificationTokenUser(ctx, db, args.string('token').trim());
	return { needs_password: Number(row.password_set) === 0, username: String(row.username) };
}

/** BR-012 + AUTH-008 effects: e-mail confirmed, `created` schedules submitted, tokens used. */
async function confirmEmail(
	tx: SqlDriver,
	userId: string,
	now: string,
	passwordHash: string | null
): Promise<void> {
	if (passwordHash !== null) {
		await tx.run('UPDATE users SET password = ?, password_set = 1 WHERE id = ?', [
			passwordHash,
			userId
		]);
	}
	await tx.run(
		'UPDATE users SET email_confirmed_at = COALESCE(email_confirmed_at, ?), updated_at = ? WHERE id = ?',
		[now, now, userId]
	);
	await tx.run(
		`UPDATE scheduled_activities SET state = 'pending_review', updated_at = ?
		WHERE submitted_by_id = ? AND state = 'created'`,
		[now, userId]
	);
	await deleteTokens(tx, 'email_verification_requests', userId);
}

/**
 * AUTH-008 + BR-012. Two modes, chosen by the account of the token (`check_email_verification`):
 * - **set password** (Q-07, account with `password_set = 0`): `newPassword` (the single password
 *   rule, Q-08, violations on `newPassword`) becomes the password, the e-mail is confirmed; the
 *   token is checked first (`validators.token_invalid`);
 * - **login** (legacy `RegistrationController::verifyUserEmail`, SPEC D-5): the visitor proves
 *   they own the account with `username` (username or e-mail) + `password`, unless already logged
 *   in; the token must then belong to that account.
 * Either way the user is then logged in (Q-11: session cookie set, `CurrentUser` returned), except
 * a logged-in caller verifying their own account, whose session is kept. CSRF: the JSON-only API
 * (docs/COMMANDS.md §1.3) replaces the legacy form token, which was a no-op (OQ-001).
 */
async function verifyEmail(ctx: CommandContext, db: SqlDriver, args: Args): Promise<CurrentUser> {
	const token = args.string('token').trim();
	const now = formatDbDateTime(ctx.now());
	if (args.has('newPassword')) {
		const newPassword = args.string('newPassword');
		const row = await verificationTokenUser(ctx, db, token);
		if (Number(row.password_set) === 1) {
			// Accounts with a password use the login mode (the link cannot replace a password).
			throw validationFailed([{ field: 'token', message: 'validators.token_invalid' }]);
		}
		const violations: Violation[] = [];
		validatePassword(newPassword, violations, 'newPassword');
		collectViolations(violations);
		const hash = await hashPassword(newPassword);
		await db.transaction((tx) => confirmEmail(tx, String(row.id), now, hash));
		return openSession(ctx, db, row);
	}

	let row: Row;
	if (args.has('password') || !ctx.user) {
		row = await checkCredentials(db, args);
	} else {
		row = (await db.get('SELECT * FROM users WHERE id = ?', [ctx.user.id])) as Row;
	}
	const userId = String(row.id);
	const tokenUserId = await findTokenUser(db, 'email_verification_requests', token, ctx.now());
	if (!tokenUserId || tokenUserId !== userId) {
		throw validationFailed([{ field: 'token', message: 'validators.token_invalid' }]);
	}
	await db.transaction((tx) => confirmEmail(tx, userId, now, null));
	if (ctx.user?.id === userId) {
		return ctx.user;
	}
	return openSession(ctx, db, row);
}

/**
 * Q-07: sends the "confirm your e-mail and choose your password" e-mail again to the account of
 * `email` when it has no password yet (`password_set = 0`), unless one was sent less than
 * `RESEND_THROTTLE_MS` (10 minutes) ago. Always `null` (like `request_password_reset`: the answer
 * never tells whether anything was sent); blank e-mail → `validators.email_blank`.
 */
async function resendSetPasswordEmail(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<null> {
	const email = args.string('email').trim();
	if (email === '') {
		throw validationFailed([{ field: 'email', message: 'validators.email_blank' }]);
	}
	const row = await db.get(
		'SELECT id, email, locale FROM users WHERE email = ? COLLATE NOCASE AND password_set = 0',
		[email]
	);
	if (
		row &&
		!(await hasRecentToken(
			db,
			'email_verification_requests',
			String(row.id),
			ctx.now(),
			RESEND_THROTTLE_MS
		))
	) {
		const locale = args.has('locale') ? readLocale(args) : String(row.locale);
		await sendVerificationEmail(
			ctx,
			db,
			{ id: String(row.id), email: String(row.email), locale },
			true
		);
	}
	return null;
}

/**
 * QUIRKS-2 N-08: a new verification link for an account whose link expired or was already used.
 * The account is the logged-in caller's, else the one of `email` (case-insensitive). A link is
 * sent when the account still has something to confirm (`email_confirmed_at` empty, or no password
 * yet: then the set-password wording of Q-07) and no verification link was created for it in the
 * last `RESEND_THROTTLE_MS`. Always `null`: the answer never tells whether the account exists or
 * whether anything was sent. Anonymous call with a blank `email` → `validators.email_blank`.
 */
async function resendVerificationEmail(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<null> {
	const columns = 'id, email, locale, password_set, email_confirmed_at';
	let row: Row | undefined;
	if (ctx.user) {
		row = await db.get(`SELECT ${columns} FROM users WHERE id = ?`, [ctx.user.id]);
	} else {
		const email = args.has('email') ? args.string('email').trim() : '';
		if (email === '') {
			throw validationFailed([{ field: 'email', message: 'validators.email_blank' }]);
		}
		row = await db.get(`SELECT ${columns} FROM users WHERE email = ? COLLATE NOCASE`, [email]);
	}
	const needsPassword = Number(row?.password_set) === 0;
	if (
		row &&
		(row.email_confirmed_at === null || needsPassword) &&
		!(await hasRecentToken(
			db,
			'email_verification_requests',
			String(row.id),
			ctx.now(),
			RESEND_THROTTLE_MS
		))
	) {
		const locale = args.has('locale') ? readLocale(args) : String(row.locale);
		await sendVerificationEmail(
			ctx,
			db,
			{ id: String(row.id), email: String(row.email), locale },
			needsPassword
		);
	}
	return null;
}

/** AUTH-009: always `null`, whether the e-mail exists or not (BR-042). */
async function requestPasswordReset(ctx: CommandContext, db: SqlDriver, args: Args): Promise<null> {
	const email = args.string('email').trim();
	if (email === '') {
		throw validationFailed([{ field: 'email', message: 'validators.email_blank' }]);
	}
	const row = await db.get('SELECT id, email FROM users WHERE email = ? COLLATE NOCASE', [email]);
	if (row) {
		await sendPasswordResetEmail(
			ctx,
			db,
			{
				id: String(row.id),
				email: String(row.email),
				locale: readLocale(args)
			},
			false,
			true
		);
	}
	return null;
}

/** The reset session of the request (AUTH-011): `not_found` without one, token violation when invalid. */
async function resetSessionUser(ctx: CommandContext, db: SqlDriver): Promise<string> {
	const state = await readResetSession(db, ctx.services?.resetSession?.token, ctx.now());
	if (state.status === 'missing') {
		throw notFound('password_reset.no_session');
	}
	if (state.status === 'invalid') {
		throw validationFailed([{ field: 'token', message: 'validators.token_invalid' }]);
	}
	return state.userId;
}

/**
 * AUTH-011, token-less page (SPEC D-5): `null` when the reset session of the cookie holds a valid
 * token; `not_found` without reset session (legacy 404), `validation_failed` on `token` when the
 * token is invalid or expired (legacy: flash + back to the request page).
 */
async function checkPasswordReset(ctx: CommandContext, db: SqlDriver): Promise<null> {
	await resetSessionUser(ctx, db);
	return null;
}

/**
 * AUTH-011 (SPEC D-5): the token comes from the server-side reset session of the cookie, never
 * from the browser. Also confirms the e-mail (OQ-019: accounts auto-created by public forms prove
 * the address this way), closes the user's sessions and clears the reset session.
 */
async function resetPassword(ctx: CommandContext, db: SqlDriver, args: Args): Promise<null> {
	const password = args.string('password');
	const userId = await resetSessionUser(ctx, db);
	const violations: Violation[] = [];
	validatePassword(password, violations);
	collectViolations(violations);
	const hash = await hashPassword(password);
	const now = formatDbDateTime(ctx.now());
	const cookie = ctx.services?.resetSession?.token as string;
	await db.transaction(async (tx) => {
		await tx.run(
			`UPDATE users SET password = ?, password_set = 1,
				email_confirmed_at = COALESCE(email_confirmed_at, ?), updated_at = ? WHERE id = ?`,
			[hash, now, now, userId]
		);
		await deleteTokens(tx, 'reset_password_requests', userId);
		await tx.run('DELETE FROM sessions WHERE user_id = ?', [userId]);
		await deleteResetSession(tx, cookie);
	});
	ctx.services?.resetSession?.clear();
	return null;
}

export const authCommands: Record<string, CommandDefinition> = {
	login: { access: 'public', handler: login, targets: WEB },
	logout: { access: 'public', handler: logout, targets: WEB },
	register: { access: 'public', handler: register, targets: WEB },
	verify_email: { access: 'public', handler: verifyEmail, targets: WEB },
	check_email_verification: { access: 'public', handler: checkEmailVerification, targets: WEB },
	resend_set_password_email: { access: 'public', handler: resendSetPasswordEmail, targets: WEB },
	resend_verification_email: { access: 'public', handler: resendVerificationEmail, targets: WEB },
	request_password_reset: { access: 'public', handler: requestPasswordReset, targets: WEB },
	check_password_reset: { access: 'public', handler: checkPasswordReset, targets: WEB },
	reset_password: { access: 'public', handler: resetPassword, targets: WEB }
};
