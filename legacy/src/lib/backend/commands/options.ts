/**
 * Choice lists of the backoffice forms, filtered by ownership for non-admins (OQ-004, D-3).
 */
import type { BoothOption, Ref, TimeSlotOption } from '#lib/types.ts';
import type { Args } from '../args.ts';
import { ownedBy, userLabel } from '../common.ts';
import type { CommandContext } from '../context.ts';
import type { Row, SqlDriver, SqlValue } from '../driver.ts';
import { isAdmin, requireUser } from '../permissions.ts';
import { searchCondition } from '../search.ts';
import { dbToApiDateTime, toBool } from '../sql.ts';
import { optionalId } from '../validation.ts';
import { BOOTH_LABEL_SQL } from './booths.ts';
import { CLOSED_FOR_PLANNING_SQL } from './time-slots.ts';

function filters(
	ctx: CommandContext,
	args: Args,
	scopeSql: string | null,
	idFilters: [string, string][]
) {
	const user = requireUser(ctx);
	const where: string[] = [];
	const params: SqlValue[] = [];
	if (scopeSql && !isAdmin(user)) {
		where.push(scopeSql);
		params.push(user.id);
	}
	for (const [arg, column] of idFilters) {
		const value = optionalId(args, arg);
		if (value) {
			where.push(`${column} = ?`);
			params.push(value);
		}
	}
	return { where: where.length ? `WHERE ${where.join(' AND ')}` : '', params };
}

const toRef = (row: Record<string, SqlValue>): Ref => ({
	id: String(row.id),
	name: String(row.name)
});

