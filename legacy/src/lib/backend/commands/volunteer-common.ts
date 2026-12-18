/**
 * Volunteer management (docs/VOLUNTEERS.md, contract docs/COMMANDS.md §12): helpers shared by
 * the volunteer command files (`volunteer-*.ts`, `volunteers.ts`). Permission subjects (C.2),
 * payload normalisation (BR-V-02, BR-V-04, BR-V-05), row mappers, fill rates (BR-V-15), hours
 * (BR-V-14) and the waiting-list promotion (BR-V-11).
 */
import type {
	Id,
	Ref,
	Violation,
	VolunteerAssignment,
	VolunteerAssignmentStatus,
	VolunteerAvailability,
	VolunteerFillStatus,
	VolunteerShift,
	VolunteerStatus
} from '#lib/types.ts';
import type { Args } from '../args.ts';
import { creatorIds, userLabel } from '../common.ts';
import type { CommandContext } from '../context.ts';
import type { Row, SqlDriver, SqlValue } from '../driver.ts';
import { invalidParams, notFound } from '../errors.ts';
import { isAdmin, type Subject } from '../permissions.ts';
import {
	apiToDbDateTime,
	dbToApiDateTime,
	formatDbDateTime,
	parseJson,
	toBool,
	toNullableNumber,
	toNullableString
} from '../sql.ts';
import { MAX_STRING_LENGTH } from '../validation.ts';
import { BOOTH_LABEL_SQL } from './booths.ts';

// ---------------------------------------------------------------------------------------------
// Permission subjects (C.2)

/** Leads of one team. */
export async function teamLeadIds(db: SqlDriver, teamId: Id): Promise<string[]> {
	const rows = await db.query<{ user_id: string }>(
		'SELECT user_id FROM volunteer_team_leads WHERE team_id = ? ORDER BY user_id',
		[teamId]
	);
	return rows.map((row) => String(row.user_id));
}

/** Leads of every team of an event. */
export async function eventLeadIds(db: SqlDriver, eventId: Id): Promise<string[]> {
	const rows = await db.query<{ user_id: string }>(
		`SELECT DISTINCT l.user_id FROM volunteer_team_leads l
		JOIN volunteer_teams t ON t.id = l.team_id WHERE t.event_id = ? ORDER BY l.user_id`,
		[eventId]
	);
	return rows.map((row) => String(row.user_id));
}

/** `volunteering.manage`: the event's creators. */
export async function manageSubject(db: SqlDriver, eventId: Id): Promise<Subject> {
	return { creator_ids: await creatorIds(db, 'event_creators', eventId) };
}

/** `volunteer_team.manage`: the event's creators + the team's leads. */
export async function teamSubject(db: SqlDriver, eventId: Id, teamId: Id): Promise<Subject> {
	return {
		creator_ids: [
			...(await creatorIds(db, 'event_creators', eventId)),
			...(await teamLeadIds(db, teamId))
		]
	};
}

/** `volunteer.view`: the event's creators + the leads of every team of the event. */
export async function viewSubject(db: SqlDriver, eventId: Id): Promise<Subject> {
	return {
		creator_ids: [
			...(await creatorIds(db, 'event_creators', eventId)),
			...(await eventLeadIds(db, eventId))
		]
	};
}

/**
 * List restriction of non-admins (`volunteer.view` scope): objects of events the user created or
 * in which they lead a team. `eventExpression` is the SQL expression of the event id; the
 * condition takes the user id twice.
 */
export function volunteerViewScope(eventExpression: string): string {
	return `(EXISTS (SELECT 1 FROM event_creators sc WHERE sc.event_id = ${eventExpression} AND sc.user_id = ?)
		OR EXISTS (SELECT 1 FROM volunteer_team_leads sl JOIN volunteer_teams st ON st.id = sl.team_id
			WHERE st.event_id = ${eventExpression} AND sl.user_id = ?))`;
}

/** `where`/`params` additions of the `volunteer.view` scope (nothing for admins). */
export function applyViewScope(
	ctx: CommandContext,
	eventExpression: string,
	where: string[],
	params: SqlValue[]
): void {
	if (ctx.user && !isAdmin(ctx.user)) {
		where.push(volunteerViewScope(eventExpression));
		params.push(ctx.user.id, ctx.user.id);
	}
}

