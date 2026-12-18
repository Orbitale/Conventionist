/**
 * Volunteer teams (V-02, docs/VOLUNTEERS.md; contract docs/COMMANDS.md §12.2). Creating, editing
 * and deleting teams (and choosing their leads) needs `volunteering.manage` on the event; seeing
 * them `volunteer.view`.
 */
import type { Id, Paginated, Violation, VolunteerTeam, VolunteerTeamSort } from '#lib/types.ts';
import type { Args } from '../args.ts';
import { paginate } from '../common.ts';
import type { CommandContext } from '../context.ts';
import type { Row, SqlDriver, SqlValue } from '../driver.ts';
import { hasDependents, notFound } from '../errors.ts';
import { readListParams } from '../list.ts';
import { denyUnlessGranted, requireUser } from '../permissions.ts';
import { dbToApiDateTime, formatDbDateTime, newId, splitIds, toNullableString } from '../sql.ts';
import { collectViolations, optionalId, requiredId, requiredText } from '../validation.ts';
import {
	applyViewScope,
	color,
	freeText,
	loadUserRefs,
	manageSubject,
	viewSubject
} from './volunteer-common.ts';

const TEAM_SORTS: Record<VolunteerTeamSort, string> = {
	name: 'vt.name COLLATE NOCASE',
	event_name: 'e.name COLLATE NOCASE',
	created_at: 'vt.created_at'
};

const COLUMNS = `vt.id, vt.event_id, e.name AS event_name, vt.name, vt.description, vt.color,
	(SELECT GROUP_CONCAT(l.user_id) FROM (SELECT user_id FROM volunteer_team_leads
		WHERE team_id = vt.id ORDER BY user_id) l) AS lead_ids,
	(SELECT COUNT(*) FROM volunteer_posts vp WHERE vp.team_id = vt.id) AS posts_count,
	vt.created_at, vt.updated_at`;
const FROM = 'volunteer_teams vt JOIN events e ON e.id = vt.event_id';

function toTeam(row: Row): VolunteerTeam {
	return {
		id: String(row.id),
		event_id: String(row.event_id),
		event_name: String(row.event_name),
		name: String(row.name),
		description: String(row.description ?? ''),
		color: toNullableString(row.color),
		lead_ids: splitIds(row.lead_ids),
		leads: [],
		posts_count: Number(row.posts_count),
		created_at: dbToApiDateTime(row.created_at),
		updated_at: dbToApiDateTime(row.updated_at)
	};
}

/** Fills `leads` (`Ref`s "username (email)" sorted by username) of some teams. */
async function withLeads(db: SqlDriver, teams: VolunteerTeam[]): Promise<VolunteerTeam[]> {
	const refs = await loadUserRefs(db, [...new Set(teams.flatMap((team) => team.lead_ids))]);
	return teams.map((team) => ({
		...team,
		leads: refs.filter((ref) => team.lead_ids.includes(ref.id))
	}));
}

export async function findTeam(db: SqlDriver, id: Id): Promise<VolunteerTeam> {
	const row = await db.get(`SELECT ${COLUMNS} FROM ${FROM} WHERE vt.id = ?`, [id]);
	if (!row) {
		throw notFound();
	}
	return (await withLeads(db, [toTeam(row)]))[0];
}