/** Venues the user can edit, sorted by name. */
export async function listVenueOptions(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Ref[]> {
	const { where, params } = filters(ctx, args, ownedBy('venue_creators', 'v.id'), []);
	const rows = await db.query(
		`SELECT v.id, v.name FROM venues v ${where} ORDER BY v.name COLLATE NOCASE, v.id`,
		params
	);
	return rows.map(toRef);
}

/** Floors of venues the user can edit, `name = "<venue> - <floor>"` (Floor::__toString). */
export async function listFloorOptions(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Ref[]> {
	const { where, params } = filters(ctx, args, ownedBy('venue_creators', 'f.venue_id'), [
		['venueId', 'f.venue_id']
	]);
	const rows = await db.query(
		`SELECT f.id, v.name || ' - ' || f.name AS name FROM floors f JOIN venues v ON v.id = f.venue_id
		${where} ORDER BY v.name COLLATE NOCASE, f.name COLLATE NOCASE, f.id`,
		params
	);
	return rows.map(toRef);
}

/** Rooms of venues the user can edit, `name = "<venue> - <floor> - <room>"` (Room::__toString). */
export async function listRoomOptions(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Ref[]> {
	const { where, params } = filters(ctx, args, ownedBy('venue_creators', 'f.venue_id'), [
		['floorId', 'r.floor_id'],
		['venueId', 'f.venue_id']
	]);
	const rows = await db.query(
		`SELECT r.id, v.name || ' - ' || f.name || ' - ' || r.name AS name
		FROM rooms r JOIN floors f ON f.id = r.floor_id JOIN venues v ON v.id = f.venue_id
		${where} ORDER BY name COLLATE NOCASE, r.id`,
		params
	);
	return rows.map(toRef);
}

/** Booths of venues the user can edit (or of `venueId`), with the BR-050 label. */
export async function listBoothOptions(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<BoothOption[]> {
	const { where, params } = filters(ctx, args, ownedBy('venue_creators', 'f.venue_id'), [
		['venueId', 'f.venue_id']
	]);
	const rows = await db.query(
		`SELECT b.id, b.name, ${BOOTH_LABEL_SQL} AS label, f.venue_id
		FROM booths b JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id
		JOIN venues v ON v.id = f.venue_id ${where} ORDER BY label COLLATE NOCASE, b.id`,
		params
	);
	return rows.map((row) => ({
		id: String(row.id),
		name: String(row.name),
		label: String(row.label),
		venue_id: String(row.venue_id)
	}));
}

/**
 * Booths usable for the time slots of an event (`eventId`): the booths of its venue, whoever owns
 * the venue, for admins and creators of the event (an event can be hosted by a venue its creators
 * do not own).
 */
export async function listEventBoothOptions(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<BoothOption[]> {
	const user = requireUser(ctx);
	const eventId = args.string('eventId');
	const scoped = !isAdmin(user);
	const rows = await db.query(
		`SELECT b.id, b.name, ${BOOTH_LABEL_SQL} AS label, f.venue_id
		FROM events e JOIN floors f ON f.venue_id = e.venue_id JOIN rooms r ON r.floor_id = f.id
		JOIN booths b ON b.room_id = r.id JOIN venues v ON v.id = f.venue_id
		WHERE e.id = ? ${scoped ? `AND ${ownedBy('event_creators', 'e.id')}` : ''}
		ORDER BY label COLLATE NOCASE, b.id`,
		scoped ? [eventId, user.id] : [eventId]
	);
	return rows.map((row) => ({
		id: String(row.id),
		name: String(row.name),
		label: String(row.label),
		venue_id: String(row.venue_id)
	}));
}

/** Events the user can edit, sorted by start date (time slot form). */
export async function listEventOptions(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Ref[]> {
	const { where, params } = filters(ctx, args, ownedBy('event_creators', 'e.id'), []);
	const rows = await db.query(
		`SELECT e.id, e.name FROM events e ${where} ORDER BY e.starts_at DESC, e.name COLLATE NOCASE, e.id`,
		params
	);
	return rows.map(toRef);
}

/**
 * Time slots of the scheduled activity form: admin all; others the slots of the events they own
 * plus the slots open to public proposals (published event allowing them, not closed for planning,
 * PUB-007) — the slots they could propose an activity to anyway.
 */
export async function listTimeSlotOptions(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<TimeSlotOption[]> {
	const { where, params } = filters(
		ctx,
		args,
		`(${ownedBy('event_creators', 'ts.event_id')} OR (e.is_published = 1
			AND e.allow_activity_registration = 1 AND NOT ${CLOSED_FOR_PLANNING_SQL}))`,
		[['eventId', 'ts.event_id']]
	);
	const rows = await db.query(
		`SELECT ts.id, ts.event_id, e.name AS event_name, ${BOOTH_LABEL_SQL} AS booth_label, ts.starts_at,
			ts.ends_at, ${CLOSED_FOR_PLANNING_SQL} AS closed_for_planning
		FROM time_slots ts JOIN events e ON e.id = ts.event_id JOIN booths b ON b.id = ts.booth_id
		JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id JOIN venues v ON v.id = f.venue_id
		${where} ORDER BY ts.starts_at, booth_label COLLATE NOCASE, ts.id`,
		params
	);
	return rows.map((row) => ({
		id: String(row.id),
		event_id: String(row.event_id),
		event_name: String(row.event_name),
		booth_label: String(row.booth_label),
		starts_at: dbToApiDateTime(row.starts_at),
		ends_at: dbToApiDateTime(row.ends_at),
		closed_for_planning: toBool(row.closed_for_planning)
	}));
}

/** Fewest characters (trimmed search) before `list_user_options` suggests users to an admin. */
export const USER_OPTIONS_MIN_SEARCH = 2;
/** Most suggestions of `list_user_options` (admins). */
export const USER_OPTIONS_LIMIT = 10;

/**
 * Creators picker (D-3 / OQ-004, QUIRKS-1 Q-22): admins get suggestions once they typed at least
 * 2 characters (list search rules of `search.ts` on username and e-mail: every word, case- and
 * accent-insensitive), at most 10, by username; other users must type an exact username or e-mail
 * (case-insensitive) and get at most that user. `name = "username (email)"`.
 */
export async function listUserOptions(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Ref[]> {
	const user = requireUser(ctx);
	const search = args.string('search', '').trim();
	let rows: Row[];
	if (isAdmin(user)) {
		const condition =
			[...search].length >= USER_OPTIONS_MIN_SEARCH
				? searchCondition(search, ['username', 'email'])
				: null;
		rows = condition
			? await db.query(
					`SELECT id, username, email FROM users WHERE ${condition.sql}
					ORDER BY username COLLATE NOCASE, id LIMIT ${USER_OPTIONS_LIMIT}`,
					condition.params
				)
			: [];
	} else if (search === '') {
		rows = [];
	} else {
		rows = await db.query(
			`SELECT id, username, email FROM users WHERE username = ? COLLATE NOCASE OR email = ? COLLATE NOCASE
			ORDER BY username, id LIMIT 1`,
			[search, search]
		);
	}
	return rows.map((row) => ({ id: String(row.id), name: userLabel(row.username, row.email) }));
}

export const optionCommands = {
	list_venue_options: { access: 'user', handler: listVenueOptions },
	list_floor_options: { access: 'user', handler: listFloorOptions },
	list_room_options: { access: 'user', handler: listRoomOptions },
	list_booth_options: { access: 'user', handler: listBoothOptions },
	list_event_booth_options: { access: 'user', handler: listEventBoothOptions },
	list_event_options: { access: 'user', handler: listEventOptions },
	list_time_slot_options: { access: 'user', handler: listTimeSlotOptions },
	list_user_options: { access: 'user', handler: listUserOptions }
} as const;