/** The event exists (`not_found` otherwise). */
export async function requireEvent(db: SqlDriver, eventId: Id): Promise<Row> {
	const row = await db.get(
		`SELECT id, name, slug, starts_at, ends_at, venue_id, is_published, allow_volunteer_registration
		FROM events WHERE id = ?`,
		[eventId]
	);
	if (!row) {
		throw notFound();
	}
	return row;
}

// ---------------------------------------------------------------------------------------------
// Payload normalisation

export const MAX_LIST_ITEMS = 50;

/**
 * BR-V-04 string lists (`skills`, `required_skills`, `team_ids`): missing/`null` → `[]`; not an
 * array of strings → `invalid_params`; items trimmed, empty ones dropped, duplicates dropped (the
 * first spelling is kept; case-insensitive when `ignoreCase`). Then, at most one violation each,
 * in this order: an item longer than 255 → `validators.too_long` `{max: 255}`; more than 50 items
 * → `validators.too_many` `{max: 50}`.
 */
export function stringSet(
	payload: Args,
	field: string,
	violations: Violation[],
	ignoreCase: boolean
): string[] {
	const value = payload.value(field);
	if (value === undefined || value === null) {
		return [];
	}
	const items = payload.stringList(field);
	const seen = new Set<string>();
	const result: string[] = [];
	for (const raw of items) {
		const item = raw.trim();
		const key = ignoreCase ? item.toLowerCase() : item;
		if (item === '' || seen.has(key)) {
			continue;
		}
		seen.add(key);
		result.push(item);
	}
	if (result.some((item) => item.length > MAX_STRING_LENGTH)) {
		violations.push({ field, message: 'validators.too_long', params: { max: MAX_STRING_LENGTH } });
	}
	if (result.length > MAX_LIST_ITEMS) {
		violations.push({ field, message: 'validators.too_many', params: { max: MAX_LIST_ITEMS } });
	}
	return result;
}

/** Stored availability (DB datetimes). */
export interface DbAvailability {
	starts_at: string;
	ends_at: string;
}

/**
 * BR-V-05: `availabilities` = list of `{ starts_at, ends_at }` objects. Missing/`null` → `[]`; not
 * an array of objects → `invalid_params`. An item whose dates are missing, not strings,
 * unparsable, or with `starts_at >= ends_at` gives ONE violation `validators.availability_invalid`
 * on `availabilities` (whatever the number of bad items). Returned sorted by `starts_at`, `ends_at`;
 * exact duplicates are dropped.
 */
export function availabilities(
	payload: Args,
	field: string,
	violations: Violation[]
): DbAvailability[] {
	const value = payload.value(field);
	if (value === undefined || value === null) {
		return [];
	}
	const items = payload.optionalObjectList(field) ?? [];
	const result: DbAvailability[] = [];
	let valid = true;
	for (const item of items) {
		const parse = (key: string) => {
			const raw = item.value(key);
			return typeof raw === 'string' ? apiToDbDateTime(raw.trim()) : null;
		};
		const starts_at = parse('starts_at');
		const ends_at = parse('ends_at');
		if (!starts_at || !ends_at || starts_at >= ends_at) {
			valid = false;
			continue;
		}
		if (!result.some((a) => a.starts_at === starts_at && a.ends_at === ends_at)) {
			result.push({ starts_at, ends_at });
		}
	}
	if (!valid) {
		violations.push({ field, message: 'validators.availability_invalid' });
	}
	return result.sort((a, b) =>
		a.starts_at === b.starts_at
			? a.ends_at.localeCompare(b.ends_at)
			: a.starts_at.localeCompare(b.starts_at)
	);
}

const COLOR = /^#[0-9a-f]{6}$/i;

/** BR-V-04: `null`/missing/blank → `null`; `#rrggbb` (stored lowercase), else `validators.color_invalid`. */
export function color(payload: Args, field: string, violations: Violation[]): string | null {
	const value = (payload.optionalString(field) ?? '').trim();
	if (value === '') {
		return null;
	}
	if (!COLOR.test(value)) {
		violations.push({ field, message: 'validators.color_invalid' });
		return null;
	}
	return value.toLowerCase();
}

/**
 * Integer ≥ 0 (BR-V-02): missing → `fallback`; `null` → `null` when `nullable`; a JSON number that
 * is not an integer ≥ 0 → `validators.integer_invalid`; any other JSON type → `invalid_params`.
 */
