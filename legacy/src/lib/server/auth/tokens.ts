import { randomBytes } from 'node:crypto';
import type { SqlDriver } from '#lib/backend/driver.ts';
import { formatDbDateTime, newId } from '#lib/backend/sql.ts';
import { hashToken } from './session.ts';

/**
 * One-time tokens of the e-mail verification and password reset links (port of the
 * SymfonyCasts bundles): the link carries `selector` (20 chars, public lookup key) + `verifier`
 * (40 chars); the table stores the selector and `sha256(verifier)`. Lifetime 1 hour (BR-042),
 * single use (the caller deletes the user's requests once used).
 */
export type TokenTable = 'reset_password_requests' | 'email_verification_requests';

const SELECTOR_LENGTH = 20;

function randomString(length: number): string {
	return randomBytes(length).toString('base64url').slice(0, length);
}

export async function createToken(
	db: SqlDriver,
	table: TokenTable,
	userId: string,
	now: Date,
	lifetimeMs: number
): Promise<string> {
	const selector = randomString(SELECTOR_LENGTH);
	const verifier = randomString(40);
	await db.run(
		`INSERT INTO ${table} (id, user_id, selector, hashed_token, requested_at, expires_at)
		VALUES (?, ?, ?, ?, ?, ?)`,
		[
			newId(),
			userId,
			selector,
			hashToken(verifier),
			formatDbDateTime(now),
			formatDbDateTime(new Date(now.getTime() + lifetimeMs))
		]
	);
	return selector + verifier;
}

/** Lookup key and stored form of a link token: `selector` + `sha256(verifier)`, or `null`. */
export function splitToken(token: string): { selector: string; hashedToken: string } | null {
	if (token.length <= SELECTOR_LENGTH) {
		return null;
	}
	return {
		selector: token.slice(0, SELECTOR_LENGTH),
		hashedToken: hashToken(token.slice(SELECTOR_LENGTH))
	};
}

/** The user id of a valid, unexpired request with this selector and hashed verifier, or `null`. */
export async function findHashedTokenUser(
	db: SqlDriver,
	table: TokenTable,
	selector: string,
	hashedToken: string,
	now: Date
): Promise<string | null> {
	const row = await db.get<{ user_id: string; hashed_token: string; expires_at: string }>(
		`SELECT user_id, hashed_token, expires_at FROM ${table} WHERE selector = ?`,
		[selector]
	);
	if (!row || row.expires_at <= formatDbDateTime(now)) {
		return null;
	}
	return row.hashed_token === hashedToken ? String(row.user_id) : null;
}

/** The user id of a valid, unexpired token, or `null`. */
export async function findTokenUser(
	db: SqlDriver,
	table: TokenTable,
	token: string,
	now: Date
): Promise<string | null> {
	const parts = splitToken(token);
	return parts ? findHashedTokenUser(db, table, parts.selector, parts.hashedToken, now) : null;
}

export async function deleteTokens(
	db: SqlDriver,
	table: TokenTable,
	userId: string
): Promise<void> {
	await db.run(`DELETE FROM ${table} WHERE user_id = ?`, [userId]);
}

/** BR-042 throttling: a non-expired request made less than `throttleMs` ago. */
export async function hasRecentToken(
	db: SqlDriver,
	table: TokenTable,
	userId: string,
	now: Date,
	throttleMs: number
): Promise<boolean> {
	const row = await db.get(
		`SELECT id FROM ${table} WHERE user_id = ? AND requested_at > ? AND expires_at > ? LIMIT 1`,
		[userId, formatDbDateTime(new Date(now.getTime() - throttleMs)), formatDbDateTime(now)]
	);
	return !!row;
}
