/**
 * Users CRUD (ADM-020), web target only, admin only. Legacy: `src/Entity/User.php`,
 * `UsersCrudController.php`.
 * - No delete; on edit username and e-mail are read-only, roles can only be added (BR-025).
 * - Creation (BR-043): e-mail confirmed immediately; a given password follows the single password
 *   rule (Q-08); empty password → no password (`password_set = 0`, Q-07) and a password-reset
 *   e-mail (OQ-022: only in that case).
 * - E-mail uniqueness is validated (OQ-021: `validators.email_taken`).
 */
import type { Args } from '#lib/backend/args.ts';
import type { CommandDefinition } from '#lib/backend/commands/index.ts';
import { paginate } from '#lib/backend/common.ts';
import type { CommandContext } from '#lib/backend/context.ts';
import type { Row, SqlDriver } from '#lib/backend/driver.ts';
import { notFound } from '#lib/backend/errors.ts';
import { readListParams } from '#lib/backend/list.ts';
import { requireUser } from '#lib/backend/permissions.ts';
import { dbToApiDateTime, formatDbDateTime, newId, parseJson } from '#lib/backend/sql.ts';
import { validatePassword } from '#lib/backend/password-rules.ts';
import { collectViolations, isValidEmail } from '#lib/backend/validation.ts';
import type { Role, User, UserSort, Violation } from '#lib/types.ts';
import { hashPassword } from '../auth/password.ts';
import { sendPasswordResetEmail } from './auth.ts';

const SORTS: Record<UserSort, string> = {
	username: 'u.username COLLATE NOCASE',
	email: 'u.email COLLATE NOCASE',
	created_at: 'u.created_at'
};

const COLUMNS =
	'u.id, u.username, u.email, u.roles, u.email_confirmed_at, u.password_set, u.timezone, u.locale, u.created_at, u.updated_at';

const ROLES: readonly Role[] = ['ROLE_USER', 'ROLE_ADMIN'];

export function toUser(row: Row): User {
	const extra = parseJson<string[]>(row.roles, []).filter((r): r is Role =>
		ROLES.includes(r as Role)
	);
	return {
		id: String(row.id),
		username: String(row.username),
		email: String(row.email),
		roles: Array.from(new Set<Role>(['ROLE_USER', ...extra])),
		email_confirmed: row.email_confirmed_at !== null,
		password_set: Number(row.password_set) === 1,
		timezone: String(row.timezone),
		locale: String(row.locale),
		created_at: dbToApiDateTime(row.created_at),
		updated_at: dbToApiDateTime(row.updated_at)
	};
}

export async function findUser(db: SqlDriver, id: string): Promise<User> {
	const row = await db.get(`SELECT ${COLUMNS} FROM users u WHERE u.id = ?`, [id]);
	if (!row) {
		throw notFound();
	}
	return toUser(row);
}

async function listUsers(ctx: CommandContext, db: SqlDriver, args: Args) {
	requireUser(ctx);
	const list = readListParams(args, Object.keys(SORTS) as UserSort[], {
		sort: 'username',
		direction: 'asc'
	});
	return paginate(
		db,
		list,
		{
			select: COLUMNS,
			from: 'users u',
			where: [],
			params: [],
			sorts: SORTS,
			tieBreaker: 'u.id',
			searchColumns: ['u.id', 'u.username', 'u.email', 'u.roles']
		},
		toUser
	);
}

async function getUser(ctx: CommandContext, db: SqlDriver, args: Args): Promise<User> {
	requireUser(ctx);
	return findUser(db, args.string('userId'));
}

/** Extra roles to store (ROLE_USER is implicit). */
function readRoles(args: Args): Role[] {
	return args.stringList('roles', []).filter((role) => role === 'ROLE_ADMIN') as Role[];
}

/** Username / e-mail rules shared with `register` (User constraints, BR-026, OQ-021). */
export async function validateIdentity(
	db: SqlDriver,
	username: string,
	email: string,
	violations: Violation[]
): Promise<void> {
	if (username === '') {
		violations.push({ field: 'username', message: 'validators.username_blank' });
	} else if (username.length > 180) {
		violations.push({ field: 'username', message: 'validators.too_long', params: { max: 180 } });
	} else if (await db.get('SELECT id FROM users WHERE username = ? COLLATE NOCASE', [username])) {
		violations.push({ field: 'username', message: 'validators.username_taken' });
	}
	if (email === '') {
		violations.push({ field: 'email', message: 'validators.email_blank' });
	} else if (!isValidEmail(email) || email.length > 255) {
		violations.push({ field: 'email', message: 'validators.email_invalid' });
	} else if (await db.get('SELECT id FROM users WHERE email = ? COLLATE NOCASE', [email])) {
		violations.push({ field: 'email', message: 'validators.email_taken' });
	}
}

async function createUser(ctx: CommandContext, db: SqlDriver, args: Args): Promise<User> {
	requireUser(ctx);
	const payload = args.object('payload');
	const violations: Violation[] = [];
	const username = payload.string('username', '').trim();
	const email = payload.string('email', '').trim();
	await validateIdentity(db, username, email, violations);
	const password = payload.optionalString('password') ?? '';
	if (password !== '') {
		validatePassword(password, violations);
	}
	const locale = payload.string('locale', 'fr');
	if (!['fr', 'en'].includes(locale)) {
		violations.push({ field: 'locale', message: 'validators.locale_invalid' });
	}
	const timezone = payload.string('timezone', 'Europe/Paris').trim() || 'Europe/Paris';
	collectViolations(violations);

	const id = newId();
	const now = formatDbDateTime(ctx.now());
	// Q-07: no password → `password_set = 0` and an empty `password` (never a valid hash).
	const hash = password !== '' ? await hashPassword(password) : '';
	await db.run(
		`INSERT INTO users (id, username, email, roles, password, password_set, email_confirmed_at,
			timezone, locale, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
		[
			id,
			username,
			email,
			JSON.stringify(readRoles(payload)),
			hash,
			password !== '' ? 1 : 0,
			now,
			timezone,
			locale,
			now,
			now
		]
	);
	if (password === '') {
		// OQ-022: the reset e-mail lets the new user choose their password.
		await sendPasswordResetEmail(ctx, db, { id, email, locale }, true);
	}
	return findUser(db, id);
}

async function updateUser(ctx: CommandContext, db: SqlDriver, args: Args): Promise<User> {
	requireUser(ctx);
	const user = await findUser(db, args.string('userId'));
	const payload = args.object('payload');
	const confirmed = payload.boolean('email_confirmed', user.email_confirmed);
	const current = await db.get('SELECT roles, email_confirmed_at FROM users WHERE id = ?', [
		user.id
	]);
	// BR-025: roles are only added.
	const roles = Array.from(
		new Set([...parseJson<string[]>(current?.roles ?? null, []), ...readRoles(payload)])
	);
	const confirmedAt = confirmed
		? (current?.email_confirmed_at ?? formatDbDateTime(ctx.now()))
		: null;
	await db.run('UPDATE users SET roles = ?, email_confirmed_at = ?, updated_at = ? WHERE id = ?', [
		JSON.stringify(roles),
		confirmedAt,
		formatDbDateTime(ctx.now()),
		user.id
	]);
	return findUser(db, user.id);
}

const WEB = ['web'] as const;

export const userCommands: Record<string, CommandDefinition> = {
	list_users: { access: 'admin', handler: listUsers, targets: WEB },
	get_user: { access: 'admin', handler: getUser, targets: WEB },
	create_user: { access: 'admin', handler: createUser, targets: WEB },
	update_user: { access: 'admin', handler: updateUser, targets: WEB }
};