export function nonNegativeInteger(
	payload: Args,
	field: string,
	violations: Violation[],
	fallback: number | null,
	nullable: boolean
): number | null {
	const value = payload.value(field);
	if (value === undefined) {
		return fallback;
	}
	if (value === null && nullable) {
		return null;
	}
	if (typeof value !== 'number') {
		throw invalidParams(`Invalid argument \`${field}\`: expected an integer`);
	}
	if (!Number.isSafeInteger(value) || value < 0) {
		violations.push({ field, message: 'validators.integer_invalid' });
		return fallback;
	}
	return value;
}

/** Free text (`""` allowed, trimmed): `description`, `instructions`, `message`, `notes`. */
export function freeText(payload: Args, field: string): string {
	return (payload.optionalString(field) ?? '').trim();
}

// ---------------------------------------------------------------------------------------------
// Hours (BR-V-14)

function utcMillis(value: string): number {
	const [date, time] = value.replace('T', ' ').split(' ');
	const [y, m, d] = date.split('-').map(Number);
	const [h, i, s] = (time ?? '00:00:00').split(':').map(Number);
	return Date.UTC(y, m - 1, d, h, i, s || 0);
}

/** Whole minutes from `start` to `end` (wall clock, no timezone), floored, never negative. */
export function minutesBetween(start: SqlValue, end: SqlValue): number {
	if (typeof start !== 'string' || typeof end !== 'string') {
		return 0;
	}
	return Math.max(0, Math.floor((utcMillis(end) - utcMillis(start)) / 60000));
}

// ---------------------------------------------------------------------------------------------
// Fill rates (BR-V-15)

export function capacityOf(min: number, max: number | null): number {
	return max ?? min;
}

export function fillStatus(min: number, capacity: number, confirmed: number): VolunteerFillStatus {
	if (confirmed < min) {
		return 'understaffed';
	}
	return confirmed >= capacity ? 'full' : 'ok';
}

// ---------------------------------------------------------------------------------------------
// Shifts

/** Columns of a shift (`vs`), its post (`vp`), team (`vt`), event (`e`), booth label, counts. */
export const SHIFT_COLUMNS = `vs.id, vs.post_id, vp.name AS post_name, vp.team_id, vt.name AS team_name,
	vt.color AS team_color, vt.event_id, e.name AS event_name,
	(SELECT ${BOOTH_LABEL_SQL} FROM booths b JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id
		JOIN venues v ON v.id = f.venue_id WHERE b.id = vp.booth_id) AS booth_label,
	vs.time_slot_id, vs.starts_at, vs.ends_at, vs.min_volunteers, vs.max_volunteers, vs.is_open,
	(SELECT COUNT(*) FROM volunteer_assignments a WHERE a.shift_id = vs.id AND a.status = 'confirmed') AS confirmed_count,
	(SELECT COUNT(*) FROM volunteer_assignments a WHERE a.shift_id = vs.id AND a.status = 'waitlisted') AS waitlisted_count,
	vs.created_at, vs.updated_at`;
export const SHIFT_FROM = `volunteer_shifts vs JOIN volunteer_posts vp ON vp.id = vs.post_id
	JOIN volunteer_teams vt ON vt.id = vp.team_id JOIN events e ON e.id = vt.event_id`;

export function toShift(row: Row, timeSlots: Map<Id, VolunteerShift['time_slot']>): VolunteerShift {
	const min = Number(row.min_volunteers);
	const max = toNullableNumber(row.max_volunteers);
	const capacity = capacityOf(min, max);
	const confirmed = Number(row.confirmed_count);
	const timeSlotId = toNullableString(row.time_slot_id);
	return {
		id: String(row.id),
		post_id: String(row.post_id),
		post_name: String(row.post_name),
		team_id: String(row.team_id),
		team_name: String(row.team_name),
		team_color: toNullableString(row.team_color),
		event_id: String(row.event_id),
		event_name: String(row.event_name),
		booth_label: toNullableString(row.booth_label),
		time_slot_id: timeSlotId,
		time_slot: timeSlotId ? (timeSlots.get(timeSlotId) ?? null) : null,
		starts_at: dbToApiDateTime(row.starts_at),
		ends_at: dbToApiDateTime(row.ends_at),
		min_volunteers: min,
		max_volunteers: max,
		capacity,
		is_open: toBool(row.is_open),
		confirmed_count: confirmed,
		waitlisted_count: Number(row.waitlisted_count),
		fill_status: fillStatus(min, capacity, confirmed),
		created_at: dbToApiDateTime(row.created_at),
		updated_at: dbToApiDateTime(row.updated_at)
	};
}

