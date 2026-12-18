import type { CurrentUser, Id, Paginated, Ref, Violation } from '#lib/types.ts';
import type { Row, SqlDriver, SqlValue } from './driver.ts';
import type { ListQuery } from './list.ts';
import { isAdmin } from './permissions.ts';
import { searchCondition } from './search.ts';

/** Helpers shared by the command domains (lists, creators). */

export interface ListSql<S extends string> {
	/** Columns of the SELECT (rows are passed to `map`). */
	select: string;
	/** `FROM ... JOIN ...` clause. */
	from: string;
	where: string[];
	params: SqlValue[];
	/** Whitelisted ORDER BY expression of each sort key. */
	sorts: Record<S, string>;
	/** Primary key expression appended to every ORDER BY (stable pages). */
	tieBreaker: string;
	/** Columns searched (Q-16: every word in one of them, case- and accent-insensitive, `search.ts`). */
	searchColumns: string[];
}

/** Runs the COUNT + page queries of a `list_*` command. */
export async function paginate<S extends string, T>(
	db: SqlDriver,
	list: ListQuery<S>,
	sql: ListSql<S>,
	map: (row: Row) => T
): Promise<Paginated<T>> {
	const where = [...sql.where];
	const params = [...sql.params];
	const search = searchCondition(list.search, sql.searchColumns);
	if (search) {
		where.push(search.sql);
		params.push(...search.params);
	}
	const whereSql = where.length ? `WHERE ${where.join(' AND ')}` : '';
	const total = await db.get<{ total: number }>(
		`SELECT COUNT(*) AS total FROM ${sql.from} ${whereSql}`,
		params
	);
	const rows = await db.query(
		`SELECT ${sql.select} FROM ${sql.from} ${whereSql}
		ORDER BY ${sql.sorts[list.sort]} ${list.direction.toUpperCase()}, ${sql.tieBreaker}
		LIMIT ? OFFSET ?`,
		[...params, list.perPage, (list.page - 1) * list.perPage]
	);
	return {
		items: rows.map(map),
		total: Number(total?.total ?? 0),
		page: list.page,
		per_page: list.perPage
	};
}

/** `"username (email)"` (User::__toString, BR-050). */
export function userLabel(username: unknown, email: unknown): string {
	return `${String(username)} (${String(email)})`;
}

export type CreatorTable = 'venue_creators' | 'event_creators' | 'activity_creators';
const CREATOR_COLUMN: Record<CreatorTable, string> = {
	venue_creators: 'venue_id',
	event_creators: 'event_id',
	activity_creators: 'activity_id'
};

/** Creators of an object as `Ref`s (`name = "username (email)"`), sorted by username. */
export async function loadCreators(db: SqlDriver, table: CreatorTable, id: Id): Promise<Ref[]> {
	const rows = await db.query(
		`SELECT u.id, u.username, u.email FROM ${table} c JOIN users u ON u.id = c.user_id
		WHERE c.${CREATOR_COLUMN[table]} = ? ORDER BY u.username COLLATE NOCASE, u.id`,
		[id]
	);
	return rows.map((row) => ({ id: String(row.id), name: userLabel(row.username, row.email) }));
}

/**
 * Creators of several objects at once (lists, QUIRKS-1 Q-14): object id → `Ref[]` sorted by
 * username (every id of `ids` has an entry, possibly empty).
 */
export async function loadCreatorsOf(
	db: SqlDriver,
	table: CreatorTable,
	ids: readonly Id[]
): Promise<Map<Id, Ref[]>> {
	const map = new Map<Id, Ref[]>(ids.map((id) => [id, []]));
	if (!ids.length) {
		return map;
	}
	const column = CREATOR_COLUMN[table];
	const rows = await db.query(
		`SELECT c.${column} AS object_id, u.id, u.username, u.email FROM ${table} c
		JOIN users u ON u.id = c.user_id WHERE c.${column} IN (${ids.map(() => '?').join(', ')})
		ORDER BY u.username COLLATE NOCASE, u.id`,
		ids
	);
	for (const row of rows) {
		map
			.get(String(row.object_id))
			?.push({ id: String(row.id), name: userLabel(row.username, row.email) });
	}
	return map;
}

/**
 * Validates `creator_ids` (existing users, `validators.user_not_found` otherwise) and returns the
 * final list: a non-admin author is always included (BR-024; OQ-007: also on update).
 */
export async function resolveCreatorIds(
	db: SqlDriver,
	user: CurrentUser,
	ids: string[],
	violations: Violation[]
): Promise<string[]> {
	const unique = Array.from(new Set(ids.map((id) => id.trim()).filter((id) => id !== '')));
	if (unique.length) {
		const found = await db.query<{ id: string }>(
			`SELECT id FROM users WHERE id IN (${unique.map(() => '?').join(', ')})`,
			unique
		);
		if (found.length !== unique.length) {
			violations.push({ field: 'creator_ids', message: 'validators.user_not_found' });
		}
	}
	if (!isAdmin(user) && !unique.includes(user.id)) {
		unique.push(user.id);
	}
	return unique;
}

/** Replaces the creators of an object. */
export async function replaceCreators(
	tx: SqlDriver,
	table: CreatorTable,
	id: Id,
	userIds: readonly string[]
): Promise<void> {
	const column = CREATOR_COLUMN[table];
	await tx.run(`DELETE FROM ${table} WHERE ${column} = ?`, [id]);
	for (const userId of userIds) {
		await tx.run(`INSERT INTO ${table} (${column}, user_id) VALUES (?, ?)`, [id, userId]);
	}
}

/** `EXISTS` restriction of a list to the objects a user created (`creatorsOf` = id expression). */
export function ownedBy(table: CreatorTable, idExpression: string): string {
	return `EXISTS (SELECT 1 FROM ${table} oc WHERE oc.${CREATOR_COLUMN[table]} = ${idExpression} AND oc.user_id = ?)`;
}

/** Ids of the creators of an object (permission subjects). */
export async function creatorIds(db: SqlDriver, table: CreatorTable, id: Id): Promise<string[]> {
	const rows = await db.query<{ user_id: string }>(
		`SELECT user_id FROM ${table} WHERE ${CREATOR_COLUMN[table]} = ?`,
		[id]
	);
	return rows.map((row) => String(row.user_id));
}

/** Non-empty address parts joined with ", " (OQ-030; legacy concatenated without separators). */
export function joinAddress(row: Row): string {
	return ['address1', 'address2', 'zip_code', 'city', 'state', 'country']
		.map((key) => (row[key] === null || row[key] === undefined ? '' : String(row[key]).trim()))
		.filter((part) => part !== '')
		.join(', ');
}
