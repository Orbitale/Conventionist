/**
 * Room commands (ADM-008). Legacy: `src/Entity/Room.php`, `RoomCrudController.php`. Permissions
 * use the creators of the room's venue (BR-023); delete is admin-only. Nested booths: `layout.ts`.
 */
import type { LayoutSaveResult, Paginated, Ref, Room, RoomSort, Violation } from '#lib/types.ts';
import type { Args } from '../args.ts';
import { creatorIds, ownedBy, paginate } from '../common.ts';
import type { CommandContext } from '../context.ts';
import type { Row, SqlDriver, SqlValue } from '../driver.ts';
import { hasDependents, notFound, validationFailed } from '../errors.ts';
import { readListParams } from '../list.ts';
import { denyUnlessGranted, ownerScope, requireUser } from '../permissions.ts';
import { newId } from '../sql.ts';
import { collectViolations, optionalId, requiredId, requiredText } from '../validation.ts';
import { requireEditableVenue } from './floors.ts';
import { checkNestedBooths, readNestedBooths, syncBooths, type NestedBooth } from './layout.ts';

const ROOM_SORTS: Record<RoomSort, string> = {
	name: 'r.name COLLATE NOCASE',
	floor_name: 'f.name COLLATE NOCASE',
	venue_name: 'v.name COLLATE NOCASE'
};

const COLUMNS = 'r.id, r.name, r.floor_id, f.name AS floor_name, f.venue_id, v.name AS venue_name';
const FROM = 'rooms r JOIN floors f ON f.id = r.floor_id JOIN venues v ON v.id = f.venue_id';

async function boothsByRoom(db: SqlDriver, roomIds: string[]): Promise<Map<string, Ref[]>> {
	const map = new Map<string, Ref[]>(roomIds.map((id) => [id, []]));
	if (roomIds.length) {
		const rows = await db.query(
			`SELECT id, name, room_id FROM booths WHERE room_id IN (${roomIds.map(() => '?').join(', ')})
			ORDER BY name COLLATE NOCASE, id`,
			roomIds
		);
		for (const row of rows) {
			map.get(String(row.room_id))?.push({ id: String(row.id), name: String(row.name) });
		}
	}
	return map;
}

function toRoom(row: Row, booths: Ref[]): Room {
	return {
		id: String(row.id),
		name: String(row.name),
		floor_id: String(row.floor_id),
		floor_name: String(row.floor_name),
		venue_id: String(row.venue_id),
		venue_name: String(row.venue_name),
		booths
	};
}

export async function findRoom(db: SqlDriver, id: string): Promise<Room> {
	const row = await db.get(`SELECT ${COLUMNS} FROM ${FROM} WHERE r.id = ?`, [id]);
	if (!row) {
		throw notFound();
	}
	return toRoom(row, (await boothsByRoom(db, [id])).get(id) ?? []);
}

export async function listRooms(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Paginated<Room>> {
	const user = requireUser(ctx);
	const list = readListParams(args, Object.keys(ROOM_SORTS) as RoomSort[], {
		sort: 'name',
		direction: 'asc'
	});
	const where: string[] = [];
	const params: SqlValue[] = [];
	const scope = ownerScope(user);
	if (scope) {
		where.push(ownedBy('venue_creators', 'f.venue_id'));
		params.push(scope);
	}
	for (const [arg, column] of [
		['floorId', 'r.floor_id'],
		['venueId', 'f.venue_id']
	] as const) {
		const value = optionalId(args, arg);
		if (value) {
			where.push(`${column} = ?`);
			params.push(value);
		}
	}
	const page = await paginate(
		db,
		list,
		{
			select: COLUMNS,
			from: FROM,
			where,
			params,
			sorts: ROOM_SORTS,
			tieBreaker: 'r.id',
			searchColumns: ['r.name', 'f.name', 'v.name']
		},
		(row) => row
	);
	const booths = await boothsByRoom(
		db,
		page.items.map((row) => String(row.id))
	);
	return { ...page, items: page.items.map((row) => toRoom(row, booths.get(String(row.id)) ?? [])) };
}

async function roomSubject(db: SqlDriver, room: Room) {
	return { creator_ids: await creatorIds(db, 'venue_creators', room.venue_id) };
}

export async function getRoom(ctx: CommandContext, db: SqlDriver, args: Args): Promise<Room> {
	requireUser(ctx);
	const room = await findRoom(db, args.string('roomId'));
	denyUnlessGranted(ctx, 'venue.view', await roomSubject(db, room));
	return room;
}

function readRoomPayload(args: Args): { name: string; floor_id: string; booths?: NestedBooth[] } {
	const payload = args.object('payload');
	const violations: Violation[] = [];
	const name = requiredText(payload, 'name', violations);
	const floor_id = requiredId(payload, 'floor_id', violations);
	const booths = readNestedBooths(payload, '', violations);
	collectViolations(violations);
	return { name, floor_id, booths };
}

export async function createRoom(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<LayoutSaveResult<Room>> {
	requireUser(ctx);
	const data = readRoomPayload(args);
	await requireEditableVenue(ctx, db, 'floor', data.floor_id, 'floor_id');
	const id = newId();
	const kept = await db.transaction(async (tx) => {
		await tx.run('INSERT INTO rooms (id, name, floor_id) VALUES (?, ?, ?)', [
			id,
			data.name,
			data.floor_id
		]);
		if (!data.booths) {
			return [];
		}
		await checkNestedBooths(tx, null, data.booths);
		return syncBooths(tx, id, data.booths);
	});
	return { ...(await findRoom(db, id)), kept };
}

export async function updateRoom(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<LayoutSaveResult<Room>> {
	requireUser(ctx);
	const room = await findRoom(db, args.string('roomId'));
	denyUnlessGranted(ctx, 'venue.edit', await roomSubject(db, room));
	const data = readRoomPayload(args);
	// Legacy: the floor field is disabled on edit.
	if (data.floor_id !== room.floor_id) {
		throw validationFailed([{ field: 'floor_id', message: 'validators.cannot_change' }]);
	}
	const kept = await db.transaction(async (tx) => {
		await tx.run('UPDATE rooms SET name = ? WHERE id = ?', [data.name, room.id]);
		if (!data.booths) {
			return [];
		}
		await checkNestedBooths(tx, room.id, data.booths);
		return syncBooths(tx, room.id, data.booths);
	});
	return { ...(await findRoom(db, room.id)), kept };
}

export async function deleteRoom(ctx: CommandContext, db: SqlDriver, args: Args): Promise<null> {
	requireUser(ctx);
	const room = await findRoom(db, args.string('roomId'));
	denyUnlessGranted(ctx, 'venue.delete', await roomSubject(db, room));
	// OQ-016 (D-3): a room that still has booths cannot be deleted.
	if (room.booths.length) {
		throw hasDependents([{ kind: 'booth', count: room.booths.length }]);
	}
	await db.run('DELETE FROM rooms WHERE id = ?', [room.id]);
	return null;
}

export const roomCommands = {
	list_rooms: { access: 'user', handler: listRooms },
	get_room: { access: 'user', handler: getRoom },
	create_room: { access: 'user', handler: createRoom },
	update_room: { access: 'user', handler: updateRoom },
	delete_room: { access: 'admin', handler: deleteRoom }
} as const;