/**
 * `VolunteerShiftTimeSlot` of the given activity time slots: BR-050 booth label, dates, and the
 * name of the accepted activity (the first accepted schedule by `updated_at`, id).
 */
export async function loadShiftTimeSlots(
	db: SqlDriver,
	ids: readonly (string | null)[]
): Promise<Map<Id, VolunteerShift['time_slot']>> {
	const unique = [...new Set(ids.filter((id): id is string => !!id))];
	const map = new Map<Id, VolunteerShift['time_slot']>();
	if (!unique.length) {
		return map;
	}
	const rows = await db.query(
		`SELECT ts.id, ${BOOTH_LABEL_SQL} AS booth_label, ts.starts_at, ts.ends_at,
			(SELECT ac.name FROM scheduled_activities sa JOIN activities ac ON ac.id = sa.activity_id
				WHERE sa.time_slot_id = ts.id AND sa.state = 'accepted' ORDER BY sa.updated_at, sa.id LIMIT 1)
				AS activity_name
		FROM time_slots ts JOIN booths b ON b.id = ts.booth_id JOIN rooms r ON r.id = b.room_id
		JOIN floors f ON f.id = r.floor_id JOIN venues v ON v.id = f.venue_id
		WHERE ts.id IN (${unique.map(() => '?').join(', ')})`,
		unique
	);
	for (const row of rows) {
		map.set(String(row.id), {
			id: String(row.id),
			booth_label: String(row.booth_label),
			starts_at: dbToApiDateTime(row.starts_at),
			ends_at: dbToApiDateTime(row.ends_at),
			activity_name: toNullableString(row.activity_name)
		});
	}
	return map;
}

/** Maps shift rows, loading their activity time slots in one query. */
export async function toShifts(db: SqlDriver, rows: Row[]): Promise<VolunteerShift[]> {
	const slots = await loadShiftTimeSlots(
		db,
		rows.map((row) => toNullableString(row.time_slot_id))
	);
	return rows.map((row) => toShift(row, slots));
}

export async function findShift(db: SqlDriver, id: Id): Promise<VolunteerShift> {
	const row = await db.get(`SELECT ${SHIFT_COLUMNS} FROM ${SHIFT_FROM} WHERE vs.id = ?`, [id]);
	if (!row) {
		throw notFound();
	}
	return (await toShifts(db, [row]))[0];
}

// ---------------------------------------------------------------------------------------------
// Assignments

export const ASSIGNMENT_COLUMNS = `a.id, a.shift_id, a.volunteer_id, vo.name AS volunteer_name, a.status,
	a.checked_in_at, a.checked_out_at, a.no_show, a.created_at, a.updated_at,
	vs.starts_at AS shift_starts_at, vs.ends_at AS shift_ends_at`;
export const ASSIGNMENT_FROM = `volunteer_assignments a JOIN volunteers vo ON vo.id = a.volunteer_id
	JOIN volunteer_shifts vs ON vs.id = a.shift_id`;

const nullableDateTime = (value: SqlValue) =>
	value === null || value === undefined ? null : dbToApiDateTime(value);

export function toAssignment(row: Row): VolunteerAssignment {
	const status = String(row.status) as VolunteerAssignmentStatus;
	return {
		id: String(row.id),
		shift_id: String(row.shift_id),
		volunteer_id: String(row.volunteer_id),
		volunteer_name: String(row.volunteer_name),
		status,
		checked_in_at: nullableDateTime(row.checked_in_at),
		checked_out_at: nullableDateTime(row.checked_out_at),
		no_show: toBool(row.no_show),
		planned_minutes:
			status === 'confirmed' ? minutesBetween(row.shift_starts_at, row.shift_ends_at) : 0,
		worked_minutes:
			row.checked_in_at && row.checked_out_at
				? minutesBetween(row.checked_in_at, row.checked_out_at)
				: 0,
		created_at: dbToApiDateTime(row.created_at),
		updated_at: dbToApiDateTime(row.updated_at)
	};
}

