/**
 * Time slot commands (ADM-011, ADM-017). Legacy: `src/Entity/TimeSlot.php`,
 * `TimeSlotCrudController.php`, `src/Validator/NoOverlappingTimeSlot*.php`, `TimeSlotVoter.php`.
 * - Lists/views are restricted to slots of events the user owns (OQ-005).
 * - `is_open` is editable (OQ-013).
 * - Validation: BR-006, BR-007, BR-008 per booth (OQ-012), booth inside the event's venue; the
 *   calendar variant applies the same rules (legacy BR-046 validated nothing).
 * - Dates are local wall-clock times, no timezone conversion (OQ-011).
 */
import type { Equipment, Paginated, TimeSlot, TimeSlotSort, Violation } from '#lib/types.ts';
import type { Args } from '../args.ts';
import { creatorIds, ownedBy, paginate } from '../common.ts';
import type { CommandContext } from '../context.ts';
import type { Row, SqlDriver, SqlValue } from '../driver.ts';
import { hasDependents, notFound } from '../errors.ts';
import { readListParams } from '../list.ts';
import { denyUnlessGranted, ownerScope, requireUser } from '../permissions.ts';
import { dbToApiDateTime, formatDbDateTime, fromBool, newId, parseJson, toBool } from '../sql.ts';
import {
	collectViolations,
	equipment,
	optionalId,
	requiredDateTime,
	requiredId,
	validateDateRange
} from '../validation.ts';
import { BOOTH_LABEL_SQL } from './booths.ts';

const TIME_SLOT_SORTS: Record<TimeSlotSort, string> = {
	starts_at: 'ts.starts_at',
	ends_at: 'ts.ends_at',
	event_name: 'e.name COLLATE NOCASE',
	booth_name: 'b.name COLLATE NOCASE'
};

/** SQL of `TimeSlot::isClosedForPlanning()` (BR-017), alias `ts`. */
export const CLOSED_FOR_PLANNING_SQL = `(ts.is_open = 0 OR EXISTS (SELECT 1 FROM scheduled_activities sa
	WHERE sa.time_slot_id = ts.id AND sa.state = 'accepted'))`;

const COLUMNS = `ts.id, ts.event_id, e.name AS event_name, ts.booth_id, b.name AS booth_name,
	${BOOTH_LABEL_SQL} AS booth_label, ts.starts_at, ts.ends_at, ts.is_open, ts.available_equipment,
	${CLOSED_FOR_PLANNING_SQL} AS closed_for_planning,
	(SELECT COUNT(*) FROM scheduled_activities sc WHERE sc.time_slot_id = ts.id) AS scheduled_activities_count,
	ts.created_at, ts.updated_at`;
const FROM = `time_slots ts JOIN events e ON e.id = ts.event_id JOIN booths b ON b.id = ts.booth_id
	JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id JOIN venues v ON v.id = f.venue_id`;

function toTimeSlot(row: Row): TimeSlot {
	return {
		id: String(row.id),
		event_id: String(row.event_id),
		event_name: String(row.event_name),
		booth_id: String(row.booth_id),
		booth_name: String(row.booth_name),
		booth_label: String(row.booth_label),
		starts_at: dbToApiDateTime(row.starts_at),
		ends_at: dbToApiDateTime(row.ends_at),
		is_open: toBool(row.is_open),
		available_equipment: parseJson(row.available_equipment, {}),
		closed_for_planning: toBool(row.closed_for_planning),
		scheduled_activities_count: Number(row.scheduled_activities_count),
		created_at: dbToApiDateTime(row.created_at),
		updated_at: dbToApiDateTime(row.updated_at)
	};
}

export async function findTimeSlot(db: SqlDriver, id: string): Promise<TimeSlot> {
	const row = await db.get(`SELECT ${COLUMNS} FROM ${FROM} WHERE ts.id = ?`, [id]);
	if (!row) {
		throw notFound();
	}
	return toTimeSlot(row);
}

