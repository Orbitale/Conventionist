/**
 * Volunteer posts / missions (V-03, docs/VOLUNTEERS.md; contract docs/COMMANDS.md §12.3). Editing
 * needs `volunteer_team.manage` on the post's team (event creators + team leads); seeing them
 * `volunteer.view`. A post may take place on a booth of the event's venue (BR-V-03).
 */
import type { Id, Paginated, Violation, VolunteerPost, VolunteerPostSort } from '#lib/types.ts';
import type { Args } from '../args.ts';
import { paginate } from '../common.ts';
import type { CommandContext } from '../context.ts';
import type { Row, SqlDriver, SqlValue } from '../driver.ts';
import { hasDependents, notFound } from '../errors.ts';
import { readListParams } from '../list.ts';
import { denyUnlessGranted, requireUser } from '../permissions.ts';
import { dbToApiDateTime, formatDbDateTime, newId, parseJson, toNullableString } from '../sql.ts';
import { collectViolations, optionalId, requiredId, requiredText } from '../validation.ts';
import { BOOTH_LABEL_SQL } from './booths.ts';
import {
	applyViewScope,
	freeText,
	stringSet,
	teamSubject,
	viewSubject
} from './volunteer-common.ts';

const POST_SORTS: Record<VolunteerPostSort, string> = {
	name: 'vp.name COLLATE NOCASE',
	team_name: 'vt.name COLLATE NOCASE',
	created_at: 'vp.created_at'
};

const COLUMNS = `vp.id, vp.team_id, vt.name AS team_name, vt.color AS team_color, vt.event_id,
	e.name AS event_name, vp.name, vp.instructions, vp.required_skills, vp.booth_id,
	(SELECT ${BOOTH_LABEL_SQL} FROM booths b JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id
		JOIN venues v ON v.id = f.venue_id WHERE b.id = vp.booth_id) AS booth_label,
	(SELECT COUNT(*) FROM volunteer_shifts vs WHERE vs.post_id = vp.id) AS shifts_count,
	vp.created_at, vp.updated_at`;
const FROM = `volunteer_posts vp JOIN volunteer_teams vt ON vt.id = vp.team_id
	JOIN events e ON e.id = vt.event_id`;

function toPost(row: Row): VolunteerPost {
	return {
		id: String(row.id),
		team_id: String(row.team_id),
		team_name: String(row.team_name),
		team_color: toNullableString(row.team_color),
		event_id: String(row.event_id),
		event_name: String(row.event_name),
		name: String(row.name),
		instructions: String(row.instructions ?? ''),
		required_skills: parseJson<string[]>(row.required_skills, []),
		booth_id: toNullableString(row.booth_id),
		booth_label: toNullableString(row.booth_label),
		shifts_count: Number(row.shifts_count),
		created_at: dbToApiDateTime(row.created_at),
		updated_at: dbToApiDateTime(row.updated_at)
	};
}

export async function findPost(db: SqlDriver, id: Id): Promise<VolunteerPost> {
	const row = await db.get(`SELECT ${COLUMNS} FROM ${FROM} WHERE vp.id = ?`, [id]);
	if (!row) {
		throw notFound();
	}
	return toPost(row);
}

