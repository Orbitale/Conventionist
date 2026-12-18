/**
 * Floor commands (ADM-007). Legacy: `src/Entity/Floor.php`, `FloorCrudController.php`. Permissions
 * use the creators of the floor's venue (BR-023); delete is admin-only (`CAN_DELETE_VENUE`).
 * Nested rooms/booths editing: see `layout.ts` (BR-039, OQ-016).
 */
import type { Floor, FloorSort, LayoutSaveResult, Paginated, Ref, Violation } from '#lib/types.ts';
import type { Args } from '../args.ts';
import { creatorIds, ownedBy, paginate } from '../common.ts';
import type { CommandContext } from '../context.ts';
import type { Row, SqlDriver, SqlValue } from '../driver.ts';
import { hasDependents, notFound, validationFailed } from '../errors.ts';
import { readListParams } from '../list.ts';
import { denyUnlessGranted, ownerScope, requireUser } from '../permissions.ts';
import { collectViolations, optionalId, requiredId, requiredText } from '../validation.ts';
import { newId } from '../sql.ts';
import { checkNestedRooms, readNestedRooms, syncRooms, type NestedRoom } from './layout.ts';

const FLOOR_SORTS: Record<FloorSort, string> = {
	name: 'f.name COLLATE NOCASE',
	venue_name: 'v.name COLLATE NOCASE'
};

const COLUMNS = 'f.id, f.name, f.venue_id, v.name AS venue_name';
const FROM = 'floors f JOIN venues v ON v.id = f.venue_id';

async function roomsByFloor(db: SqlDriver, floorIds: string[]): Promise<Map<string, Ref[]>> {
	const map = new Map<string, Ref[]>(floorIds.map((id) => [id, []]));
	if (floorIds.length) {
		const rows = await db.query(
			`SELECT id, name, floor_id FROM rooms WHERE floor_id IN (${floorIds.map(() => '?').join(', ')})
			ORDER BY name COLLATE NOCASE, id`,
			floorIds
		);
		for (const row of rows) {
			map.get(String(row.floor_id))?.push({ id: String(row.id), name: String(row.name) });
		}
	}
	return map;
}

function toFloor(row: Row, rooms: Ref[]): Floor {
	return {
		id: String(row.id),
		name: String(row.name),
		venue_id: String(row.venue_id),
		venue_name: String(row.venue_name),
		rooms
	};
}

export async function findFloor(db: SqlDriver, id: string): Promise<Floor> {
	const row = await db.get(`SELECT ${COLUMNS} FROM ${FROM} WHERE f.id = ?`, [id]);
	if (!row) {
		throw notFound();
	}
	return toFloor(row, (await roomsByFloor(db, [id])).get(id) ?? []);
}

/**
 * A parent referenced by a payload (`venue_id`, `floor_id`, `room_id`): missing →
 * `validators.not_found` on `field`; existing but its venue is not editable by the user →
 * `forbidden` (OQ-004: users only attach things to what they own). Returns the venue id.
 */
export async function requireEditableVenue(
	ctx: CommandContext,
	db: SqlDriver,
	parent: 'venue' | 'floor' | 'room',
	parentId: string,
	field: string
): Promise<string> {
	const sql = {
		venue: 'SELECT id AS venue_id FROM venues WHERE id = ?',
		floor: 'SELECT venue_id FROM floors WHERE id = ?',
		room: 'SELECT f.venue_id FROM rooms r JOIN floors f ON f.id = r.floor_id WHERE r.id = ?'
	}[parent];
	const row = await db.get(sql, [parentId]);
	if (!row) {
		throw validationFailed([{ field, message: 'validators.not_found' }]);
	}
	const venueId = String(row.venue_id);
	denyUnlessGranted(ctx, 'venue.edit', {
		creator_ids: await creatorIds(db, 'venue_creators', venueId)
	});
	return venueId;
}

