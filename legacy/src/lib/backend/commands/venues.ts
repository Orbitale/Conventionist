/**
 * Venue commands — REFERENCE IMPLEMENTATION for every other domain.
 *
 * Pattern (copy it):
 * 1. One exported function per command: `(ctx, db, args) => Promise<Result>`. It reads its
 *    parameters with `Args` (→ `invalid_params`), validates the payload (→ `validation_failed`
 *    with i18n violations), checks permissions with `permissions.ts` (→ `unauthenticated` /
 *    `forbidden`), runs SQL through the driver and returns plain objects of `#lib/types.ts`.
 * 2. A `*Commands` map at the bottom, merged into the registry of `./index.ts`.
 * 3. Row → type mapping in one `to<Type>()` function; SQL columns listed explicitly.
 * 4. Tests: `venues.test.ts` (every rule, run on both drivers with `describe.each(DRIVER_KINDS)`:
 *    node:sqlite and sql.js), and `src/routes/api/commands/[command]/server.test.ts` (HTTP mapping).
 *
 * Legacy reference: `src/Entity/Venue.php`, `src/Controller/Admin/VenueCrudController.php`,
 * `src/Security/Voter/VenueVoter.php`.
 */
import type {
	CurrentUser,
	LayoutSaveResult,
	Paginated,
	Ref,
	Venue,
	VenueListItem,
	VenuePayload,
	VenueSort,
	Violation
} from '#lib/types.ts';
import { Args } from '../args.ts';
import type { CommandContext } from '../context.ts';
import type { Row, SqlDriver, SqlValue } from '../driver.ts';
import { hasDependents, notFound } from '../errors.ts';
import { denyUnlessGranted, isAdmin, ownerScope, requireUser } from '../permissions.ts';
import { readListParams, type ListQuery } from '../list.ts';
import { loadCreators, replaceCreators, resolveCreatorIds } from '../common.ts';
import { searchCondition } from '../search.ts';
import { checkNestedFloors, readNestedFloors, syncFloors, type NestedFloor } from './layout.ts';
import {
	dbToApiDateTime,
	formatDbDateTime,
	newId,
	splitIds,
	toNullableNumber,
	toNullableString
} from '../sql.ts';
import {
	collectViolations,
	nullableText,
	requiredText,
	validateEmail,
	validateMapImage
} from '../validation.ts';

const VENUE_SORTS: Record<VenueSort, string> = {
	name: 'v.name COLLATE NOCASE',
	city: 'v.city COLLATE NOCASE',
	created_at: 'v.created_at',
	updated_at: 'v.updated_at'
};

const ADDRESS_FIELDS = [
	'address1',
	'address2',
	'state',
	'zip_code',
	'city',
	'country',
	'latitude',
	'longitude'
] as const;

const CONTACT_FIELDS = ['contact_name', 'contact_email', 'contact_phone'] as const;

const TEXT_FIELDS = [...ADDRESS_FIELDS, ...CONTACT_FIELDS] as const;

const LIST_COLUMNS = `v.id, v.name, ${TEXT_FIELDS.map((f) => `v.${f}`).join(', ')},
	v.map_image IS NOT NULL AS has_map, v.created_at, v.updated_at,
	(SELECT COUNT(*) FROM floors f WHERE f.venue_id = v.id) AS floors_count`;

const DETAIL_COLUMNS = `v.id, v.name, ${TEXT_FIELDS.map((f) => `v.${f}`).join(', ')},
	v.map_image, v.map_width, v.map_height, v.map_mime_type, v.created_at, v.updated_at,
	(SELECT GROUP_CONCAT(vc.user_id) FROM venue_creators vc WHERE vc.venue_id = v.id) AS creator_ids`;

function textFields(row: Row) {
	return Object.fromEntries(TEXT_FIELDS.map((f) => [f, toNullableString(row[f])])) as Record<
		(typeof TEXT_FIELDS)[number],
		string | null
	>;
}