export async function listVolunteerPosts(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Paginated<VolunteerPost>> {
	requireUser(ctx);
	const list = readListParams(args, Object.keys(POST_SORTS) as VolunteerPostSort[], {
		sort: 'name',
		direction: 'asc'
	});
	const where: string[] = [];
	const params: SqlValue[] = [];
	applyViewScope(ctx, 'vt.event_id', where, params);
	for (const [arg, column] of [
		['eventId', 'vt.event_id'],
		['teamId', 'vp.team_id']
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
			sorts: POST_SORTS,
			tieBreaker: 'vp.id',
			searchColumns: ['vp.name', 'vt.name']
		},
		toPost
	);
}

export async function getVolunteerPost(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteerPost> {
	requireUser(ctx);
	const post = await findPost(db, args.string('postId'));
	denyUnlessGranted(ctx, 'volunteer.view', await viewSubject(db, post.event_id));
	return post;
}

interface PostData {
	team_id: string;
	name: string;
	instructions: string;
	required_skills: string[];
	booth_id: string | null;
}

/**
 * Payload of create/update. Violations, in this order: `name`, `team_id` (required; unknown →
 * `validators.not_found`; update: another team → `validators.cannot_change`), `required_skills`
 * (BR-V-04), `booth_id` (unknown → `validators.not_found`, not in the event's venue →
 * `validators.booth_not_in_venue`, BR-V-03). On create, an existing team the user cannot manage →
 * `forbidden` at once.
 */
async function readPostPayload(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args,
	current: VolunteerPost | null
): Promise<PostData> {
	const payload = args.object('payload');
	const violations: Violation[] = [];
	const name = requiredText(payload, 'name', violations);
	const team_id = requiredId(payload, 'team_id', violations);
	let venueId: string | null = null;
	if (team_id && current && team_id !== current.team_id) {
		violations.push({ field: 'team_id', message: 'validators.cannot_change' });
	} else if (team_id) {
		const team = await db.get(
			`SELECT vt.event_id, e.venue_id FROM volunteer_teams vt JOIN events e ON e.id = vt.event_id
			WHERE vt.id = ?`,
			[team_id]
		);
		if (!team) {
			violations.push({ field: 'team_id', message: 'validators.not_found' });
		} else {
			venueId = String(team.venue_id);
			if (!current) {
				denyUnlessGranted(
					ctx,
					'volunteer_team.manage',
					await teamSubject(db, String(team.event_id), team_id)
				);
			}
		}
	}
	const instructions = freeText(payload, 'instructions');
	const required_skills = stringSet(payload, 'required_skills', violations, true);
	const booth_id = optionalId(payload, 'booth_id');
	if (booth_id) {
		const booth = await db.get(
			`SELECT f.venue_id FROM booths b JOIN rooms r ON r.id = b.room_id
			JOIN floors f ON f.id = r.floor_id WHERE b.id = ?`,
			[booth_id]
		);
		if (!booth) {
			violations.push({ field: 'booth_id', message: 'validators.not_found' });
		} else if (venueId !== null && String(booth.venue_id) !== venueId) {
			violations.push({ field: 'booth_id', message: 'validators.booth_not_in_venue' });
		}
	}
	collectViolations(violations);
	return { team_id, name, instructions, required_skills, booth_id };
}

export async function createVolunteerPost(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteerPost> {
	requireUser(ctx);
	const data = await readPostPayload(ctx, db, args, null);
	const id = newId();
	const now = formatDbDateTime(ctx.now());
	await db.run(
		`INSERT INTO volunteer_posts (id, team_id, name, instructions, required_skills, booth_id,
			created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)`,
		[
			id,
			data.team_id,
			data.name,
			data.instructions,
			JSON.stringify(data.required_skills),
			data.booth_id,
			now,
			now
		]
	);
	return findPost(db, id);
}

export async function updateVolunteerPost(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteerPost> {
	requireUser(ctx);
	const post = await findPost(db, args.string('postId'));
	denyUnlessGranted(
		ctx,
		'volunteer_team.manage',
		await teamSubject(db, post.event_id, post.team_id)
	);
	const data = await readPostPayload(ctx, db, args, post);
	await db.run(
		`UPDATE volunteer_posts SET name = ?, instructions = ?, required_skills = ?, booth_id = ?,
			updated_at = ? WHERE id = ?`,
		[
			data.name,
			data.instructions,
			JSON.stringify(data.required_skills),
			data.booth_id,
			formatDbDateTime(ctx.now()),
			post.id
		]
	);
	return findPost(db, post.id);
}

export async function deleteVolunteerPost(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<null> {
	requireUser(ctx);
	const post = await findPost(db, args.string('postId'));
	denyUnlessGranted(
		ctx,
		'volunteer_team.manage',
		await teamSubject(db, post.event_id, post.team_id)
	);
	// BR-V-16.
	if (post.shifts_count > 0) {
		throw hasDependents([{ kind: 'volunteer_shift', count: post.shifts_count }]);
	}
	await db.run('DELETE FROM volunteer_posts WHERE id = ?', [post.id]);
	return null;
}

export const volunteerPostCommands = {
	list_volunteer_posts: { access: 'user', handler: listVolunteerPosts },
	get_volunteer_post: { access: 'user', handler: getVolunteerPost },
	create_volunteer_post: { access: 'user', handler: createVolunteerPost },
	update_volunteer_post: { access: 'user', handler: updateVolunteerPost },
	delete_volunteer_post: { access: 'user', handler: deleteVolunteerPost }
} as const;
