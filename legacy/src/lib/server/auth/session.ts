import { createHash, randomBytes } from 'node:crypto';
import type { Cookies } from '@sveltejs/kit';
import type { SqlDriver } from '#lib/backend/driver.ts';
import { formatDbDateTime, parseJson } from '#lib/backend/sql.ts';
import type { CurrentUser, Role } from '#lib/types.ts';

/**
 * Opaque session tokens (web target). The cookie holds a random token; the database only stores
 * its SHA-256, so a leaked database does not leak usable sessions. Sessions slide: each use
 * pushes the expiry (legacy `remember_me` lifetime: 7 days).
 */
export const SESSION_COOKIE = 'conventionist_session';
export const SESSION_LIFETIME_MS = 7 * 24 * 3600 * 1000;
/** Do not rewrite the session row on every request. */
const REFRESH_AFTER_MS = 3600 * 1000;

export function hashToken(token: string): string {
	return createHash('sha256').update(token).digest('hex');
}

export async function createSession(db: SqlDriver, userId: string, now: Date): Promise<string> {
	const token = randomBytes(32).toString('base64url');
	const timestamp = formatDbDateTime(now);
	// F-13: expired sessions are purged in bulk at each login.
	await db.run('DELETE FROM sessions WHERE expires_at <= ?', [timestamp]);
	await db.run(
		'INSERT INTO sessions (id, user_id, created_at, expires_at, last_seen_at) VALUES (?, ?, ?, ?, ?)',
		[
			hashToken(token),
			userId,
			timestamp,
			formatDbDateTime(new Date(now.getTime() + SESSION_LIFETIME_MS)),
			timestamp
		]
	);
	return token;
}

interface SessionRow {
	session_id: string;
	expires_at: string;
	last_seen_at: string;
	id: string;
	username: string;
	email: string;
	roles: string;
	locale: string;
	timezone: string;
	email_confirmed_at: string | null;
}

export function toCurrentUser(row: {
	id: string;
	username: string;
	email: string;
	roles: string;
	locale: string;
	timezone: string;
}): CurrentUser {
	const roles = Array.from(new Set<Role>(['ROLE_USER', ...parseJson<Role[]>(row.roles, [])]));
	return {
		id: row.id,
		username: row.username,
		email: row.email,
		roles,
		locale: row.locale,
		timezone: row.timezone,
		is_admin: roles.includes('ROLE_ADMIN')
	};
}

/**
 * The user of a valid session token, or `null` (unknown, expired, or e-mail not confirmed).
 * `onRefresh` is called when the expiry was pushed (the caller renews the cookie Max-Age, F-13).
 */
export async function resolveSession(
	db: SqlDriver,
	token: string,
	now: Date,
	onRefresh?: () => void
): Promise<CurrentUser | null> {
	const row = await db.get<SessionRow>(
		`SELECT s.id AS session_id, s.expires_at, s.last_seen_at,
			u.id, u.username, u.email, u.roles, u.locale, u.timezone, u.email_confirmed_at
		FROM sessions s JOIN users u ON u.id = s.user_id
		WHERE s.id = ?`,
		[hashToken(token)]
	);
	const timestamp = formatDbDateTime(now);
	if (!row || row.expires_at <= timestamp) {
		if (row) {
			await db.run('DELETE FROM sessions WHERE id = ?', [row.session_id]);
		}
		return null;
	}
	// `UserChecker::checkPostAuth`: unconfirmed e-mails cannot be authenticated.
	if (!row.email_confirmed_at) {
		return null;
	}
	const lastSeen = new Date(row.last_seen_at.replace(' ', 'T')).getTime();
	if (now.getTime() - lastSeen > REFRESH_AFTER_MS) {
		await db.run('UPDATE sessions SET last_seen_at = ?, expires_at = ? WHERE id = ?', [
			timestamp,
			formatDbDateTime(new Date(now.getTime() + SESSION_LIFETIME_MS)),
			row.session_id
		]);
		onRefresh?.();
	}
	return toCurrentUser(row);
}

export async function deleteSession(db: SqlDriver, token: string): Promise<void> {
	await db.run('DELETE FROM sessions WHERE id = ?', [hashToken(token)]);
}

export function setSessionCookie(cookies: Cookies, token: string, secure: boolean): void {
	cookies.set(SESSION_COOKIE, token, {
		path: '/',
		httpOnly: true,
		sameSite: 'lax',
		secure,
		maxAge: SESSION_LIFETIME_MS / 1000
	});
}

/**
 * Clients of the Tauri app talking to a remote instance (docs/INSTANCES.md §4) send
 * `X-Conventionist-Client: app` and authenticate with `Authorization: Bearer <token>` instead of
 * the cookie; the server mirrors every session cookie it sets or clears in the
 * `X-Conventionist-Session` response header (empty value = cleared).
 */
export const APP_CLIENT_HEADER = 'x-conventionist-client';
export const SESSION_HEADER = 'x-conventionist-session';

/** The request comes from the Tauri app (`X-Conventionist-Client: app`). */
export function isAppClient(headers: Headers): boolean {
	return (headers.get(APP_CLIENT_HEADER) ?? '').trim().toLowerCase() === 'app';
}

/** Token of an `Authorization: Bearer <token>` header, or `null`. */
export function bearerToken(headers: Headers): string | null {
	const match = /^Bearer[ \t]+(\S+)[ \t]*$/i.exec(headers.get('authorization') ?? '');
	return match ? match[1] : null;
}

/** Deletes the cookie with the same attributes it was set with (F-13). */
export function clearSessionCookie(cookies: Cookies, secure = true): void {
	cookies.delete(SESSION_COOKIE, { path: '/', httpOnly: true, sameSite: 'lax', secure });
}