export async function findAssignment(db: SqlDriver, id: Id): Promise<VolunteerAssignment> {
	const row = await db.get(`SELECT ${ASSIGNMENT_COLUMNS} FROM ${ASSIGNMENT_FROM} WHERE a.id = ?`, [
		id
	]);
	if (!row) {
		throw notFound();
	}
	return toAssignment(row);
}

/** The assignment with what the permission checks need (`not_found` otherwise). */
export async function findAssignmentContext(
	db: SqlDriver,
	id: Id
): Promise<{
	assignment: VolunteerAssignment;
	event_id: Id;
	team_id: Id;
	volunteer_user_id: Id | null;
}> {
	const assignment = await findAssignment(db, id);
	const row = await db.get(
		`SELECT vt.event_id, vt.id AS team_id, vo.user_id FROM volunteer_assignments a
		JOIN volunteer_shifts vs ON vs.id = a.shift_id JOIN volunteer_posts vp ON vp.id = vs.post_id
		JOIN volunteer_teams vt ON vt.id = vp.team_id JOIN volunteers vo ON vo.id = a.volunteer_id
		WHERE a.id = ?`,
		[id]
	);
	return {
		assignment,
		event_id: String(row?.event_id),
		team_id: String(row?.team_id),
		volunteer_user_id: toNullableString(row?.user_id ?? null)
	};
}

/** API (`T`) or DB datetime → DB form, for comparisons with stored values. */
const toDb = (value: string) => value.replace('T', ' ');

/**
 * BR-V-09 rule 4: the volunteer has a **confirmed** assignment on another shift overlapping
 * `[starts_at, ends_at)` (`a.starts_at < b.ends_at AND a.ends_at > b.starts_at`).
 */
export async function hasConfirmedOverlap(
	db: SqlDriver,
	volunteerId: Id,
	shift: { id: Id; starts_at: string; ends_at: string }
): Promise<boolean> {
	return !!(await db.get(
		`SELECT a.id FROM volunteer_assignments a JOIN volunteer_shifts vs ON vs.id = a.shift_id
		WHERE a.volunteer_id = ? AND a.status = 'confirmed' AND a.shift_id <> ?
		AND vs.starts_at < ? AND vs.ends_at > ? LIMIT 1`,
		[volunteerId, shift.id, toDb(shift.ends_at), toDb(shift.starts_at)]
	));
}

/** BR-V-09 rule 6: no availability declared, or the shift is inside ONE of them. */
export async function isAvailable(
	db: SqlDriver,
	volunteerId: Id,
	shift: { starts_at: string; ends_at: string }
): Promise<boolean> {
	const rows = await db.query<{ starts_at: string; ends_at: string }>(
		'SELECT starts_at, ends_at FROM volunteer_availabilities WHERE volunteer_id = ?',
		[volunteerId]
	);
	const starts = toDb(shift.starts_at);
	const ends = toDb(shift.ends_at);
	return (
		rows.length === 0 ||
		rows.some((a) => String(a.starts_at) <= starts && String(a.ends_at) >= ends)
	);
}

/** Confirmed assignments of a shift. */
export async function confirmedCount(db: SqlDriver, shiftId: Id): Promise<number> {
	const row = await db.get<{ n: number }>(
		"SELECT COUNT(*) AS n FROM volunteer_assignments WHERE shift_id = ? AND status = 'confirmed'",
		[shiftId]
	);
	return Number(row?.n ?? 0);
}

/**
 * BR-V-11: after a confirmed assignment of `shiftId` was removed, the first waitlisted assignment
 * (by `created_at`, then id) whose volunteer has no overlapping confirmed assignment becomes
 * confirmed — only while the shift has fewer confirmed assignments than its capacity. Runs inside
 * the caller's transaction.
 */
