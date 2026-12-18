/**
 * Activity commands (ADM-010). Legacy: `src/Entity/Activity.php`, `ActivityCrudController.php`,
 * `ActivityVoter.php`. Lists scoped to the creators; view/edit by creators (OQ-002); delete
 * admin-only (OQ-008: `CAN_DELETE_ACTIVITY` applied); non-admin author always kept in the creators
 * (BR-024, OQ-007).
 */
import type { Activity, ActivitySort, Paginated, Ref, Violation } from '#lib/types.ts';
import type { Args } from '../args.ts';
import {
	loadCreators,
	loadCreatorsOf,
	ownedBy,
	paginate,
	replaceCreators,
	resolveCreatorIds
} from '../common.ts';
import type { CommandContext } from '../context.ts';
import type { Row, SqlDriver, SqlValue } from '../driver.ts';
import { hasDependents, notFound } from '../errors.ts';
import { readListParams } from '../list.ts';
import { denyUnlessGranted, isAdmin, ownerScope, requireUser } from '../permissions.ts';
import {
	dbToApiDateTime,
	formatDbDateTime,
	newId,
	parseJson,
	splitIds,
	toNullableNumber
} from '../sql.ts';
import {
	collectViolations,
	equipment,
	optionalPositiveInteger,
	requiredText
} from '../validation.ts';

const ACTIVITY_SORTS: Record<ActivitySort, string> = {
	name: 'a.name COLLATE NOCASE',
	max_number_of_participants: 'a.max_number_of_participants',
	created_at: 'a.created_at'
};

const COLUMNS = `a.id, a.name, a.description, a.max_number_of_participants, a.needed_equipment,
	a.created_at, a.updated_at,
	(SELECT GROUP_CONCAT(ac.user_id) FROM activity_creators ac WHERE ac.activity_id = a.id) AS creator_ids`;

function toActivity(row: Row, creators: Ref[]): Activity {
	return {
		id: String(row.id),
		name: String(row.name),
		description: String(row.description ?? ''),
		max_number_of_participants: toNullableNumber(row.max_number_of_participants),
		needed_equipment: parseJson(row.needed_equipment, {}),
		creator_ids: splitIds(row.creator_ids),
		creators,
		created_at: dbToApiDateTime(row.created_at),
		updated_at: dbToApiDateTime(row.updated_at)
	};
}

export async function findActivity(db: SqlDriver, id: string): Promise<Activity> {
	const row = await db.get(`SELECT ${COLUMNS} FROM activities a WHERE a.id = ?`, [id]);
	if (!row) {
		throw notFound();
	}
	return toActivity(row, await loadCreators(db, 'activity_creators', id));
}