export async function listVolunteerTeams(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Paginated<VolunteerTeam>> {
	requireUser(ctx);
	const list = readListParams(args, Object.keys(TEAM_SORTS) as VolunteerTeamSort[], {
		sort: 'name',
		direction: 'asc'
	});
	const where: string[] = [];
	const params: SqlValue[] = [];
	applyViewScope(ctx, 'vt.event_id', where, params);
	const eventId = optionalId(args, 'eventId');
	if (eventId) {
		where.push('vt.event_id = ?');
		params.push(eventId);
	}
	const page = await paginate(
		db,
		list,
		{
			select: COLUMNS,
			from: FROM,
			where,
			params,
			sorts: TEAM_SORTS,
			tieBreaker: 'vt.id',
			searchColumns: ['vt.name', 'e.name']
		},
		toTeam
	);
	return { ...page, items: await withLeads(db, page.items) };
}

export async function getVolunteerTeam(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteerTeam> {
	requireUser(ctx);
	const team = await findTeam(db, args.string('teamId'));
	denyUnlessGranted(ctx, 'volunteer.view', await viewSubject(db, team.event_id));
	return team;
}

interface TeamData {
	event_id: string;
	name: string;
	description: string;
	color: string | null;
	/** `null` = unchanged (update without `lead_ids`). */
	lead_ids: string[] | null;
}

/**
 * Payload of create/update. Violations, in this order: `name`, `event_id` (required; unknown →
 * `validators.not_found`; update: another event → `validators.cannot_change`), `color`,
 * `lead_ids` (`validators.user_not_found`). On create, an existing event the user cannot manage →
 * `forbidden` at once.
 */
async function readTeamPayload(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args,
	current: VolunteerTeam | null
): Promise<TeamData> {
	const payload = args.object('payload');
	const violations: Violation[] = [];
	const name = requiredText(payload, 'name', violations);
	const event_id = requiredId(payload, 'event_id', violations);
	if (event_id && current && event_id !== current.event_id) {
		violations.push({ field: 'event_id', message: 'validators.cannot_change' });
	} else if (event_id && !current) {
		if (await db.get('SELECT id FROM events WHERE id = ?', [event_id])) {
			denyUnlessGranted(ctx, 'volunteering.manage', await manageSubject(db, event_id));
		} else {
			violations.push({ field: 'event_id', message: 'validators.not_found' });
		}
	}
	const description = freeText(payload, 'description');
	const teamColor = color(payload, 'color', violations);
	let lead_ids: string[] | null = null;
	if (payload.has('lead_ids') || !current) {
		const ids = payload.value('lead_ids') === null ? [] : payload.stringList('lead_ids', []);
		lead_ids = [...new Set(ids.map((id) => id.trim()).filter((id) => id !== ''))];
		if (lead_ids.length) {
			const found = await db.query(
				`SELECT id FROM users WHERE id IN (${lead_ids.map(() => '?').join(', ')})`,
				lead_ids
			);
			if (found.length !== lead_ids.length) {
				violations.push({ field: 'lead_ids', message: 'validators.user_not_found' });
			}
		}
	}
	collectViolations(violations);
	return { event_id, name, description, color: teamColor, lead_ids };
}

async function writeLeads(tx: SqlDriver, teamId: Id, leadIds: string[] | null): Promise<void> {
	if (leadIds === null) {
		return;
	}
	await tx.run('DELETE FROM volunteer_team_leads WHERE team_id = ?', [teamId]);
	for (const userId of leadIds) {
		await tx.run('INSERT INTO volunteer_team_leads (team_id, user_id) VALUES (?, ?)', [
			teamId,
			userId
		]);
	}
}

export async function createVolunteerTeam(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteerTeam> {
	requireUser(ctx);
	const data = await readTeamPayload(ctx, db, args, null);
	const id = newId();
	const now = formatDbDateTime(ctx.now());
	await db.transaction(async (tx) => {
		await tx.run(
			`INSERT INTO volunteer_teams (id, event_id, name, description, color, created_at, updated_at)
			VALUES (?, ?, ?, ?, ?, ?, ?)`,
			[id, data.event_id, data.name, data.description, data.color, now, now]
		);
		await writeLeads(tx, id, data.lead_ids);
	});
	return findTeam(db, id);
}

export async function updateVolunteerTeam(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteerTeam> {
	requireUser(ctx);
	const team = await findTeam(db, args.string('teamId'));
	denyUnlessGranted(ctx, 'volunteering.manage', await manageSubject(db, team.event_id));
	const data = await readTeamPayload(ctx, db, args, team);
	await db.transaction(async (tx) => {
		await tx.run(
			'UPDATE volunteer_teams SET name = ?, description = ?, color = ?, updated_at = ? WHERE id = ?',
			[data.name, data.description, data.color, formatDbDateTime(ctx.now()), team.id]
		);
		await writeLeads(tx, team.id, data.lead_ids);
	});
	return findTeam(db, team.id);
}

export async function deleteVolunteerTeam(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<null> {
	requireUser(ctx);
	const team = await findTeam(db, args.string('teamId'));
	denyUnlessGranted(ctx, 'volunteering.manage', await manageSubject(db, team.event_id));
	// BR-V-16.
	if (team.posts_count > 0) {
		throw hasDependents([{ kind: 'volunteer_post', count: team.posts_count }]);
	}
	await db.run('DELETE FROM volunteer_teams WHERE id = ?', [team.id]);
	return null;
}

export const volunteerTeamCommands = {
	list_volunteer_teams: { access: 'user', handler: listVolunteerTeams },
	get_volunteer_team: { access: 'user', handler: getVolunteerTeam },
	create_volunteer_team: { access: 'user', handler: createVolunteerTeam },
	update_volunteer_team: { access: 'user', handler: updateVolunteerTeam },
	delete_volunteer_team: { access: 'user', handler: deleteVolunteerTeam }
} as const;
