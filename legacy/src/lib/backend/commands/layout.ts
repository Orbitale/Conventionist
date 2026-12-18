/**
 * Nested editing of a venue layout (venue → floors → rooms → booths), shared by `venues.ts`,
 * `floors.ts` and `rooms.ts`. Port of the EasyAdmin nested collections
 * (`src/Controller/Admin/NestedControllers/*`, `GenericCrudMethods::refreshNestedRelations`,
 * BR-039) with the OQ-016 decision (D-3): removing a nested item really deletes it (with its own
 * nested items), unless a time slot references one of its booths: then the item is KEPT whole and
 * reported in the result's `kept` (QUIRKS-1 Q-13, as the form's help text says), and the rest of
 * the save goes on.
 *
 * Payload semantics (`NestedFloorPayload`, `NestedRoomPayload`, `NestedBoothPayload`):
 * - a list that is absent (`undefined`) leaves the children untouched;
 * - a list that is present is the complete list of children: items with an `id` update that
 *   child (it must already belong to the same parent, else `validators.not_found` on `<path>.id`),
 *   items without `id` are created, existing children that are absent are deleted.
 * Violations use dotted paths: `floors.0.rooms.1.booths.2.name`.
 */
import type { Equipment, KeptLayoutItem, Violation } from '#lib/types.ts';
import type { Args } from '../args.ts';
import type { SqlDriver } from '../driver.ts';
import { validationFailed } from '../errors.ts';
import { fromBool, newId } from '../sql.ts';
import { equipment, optionalId, optionalPositiveInteger, requiredText } from '../validation.ts';

export interface BoothFields {
	name: string;
	max_number_of_participants: number | null;
	available_equipment: Equipment;
	allow_attendee_registration: boolean;
}

export interface NestedBooth extends BoothFields {
	id: string | null;
	path: string;
}

export interface NestedRoom {
	id: string | null;
	name: string;
	path: string;
	booths?: NestedBooth[];
}

export interface NestedFloor {
	id: string | null;
	name: string;
	path: string;
	rooms?: NestedRoom[];
}

function prefixed(prefix: string, violations: Violation[], local: Violation[]): void {
	violations.push(...local.map((v) => ({ ...v, field: `${prefix}${v.field}` })));
}

/** Booth fields (`BoothPayload` minus `room_id`): name required, BR-037 equipment, BR-051 default. */
export function readBoothFields(payload: Args, violations: Violation[]): BoothFields {
	return {
		name: requiredText(payload, 'name', violations),
		max_number_of_participants: optionalPositiveInteger(
			payload,
			'max_number_of_participants',
			violations
		),
		available_equipment: equipment(payload, 'available_equipment', violations),
		allow_attendee_registration: payload.boolean('allow_attendee_registration', true)
	};
}

export function readNestedBooths(
	payload: Args,
	prefix: string,
	violations: Violation[]
): NestedBooth[] | undefined {
	return payload.optionalObjectList('booths')?.map((item, index) => {
		const path = `${prefix}booths.${index}.`;
		const local: Violation[] = [];
		const fields = readBoothFields(item, local);
		prefixed(path, violations, local);
		return { id: optionalId(item, 'id'), path, ...fields };
	});
}

export function readNestedRooms(
	payload: Args,
	prefix: string,
	violations: Violation[]
): NestedRoom[] | undefined {
	return payload.optionalObjectList('rooms')?.map((item, index) => {
		const path = `${prefix}rooms.${index}.`;
		const local: Violation[] = [];
		const name = requiredText(item, 'name', local);
		prefixed(path, violations, local);
		return {
			id: optionalId(item, 'id'),
			name,
			path,
			booths: readNestedBooths(item, path, violations)
		};
	});
}

export function readNestedFloors(
	payload: Args,
	violations: Violation[]
): NestedFloor[] | undefined {
	return payload.optionalObjectList('floors')?.map((item, index) => {
		const path = `floors.${index}.`;
		const local: Violation[] = [];
		const name = requiredText(item, 'name', local);
		prefixed(path, violations, local);
		return {
			id: optionalId(item, 'id'),
			name,
			path,
			rooms: readNestedRooms(item, path, violations)
		};
	});
}

// ---------------------------------------------------------------------------------------------
// Synchronisation (inside the caller's transaction)

/** Children of a parent, in insertion (`rowid`) order (deterministic `kept` order). */
async function childIds(
	tx: SqlDriver,
	table: string,
	parentColumn: string,
	parentId: string
): Promise<string[]> {
	const rows = await tx.query<{ id: string }>(
		`SELECT id FROM ${table} WHERE ${parentColumn} = ? ORDER BY rowid`,
		[parentId]
	);
	return rows.map((row) => String(row.id));
}