export async function listFloors(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Paginated<Floor>> {
	const user = requireUser(ctx);
	const list = readListParams(args, Object.keys(FLOOR_SORTS) as FloorSort[], {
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
	const venueId = optionalId(args, 'venueId');
	if (venueId) {
		where.push('f.venue_id = ?');
		params.push(venueId);
	}
	const page = await paginate(
		db,
		list,
		{
			select: COLUMNS,
			from: FROM,
			where,
			params,
			sorts: FLOOR_SORTS,
			tieBreaker: 'f.id',
			searchColumns: ['f.name', 'v.name']
		},
		(row) => row
	);
	const rooms = await roomsByFloor(
		db,
		page.items.map((row) => String(row.id))
	);
	return { ...page, items: page.items.map((row) => toFloor(row, rooms.get(String(row.id)) ?? [])) };
}

async function floorSubject(db: SqlDriver, floor: Floor) {
	return { creator_ids: await creatorIds(db, 'venue_creators', floor.venue_id) };
}

export async function getFloor(ctx: CommandContext, db: SqlDriver, args: Args): Promise<Floor> {
	requireUser(ctx);
	const floor = await findFloor(db, args.string('floorId'));
	denyUnlessGranted(ctx, 'venue.view', await floorSubject(db, floor));
	return floor;
}

function readFloorPayload(args: Args): { name: string; venue_id: string; rooms?: NestedRoom[] } {
	const payload = args.object('payload');
	const violations: Violation[] = [];
	const name = requiredText(payload, 'name', violations);
	const venue_id = requiredId(payload, 'venue_id', violations);
	const rooms = readNestedRooms(payload, '', violations);
	collectViolations(violations);
	return { name, venue_id, rooms };
}

export async function createFloor(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<LayoutSaveResult<Floor>> {
	requireUser(ctx);
	const data = readFloorPayload(args);
	await requireEditableVenue(ctx, db, 'venue', data.venue_id, 'venue_id');
	const id = newId();
	const kept = await db.transaction(async (tx) => {
		await tx.run('INSERT INTO floors (id, name, venue_id) VALUES (?, ?, ?)', [
			id,
			data.name,
			data.venue_id
		]);
		if (!data.rooms) {
			return [];
		}
		await checkNestedRooms(tx, null, data.rooms);
		return syncRooms(tx, id, data.rooms);
	});
	return { ...(await findFloor(db, id)), kept };
}

export async function updateFloor(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<LayoutSaveResult<Floor>> {
	requireUser(ctx);
	const floor = await findFloor(db, args.string('floorId'));
	denyUnlessGranted(ctx, 'venue.edit', await floorSubject(db, floor));
	const data = readFloorPayload(args);
	// Legacy: the venue field is disabled on edit.
	if (data.venue_id !== floor.venue_id) {
		throw validationFailed([{ field: 'venue_id', message: 'validators.cannot_change' }]);
	}
	const kept = await db.transaction(async (tx) => {
		await tx.run('UPDATE floors SET name = ? WHERE id = ?', [data.name, floor.id]);
		if (!data.rooms) {
			return [];
		}
		await checkNestedRooms(tx, floor.id, data.rooms);
		return syncRooms(tx, floor.id, data.rooms);
	});
	return { ...(await findFloor(db, floor.id)), kept };
}

export async function deleteFloor(ctx: CommandContext, db: SqlDriver, args: Args): Promise<null> {
	requireUser(ctx);
	const floor = await findFloor(db, args.string('floorId'));
	denyUnlessGranted(ctx, 'venue.delete', await floorSubject(db, floor));
	// OQ-016 (D-3): a floor that still has rooms cannot be deleted.
	if (floor.rooms.length) {
		throw hasDependents([{ kind: 'room', count: floor.rooms.length }]);
	}
	await db.run('DELETE FROM floors WHERE id = ?', [floor.id]);
	return null;
}

export const floorCommands = {
	list_floors: { access: 'user', handler: listFloors },
	get_floor: { access: 'user', handler: getFloor },
	create_floor: { access: 'user', handler: createFloor },
	update_floor: { access: 'user', handler: updateFloor },
	delete_floor: { access: 'admin', handler: deleteFloor }
} as const;