function toVenueListItem(row: Row): VenueListItem {
	return {
		id: String(row.id),
		name: String(row.name),
		...textFields(row),
		has_map: Number(row.has_map) === 1,
		floors_count: Number(row.floors_count),
		created_at: dbToApiDateTime(row.created_at),
		updated_at: dbToApiDateTime(row.updated_at)
	};
}

function toVenue(row: Row, floors: Ref[], creators: Ref[]): Venue {
	return {
		id: String(row.id),
		name: String(row.name),
		...textFields(row),
		map_image: toNullableString(row.map_image),
		map_width: toNullableNumber(row.map_width),
		map_height: toNullableNumber(row.map_height),
		map_mime_type: toNullableString(row.map_mime_type),
		creator_ids: splitIds(row.creator_ids),
		creators,
		floors,
		created_at: dbToApiDateTime(row.created_at),
		updated_at: dbToApiDateTime(row.updated_at)
	};
}

/** Loads a venue or throws `not_found`. No permission check: callers do it. */
export async function findVenue(db: SqlDriver, id: string): Promise<Venue> {
	const row = await db.get(`SELECT ${DETAIL_COLUMNS} FROM venues v WHERE v.id = ?`, [id]);
	if (!row) {
		throw notFound();
	}
	const floors = await db.query<Ref>(
		'SELECT id, name FROM floors WHERE venue_id = ? ORDER BY name COLLATE NOCASE, id',
		[id]
	);
	return toVenue(row, floors, await loadCreators(db, 'venue_creators', id));
}

// ---------------------------------------------------------------------------------------------
// Payload validation

/** `map_image` absent from the payload = keep the current map (update only). */
type ValidatedVenue = Omit<
	VenuePayload,
	'map_image' | 'map_width' | 'map_height' | 'creator_ids' | 'floors'
> & {
	map?: { image: string; width: number; height: number; mime_type: string } | null;
	/** `undefined` = keep the current creators (update). */
	creator_ids?: string[];
	floors?: NestedFloor[];
};

export async function readVenuePayload(
	db: SqlDriver,
	user: CurrentUser,
	args: Args
): Promise<ValidatedVenue> {
	const payload = args.object('payload');
	const violations: Violation[] = [];
	const name = requiredText(payload, 'name', violations);
	const texts = Object.fromEntries(
		TEXT_FIELDS.map((field) => [field, nullableText(payload, field, violations)])
	) as Record<(typeof TEXT_FIELDS)[number], string | null>;
	validateEmail('contact_email', texts.contact_email, violations);

	let map: ValidatedVenue['map'];
	if (payload.has('map_image')) {
		map = validateMapImage(
			payload.optionalString('map_image'),
			payload.optionalInteger('map_width'),
			payload.optionalInteger('map_height'),
			violations
		);
	}
	const floors = readNestedFloors(payload, violations);
	const creator_ids = payload.has('creator_ids')
		? await resolveCreatorIds(db, user, payload.stringList('creator_ids'), violations)
		: undefined;
	collectViolations(violations);
	return { name, ...texts, map, creator_ids, floors };
}

// ---------------------------------------------------------------------------------------------
// Commands