export async function promoteFromWaitlist(
	tx: SqlDriver,
	shiftId: Id,
	now: Date
): Promise<Id | null> {
	const shift = await tx.get(
		'SELECT id, starts_at, ends_at, min_volunteers, max_volunteers FROM volunteer_shifts WHERE id = ?',
		[shiftId]
	);
	if (!shift) {
		return null;
	}
	const capacity = capacityOf(Number(shift.min_volunteers), toNullableNumber(shift.max_volunteers));
	if ((await confirmedCount(tx, shiftId)) >= capacity) {
		return null;
	}
	const waiting = await tx.query(
		`SELECT id, volunteer_id FROM volunteer_assignments WHERE shift_id = ? AND status = 'waitlisted'
		ORDER BY created_at, id`,
		[shiftId]
	);
	const period = {
		id: shiftId,
		starts_at: String(shift.starts_at),
		ends_at: String(shift.ends_at)
	};
	for (const candidate of waiting) {
		if (!(await hasConfirmedOverlap(tx, String(candidate.volunteer_id), period))) {
			await tx.run(
				"UPDATE volunteer_assignments SET status = 'confirmed', updated_at = ? WHERE id = ?",
				[formatDbDateTime(now), String(candidate.id)]
			);
			return String(candidate.id);
		}
	}
	return null;
}

/**
 * Deletes an assignment and applies BR-V-11 when it was confirmed (inside the caller's
 * transaction).
 */
export async function removeAssignment(
	tx: SqlDriver,
	assignment: { id: Id; shift_id: Id; status: VolunteerAssignmentStatus },
	now: Date
): Promise<void> {
	await tx.run('DELETE FROM volunteer_assignments WHERE id = ?', [assignment.id]);
	if (assignment.status === 'confirmed') {
		await promoteFromWaitlist(tx, assignment.shift_id, now);
	}
}

/**
 * BR-V-13: a volunteer becomes `rejected`/`withdrawn` → their assignments that are not checked in
 * are deleted (in `created_at`, id order), each confirmed one promoting the waiting list.
 */
export async function releaseAssignments(tx: SqlDriver, volunteerId: Id, now: Date): Promise<void> {
	const rows = await tx.query(
		`SELECT id, shift_id, status FROM volunteer_assignments
		WHERE volunteer_id = ? AND checked_in_at IS NULL ORDER BY created_at, id`,
		[volunteerId]
	);
	for (const row of rows) {
		await removeAssignment(
			tx,
			{
				id: String(row.id),
				shift_id: String(row.shift_id),
				status: String(row.status) as VolunteerAssignmentStatus
			},
			now
		);
	}
}

/** Sets the status of an application, with the BR-V-13 effects (inside a transaction). */
export async function changeVolunteerStatus(
	tx: SqlDriver,
	volunteerId: Id,
	status: VolunteerStatus,
	now: Date
): Promise<void> {
	await tx.run('UPDATE volunteers SET status = ?, updated_at = ? WHERE id = ?', [
		status,
		formatDbDateTime(now),
		volunteerId
	]);
	if (status === 'rejected' || status === 'withdrawn') {
		await releaseAssignments(tx, volunteerId, now);
	}
}

// ---------------------------------------------------------------------------------------------
// Volunteers (applications)

export const VOLUNTEER_COLUMNS = `vo.id, vo.event_id, e.name AS event_name, vo.user_id, u.username,
	vo.name, vo.email, vo.phone, vo.skills, vo.message, vo.notes, vo.status, vo.created_at, vo.updated_at`;
export const VOLUNTEER_FROM = `volunteers vo JOIN events e ON e.id = vo.event_id
	LEFT JOIN users u ON u.id = vo.user_id`;

/** Preferred teams, availabilities and assignment figures of some volunteers (one query each). */
export interface VolunteerExtras {
	teams: Map<Id, Ref[]>;
	availabilities: Map<Id, VolunteerAvailability[]>;
	figures: Map<
		Id,
		{ confirmed: number; waitlisted: number; planned_minutes: number; worked_minutes: number }
	>;
}

