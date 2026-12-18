import type { CurrentUser } from '#lib/types.ts';
import type { SqlDriver } from './driver.ts';
import { formatDbDateTime } from './sql.ts';

export type AppMode = 'tauri' | 'web' | 'demo';

/** Session cookie control, given by the web endpoint to the auth commands (`login`, `logout`). */
export interface SessionControl {
	/** Token of the current request's session cookie, if any. */
	readonly token: string | null;
	/** Sets the session cookie (HttpOnly, SameSite=Lax, Secure on https). */
	set(token: string): void;
	/** Clears the session cookie. */
	clear(): void;
}

/**
 * Password reset session cookie (AUTH-011, SPEC D-5), given by the web endpoint to
 * `check_password_reset` and `reset_password`: the reset token itself never reaches the browser
 * after the e-mail link was opened (`src/lib/server/auth/reset-session.ts`).
 */
export interface ResetSessionControl {
	/** Value of the request's `conventionist_reset` cookie, if any. */
	readonly token: string | null;
	/** Clears the cookie (after a successful reset). */
	clear(): void;
}

/** A user account created by a public form for an unknown e-mail (BR-030). */
export interface AutoCreatedUser {
	id: string;
	username: string;
	email: string;
	locale: string;
}

/**
 * Side effects only the web target provides (the browser and Rust backends have none: they run as
 * the local administrator, without e-mails or cookies).
 */
export interface CommandServices {
	/** Absolute origin of the web app (`https://example.com`), for links in e-mails. */
	origin?: string;
	session?: SessionControl;
	resetSession?: ResetSessionControl;
	/** Web: sends the verification e-mail to an account auto-created by a public form (OQ-019). */
	onUserAutoCreated?: (db: SqlDriver, user: AutoCreatedUser) => Promise<void>;
}

/** Execution context of every command. */
export interface CommandContext {
	/** `null` = anonymous visitor (web target only). */
	user: CurrentUser | null;
	mode: AppMode;
	/** Injected clock, for deterministic tests. */
	now: () => Date;
	services?: CommandServices;
}

/**
 * In the local targets (`tauri`, `demo`) there is no login screen: every command runs as this
 * built-in administrator. It is a real row of `users` (created by `ensureLocalUser`) so that the
 * foreign keys (`submitted_by_id`, `registered_by_id`) stay valid. The Rust backend uses the same
 * id. Its password is not a valid scrypt hash, so it can never log in on the web target.
 */
export const LOCAL_USER: CurrentUser = {
	id: '00000000-0000-4000-8000-000000000001',
	username: 'local-admin',
	email: 'local-admin@conventionist.localhost',
	roles: ['ROLE_USER', 'ROLE_ADMIN'],
	locale: 'fr',
	timezone: 'Europe/Paris',
	is_admin: true
};

export async function ensureLocalUser(db: SqlDriver, now: Date = new Date()): Promise<void> {
	const timestamp = formatDbDateTime(now);
	await db.run(
		`INSERT OR IGNORE INTO users
			(id, username, email, roles, password, email_confirmed_at, timezone, locale, created_at, updated_at)
		VALUES (?, ?, ?, '["ROLE_ADMIN"]', '!', ?, ?, ?, ?, ?)`,
		[
			LOCAL_USER.id,
			LOCAL_USER.username,
			LOCAL_USER.email,
			timestamp,
			LOCAL_USER.timezone,
			LOCAL_USER.locale,
			timestamp,
			timestamp
		]
	);
}

export function localContext(mode: Exclude<AppMode, 'web'>): CommandContext {
	return { user: LOCAL_USER, mode, now: () => new Date() };
}
