import { randomBytes } from 'node:crypto';
import type { Cookies } from '@sveltejs/kit';
import type { SqlDriver } from '#lib/backend/driver.ts';
import { formatDbDateTime } from '#lib/backend/sql.ts';
import { hashToken } from './session.ts';
import { findHashedTokenUser, splitToken } from './tokens.ts';

/**
 * AUTH-011 (SPEC D-5): server-side "reset session", port of the legacy ResetPasswordBundle flow
 * (`ResetPasswordController::reset`: the token of the e-mail link is stored in the session, then
 * the browser is redirected to the URL without it).
 *
 * Opening `/password/reset/{token}` (web server, `hooks.server.ts`) stores the token in
 * `password_reset_sessions` as `selector` + `sha256(verifier)` (never in clear) under the SHA-256 of
 * a random value; that value is the `conventionist_reset` cookie (HttpOnly, SameSite=Strict,
 * 15 minutes). `check_password_reset` and `reset_password` read the cookie, never a token.
 */
export const RESET_COOKIE = 'conventionist_reset';
export const RESET_SESSION_LIFETIME_MS = 15 * 60 * 1000;

/** Stores the link token (valid or not: it is checked when used, as legacy) and returns the cookie value. */
export async function createResetSession(db: SqlDriver, token: string, now: Date): Promise<string> {
	const value = randomBytes(32).toString('base64url');
	const timestamp = formatDbDateTime(now);
	// Short-lived rows: purge the expired ones at each new link.
	await db.run('DELETE FROM password_reset_sessions WHERE expires_at <= ?', [timestamp]);
	const parts = splitToken(token) ?? { selector: '', hashedToken: '' };
	await db.run(
		`INSERT INTO password_reset_sessions (id, selector, hashed_token, created_at, expires_at)
		VALUES (?, ?, ?, ?, ?)`,
		[
			hashToken(value),
			parts.selector,
			parts.hashedToken,
			timestamp,
			formatDbDateTime(new Date(now.getTime() + RESET_SESSION_LIFETIME_MS))
		]
	);
	return value;
}

export type ResetSessionState =
	/** No cookie, or an unknown / expired reset session (legacy: no token in session → 404). */
	| { status: 'missing' }
	/** The stored token is unknown, expired or already used (legacy: "problem validating" flash). */
	| { status: 'invalid' }
	| { status: 'valid'; userId: string };

export async function readResetSession(
	db: SqlDriver,
	value: string | null | undefined,
	now: Date
): Promise<ResetSessionState> {
	if (!value) {
		return { status: 'missing' };
	}
	const row = await db.get<{ selector: string; hashed_token: string; expires_at: string }>(
		'SELECT selector, hashed_token, expires_at FROM password_reset_sessions WHERE id = ?',
		[hashToken(value)]
	);
	if (!row || row.expires_at <= formatDbDateTime(now)) {
		return { status: 'missing' };
	}
	const userId = row.selector
		? await findHashedTokenUser(db, 'reset_password_requests', row.selector, row.hashed_token, now)
		: null;
	return userId ? { status: 'valid', userId } : { status: 'invalid' };
}

export async function deleteResetSession(db: SqlDriver, value: string): Promise<void> {
	await db.run('DELETE FROM password_reset_sessions WHERE id = ?', [hashToken(value)]);
}

const cookieOptions = (secure: boolean) =>
	({ path: '/', httpOnly: true, sameSite: 'strict', secure }) as const;

/**
 * `Set-Cookie` value of a new reset session, for the redirect response built by the server hook
 * (a response returned by `handle` itself does not get the `cookies.set` headers).
 */
export function serializeResetCookie(cookies: Cookies, value: string, secure: boolean): string {
	return cookies.serialize(RESET_COOKIE, value, {
		...cookieOptions(secure),
		maxAge: RESET_SESSION_LIFETIME_MS / 1000
	});
}

export function clearResetCookie(cookies: Cookies, secure = true): void {
	cookies.delete(RESET_COOKIE, cookieOptions(secure));
}