/** Ids given in a nested list must belong to the parent (and appear once). */
function checkIds(
	items: { id: string | null; path: string }[],
	existing: Set<string>,
	violations: Violation[]
): void {
	const seen = new Set<string>();
	for (const item of items) {
		if (item.id === null) {
			continue;
		}
		if (!existing.has(item.id) || seen.has(item.id)) {
			violations.push({ field: `${item.path}id`, message: 'validators.not_found' });
		}
		seen.add(item.id);
	}
}

/**
 * Number of time slots using the booths of a floor, a room or a booth (`kind`, `id`).
 * Same SQL in Rust (`layout.rs`).
 */
async function timeSlotsUsing(
	tx: SqlDriver,
	kind: KeptLayoutItem['kind'],
	id: string
): Promise<number> {
	const booths = {
		booth: 'SELECT ?',
		room: 'SELECT b.id FROM booths b WHERE b.room_id = ?',
		floor: 'SELECT b.id FROM booths b JOIN rooms r ON r.id = b.room_id WHERE r.floor_id = ?'
	}[kind];
	const row = await tx.get<{ n: number }>(
		`SELECT COUNT(*) AS n FROM time_slots WHERE booth_id IN (${booths})`,
		[id]
	);
	return Number(row?.n ?? 0);
}

/** Name and BR-050 label of a kept item. */
async function keptItem(
	tx: SqlDriver,
	kind: KeptLayoutItem['kind'],
	id: string,
	count: number
): Promise<KeptLayoutItem> {
	const sql = {
		floor: `SELECT f.name, v.name || ' - ' || f.name AS label
			FROM floors f JOIN venues v ON v.id = f.venue_id WHERE f.id = ?`,
		room: `SELECT r.name, v.name || ' - ' || f.name || ' - ' || r.name AS label
			FROM rooms r JOIN floors f ON f.id = r.floor_id JOIN venues v ON v.id = f.venue_id
			WHERE r.id = ?`,
		booth: `SELECT b.name, v.name || ' - ' || f.name || ' - ' || r.name || ' - ' || b.name AS label
			FROM booths b JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id
			JOIN venues v ON v.id = f.venue_id WHERE b.id = ?`
	}[kind];
	const row = await tx.get<{ name: string; label: string }>(sql, [id]);
	return {
		kind,
		id,
		name: String(row?.name ?? ''),
		label: String(row?.label ?? ''),
		reason: 'used_by_time_slots',
		time_slots_count: count
	};
}

/**
 * Removes a child that the payload left out (OQ-016 + QUIRKS-1 Q-13): when time slots use one of
 * its booths it is **kept whole** (with its rooms and booths) and reported in `kept`; otherwise it
 * is deleted with its subtree.
 */
async function removeChild(
	tx: SqlDriver,
	kind: KeptLayoutItem['kind'],
	id: string,
	kept: KeptLayoutItem[]
): Promise<void> {
	const used = await timeSlotsUsing(tx, kind, id);
	if (used > 0) {
		kept.push(await keptItem(tx, kind, id, used));
		return;
	}
	if (kind === 'floor') {
		await tx.run('DELETE FROM booths WHERE room_id IN (SELECT id FROM rooms WHERE floor_id = ?)', [
			id
		]);
		await tx.run('DELETE FROM rooms WHERE floor_id = ?', [id]);
		await tx.run('DELETE FROM floors WHERE id = ?', [id]);
	} else if (kind === 'room') {
		await tx.run('DELETE FROM booths WHERE room_id = ?', [id]);
		await tx.run('DELETE FROM rooms WHERE id = ?', [id]);
	} else {
		await tx.run('DELETE FROM booths WHERE id = ?', [id]);
	}
}

/**
 * Pre-checks every nested id of the tree (before writing anything) so that all wrong ids are
 * reported at once as violations.
 */
async function checkTree(
	tx: SqlDriver,
	level: 'floors' | 'rooms' | 'booths',
	parentId: string | null,
	items: (NestedFloor | NestedRoom | NestedBooth)[],
	violations: Violation[]
): Promise<void> {
	const parentColumn = { floors: 'venue_id', rooms: 'floor_id', booths: 'room_id' }[level];
	const existing = new Set(parentId ? await childIds(tx, level, parentColumn, parentId) : []);
	checkIds(items, existing, violations);
	for (const item of items) {
		const id = item.id !== null && existing.has(item.id) ? item.id : null;
		if ('rooms' in item && item.rooms) {
			await checkTree(tx, 'rooms', id, item.rooms, violations);
		}
		if ('booths' in item && item.booths) {
			await checkTree(tx, 'booths', id, item.booths, violations);
		}
	}
}