export async function loadVolunteerExtras(
	db: SqlDriver,
	ids: readonly Id[]
): Promise<VolunteerExtras> {
	const extras: VolunteerExtras = {
		teams: new Map(ids.map((id) => [id, []])),
		availabilities: new Map(ids.map((id) => [id, []])),
		figures: new Map(
			ids.map((id) => [id, { confirmed: 0, waitlisted: 0, planned_minutes: 0, worked_minutes: 0 }])
		)
	};
	if (!ids.length) {
		return extras;
	}
	const placeholders = ids.map(() => '?').join(', ');
	for (const row of await db.query(
		`SELECT p.volunteer_id, t.id, t.name FROM volunteer_team_preferences p
		JOIN volunteer_teams t ON t.id = p.team_id WHERE p.volunteer_id IN (${placeholders})
		ORDER BY t.name COLLATE NOCASE, t.id`,
		ids
	)) {
		extras.teams
			.get(String(row.volunteer_id))
			?.push({ id: String(row.id), name: String(row.name) });
	}
	for (const row of await db.query(
		`SELECT volunteer_id, starts_at, ends_at FROM volunteer_availabilities
		WHERE volunteer_id IN (${placeholders}) ORDER BY starts_at, ends_at, id`,
		ids
	)) {
		extras.availabilities.get(String(row.volunteer_id))?.push({
			starts_at: dbToApiDateTime(row.starts_at),
			ends_at: dbToApiDateTime(row.ends_at)
		});
	}
	for (const row of await db.query(
		`SELECT ${ASSIGNMENT_COLUMNS} FROM ${ASSIGNMENT_FROM} WHERE a.volunteer_id IN (${placeholders})`,
		ids
	)) {
		const assignment = toAssignment(row);
		const figures = extras.figures.get(assignment.volunteer_id);
		if (figures) {
			figures[assignment.status === 'confirmed' ? 'confirmed' : 'waitlisted']++;
			figures.planned_minutes += assignment.planned_minutes;
			figures.worked_minutes += assignment.worked_minutes;
		}
	}
	return extras;
}

export function toVolunteerBase(row: Row) {
	return {
		id: String(row.id),
		event_id: String(row.event_id),
		user_id: toNullableString(row.user_id),
		name: String(row.name),
		email: toNullableString(row.email),
		phone: toNullableString(row.phone),
		skills: parseJson<string[]>(row.skills, []),
		message: String(row.message ?? ''),
		status: String(row.status) as VolunteerStatus,
		created_at: dbToApiDateTime(row.created_at),
		updated_at: dbToApiDateTime(row.updated_at)
	};
}

/** `"username (email)"` labels of users, by id (team leads). */
export async function loadUserRefs(db: SqlDriver, userIds: readonly Id[]): Promise<Ref[]> {
	if (!userIds.length) {
		return [];
	}
	const rows = await db.query(
		`SELECT id, username, email FROM users WHERE id IN (${userIds.map(() => '?').join(', ')})
		ORDER BY username COLLATE NOCASE, id`,
		userIds
	);
	return rows.map((row) => ({ id: String(row.id), name: userLabel(row.username, row.email) }));
}

/**
 * Replaces the preferred teams and the availabilities of a volunteer (inside a transaction);
 * `newId` gives the availability ids.
 */
export async function writeVolunteerLists(
	tx: SqlDriver,
	volunteerId: Id,
	teamIds: readonly Id[],
	periods: readonly DbAvailability[],
	newId: () => string
): Promise<void> {
	await tx.run('DELETE FROM volunteer_team_preferences WHERE volunteer_id = ?', [volunteerId]);
	for (const teamId of teamIds) {
		await tx.run('INSERT INTO volunteer_team_preferences (volunteer_id, team_id) VALUES (?, ?)', [
			volunteerId,
			teamId
		]);
	}
	await tx.run('DELETE FROM volunteer_availabilities WHERE volunteer_id = ?', [volunteerId]);
	for (const period of periods) {
		await tx.run(
			'INSERT INTO volunteer_availabilities (id, volunteer_id, starts_at, ends_at) VALUES (?, ?, ?, ?)',
			[newId(), volunteerId, period.starts_at, period.ends_at]
		);
	}
}

/**
 * BR-V-04: `team_ids` must be teams of the event; otherwise one violation `validators.not_found`
 * on `team_ids`.
 */
export async function checkEventTeams(
	db: SqlDriver,
	eventId: Id | null,
	teamIds: readonly Id[],
	field: string,
	violations: Violation[]
): Promise<void> {
	if (!teamIds.length) {
		return;
	}
	const rows = eventId
		? await db.query(
				`SELECT id FROM volunteer_teams WHERE event_id = ? AND id IN (${teamIds.map(() => '?').join(', ')})`,
				[eventId, ...teamIds]
			)
		: [];
	if (rows.length !== teamIds.length) {
		violations.push({ field, message: 'validators.not_found' });
	}
}
