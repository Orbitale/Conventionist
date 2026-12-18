/**
 * Booth commands (ADM-009). Legacy: `src/Entity/Booth.php`, `BoothCrudController.php`. Permissions
 * use the creators of the booth's venue (BR-023); delete is admin-only.
 */
import type { Booth, BoothSort, Paginated, Violation } from '#lib/types.ts';
import type { Args } from '../args.ts';
import { creatorIds, ownedBy, paginate } from '../common.ts';
import type { CommandContext } from '../context.ts';
import type { Row, SqlDriver, SqlValue } from '../driver.ts';
import { hasDependents, notFound } from '../errors.ts';
import { readListParams } from '../list.ts';
import { denyUnlessGranted, ownerScope, requireUser } from '../permissions.ts';
import { fromBool, newId, parseJson, toBool, toNullableNumber } from '../sql.ts';
import { collectViolations, optionalId, requiredId } from '../validation.ts';
import { requireEditableVenue } from './floors.ts';
import { readBoothFields, type BoothFields } from './layout.ts';

const BOOTH_SORTS: Record<BoothSort, string> = {
	name: 'b.name COLLATE NOCASE',
	room_name: 'r.name COLLATE NOCASE',
	max_number_of_participants: 'b.max_number_of_participants'
};

export const BOOTH_COLUMNS = `b.id, b.name, b.max_number_of_participants, b.available_equipment,
	b.allow_attendee_registration, b.room_id, r.name AS room_name, r.floor_id, f.name AS floor_name,
	f.venue_id, v.name AS venue_name`;
export const BOOTH_FROM = `booths b JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id
	JOIN venues v ON v.id = f.venue_id`;

/** `"<venue> - <floor> - <room> - <booth>"` (Booth::__toString, BR-050). */
export function boothLabel(row: Row): string {
	return ['venue_name', 'floor_name', 'room_name', 'name']
		.map((key) => String(row[key]))
		.join(' - ');
}

/** SQL expression of the BR-050 label, with aliases `v`, `f`, `r`, `b`. */
export const BOOTH_LABEL_SQL = "v.name || ' - ' || f.name || ' - ' || r.name || ' - ' || b.name";

function toBooth(row: Row): Booth {
	return {
		id: String(row.id),
		name: String(row.name),
		max_number_of_participants: toNullableNumber(row.max_number_of_participants),
		available_equipment: parseJson(row.available_equipment, {}),
		allow_attendee_registration: toBool(row.allow_attendee_registration),
		room_id: String(row.room_id),
		room_name: String(row.room_name),
		floor_id: String(row.floor_id),
		floor_name: String(row.floor_name),
		venue_id: String(row.venue_id),
		venue_name: String(row.venue_name),
		label: boothLabel(row)
	};
}

export async function findBooth(db: SqlDriver, id: string): Promise<Booth> {
	const row = await db.get(`SELECT ${BOOTH_COLUMNS} FROM ${BOOTH_FROM} WHERE b.id = ?`, [id]);
	if (!row) {
		throw notFound();
	}
	return toBooth(row);
}

export async function listBooths(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Paginated<Booth>> {
	const user = requireUser(ctx);
	const list = readListParams(args, Object.keys(BOOTH_SORTS) as BoothSort[], {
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
		['roomId', 'b.room_id'],
		['floorId', 'r.floor_id'],
		['venueId', 'f.venue_id']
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
			select: BOOTH_COLUMNS,
			from: BOOTH_FROM,
			where,
			params,
			sorts: BOOTH_SORTS,
			tieBreaker: 'b.id',
			searchColumns: ['b.name', 'r.name', 'f.name', 'v.name']
		},
		toBooth
	);
}

async function boothSubject(db: SqlDriver, booth: Booth) {
	return { creator_ids: await creatorIds(db, 'venue_creators', booth.venue_id) };
}

export async function getBooth(ctx: CommandContext, db: SqlDriver, args: Args): Promise<Booth> {
	requireUser(ctx);
	const booth = await findBooth(db, args.string('boothId'));
	denyUnlessGranted(ctx, 'venue.view', await boothSubject(db, booth));
	return booth;
}

function readBoothPayload(args: Args): BoothFields & { room_id: string } {
	const payload = args.object('payload');
	const violations: Violation[] = [];
	const fields = readBoothFields(payload, violations);
	const room_id = requiredId(payload, 'room_id', violations);
	collectViolations(violations);
	return { ...fields, room_id };
}

function boothValues(data: BoothFields & { room_id: string }) {
	return [
		data.name,
		data.max_number_of_participants,
		JSON.stringify(data.available_equipment),
		fromBool(data.allow_attendee_registration),
		data.room_id
	];
}

export async function createBooth(ctx: CommandContext, db: SqlDriver, args: Args): Promise<Booth> {
	requireUser(ctx);
	const data = readBoothPayload(args);
	await requireEditableVenue(ctx, db, 'room', data.room_id, 'room_id');
	const id = newId();
	await db.run(
		`INSERT INTO booths (name, max_number_of_participants, available_equipment,
			allow_attendee_registration, room_id, id) VALUES (?, ?, ?, ?, ?, ?)`,
		[...boothValues(data), id]
	);
	return findBooth(db, id);
}

export async function updateBooth(ctx: CommandContext, db: SqlDriver, args: Args): Promise<Booth> {
	requireUser(ctx);
	const booth = await findBooth(db, args.string('boothId'));
	denyUnlessGranted(ctx, 'venue.edit', await boothSubject(db, booth));
	const data = readBoothPayload(args);
	if (data.room_id !== booth.room_id) {
		// The room may change, to a room of a venue the user can edit.
		await requireEditableVenue(ctx, db, 'room', data.room_id, 'room_id');
	}
	await db.run(
		`UPDATE booths SET name = ?, max_number_of_participants = ?, available_equipment = ?,
			allow_attendee_registration = ?, room_id = ? WHERE id = ?`,
		[...boothValues(data), booth.id]
	);
	return findBooth(db, booth.id);
}

export async function deleteBooth(ctx: CommandContext, db: SqlDriver, args: Args): Promise<null> {
	requireUser(ctx);
	const booth = await findBooth(db, args.string('boothId'));
	denyUnlessGranted(ctx, 'venue.delete', await boothSubject(db, booth));
	const counts = await db.get<{ slots: number; posts: number }>(
		`SELECT (SELECT COUNT(*) FROM time_slots WHERE booth_id = ?) AS slots,
			(SELECT COUNT(*) FROM volunteer_posts WHERE booth_id = ?) AS posts`,
		[booth.id, booth.id]
	);
	// OQ-016 (D-3): a booth still used by time slots (or volunteer posts, docs/VOLUNTEERS.md C.1)
	// cannot be deleted.
	const blocking = [
		{ kind: 'time_slot' as const, count: Number(counts?.slots ?? 0) },
		{ kind: 'volunteer_post' as const, count: Number(counts?.posts ?? 0) }
	];
	if (blocking.some((blocker) => blocker.count > 0)) {
		throw hasDependents(blocking);
	}
	await db.run('DELETE FROM booths WHERE id = ?', [booth.id]);
	return null;
}

export const boothCommands = {
	list_booths: { access: 'user', handler: listBooths },
	get_booth: { access: 'user', handler: getBooth },
	create_booth: { access: 'user', handler: createBooth },
	update_booth: { access: 'user', handler: updateBooth },
	delete_booth: { access: 'admin', handler: deleteBooth }
} as const;