export async function listActivities(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Paginated<Activity>> {
	const user = requireUser(ctx);
	const list = readListParams(args, Object.keys(ACTIVITY_SORTS) as ActivitySort[], {
		sort: 'name',
		direction: 'asc'
	});
	const where: string[] = [];
	const params: SqlValue[] = [];
	const scope = ownerScope(user);
	if (scope) {
		where.push(ownedBy('activity_creators', 'a.id'));
		params.push(scope);
	}
	const page = await paginate(
		db,
		list,
		{
			select: COLUMNS,
			from: 'activities a',
			where,
			params,
			sorts: ACTIVITY_SORTS,
			tieBreaker: 'a.id',
			searchColumns: ['a.name', 'a.description']
		},
		(row) => toActivity(row, [])
	);
	// Q-14: the list shows the creators' names too.
	const creators = await loadCreatorsOf(
		db,
		'activity_creators',
		page.items.map((item) => item.id)
	);
	return {
		...page,
		items: page.items.map((item) => ({ ...item, creators: creators.get(item.id) ?? [] }))
	};
}

export async function getActivity(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Activity> {
	requireUser(ctx);
	const activity = await findActivity(db, args.string('activityId'));
	denyUnlessGranted(ctx, 'activity.view', activity);
	return activity;
}

interface ActivityData {
	name: string;
	description: string;
	max_number_of_participants: number | null;
	needed_equipment: Record<string, number>;
	creator_ids: string[];
}

async function readActivityPayload(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<ActivityData> {
	const user = requireUser(ctx);
	const payload = args.object('payload');
	const violations: Violation[] = [];
	const data = {
		name: requiredText(payload, 'name', violations),
		description: (payload.optionalString('description') ?? '').trim(),
		max_number_of_participants: optionalPositiveInteger(
			payload,
			'max_number_of_participants',
			violations
		),
		needed_equipment: equipment(payload, 'needed_equipment', violations),
		creator_ids: await resolveCreatorIds(
			db,
			user,
			payload.stringList('creator_ids', []),
			violations
		)
	};
	collectViolations(violations);
	return data;
}

/** Inserts an activity (also used by the public proposal flow, BR-035). */
export async function insertActivity(
	tx: SqlDriver,
	data: ActivityData,
	now: Date
): Promise<string> {
	const id = newId();
	const timestamp = formatDbDateTime(now);
	await tx.run(
		`INSERT INTO activities (id, name, description, max_number_of_participants, needed_equipment,
			created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)`,
		[
			id,
			data.name,
			data.description,
			data.max_number_of_participants,
			JSON.stringify(data.needed_equipment),
			timestamp,
			timestamp
		]
	);
	await replaceCreators(tx, 'activity_creators', id, data.creator_ids);
	return id;
}

export async function createActivity(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Activity> {
	denyUnlessGranted(ctx, 'activity.create');
	const data = await readActivityPayload(ctx, db, args);
	const id = await db.transaction((tx) => insertActivity(tx, data, ctx.now()));
	return findActivity(db, id);
}

export async function updateActivity(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Activity> {
	requireUser(ctx);
	const activity = await findActivity(db, args.string('activityId'));
	denyUnlessGranted(ctx, 'activity.edit', activity);
	const data = await readActivityPayload(ctx, db, args);
	await db.transaction(async (tx) => {
		await tx.run(
			`UPDATE activities SET name = ?, description = ?, max_number_of_participants = ?,
				needed_equipment = ?, updated_at = ? WHERE id = ?`,
			[
				data.name,
				data.description,
				data.max_number_of_participants,
				JSON.stringify(data.needed_equipment),
				formatDbDateTime(ctx.now()),
				activity.id
			]
		);
		await replaceCreators(tx, 'activity_creators', activity.id, data.creator_ids);
	});
	return findActivity(db, activity.id);
}

export async function deleteActivity(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<null> {
	requireUser(ctx);
	const activity = await findActivity(db, args.string('activityId'));
	denyUnlessGranted(ctx, 'activity.delete', activity);
	const used = await db.get<{ n: number }>(
		'SELECT COUNT(*) AS n FROM scheduled_activities WHERE activity_id = ?',
		[activity.id]
	);
	if (Number(used?.n) > 0) {
		throw hasDependents([{ kind: 'scheduled_activity', count: Number(used?.n) }]);
	}
	await db.run('DELETE FROM activities WHERE id = ?', [activity.id]);
	return null;
}

/** Activities whose creators contain the user (BR-036), sorted by name. */
export async function myActivities(db: SqlDriver, userId: string): Promise<Ref[]> {
	const rows = await db.query(
		`SELECT a.id, a.name FROM activities a WHERE ${ownedBy('activity_creators', 'a.id')}
		ORDER BY a.name COLLATE NOCASE, a.id`,
		[userId]
	);
	return rows.map((row) => ({ id: String(row.id), name: String(row.name) }));
}

export async function listMyActivities(ctx: CommandContext, db: SqlDriver): Promise<Ref[]> {
	return myActivities(db, requireUser(ctx).id);
}

/** Options of the scheduled activity form: own activities (admin: all). */
export async function listActivityOptions(ctx: CommandContext, db: SqlDriver): Promise<Ref[]> {
	const user = requireUser(ctx);
	if (!isAdmin(user)) {
		return myActivities(db, user.id);
	}
	const rows = await db.query('SELECT id, name FROM activities ORDER BY name COLLATE NOCASE, id');
	return rows.map((row) => ({ id: String(row.id), name: String(row.name) }));
}

export const activityCommands = {
	list_activities: { access: 'user', handler: listActivities },
	get_activity: { access: 'user', handler: getActivity },
	create_activity: { access: 'user', handler: createActivity },
	update_activity: { access: 'user', handler: updateActivity },
	delete_activity: { access: 'admin', handler: deleteActivity },
	list_my_activities: { access: 'user', handler: listMyActivities },
	list_activity_options: { access: 'user', handler: listActivityOptions }
} as const;