export async function listTimeSlots(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Paginated<TimeSlot>> {
	const user = requireUser(ctx);
	const list = readListParams(args, Object.keys(TIME_SLOT_SORTS) as TimeSlotSort[], {
		sort: 'starts_at',
		direction: 'asc'
	});
	const where: string[] = [];
	const params: SqlValue[] = [];
	const scope = ownerScope(user);
	if (scope) {
		where.push(ownedBy('event_creators', 'ts.event_id'));
		params.push(scope);
	}
	for (const [arg, column] of [
		['eventId', 'ts.event_id'],
		['boothId', 'ts.booth_id']
	] as const) {
		const value = optionalId(args, arg);
		if (value) {
			where.push(`${column} = ?`);
			params.push(value);
		}
	}
	return paginate(
		db,
		list,
		{
			select: COLUMNS,
			from: FROM,
			where,
			params,
			sorts: TIME_SLOT_SORTS,
			tieBreaker: 'ts.id',
			// Q-16/Q-18: the booth label (BR-050) lets one search "<room> <booth>" in one go.
			searchColumns: ['e.name', BOOTH_LABEL_SQL]
		},
		toTimeSlot
	);
}

const eventSubject = async (db: SqlDriver, eventId: string) => ({
	creator_ids: await creatorIds(db, 'event_creators', eventId)
});

export async function getTimeSlot(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<TimeSlot> {
	requireUser(ctx);
	const slot = await findTimeSlot(db, args.string('timeSlotId'));
	denyUnlessGranted(ctx, 'time_slot.view', await eventSubject(db, slot.event_id));
	return slot;
}

interface TimeSlotData {
	event_id: string;
	booth_id: string;
	starts_at: string;
	ends_at: string;
	is_open: boolean;
	available_equipment: Equipment;
}

/**
 * Validates a slot. `violations` may already hold the field-level ones; the event must exist and
 * be editable (checked by the callers). Throws `validation_failed` with every violation.
 */
async function validateTimeSlot(
	db: SqlDriver,
	data: { event_id: string; booth_id: string; starts_at: string | null; ends_at: string | null },
	excludeId: string | null,
	violations: Violation[]
): Promise<void> {
	validateDateRange(data.starts_at, data.ends_at, violations);
	const event = data.event_id
		? await db.get('SELECT starts_at, ends_at, venue_id FROM events WHERE id = ?', [data.event_id])
		: undefined;
	if (data.booth_id) {
		const booth = await db.get(
			`SELECT f.venue_id FROM booths b JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id
			WHERE b.id = ?`,
			[data.booth_id]
		);
		if (!booth) {
			violations.push({ field: 'booth_id', message: 'validators.not_found' });
		} else if (event && booth.venue_id !== event.venue_id) {
			violations.push({ field: 'booth_id', message: 'validators.booth_not_in_venue' });
		}
	}
	const { starts_at, ends_at } = data;
	if (event && starts_at && ends_at) {
		// BR-007 (`TimeSlot::isEventDateValid`).
		const eventStart = String(event.starts_at);
		const eventEnd = String(event.ends_at);
		const inside = (d: string) => d >= eventStart && d <= eventEnd;
		if (!inside(starts_at) || !inside(ends_at)) {
			violations.push({ field: 'starts_at', message: 'validators.time_slot_outside_event' });
		}
	}
	if (data.event_id && data.booth_id && starts_at && ends_at && starts_at < ends_at) {
		// BR-008, per booth (OQ-012: "same time and place").
		const overlap = await db.get(
			`SELECT id FROM time_slots WHERE event_id = ? AND booth_id = ? AND starts_at < ? AND ends_at > ?
			AND id <> ? LIMIT 1`,
			[data.event_id, data.booth_id, ends_at, starts_at, excludeId ?? '']
		);
		if (overlap) {
			violations.push({ field: 'starts_at', message: 'validators.time_slot_overlap' });
			violations.push({ field: 'ends_at', message: '' });
		}
	}
	collectViolations(violations);
}

/** Reads the payload; the referenced event must exist (violation) and be editable (`forbidden`). */
async function readTimeSlotPayload(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args,
	excludeId: string | null
): Promise<TimeSlotData> {
	const payload = args.object('payload');
	const violations: Violation[] = [];
	const event_id = requiredId(payload, 'event_id', violations);
	const booth_id = requiredId(payload, 'booth_id', violations);
	const starts_at = requiredDateTime(payload, 'starts_at', violations);
	const ends_at = requiredDateTime(payload, 'ends_at', violations);
	const is_open = payload.boolean('is_open', true);
	const available_equipment = equipment(payload, 'available_equipment', violations);
	if (event_id) {
		if (await db.get('SELECT id FROM events WHERE id = ?', [event_id])) {
			denyUnlessGranted(ctx, 'event.edit', await eventSubject(db, event_id));
		} else {
			violations.push({ field: 'event_id', message: 'validators.not_found' });
		}
	}
	await validateTimeSlot(db, { event_id, booth_id, starts_at, ends_at }, excludeId, violations);
	return {
		event_id,
		booth_id,
		starts_at: starts_at as string,
		ends_at: ends_at as string,
		is_open,
		available_equipment
	};
}

/** Inserts the slot and returns its id (callers validate and insert in one transaction, F-30). */
async function insertTimeSlot(
	ctx: CommandContext,
	db: SqlDriver,
	data: TimeSlotData
): Promise<string> {
	const id = newId();
	const now = formatDbDateTime(ctx.now());
	await db.run(
		`INSERT INTO time_slots (id, event_id, booth_id, starts_at, ends_at, is_open, available_equipment,
			created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)`,
		[
			id,
			data.event_id,
			data.booth_id,
			data.starts_at,
			data.ends_at,
			fromBool(data.is_open),
			JSON.stringify(data.available_equipment),
			now,
			now
		]
	);
	return id;
}

export async function createTimeSlot(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<TimeSlot> {
	requireUser(ctx);
	// F-30: the BR-008 overlap check and the write run in the same transaction (serialised).
	const id = await db.transaction(async (tx) =>
		insertTimeSlot(ctx, tx, await readTimeSlotPayload(ctx, tx, args, null))
	);
	return findTimeSlot(db, id);
}

export async function updateTimeSlot(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<TimeSlot> {
	requireUser(ctx);
	const slot = await findTimeSlot(db, args.string('timeSlotId'));
	denyUnlessGranted(ctx, 'time_slot.edit', await eventSubject(db, slot.event_id));
	await db.transaction(async (tx) => {
		const data = await readTimeSlotPayload(ctx, tx, args, slot.id);
		await tx.run(
			`UPDATE time_slots SET event_id = ?, booth_id = ?, starts_at = ?, ends_at = ?, is_open = ?,
				available_equipment = ?, updated_at = ? WHERE id = ?`,
			[
				data.event_id,
				data.booth_id,
				data.starts_at,
				data.ends_at,
				fromBool(data.is_open),
				JSON.stringify(data.available_equipment),
				formatDbDateTime(ctx.now()),
				slot.id
			]
		);
	});
	return findTimeSlot(db, slot.id);
}

export async function deleteTimeSlot(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<null> {
	requireUser(ctx);
	const slot = await findTimeSlot(db, args.string('timeSlotId'));
	denyUnlessGranted(ctx, 'time_slot.delete', await eventSubject(db, slot.event_id));
	const shifts = await db.get<{ n: number }>(
		'SELECT COUNT(*) AS n FROM volunteer_shifts WHERE time_slot_id = ?',
		[slot.id]
	);
	// docs/VOLUNTEERS.md C.1: volunteer shifts attached to the slot block it too.
	const blocking = [
		{ kind: 'scheduled_activity' as const, count: slot.scheduled_activities_count },
		{ kind: 'volunteer_shift' as const, count: Number(shifts?.n ?? 0) }
	];
	if (blocking.some((blocker) => blocker.count > 0)) {
		throw hasDependents(blocking);
	}
	await db.run('DELETE FROM time_slots WHERE id = ?', [slot.id]);
	return null;
}

/**
 * ADM-017 / BR-046: selection on a booth row of the calendar. Admin or owner of the event (OQ-001,
 * OQ-006); same validation as `create_time_slot`. Violations use the payload names (`booth_id`,
 * `starts_at`, `ends_at`).
 */
export async function createTimeSlotFromCalendar(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<TimeSlot> {
	requireUser(ctx);
	const eventId = args.string('eventId');
	if (!(await db.get('SELECT id FROM events WHERE id = ?', [eventId]))) {
		throw notFound();
	}
	denyUnlessGranted(ctx, 'event.edit', await eventSubject(db, eventId));
	const violations: Violation[] = [];
	const booth_id = args.string('boothId').trim();
	const starts_at = requiredDateTime(args, 'startsAt', violations);
	const ends_at = requiredDateTime(args, 'endsAt', violations);
	violations.forEach((v) => (v.field = v.field === 'startsAt' ? 'starts_at' : 'ends_at'));
	if (!booth_id) {
		violations.push({ field: 'booth_id', message: 'validators.required' });
	}
	const id = await db.transaction(async (tx) => {
		await validateTimeSlot(
			tx,
			{ event_id: eventId, booth_id, starts_at, ends_at },
			null,
			violations
		);
		return insertTimeSlot(ctx, tx, {
			event_id: eventId,
			booth_id,
			starts_at: starts_at as string,
			ends_at: ends_at as string,
			is_open: true,
			available_equipment: {}
		});
	});
	return findTimeSlot(db, id);
}

export const timeSlotCommands = {
	list_time_slots: { access: 'user', handler: listTimeSlots },
	get_time_slot: { access: 'user', handler: getTimeSlot },
	create_time_slot: { access: 'user', handler: createTimeSlot },
	update_time_slot: { access: 'user', handler: updateTimeSlot },
	delete_time_slot: { access: 'admin', handler: deleteTimeSlot },
	create_time_slot_from_calendar: { access: 'user', handler: createTimeSlotFromCalendar }
} as const;