export async function checkNestedFloors(
	tx: SqlDriver,
	venueId: string | null,
	floors: NestedFloor[]
): Promise<void> {
	const violations: Violation[] = [];
	await checkTree(tx, 'floors', venueId, floors, violations);
	if (violations.length) {
		throw validationFailed(violations);
	}
}

export async function checkNestedRooms(
	tx: SqlDriver,
	floorId: string | null,
	rooms: NestedRoom[]
): Promise<void> {
	const violations: Violation[] = [];
	await checkTree(tx, 'rooms', floorId, rooms, violations);
	if (violations.length) {
		throw validationFailed(violations);
	}
}

export async function checkNestedBooths(
	tx: SqlDriver,
	roomId: string | null,
	booths: NestedBooth[]
): Promise<void> {
	const violations: Violation[] = [];
	await checkTree(tx, 'booths', roomId, booths, violations);
	if (violations.length) {
		throw validationFailed(violations);
	}
}

/** Existing children absent from the payload, removed (or kept, Q-13) in `rowid` order. */
async function removeAbsent(
	tx: SqlDriver,
	kind: KeptLayoutItem['kind'],
	existing: string[],
	items: { id: string | null }[],
	kept: KeptLayoutItem[]
): Promise<void> {
	const listed = new Set(items.map((item) => item.id).filter((id): id is string => id !== null));
	for (const id of existing) {
		if (!listed.has(id)) {
			await removeChild(tx, kind, id, kept);
		}
	}
}

/**
 * Synchronises the booths of a room with the payload. Removed booths used by time slots are kept
 * and appended to `kept` (Q-13). Returns `kept`.
 */
export async function syncBooths(
	tx: SqlDriver,
	roomId: string,
	booths: NestedBooth[],
	kept: KeptLayoutItem[] = []
): Promise<KeptLayoutItem[]> {
	await removeAbsent(tx, 'booth', await childIds(tx, 'booths', 'room_id', roomId), booths, kept);
	for (const booth of booths) {
		const values = [
			booth.name,
			booth.max_number_of_participants,
			JSON.stringify(booth.available_equipment),
			fromBool(booth.allow_attendee_registration)
		];
		if (booth.id) {
			await tx.run(
				`UPDATE booths SET name = ?, max_number_of_participants = ?, available_equipment = ?,
					allow_attendee_registration = ? WHERE id = ?`,
				[...values, booth.id]
			);
		} else {
			await tx.run(
				`INSERT INTO booths (id, name, max_number_of_participants, available_equipment,
					allow_attendee_registration, room_id) VALUES (?, ?, ?, ?, ?, ?)`,
				[newId(), ...values, roomId]
			);
		}
	}
	return kept;
}

export async function syncRooms(
	tx: SqlDriver,
	floorId: string,
	rooms: NestedRoom[],
	kept: KeptLayoutItem[] = []
): Promise<KeptLayoutItem[]> {
	await removeAbsent(tx, 'room', await childIds(tx, 'rooms', 'floor_id', floorId), rooms, kept);
	for (const room of rooms) {
		let id = room.id;
		if (id) {
			await tx.run('UPDATE rooms SET name = ? WHERE id = ?', [room.name, id]);
		} else {
			id = newId();
			await tx.run('INSERT INTO rooms (id, name, floor_id) VALUES (?, ?, ?)', [
				id,
				room.name,
				floorId
			]);
		}
		if (room.booths) {
			await syncBooths(tx, id, room.booths, kept);
		}
	}
	return kept;
}

export async function syncFloors(
	tx: SqlDriver,
	venueId: string,
	floors: NestedFloor[],
	kept: KeptLayoutItem[] = []
): Promise<KeptLayoutItem[]> {
	await removeAbsent(tx, 'floor', await childIds(tx, 'floors', 'venue_id', venueId), floors, kept);
	for (const floor of floors) {
		let id = floor.id;
		if (id) {
			await tx.run('UPDATE floors SET name = ? WHERE id = ?', [floor.name, id]);
		} else {
			id = newId();
			await tx.run('INSERT INTO floors (id, name, venue_id) VALUES (?, ?, ?)', [
				id,
				floor.name,
				venueId
			]);
		}
		if (floor.rooms) {
			await syncRooms(tx, id, floor.rooms, kept);
		}
	}
	return kept;
}