export async function listVenues(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Paginated<VenueListItem>> {
	const user = requireUser(ctx);
	const list: ListQuery<VenueSort> = readListParams(args, Object.keys(VENUE_SORTS) as VenueSort[], {
		sort: 'created_at',
		direction: 'desc'
	});

	const where: string[] = [];
	const params: SqlValue[] = [];
	const scope = ownerScope(user);
	if (scope) {
		where.push(
			'EXISTS (SELECT 1 FROM venue_creators vc WHERE vc.venue_id = v.id AND vc.user_id = ?)'
		);
		params.push(scope);
	}
	const search = searchCondition(
		list.search,
		['name', 'city', 'address1', 'zip_code', 'country'].map((c) => `v.${c}`)
	);
	if (search) {
		where.push(search.sql);
		params.push(...search.params);
	}
	const whereSql = where.length ? `WHERE ${where.join(' AND ')}` : '';

	const total = await db.get<{ total: number }>(
		`SELECT COUNT(*) AS total FROM venues v ${whereSql}`,
		params
	);
	const rows = await db.query(
		`SELECT ${LIST_COLUMNS} FROM venues v ${whereSql}
		ORDER BY ${VENUE_SORTS[list.sort]} ${list.direction.toUpperCase()}, v.id
		LIMIT ? OFFSET ?`,
		[...params, list.perPage, (list.page - 1) * list.perPage]
	);
	return {
		items: rows.map(toVenueListItem),
		total: Number(total?.total ?? 0),
		page: list.page,
		per_page: list.perPage
	};
}

export async function getVenue(ctx: CommandContext, db: SqlDriver, args: Args): Promise<Venue> {
	requireUser(ctx);
	const venue = await findVenue(db, args.string('venueId'));
	denyUnlessGranted(ctx, 'venue.view', venue);
	return venue;
}

export async function createVenue(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<LayoutSaveResult<Venue>> {
	const user = denyUnlessGranted(ctx, 'venue.create');
	const data = await readVenuePayload(db, user, args);
	const id = newId();
	const now = formatDbDateTime(ctx.now());

	const kept = await db.transaction(async (tx) => {
		await tx.run(
			`INSERT INTO venues (id, name, ${TEXT_FIELDS.join(', ')},
				map_image, map_width, map_height, map_mime_type, created_at, updated_at)
			VALUES (?, ?, ${TEXT_FIELDS.map(() => '?').join(', ')}, ?, ?, ?, ?, ?, ?)`,
			[
				id,
				data.name,
				...TEXT_FIELDS.map((f) => data[f]),
				data.map?.image ?? null,
				data.map?.width ?? null,
				data.map?.height ?? null,
				data.map?.mime_type ?? null,
				now,
				now
			]
		);
		// Like Event/Activity (`persistEntity()`), a non-admin creator owns what they create. The
		// legacy Venue controller forgot it, which made new venues invisible to their creator
		// (OQ-003).
		await replaceCreators(
			tx,
			'venue_creators',
			id,
			data.creator_ids ?? (isAdmin(user) ? [] : [user.id])
		);
		if (!data.floors) {
			return [];
		}
		await checkNestedFloors(tx, null, data.floors);
		return syncFloors(tx, id, data.floors);
	});
	return { ...(await findVenue(db, id)), kept };
}

export async function updateVenue(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<LayoutSaveResult<Venue>> {
	const user = requireUser(ctx);
	const id = args.string('venueId');
	const venue = await findVenue(db, id);
	denyUnlessGranted(ctx, 'venue.edit', venue);
	const data = await readVenuePayload(db, user, args);

	const sets = ['name = ?', ...TEXT_FIELDS.map((f) => `${f} = ?`), 'updated_at = ?'];
	const params: SqlValue[] = [
		data.name,
		...TEXT_FIELDS.map((f) => data[f]),
		formatDbDateTime(ctx.now())
	];
	if (data.map !== undefined) {
		sets.push('map_image = ?', 'map_width = ?', 'map_height = ?', 'map_mime_type = ?');
		params.push(
			data.map?.image ?? null,
			data.map?.width ?? null,
			data.map?.height ?? null,
			data.map?.mime_type ?? null
		);
	}
	const kept = await db.transaction(async (tx) => {
		await tx.run(`UPDATE venues SET ${sets.join(', ')} WHERE id = ?`, [...params, id]);
		if (data.creator_ids) {
			await replaceCreators(tx, 'venue_creators', id, data.creator_ids);
		}
		if (!data.floors) {
			return [];
		}
		await checkNestedFloors(tx, id, data.floors);
		return syncFloors(tx, id, data.floors);
	});
	return { ...(await findVenue(db, id)), kept };
}

export async function deleteVenue(ctx: CommandContext, db: SqlDriver, args: Args): Promise<null> {
	requireUser(ctx);
	const venue = await findVenue(db, args.string('venueId'));
	denyUnlessGranted(ctx, 'venue.delete', venue);

	await db.transaction(async (tx) => {
		// Doctrine relations have no ON DELETE: the legacy app fails on a foreign key error when the
		// venue still has floors or events. Report it as a clean `conflict`.
		const dependents = await tx.get<{ floors: number; events: number }>(
			`SELECT (SELECT COUNT(*) FROM floors WHERE venue_id = ?) AS floors,
				(SELECT COUNT(*) FROM events WHERE venue_id = ?) AS events`,
			[venue.id, venue.id]
		);
		const floors = Number(dependents?.floors ?? 0);
		const events = Number(dependents?.events ?? 0);
		if (floors + events > 0) {
			throw hasDependents([
				{ kind: 'floor', count: floors },
				{ kind: 'event', count: events }
			]);
		}
		await tx.run('DELETE FROM venues WHERE id = ?', [venue.id]);
	});
	return null;
}

/**
 * BR-038 (ADM-005): deep copy of a venue with new ids for the venue, its floors, rooms and booths
 * (booth fields, equipment, creators and map copied); events and time slots are not copied. The
 * copy is named after `name` (the UI appends `venue.copy.suffix` in the user's locale). Timestamps
 * of the copy = now.
 */
export async function copyVenue(ctx: CommandContext, db: SqlDriver, args: Args): Promise<Venue> {
	requireUser(ctx);
	const source = await findVenue(db, args.string('venueId'));
	denyUnlessGranted(ctx, 'venue.edit', source);
	const violations: Violation[] = [];
	const name = requiredText(args, 'name', violations);
	collectViolations(violations);

	const id = newId();
	const now = formatDbDateTime(ctx.now());
	await db.transaction(async (tx) => {
		await tx.run(
			`INSERT INTO venues (id, name, ${TEXT_FIELDS.join(', ')},
				map_image, map_width, map_height, map_mime_type, created_at, updated_at)
			SELECT ?, ?, ${TEXT_FIELDS.join(', ')}, map_image, map_width, map_height, map_mime_type, ?, ?
			FROM venues WHERE id = ?`,
			[id, name, now, now, source.id]
		);
		await replaceCreators(tx, 'venue_creators', id, source.creator_ids);
		const floors = await tx.query('SELECT id, name FROM floors WHERE venue_id = ? ORDER BY rowid', [
			source.id
		]);
		for (const floor of floors) {
			const floorId = newId();
			await tx.run('INSERT INTO floors (id, name, venue_id) VALUES (?, ?, ?)', [
				floorId,
				floor.name,
				id
			]);
			const rooms = await tx.query('SELECT id, name FROM rooms WHERE floor_id = ? ORDER BY rowid', [
				floor.id
			]);
			for (const room of rooms) {
				const roomId = newId();
				await tx.run('INSERT INTO rooms (id, name, floor_id) VALUES (?, ?, ?)', [
					roomId,
					room.name,
					floorId
				]);
				const booths = await tx.query('SELECT id FROM booths WHERE room_id = ? ORDER BY rowid', [
					room.id
				]);
				for (const booth of booths) {
					await tx.run(
						`INSERT INTO booths (id, name, max_number_of_participants, available_equipment,
							allow_attendee_registration, room_id)
						SELECT ?, name, max_number_of_participants, available_equipment,
							allow_attendee_registration, ? FROM booths WHERE id = ?`,
						[newId(), roomId, booth.id]
					);
				}
			}
		}
	});
	return findVenue(db, id);
}

export const venueCommands = {
	list_venues: { access: 'user', handler: listVenues },
	get_venue: { access: 'user', handler: getVenue },
	create_venue: { access: 'user', handler: createVenue },
	update_venue: { access: 'user', handler: updateVenue },
	delete_venue: { access: 'admin', handler: deleteVenue },
	copy_venue: { access: 'user', handler: copyVenue }
} as const;
